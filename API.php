<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Piwik;
use Piwik\Plugins\Goals\API as GoalsAPI;

/**
 * Fills a goal with the conversions that earlier visits would have had. Matomo counts a goal from the moment it is
 * created; this API finds the stored page views, downloads, outlinks and events that match the goal and adds a
 * conversion for each.
 *
 * `preview` shows what a few days would get. `startBackfill` creates a run for a period and `continueRun` works on
 * it; the hourly task of Matomo goes on with it too. `undoRun` takes away what a run has added. Every method needs
 * admin access to the website.
 *
 * @method static \Piwik\Plugins\RebelBackfillGoals\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    private const SECONDS_PER_REQUEST = 3;

    /** @var Backfill */
    private $backfill;
    /** @var Model */
    private $model;

    public function __construct(Backfill $backfill, Model $model)
    {
        $this->backfill = $backfill;
        $this->model = $model;
    }

    /**
     * The goals of a website, and whether they can be backfilled. A goal that is triggered manually or by the length
     * of a visit cannot: earlier visits hold no trace of it.
     *
     * @param int $idSite
     * @return array[] `idgoal`, `name`, `match_attribute`, `is_supported`
     */
    public function getGoals(int $idSite): array
    {
        Piwik::checkUserHasAdminAccess($idSite);

        return array_values(array_map(static function (array $goal): array {
            return [
                'idgoal' => (int) $goal['idgoal'],
                'name' => $goal['name'],
                'match_attribute' => $goal['match_attribute'],
                'is_supported' => GoalMatcher::isSupported($goal),
            ];
        }, GoalsAPI::getInstance()->getGoals($idSite)));
    }

    /**
     * The days of a website that can be backfilled.
     *
     * @param int $idSite
     * @return array `start_date` and `end_date` (YYYY-MM-DD in the time zone of the website, null when there are no
     *               days), `max_days` (the most days one backfill may cover) and `preview_max_days`
     */
    public function getPeriod(int $idSite): array
    {
        Piwik::checkUserHasAdminAccess($idSite);

        return $this->backfill->period($idSite);
    }

    /**
     * Searches a few days for the conversions a backfill would add. Changes nothing.
     *
     * @param int $idSite
     * @param int $idGoal
     * @param string $startDate YYYY-MM-DD
     * @param string $endDate YYYY-MM-DD, at most `preview_max_days` days from `startDate`
     * @return array `conversions`, `revenue`, `days` (`date`, `conversions`, `revenue`), `examples` (`idvisit`,
     *               `time`, `matched`, `revenue`) and `is_complete`, which is false when the search took too long
     *               to finish
     */
    public function preview(int $idSite, int $idGoal, string $startDate, string $endDate): array
    {
        Piwik::checkUserHasAdminAccess($idSite);

        return $this->backfill->preview($idSite, $this->goal($idSite, $idGoal), trim($startDate), trim($endDate));
    }

    /**
     * Creates a run that adds the conversions of a period. Continue with `continueRun`, or leave it to the hourly
     * task. A website has one unfinished run at a time.
     *
     * @param int $idSite
     * @param int $idGoal
     * @param string $startDate YYYY-MM-DD
     * @param string $endDate YYYY-MM-DD, at most `max_days` days from `startDate`
     * @return array the run, as `getRun` returns it
     */
    public function startBackfill(int $idSite, int $idGoal, string $startDate, string $endDate): array
    {
        Piwik::checkUserHasAdminAccess($idSite);
        $run = $this->backfill->start($idSite, $this->goal($idSite, $idGoal), trim($startDate), trim($endDate), (string) Piwik::getCurrentUserLogin());

        return self::present($run);
    }

    /**
     * Works on a run for a few seconds. Call it again while `is_working` is true and `error` is null.
     *
     * @param int $idSite
     * @param int $idRun
     * @return array the run, as `getRun` returns it
     */
    public function continueRun(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasAdminAccess($idSite);
        $this->run($idSite, $idRun);
        $this->backfill->advance($idSite, $idRun, self::SECONDS_PER_REQUEST);

        return self::present($this->run($idSite, $idRun));
    }

    /**
     * @param int $idSite
     * @param int $idRun
     * @return array `idrun`, `idsite`, `idgoal`, `goal_name`, `start_date`, `end_date`, `status` (`adding`, `done`,
     *               `stopped` when the goal was changed or deleted during the run, `undoing`, `undone`),
     *               `is_working`, `progress` (0 to 100 while adding, else null), `conversions` and `revenue` (what
     *               the run has added), `login`, `created` and `finished` (UTC), `error` (why the last step failed,
     *               or null) and `can_undo`
     */
    public function getRun(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasAdminAccess($idSite);

        return self::present($this->run($idSite, $idRun));
    }

    /**
     * @param int $idSite
     * @return array[] the runs of the website as `getRun` returns them, the latest first
     */
    public function getRuns(int $idSite): array
    {
        Piwik::checkUserHasAdminAccess($idSite);

        return array_map([self::class, 'present'], $this->model->findOfSite($idSite));
    }

    /**
     * Turns a run into the task to take away the conversions it has added. Continue with `continueRun`, or leave it
     * to the hourly task.
     *
     * @param int $idSite
     * @param int $idRun a run with the status `adding`, `done` or `stopped`
     * @return array the run, as `getRun` returns it
     */
    public function undoRun(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasAdminAccess($idSite);
        $this->backfill->undo($this->run($idSite, $idRun));

        return self::present($this->run($idSite, $idRun));
    }

    private function goal(int $idSite, int $idGoal): array
    {
        $goal = GoalsAPI::getInstance()->getGoal($idSite, $idGoal);
        if (empty($goal)) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorNoGoal'));
        }

        return $goal;
    }

    private function run(int $idSite, int $idRun): array
    {
        $run = $this->model->find($idSite, $idRun);
        if ($run === null) {
            throw new \Exception(Piwik::translate('RebelBackfillGoals_ErrorNoRun'));
        }

        return $run;
    }

    private static function present(array $run): array
    {
        $progress = null;
        if ($run['status'] === Model::ADDING) {
            $from = strtotime($run['ts_from'] . ' UTC');
            $length = max(1, strtotime($run['ts_to'] . ' UTC') - $from);
            $progress = (int) floor(min(1, max(0, (strtotime($run['cursor_time'] . ' UTC') - $from) / $length)) * 100);
        }

        return [
            'idrun' => (int) $run['idrun'],
            'idsite' => (int) $run['idsite'],
            'idgoal' => (int) $run['idgoal'],
            'goal_name' => $run['goal_name'],
            'start_date' => $run['date_from'],
            'end_date' => $run['date_to'],
            'status' => $run['status'],
            'is_working' => in_array($run['status'], Model::WORKING, true),
            'progress' => $progress,
            'conversions' => (int) $run['conversions'],
            'revenue' => (float) $run['revenue'],
            'login' => $run['login'],
            'created' => $run['ts_created'],
            'finished' => $run['ts_finished'],
            // the text of a database error names tables and queries
            'error' => $run['error'] === null || $run['status'] === Model::STOPPED || Piwik::hasUserSuperUserAccess()
                ? $run['error']
                : Piwik::translate('RebelBackfillGoals_ErrorStep'),
            'can_undo' => in_array($run['status'], Model::UNDOABLE, true),
        ];
    }
}
