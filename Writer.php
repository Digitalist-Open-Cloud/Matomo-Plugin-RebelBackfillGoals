<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Tracker\Action;
use Piwik\Tracker\PageUrl;

/**
 * Adds conversions to the raw data of Matomo and takes them away again. The caller opens the transaction.
 *
 * The rows are written here and not sent through the tracker: nothing that listens to new conversions, such as a
 * plugin that reports them to an ad network, hears of an old one.
 */
class Writer
{
    private const MAX_BUSTER = 4294967295;
    private const REMOVED_PER_STEP = 1000;

    /**
     * Leaves out what the goal already has: any conversion of the visit for a goal that counts once in a visit,
     * the conversion of the same action for one that counts every time.
     *
     * @param array[] $hits as Scanner::next() returns them, in the order they happened
     * @param array<int, true> $seen the visits found earlier in the same search; a goal that counts once gets them added
     * @return array[] the hits that are new, each with the `buster` its conversion gets
     */
    public function withoutExisting(int $idGoal, bool $allowMultiple, array $hits, array &$seen): array
    {
        if (!$hits) {
            return [];
        }
        $existing = Db::fetchAll(
            'SELECT idvisit, idlink_va, server_time, buster FROM ' . Common::prefixTable('log_conversion') . '
              WHERE idgoal = ? AND idvisit IN (' . self::ids(array_column($hits, 'idvisit')) . ')',
            [$idGoal]
        );
        $taken = [];
        foreach ($existing as $conversion) {
            $idVisit = (int) $conversion['idvisit'];
            $taken[$idVisit] = true;
            $taken[$idVisit . ' buster ' . $conversion['buster']] = true;
            // a conversion from before Matomo stored its action is told by its time
            $taken[$idVisit . ' ' . ($conversion['idlink_va'] ?: $conversion['server_time'])] = true;
        }

        $new = [];
        foreach ($hits as $hit) {
            $idVisit = $hit['idvisit'];
            if (!$allowMultiple) {
                if (isset($taken[$idVisit]) || isset($seen[$idVisit])) {
                    continue;
                }
                $seen[$idVisit] = true;
                $new[] = $hit + ['buster' => 0];
                continue;
            }
            $buster = $hit['idlink_va'] % self::MAX_BUSTER + 1;
            if (
                isset($taken[$idVisit . ' ' . $hit['idlink_va']])
                || isset($taken[$idVisit . ' ' . $hit['server_time']])
                || isset($taken[$idVisit . ' buster ' . $buster])
            ) {
                continue;
            }
            $new[] = $hit + ['buster' => $buster];
        }

        return $new;
    }

    /**
     * @param array $goal the goal as Matomo has it
     * @param array[] $hits as withoutExisting() returns them
     * @return array[] the conversions that were added: idvisit, server_time, revenue
     */
    public function add(int $idRun, array $goal, array $hits): array
    {
        if (!$hits) {
            return [];
        }
        $added = Common::prefixTable(Model::ADDED);
        $conversion = Common::prefixTable('log_conversion');
        $visit = Common::prefixTable('log_visit');
        $action = Common::prefixTable('log_link_visit_action');
        $logAction = Common::prefixTable('log_action');
        $mine = 'r.idrun = ' . $idRun . ' AND r.idlink_va IN (' . self::ids(array_column($hits, 'idlink_va')) . ')';
        $sameConversion = 'c.idvisit = r.idvisit AND c.idgoal = r.idgoal AND c.buster = r.buster AND c.idlink_va = r.idlink_va';

        $bind = [];
        foreach ($hits as $hit) {
            array_push($bind, $hit['idvisit'], $goal['idgoal'], $hit['buster'], $idRun, $hit['idlink_va'], $hit['server_time']);
        }
        Db::query(
            "INSERT IGNORE INTO `$added` (idvisit, idgoal, buster, idrun, idlink_va, server_time)
             VALUES " . implode(', ', array_fill(0, count($hits), '(?, ?, ?, ?, ?, ?)')),
            $bind
        );
        Db::query("UPDATE `$added` r INNER JOIN `$visit` v ON v.idvisit = r.idvisit
                      SET r.was_converted = COALESCE(v.visit_goal_converted, 0) WHERE $mine");

        // Matomo copies the columns a visit and a conversion share from the visit, as the tracker does
        $shared = array_diff(
            array_keys(array_intersect_key(DbHelper::getTableColumns($visit), DbHelper::getTableColumns($conversion))),
            ['idvisit']
        );
        $prefixes = '';
        foreach (PageUrl::$urlPrefixMap as $prefix => $id) {
            $prefixes .= ' WHEN ' . (int) $id . " THEN '$prefix'";
        }
        $usesEventValue = GoalMatcher::kind($goal) === GoalMatcher::EVENT && !empty($goal['event_value_as_revenue']);
        Db::query(
            "INSERT IGNORE INTO `$conversion`
                    (idvisit, idgoal, buster, server_time, idlink_va, idaction_url, url, revenue, pageviews_before, `"
            . implode('`, `', $shared) . "`)
             SELECT r.idvisit, r.idgoal, r.buster, a.server_time, a.idlink_va, a.idaction_url,
                    COALESCE(CONCAT(CASE la.url_prefix $prefixes ELSE '' END, la.name), ''),
                    IF(? = 1 AND a.custom_float IS NOT NULL, a.custom_float, ?),
                    LEAST(65535, (SELECT COUNT(*) FROM `$action` p
                                   INNER JOIN `$logAction` pa ON pa.idaction = p.idaction_url AND pa.type = " . Action::TYPE_PAGE_URL . "
                                   WHERE p.idvisit = a.idvisit AND p.idlink_va <= a.idlink_va
                                     AND p.idaction_event_category IS NULL AND p.idaction_content_name IS NULL)),
                    v.`" . implode('`, v.`', $shared) . "`
               FROM `$added` r
              INNER JOIN `$action` a ON a.idlink_va = r.idlink_va
              INNER JOIN `$visit` v ON v.idvisit = r.idvisit
               LEFT JOIN `$logAction` la ON la.idaction = a.idaction_url
              WHERE $mine",
            [$usesEventValue ? 1 : 0, (float) $goal['revenue']]
        );

        // the tracker may have stored a conversion under the same key meanwhile: that one is not ours
        Db::query("DELETE r FROM `$added` r LEFT JOIN `$conversion` c ON $sameConversion WHERE $mine AND c.idvisit IS NULL");
        Db::query("UPDATE `$visit` v INNER JOIN `$added` r ON r.idvisit = v.idvisit SET v.visit_goal_converted = 1 WHERE $mine");

        return Db::fetchAll(
            "SELECT c.idvisit, c.server_time, c.revenue FROM `$added` r INNER JOIN `$conversion` c ON $sameConversion WHERE $mine"
        );
    }

    /**
     * Takes away the next conversions a run has added.
     *
     * @return string[]|null the times of the conversions that were handled, null when none are left
     */
    public function remove(int $idRun): ?array
    {
        $added = Common::prefixTable(Model::ADDED);
        $conversion = Common::prefixTable('log_conversion');
        $visit = Common::prefixTable('log_visit');
        $records = Db::fetchAll(
            "SELECT idlink_va, server_time FROM `$added` WHERE idrun = ? ORDER BY idlink_va LIMIT " . self::REMOVED_PER_STEP,
            [$idRun]
        );
        if (!$records) {
            return null;
        }
        $mine = 'r.idrun = ' . $idRun . ' AND r.idlink_va IN (' . self::ids(array_column($records, 'idlink_va')) . ')';

        // another added conversion of the visit, which found it converted by this one, resets the visit when it goes
        Db::query("UPDATE `$added` o INNER JOIN `$added` r ON r.idvisit = o.idvisit
                      SET o.was_converted = 0 WHERE $mine AND r.was_converted = 0 AND o.idlink_va <> r.idlink_va");
        Db::query("DELETE c FROM `$conversion` c INNER JOIN `$added` r
                       ON c.idvisit = r.idvisit AND c.idgoal = r.idgoal AND c.buster = r.buster AND c.idlink_va = r.idlink_va
                    WHERE $mine");
        // an abandoned cart, which has the goal -1, does not make a visit a converted one
        Db::query("UPDATE `$visit` v INNER JOIN `$added` r ON r.idvisit = v.idvisit
                      SET v.visit_goal_converted = 0
                    WHERE $mine AND r.was_converted = 0
                      AND NOT EXISTS (SELECT 1 FROM `$conversion` c WHERE c.idvisit = v.idvisit AND c.idgoal >= 0)");
        Db::query("DELETE r FROM `$added` r WHERE $mine");

        return array_column($records, 'server_time');
    }

    /**
     * @param array<int|string> $ids
     */
    private static function ids(array $ids): string
    {
        return implode(',', array_map('intval', $ids)) ?: '0';
    }
}
