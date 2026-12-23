<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\Common;
use Piwik\Config;
use Piwik\Date;
use Piwik\Db;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\Goals\API as GoalsAPI;

/**
 * Finds the conversions earlier visits would have had, adds them and takes them away again.
 *
 * A run works in small steps, so that the page, the hourly task and the console can take turns on it.
 */
class Backfill
{
    public const PREVIEW_MAX_DAYS = 7;
    private const EXAMPLES = 10;

    /** @var int how many stored actions one step of a run reads */
    public $actionsPerStep = Scanner::ACTIONS_PER_BATCH;

    /** @var Model */
    private $model;
    /** @var Writer */
    private $writer;
    /** @var SystemSettings */
    private $settings;
    /** @var ArchiveInvalidator */
    private $invalidator;
    /** @var LoggerInterface */
    private $logger;
    /** @var array<int, Scanner> by run, so that a run looks an action up once */
    private $scanners = [];

    public function __construct(Model $model, Writer $writer, SystemSettings $settings, ArchiveInvalidator $invalidator, LoggerInterface $logger)
    {
        $this->model = $model;
        $this->writer = $writer;
        $this->settings = $settings;
        $this->invalidator = $invalidator;
        $this->logger = $logger;
    }

    /**
     * @return array{start_date: ?string, end_date: ?string, max_days: int, preview_max_days: int}
     */
    public function period(int $idSite): array
    {
        $days = new SiteDays($idSite);
        $earliest = $days->earliest();
        $latest = $days->yesterday();
        $hasDays = $earliest !== null && $earliest <= $latest;

        return [
            'start_date' => $hasDays ? $earliest : null,
            'end_date' => $hasDays ? $latest : null,
            'max_days' => $this->settings->getMaxDays(),
            'preview_max_days' => self::PREVIEW_MAX_DAYS,
        ];
    }

    /**
     * Searches a few days and changes nothing.
     *
     * @param float $seconds how long to search at most; `is_complete` tells whether that was enough
     */
    public function preview(int $idSite, array $goal, string $from, string $to, float $seconds = 10): array
    {
        $this->check($idSite, $goal, $from, $to, self::PREVIEW_MAX_DAYS);

        return $this->search($idSite, $goal, $from, $to, microtime(true) + $seconds, null);
    }

    /**
     * Searches a whole period as a run would and changes nothing.
     *
     * @param callable|null $progress function (string $day): void, called with the day the search has reached
     */
    public function dryRun(int $idSite, array $goal, string $from, string $to, ?callable $progress = null): array
    {
        $this->check($idSite, $goal, $from, $to, $this->settings->getMaxDays());

        return $this->search($idSite, $goal, $from, $to, null, $progress);
    }

    /**
     * Creates a run that adds the conversions of a period. Nothing is added before advance() works on it.
     */
    public function start(int $idSite, array $goal, string $from, string $to, string $login): array
    {
        $this->check($idSite, $goal, $from, $to, $this->settings->getMaxDays());
        if ($this->model->findWorking($idSite)) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorRunInProgress'));
        }

        $days = new SiteDays($idSite);
        $idRun = $this->model->add([
            'idsite' => $idSite,
            'idgoal' => (int) $goal['idgoal'],
            'goal_name' => $goal['name'],
            'definition' => json_encode(GoalMatcher::definition($goal)),
            'date_from' => $from,
            'date_to' => $to,
            'ts_from' => $days->startOf($from),
            'ts_to' => $days->endOf($to),
            'status' => Model::ADDING,
            'cursor_time' => $days->startOf($from),
            'login' => $login,
            'ts_created' => Date::now()->getDatetime(),
        ]);

        return $this->model->find($idSite, $idRun);
    }

    /**
     * Turns a run into the task to take its conversions away, also one that is still adding.
     */
    public function undo(array $run): void
    {
        $changed = $this->model->update(
            (int) $run['idrun'],
            ['status' => Model::UNDOING, 'error' => null, 'ts_finished' => null],
            Model::UNDOABLE
        );
        if (!$changed) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorNothingToUndo'));
        }
    }

    /**
     * Works on a run until it is finished or the time is up.
     *
     * @return bool whether work is left; false also when a step failed, the run then has the reason in `error`
     */
    public function advance(int $idSite, int $idRun, float $seconds): bool
    {
        $lock = self::lockName($idSite);
        if (!Db::getDbLock($lock, 1)) {
            return true; // another process is working on the runs of this website
        }
        try {
            $end = microtime(true) + $seconds;
            do {
                $run = $this->model->find($idSite, $idRun);
                if ($run === null || !in_array($run['status'], Model::WORKING, true)) {
                    return false;
                }
                $hasMore = $this->step($run);
            } while ($hasMore && microtime(true) < $end);

            return $hasMore;
        } finally {
            Db::releaseDbLock($lock);
        }
    }

    /**
     * Goes on with the unfinished runs of all websites, the oldest first.
     */
    public function advanceAll(float $seconds): void
    {
        $end = microtime(true) + $seconds;
        foreach ($this->model->findWorking() as $run) {
            if (microtime(true) >= $end) {
                return;
            }
            $this->advance((int) $run['idsite'], (int) $run['idrun'], $end - microtime(true));
        }
    }

    private function step(array $run): bool
    {
        $db = Db::get();
        if (!$db instanceof \Zend_Db_Adapter_Abstract) {
            throw new \Exception('RebelBackfillGoals needs the database connection of the Matomo interface.');
        }
        $db->beginTransaction();
        try {
            $times = $run['status'] === Model::ADDING ? $this->addNext($run) : $this->removeNext($run);
            if ($times === null) {
                $db->rollBack(); // somebody gave the run another task meanwhile: this step did not happen
                return true;
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            $this->model->update((int) $run['idrun'], ['error' => $e->getMessage()], Model::WORKING);
            $this->logger->error('RebelBackfillGoals: run {run} failed: {exception}', ['run' => $run['idrun'], 'exception' => $e]);

            return false;
        }
        $this->markReports((int) $run['idsite'], $times);
        $after = $this->model->find((int) $run['idsite'], (int) $run['idrun']);

        return $after !== null && in_array($after['status'], Model::WORKING, true);
    }

    /**
     * @return string[]|null the times of the conversions that were added, null when the run was changed meanwhile
     */
    private function addNext(array $run): ?array
    {
        $idRun = (int) $run['idrun'];
        $idSite = (int) $run['idsite'];
        $goal = GoalsAPI::getInstance()->getGoal($idSite, (int) $run['idgoal']);
        if (empty($goal) || !GoalMatcher::isSupported($goal) || json_encode(GoalMatcher::definition($goal)) !== $run['definition']) {
            $stopped = ['status' => Model::STOPPED, 'error' => Piwik::translate('RebelBackfillGoals_ErrorGoalChanged'), 'ts_finished' => Date::now()->getDatetime()];

            return $this->model->update($idRun, $stopped, [Model::ADDING]) ? [] : null;
        }

        $this->scanners[$idRun] = $this->scanners[$idRun] ?? new Scanner($idSite, $goal, $this->actionsPerStep);
        $batch = $this->scanners[$idRun]->next($run['ts_from'], $run['ts_to'], $run['cursor_time'], (int) $run['cursor_id']);
        $seen = [];
        $hits = $this->writer->withoutExisting((int) $goal['idgoal'], !empty($goal['allow_multiple']), $batch['hits'], $seen);
        $added = $this->writer->add($idRun, $goal, $hits);

        $values = [
            'cursor_time' => $batch['time'],
            'cursor_id' => $batch['id'],
            'conversions' => $run['conversions'] + count($added),
            'revenue' => $run['revenue'] + array_sum(array_column($added, 'revenue')),
            'error' => null,
        ];
        if ($batch['done']) {
            $values += ['status' => Model::DONE, 'ts_finished' => Date::now()->getDatetime()];
        }

        return $this->model->update($idRun, $values, [Model::ADDING]) ? array_column($added, 'server_time') : null;
    }

    /**
     * @return string[]|null the times of the conversions that were taken away, null when the run was changed meanwhile
     */
    private function removeNext(array $run): ?array
    {
        $times = $this->writer->remove((int) $run['idrun']);
        if ($times !== null) {
            return $times;
        }
        $undone = ['status' => Model::UNDONE, 'ts_finished' => Date::now()->getDatetime(), 'error' => null];

        return $this->model->update((int) $run['idrun'], $undone, [Model::UNDOING]) ? [] : null;
    }

    /**
     * Tells Matomo to process the reports of the changed days again. Whole reports, not only those of goals:
     * conversions are in the reports of most plugins. After every step, also for a day that was marked before:
     * Matomo may have processed its reports in between.
     *
     * @param string[] $times UTC
     */
    private function markReports(int $idSite, array $times): void
    {
        $siteDays = new SiteDays($idSite);
        $days = [];
        foreach (array_unique($times) as $time) {
            $day = $siteDays->dayOf($time);
            $days[$day] = Date::factory($day);
        }
        if ($days) {
            $this->invalidator->markArchivesAsInvalidated([$idSite], array_values($days), false);
        }
    }

    private function search(int $idSite, array $goal, string $from, string $to, ?float $deadline, ?callable $progress): array
    {
        $siteDays = new SiteDays($idSite);
        $scanner = new Scanner($idSite, $goal);
        $tsFrom = $siteDays->startOf($from);
        $tsTo = $siteDays->endOf($to);
        $position = ['time' => $tsFrom, 'id' => 0, 'done' => false];
        // ponytail: one entry for each visit that converts; a database table if a dry run ever meets tens of millions
        $seen = [];
        $days = [];
        $examples = [];

        while (!$position['done'] && ($deadline === null || microtime(true) < $deadline)) {
            $position = $scanner->next($tsFrom, $tsTo, $position['time'], $position['id']);
            $hits = $this->writer->withoutExisting((int) $goal['idgoal'], !empty($goal['allow_multiple']), $position['hits'], $seen);
            foreach ($hits as $hit) {
                $day = $siteDays->dayOf($hit['server_time']);
                $days[$day] = $days[$day] ?? ['date' => $day, 'conversions' => 0, 'revenue' => 0.0];
                $days[$day]['conversions']++;
                $days[$day]['revenue'] += $hit['revenue'];
                if (count($examples) < self::EXAMPLES) {
                    $examples[] = [
                        'idvisit' => $hit['idvisit'],
                        'time' => $siteDays->localTime($hit['server_time']),
                        'matched' => Common::unsanitizeInputValue($hit['matched']),
                        'revenue' => $hit['revenue'],
                    ];
                }
            }
            if ($progress) {
                $progress($position['done'] ? $to : $siteDays->dayOf($position['time']));
            }
        }
        ksort($days);

        return [
            'idsite' => $idSite,
            'idgoal' => (int) $goal['idgoal'],
            'goal_name' => $goal['name'],
            'start_date' => $from,
            'end_date' => $to,
            'is_complete' => $position['done'],
            'conversions' => array_sum(array_column($days, 'conversions')),
            'revenue' => array_sum(array_column($days, 'revenue')),
            'days' => array_values($days),
            'examples' => $examples,
        ];
    }

    private function check(int $idSite, array $goal, string $from, string $to, int $maxDays): void
    {
        if (!GoalMatcher::isSupported($goal)) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorGoalNotSupported'));
        }
        if (!SiteDays::isDay($from) || !SiteDays::isDay($to) || $from > $to) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorDates'));
        }
        if ((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400 + 1 > $maxDays) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorTooManyDays', [$maxDays]));
        }
        $period = $this->period($idSite);
        if ($period['start_date'] === null) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorNoDays'));
        }
        if ($from < $period['start_date'] || $to > $period['end_date']) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorOutsideDays', [$period['start_date'], $period['end_date']]));
        }
    }

    /**
     * MySQL shares the names of its locks between the databases of a server.
     */
    private static function lockName(int $idSite): string
    {
        $database = Config::getInstance()->database;

        return 'RebelBackfillGoals.' . substr(sha1(($database['dbname'] ?? '') . Common::prefixTable('')), 0, 12) . '.' . $idSite;
    }
}
