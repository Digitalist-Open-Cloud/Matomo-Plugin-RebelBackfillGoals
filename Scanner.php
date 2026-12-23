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
use Piwik\Tracker\Action;
use Piwik\Tracker\PageUrl;

/**
 * Goes through the stored actions of a website in the order they happened and returns those that convert a goal.
 * Reads only, from the reader database when Matomo has one.
 */
class Scanner
{
    public const ACTIONS_PER_BATCH = 5000;
    private const URL_TYPES = [
        GoalMatcher::PAGEVIEW => Action::TYPE_PAGE_URL,
        GoalMatcher::DOWNLOAD => Action::TYPE_DOWNLOAD,
        GoalMatcher::OUTLINK => Action::TYPE_OUTLINK,
    ];

    /** @var int */
    private $idSite;
    /** @var array */
    private $goal;
    /** @var int */
    private $batch;
    /** @var array<int, array{type: int, text: string}> rows of log_action that were looked up */
    private $actions = [];
    /** @var array<int, bool> whether the text of an action matches the goal */
    private $matches = [];

    public function __construct(int $idSite, array $goal, int $batch = self::ACTIONS_PER_BATCH)
    {
        $this->idSite = $idSite;
        $this->goal = $goal;
        $this->batch = $batch;
    }

    /**
     * @param string $from first moment that counts, UTC
     * @param string $to first moment that no longer counts, UTC
     * @param string $afterTime time of the action read last, or $from to begin
     * @param int $afterId the action read last, 0 to begin
     * @return array{hits: array[], time: string, id: int, done: bool} `hits` have idlink_va, idvisit, server_time,
     *         revenue and matched, the text that matched
     */
    public function next(string $from, string $to, string $afterTime, int $afterId): array
    {
        $read = Db::getReader()->fetchAll(
            'SELECT idlink_va, idvisit, server_time, idaction_url, idaction_name, custom_float,
                    idaction_event_category, idaction_event_action, idaction_content_name
               FROM ' . Common::prefixTable('log_link_visit_action') . '
              WHERE idsite = ? AND server_time >= ? AND server_time < ? AND NOT (server_time = ? AND idlink_va <= ?)
              ORDER BY server_time, idlink_va
              LIMIT ' . $this->batch,
            [$this->idSite, max($from, $afterTime), $to, $afterTime, $afterId]
        );

        $kind = GoalMatcher::kind($this->goal);
        $column = GoalMatcher::column($this->goal);
        $rows = array_values(array_filter($read, static function (array $row) use ($kind): bool {
            $isEvent = !empty($row['idaction_event_category']);
            if ($kind === GoalMatcher::EVENT) {
                return $isEvent;
            }

            // an event and a piece of content carry the address of their page
            return !$isEvent && empty($row['idaction_content_name']) && !empty($row['idaction_url']);
        }));
        $this->lookUp(array_merge(array_column($rows, 'idaction_url'), array_column($rows, $column)));

        $hits = [];
        foreach ($rows as $row) {
            $idAction = (int) $row[$column];
            if (
                ($kind !== GoalMatcher::EVENT && $this->typeOf((int) $row['idaction_url']) !== self::URL_TYPES[$kind])
                || !$this->isMatch($idAction)
            ) {
                continue;
            }
            $hits[] = [
                'idlink_va' => (int) $row['idlink_va'],
                'idvisit' => (int) $row['idvisit'],
                'server_time' => $row['server_time'],
                'revenue' => $this->revenueOf($row),
                'matched' => $this->actions[$idAction]['text'] ?? '',
            ];
        }

        $last = end($read);

        return [
            'hits' => $hits,
            'time' => $last ? $last['server_time'] : $afterTime,
            'id' => $last ? (int) $last['idlink_va'] : $afterId,
            'done' => count($read) < $this->batch,
        ];
    }

    private function revenueOf(array $row): float
    {
        $usesEventValue = GoalMatcher::kind($this->goal) === GoalMatcher::EVENT && !empty($this->goal['event_value_as_revenue']);

        return (float) ($usesEventValue && $row['custom_float'] !== null ? $row['custom_float'] : $this->goal['revenue']);
    }

    /**
     * @param array<int|string|null> $idActions
     */
    private function lookUp(array $idActions): void
    {
        $unknown = array_diff_key(array_flip(array_map('intval', array_filter($idActions))), $this->actions);
        foreach (array_chunk(array_keys($unknown), 1000) as $ids) {
            $found = Db::getReader()->fetchAll(
                'SELECT idaction, name, type, url_prefix FROM ' . Common::prefixTable('log_action') . '
                  WHERE idaction IN (' . implode(',', $ids) . ')'
            );
            foreach ($found as $action) {
                $text = $action['url_prefix'] === null
                    ? (string) $action['name']
                    : PageUrl::reconstructNormalizedUrl((string) $action['name'], (int) $action['url_prefix']);
                $this->actions[(int) $action['idaction']] = ['type' => (int) $action['type'], 'text' => $text];
            }
        }
    }

    private function typeOf(int $idAction): int
    {
        return $this->actions[$idAction]['type'] ?? 0;
    }

    private function isMatch(int $idAction): bool
    {
        if (!isset($this->matches[$idAction])) {
            // an event without a name has no action; the tracker compares an empty text then
            $this->matches[$idAction] = GoalMatcher::matches($this->goal, $this->actions[$idAction]['text'] ?? '');
        }

        return $this->matches[$idAction];
    }
}
