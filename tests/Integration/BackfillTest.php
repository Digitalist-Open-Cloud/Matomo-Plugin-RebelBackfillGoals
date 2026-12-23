<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\tests\Integration;

use Piwik\API\Request;
use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Db;
use Piwik\LogDeleter;
use Piwik\NoAccessException;
use Piwik\Plugins\Goals\API as GoalsApi;
use Piwik\Plugins\RebelBackfillGoals\API;
use Piwik\Plugins\RebelBackfillGoals\Backfill;
use Piwik\Plugins\PrivacyManager\PrivacyManager;
use Piwik\Plugins\RebelBackfillGoals\Model;
use Piwik\Plugins\RebelBackfillGoals\SiteDays;
use Piwik\Plugins\RebelBackfillGoals\SystemSettings;
use Piwik\Plugins\RebelBackfillGoals\Tasks;
use Piwik\Plugins\RebelBackfillGoals\tests\Fixtures\VisitsAndGoals;
use Piwik\Plugins\RebelBackfillGoals\Widgets\BackfillPage;
use Piwik\Plugins\SitesManager\API as SitesManagerApi;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group RebelBackfillGoals
 * @group Plugins
 */
class BackfillTest extends IntegrationTestCase
{
    /**
     * @var VisitsAndGoals
     */
    public static $fixture;

    public function setUp(): void
    {
        parent::setUp();
        Fixture::loadAllTranslations();
    }

    /**
     * @dataProvider getGoals
     */
    public function testABackfilledConversionIsTheOneTheTrackerStored(int $idGoal, int $conversions): void
    {
        $tracked = $this->conversions($idGoal);
        $this->assertCount($conversions, $tracked, 'the fixture');
        $visits = $this->visits();
        $this->forgetConversions();

        $run = $this->backfill($idGoal);

        $this->assertSame('done', $run['status']);
        $this->assertSame($conversions, $run['conversions']);
        $this->assertEquals($tracked, $this->conversions($idGoal));
        $this->assertEquals(array_sum(array_column($tracked, 'revenue')), $run['revenue']);
        $converted = array_unique(array_column($tracked, 'idvisit'));
        foreach ($visits as $idVisit => $wasConverted) {
            $this->assertEquals(in_array($idVisit, $converted) ? 1 : 0, $this->visits()[$idVisit], "visit $idVisit");
        }
    }

    public function getGoals(): array
    {
        return [
            'page address, once in a visit' => [VisitsAndGoals::SIGNUP, 2],
            'page title' => [VisitsAndGoals::THANKS, 1],
            'download' => [VisitsAndGoals::PDF, 1],
            'outlink' => [VisitsAndGoals::PARTNER, 1],
            'event category, every time, value as revenue' => [VisitsAndGoals::FORM, 2],
            'event action' => [VisitsAndGoals::SUBMIT, 1],
            'event name, any case' => [VisitsAndGoals::NEWS, 1],
            'page address, every time' => [VisitsAndGoals::PRICING, 2],
            'pattern with an ampersand' => [VisitsAndGoals::SEARCH, 1],
        ];
    }

    public function testThePreviewCountsByTheDaysOfTheWebsiteAndChangesNothing(): void
    {
        $this->forgetConversions();

        $preview = API::getInstance()->preview(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);

        $this->assertTrue($preview['is_complete']);
        $this->assertSame(2, $preview['conversions']);
        $this->assertEquals(20, $preview['revenue']);
        // the visit late on the first day in UTC is on the second day of the website, which is an hour ahead
        $this->assertEquals([
            ['date' => VisitsAndGoals::DAY_1, 'conversions' => 1, 'revenue' => 10],
            ['date' => VisitsAndGoals::DAY_2, 'conversions' => 1, 'revenue' => 10],
        ], $preview['days']);
        $this->assertSame('http://example.org/signup', $preview['examples'][0]['matched']);
        $this->assertSame(VisitsAndGoals::DAY_2 . ' 00:30:00', $preview['examples'][1]['time']);
        $this->assertSame(0, $this->rows('log_conversion'));
        $this->assertSame(0, $this->rows(Model::RUNS));
    }

    public function testThePreviewOfOneDayLeavesOutTheOtherDays(): void
    {
        $this->forgetConversions();

        $preview = API::getInstance()->preview(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_2, VisitsAndGoals::DAY_2);

        $this->assertSame(1, $preview['conversions']);
    }

    public function testThePreviewTakesTheRevenueOfAnEventFromItsValueAndElseFromTheGoal(): void
    {
        $this->forgetConversions();

        $preview = API::getInstance()->preview(1, VisitsAndGoals::FORM, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);

        $this->assertSame(2, $preview['conversions']);
        $this->assertEquals(9.5, $preview['revenue']);
        $this->assertSame('Form', $preview['examples'][0]['matched']);
    }

    public function testThePreviewRefusesMoreThanAWeek(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('At most 7 days');

        API::getInstance()->preview(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, '2024-03-11');
    }

    /**
     * @dataProvider getGoals
     */
    public function testAConversionTheGoalHasIsNotFoundAgain(int $idGoal): void
    {
        $preview = API::getInstance()->preview(1, $idGoal, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);

        $this->assertSame(0, $preview['conversions']);
        $this->assertSame(0, $this->backfill($idGoal)['conversions']);
    }

    public function testASecondBackfillAddsNothing(): void
    {
        $this->forgetConversions();
        $this->backfill(VisitsAndGoals::PRICING);

        $this->assertSame(0, $this->backfill(VisitsAndGoals::PRICING)['conversions']);
        $this->assertCount(2, $this->conversions(VisitsAndGoals::PRICING));
    }

    public function testUndoLeavesTheVisitsAsTheyWere(): void
    {
        $this->forgetConversions();
        $visits = $this->visits();
        $signup = $this->backfill(VisitsAndGoals::SIGNUP);
        $form = $this->backfill(VisitsAndGoals::FORM);
        $this->assertSame(4, $this->rows('log_conversion'));

        $this->assertSame('undone', $this->undo($form)['status']);
        $this->undo($signup);

        $this->assertSame(0, $this->rows('log_conversion'));
        $this->assertSame(0, $this->rows(Model::ADDED));
        $this->assertEquals($visits, $this->visits());
    }

    public function testUndoKeepsWhatTheTrackerStored(): void
    {
        $tracked = $this->conversions(VisitsAndGoals::SIGNUP);
        $late = (int) $tracked[1]['idvisit'];
        Db::query('DELETE FROM ' . Common::prefixTable('log_conversion') . ' WHERE idvisit = ?', [$late]);
        Db::query('UPDATE ' . Common::prefixTable('log_visit') . ' SET visit_goal_converted = 0 WHERE idvisit = ?', [$late]);
        $visits = $this->visits();
        $others = $this->rows('log_conversion');

        $run = $this->backfill(VisitsAndGoals::SIGNUP);
        $this->assertSame(1, $run['conversions']);
        $this->assertEquals($tracked, $this->conversions(VisitsAndGoals::SIGNUP));
        $this->undo($run);

        $this->assertEquals([$tracked[0]], $this->conversions(VisitsAndGoals::SIGNUP));
        $this->assertSame($others, $this->rows('log_conversion'));
        $this->assertEquals($visits, $this->visits());
    }

    public function testAVisitStaysConvertedWhileAnotherBackfilledGoalHasIt(): void
    {
        $this->forgetConversions();
        $visits = $this->visits();
        $first = (int) array_key_first($visits);
        $signup = $this->backfill(VisitsAndGoals::SIGNUP);
        $pricing = $this->backfill(VisitsAndGoals::PRICING);

        $this->undo($signup);
        $this->assertEquals(1, $this->visits()[$first]);

        $this->undo($pricing);
        $this->assertEquals($visits, $this->visits());
    }

    public function testAnInterruptedRunGoesOnWhereItStopped(): void
    {
        $tracked = $this->conversions(VisitsAndGoals::PRICING);
        $this->forgetConversions();
        $backfill = StaticContainer::get(Backfill::class);
        $backfill->actionsPerStep = 2;
        $run = API::getInstance()->startBackfill(1, VisitsAndGoals::PRICING, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);

        $steps = 0;
        $progress = [];
        while ($backfill->advance(1, $run['idrun'], 0)) {
            $steps++;
            $progress[] = API::getInstance()->getRun(1, $run['idrun'])['progress'];
        }

        $this->assertGreaterThan(3, $steps);
        $sorted = $progress;
        sort($sorted);
        $this->assertSame($sorted, $progress);
        $run = API::getInstance()->getRun(1, $run['idrun']);
        $this->assertSame('done', $run['status']);
        $this->assertSame(2, $run['conversions']);
        $this->assertEquals($tracked, $this->conversions(VisitsAndGoals::PRICING));
    }

    public function testARunStopsWhenItsGoalIsChangedAndCanBeUndone(): void
    {
        $this->forgetConversions();
        $backfill = StaticContainer::get(Backfill::class);
        $backfill->actionsPerStep = 3;
        $run = API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);
        $backfill->advance(1, $run['idrun'], 0);
        $this->assertSame(1, $this->rows('log_conversion'));

        GoalsApi::getInstance()->updateGoal(1, VisitsAndGoals::SIGNUP, 'Signed up', 'url', '/home', 'contains', false, 10);
        $this->assertFalse($backfill->advance(1, $run['idrun'], 0));

        $run = API::getInstance()->getRun(1, $run['idrun']);
        $this->assertSame('stopped', $run['status']);
        $this->assertStringContainsString('changed or deleted', $run['error']);
        $this->assertSame(1, $run['conversions']);
        $this->undo($run);
        $this->assertSame(0, $this->rows('log_conversion'));
    }

    public function testAWebsiteHasOneUnfinishedRunAtATime(): void
    {
        API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('not finished yet');

        API::getInstance()->startBackfill(1, VisitsAndGoals::PRICING, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);
    }

    public function testTheHourlyTaskGoesOnWithARun(): void
    {
        $this->forgetConversions();
        $run = API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);

        (new Tasks())->continueRuns();

        $this->assertSame('done', API::getInstance()->getRun(1, $run['idrun'])['status']);
        $this->assertCount(2, $this->conversions(VisitsAndGoals::SIGNUP));
    }

    public function testTheReportsOfTheDaysAreProcessedAgain(): void
    {
        $this->forgetConversions();
        $this->assertEquals(0, $this->reported(VisitsAndGoals::DAY_2));

        $run = $this->backfill(VisitsAndGoals::SIGNUP);
        $this->assertEquals(1, $this->reported(VisitsAndGoals::DAY_2));
        $this->assertEquals(1, $this->reported(VisitsAndGoals::DAY_1));

        $this->undo($run);
        $this->assertEquals(0, $this->reported(VisitsAndGoals::DAY_2));
    }

    public function testAGoalWithoutATraceInTheVisitsIsRefused(): void
    {
        $goals = array_column(API::getInstance()->getGoals(1), 'is_supported', 'idgoal');
        $this->assertFalse($goals[VisitsAndGoals::MANUAL]);
        $this->assertTrue($goals[VisitsAndGoals::SIGNUP]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('cannot be backfilled');

        API::getInstance()->startBackfill(1, VisitsAndGoals::MANUAL, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);
    }

    /**
     * @dataProvider getPeriodsRefused
     */
    public function testAPeriodOutsideTheDaysWithVisitsIsRefused(string $from, string $to, string $message): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage($message);

        API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, $from, $to);
    }

    public function getPeriodsRefused(): array
    {
        return [
            'before the first visit' => ['2024-03-03', VisitsAndGoals::DAY_1, 'has to be within 2024-03-04'],
            'today, which the tracker is still writing' => [gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 3600), 'has to be within 2024-03-04'],
            'the end before the start' => [VisitsAndGoals::DAY_2, VisitsAndGoals::DAY_1, 'YYYY-MM-DD'],
            'not a day' => ['2024-02-31', VisitsAndGoals::DAY_1, 'YYYY-MM-DD'],
        ];
    }

    public function testTodayIsNotBackfilled(): void
    {
        $period = API::getInstance()->getPeriod(1);

        $this->assertSame(VisitsAndGoals::DAY_1, $period['start_date']);
        $this->assertLessThan(Date::factory('now', 'UTC+1')->toString(), $period['end_date']);
        $this->assertSame(90, $period['max_days']);
        $this->assertSame(7, $period['preview_max_days']);
    }

    public function testAWebsiteWithoutVisitsHasNoDays(): void
    {
        Db::query('DELETE FROM ' . Common::prefixTable('log_visit') . ' WHERE idsite = 2');

        $this->assertNull(API::getInstance()->getPeriod(2)['start_date']);
    }

    public function testWhereOldRawDataIsDeletedOnlyDaysWithTheirWholeWeekAndMonthCanBeBackfilled(): void
    {
        // the oldest visit may be half deleted, so the raw data is whole from 5 March
        $daysKept = (int) ceil((time() - strtotime('2024-03-01 UTC')) / 86400);
        PrivacyManager::savePurgeDataSettings(['delete_logs_enable' => 1, 'delete_logs_older_than' => $daysKept]);

        $this->assertSame('2024-04-01', API::getInstance()->getPeriod(1)['start_date']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('has to be within 2024-04-01');

        API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);
    }

    public function testTheSettingLimitsTheDaysOfABackfill(): void
    {
        StaticContainer::get(SystemSettings::class)->maxDays->setValue(2);
        $this->assertSame(2, API::getInstance()->getPeriod(1)['max_days']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('At most 2 days');

        API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);
    }

    public function testTheConfigFileDecidesOverTheSetting(): void
    {
        StaticContainer::get(SystemSettings::class)->maxDays->setValue(2);
        Config::getInstance()->RebelBackfillGoals = ['max_days' => 3];

        $this->assertSame(3, API::getInstance()->getPeriod(1)['max_days']);
        $this->assertFalse((new SystemSettings())->maxDays->isWritableByCurrentUser());
        $this->assertSame('done', $this->backfill(VisitsAndGoals::SIGNUP)['status']);
    }

    public function testTheSettingCanBeChangedWhenTheConfigFileSaysNothing(): void
    {
        $this->assertTrue((new SystemSettings())->maxDays->isWritableByCurrentUser());

        $this->expectException(\Exception::class);

        (new SystemSettings())->maxDays->setValue(0);
    }

    /**
     * @dataProvider getMethods
     */
    public function testAnAdminOfTheWebsiteMayUseEveryMethod(string $method, array $arguments): void
    {
        $this->forgetConversions();
        $this->backfill(VisitsAndGoals::PRICING, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_1);
        FakeAccess::clearAccess(false, [1]);

        $this->assertNotEmpty(API::getInstance()->$method(1, ...$arguments));
    }

    /**
     * @dataProvider getUsersWithoutAdminAccess
     */
    public function testEveryMethodNeedsAdminAccessToTheWebsite(array $access): void
    {
        $this->forgetConversions();
        API::getInstance()->startBackfill(1, VisitsAndGoals::PRICING, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_1);
        FakeAccess::clearAccess(...$access);

        foreach ($this->getMethods() as [$method, $arguments]) {
            try {
                API::getInstance()->$method(1, ...$arguments);
                $this->fail("$method was allowed");
            } catch (NoAccessException $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, $this->rows('log_conversion'));
        $this->assertSame(1, $this->rows(Model::RUNS));
    }

    public function getMethods(): array
    {
        return [
            ['getGoals', []],
            ['getPeriod', []],
            ['preview', [VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_1]],
            ['startBackfill', [VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_1]],
            ['getRuns', []],
            ['getRun', [1]],
            ['continueRun', [1]],
            ['undoRun', [1]],
        ];
    }

    public function getUsersWithoutAdminAccess(): array
    {
        return [
            'view access' => [[false, [], [1]]],
            'write access' => [[false, [], [], 'writer', [1]]],
            'admin of another website' => [[false, [2]]],
            'nobody' => [[false, [], [], 'anonymous']],
        ];
    }

    public function testThePageShowsTheGoalsToAnAdminOfTheWebsite(): void
    {
        $_GET['idSite'] = 1;
        FakeAccess::clearAccess(false, [1]);

        $page = (new BackfillPage())->render();

        $this->assertStringContainsString('Signed up', $page);
        $this->assertStringContainsString('By hand (cannot be backfilled)', $page);
        $this->assertStringContainsString('min="' . VisitsAndGoals::DAY_1 . '"', $page);
    }

    /**
     * @dataProvider getUsersWithoutAdminAccess
     */
    public function testThePageNeedsAdminAccessToTheWebsite(array $access): void
    {
        $_GET['idSite'] = 1;
        FakeAccess::clearAccess(...$access);

        $this->expectException(NoAccessException::class);

        (new BackfillPage())->render();
    }

    /**
     * @dataProvider getRunMethods
     */
    public function testARunIsNotReachedThroughAnotherWebsite(string $method): void
    {
        $this->forgetConversions();
        $run = API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);
        FakeAccess::clearAccess(false, [2]);

        try {
            API::getInstance()->$method(2, $run['idrun']);
            $this->fail("$method was allowed");
        } catch (\Exception $e) {
            $this->assertStringContainsString('no such run', $e->getMessage());
        }
        $this->assertSame([], API::getInstance()->getRuns(2));
        FakeAccess::clearAccess(true);
        $this->assertSame('adding', API::getInstance()->getRun(1, $run['idrun'])['status']);
        $this->assertSame(0, $this->rows('log_conversion'));
    }

    public function getRunMethods(): array
    {
        return [['getRun'], ['continueRun'], ['undoRun']];
    }

    public function testAGoalOfAnotherWebsiteIsNotBackfilled(): void
    {
        FakeAccess::clearAccess(false, [2]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('no such goal');

        API::getInstance()->startBackfill(2, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_1);
    }

    public function testOnlyASuperUserReadsWhyAStepFailed(): void
    {
        $run = API::getInstance()->startBackfill(1, VisitsAndGoals::SIGNUP, VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3);
        StaticContainer::get(Model::class)->update($run['idrun'], ['error' => 'SQLSTATE of a table'], ['adding']);

        $this->assertSame('SQLSTATE of a table', API::getInstance()->getRun(1, $run['idrun'])['error']);
        FakeAccess::clearAccess(false, [1]);
        $this->assertStringContainsString('last step failed', API::getInstance()->getRun(1, $run['idrun'])['error']);
    }

    public function testTheRecordOfAnAddedConversionIsDeletedWithItsVisit(): void
    {
        $this->forgetConversions();
        $this->backfill(VisitsAndGoals::SIGNUP);
        $idVisit = (int) Db::fetchOne('SELECT MAX(idvisit) FROM ' . Common::prefixTable(Model::ADDED));

        StaticContainer::get(LogDeleter::class)->deleteVisits([$idVisit]);

        $this->assertSame(1, $this->rows(Model::ADDED));
    }

    public function testTheRunsOfADeletedWebsiteAreForgotten(): void
    {
        $this->forgetConversions();
        $this->backfill(VisitsAndGoals::SIGNUP);

        SitesManagerApi::getInstance()->deleteSite(1);

        $this->assertSame(0, $this->rows(Model::RUNS));
        $this->assertSame(0, $this->rows(Model::ADDED));
    }

    /**
     * @dataProvider getFirstDays
     */
    public function testTheFirstDayWithItsWholeWeekAndMonth(string $complete, bool $wholeYear, string $expected): void
    {
        $this->assertSame($expected, SiteDays::firstWithWholePeriods($complete, $wholeYear));
    }

    public function getFirstDays(): array
    {
        return [
            'a Monday that begins a month' => ['2024-04-01', false, '2024-04-01'],
            'a Monday in a month' => ['2024-03-04', false, '2024-04-01'],
            'the first of a month, a Wednesday' => ['2024-05-01', false, '2024-05-06'],
            'with the year, the first of January' => ['2024-01-01', true, '2024-01-01'],
            'with the year, a day later' => ['2024-01-02', true, '2025-01-01'],
        ];
    }

    /**
     * Starts a backfill of the three days with visits and works on it until it is finished.
     */
    private function backfill(int $idGoal, string $from = VisitsAndGoals::DAY_1, string $to = VisitsAndGoals::DAY_3): array
    {
        return $this->finish(API::getInstance()->startBackfill(1, $idGoal, $from, $to));
    }

    /**
     * Takes away what a run has added and works on it until it is finished.
     */
    private function undo(array $run): array
    {
        return $this->finish(API::getInstance()->undoRun(1, $run['idrun']));
    }

    private function finish(array $run): array
    {
        for ($i = 0; $run['is_working'] && $i < 50; $i++) {
            $run = API::getInstance()->continueRun(1, $run['idrun']);
            $this->assertNull($run['error']);
        }

        return $run;
    }

    private function rows(string $table): int
    {
        return (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable($table));
    }

    /**
     * @return mixed the conversions of the goal "Signed up" in the report of a day
     */
    private function reported(string $day)
    {
        $report = Request::processRequest('Goals.get', [
            'idSite' => 1,
            'period' => 'day',
            'date' => $day,
            'idGoal' => VisitsAndGoals::SIGNUP,
            'format' => 'original',
        ], []);

        return $report->getFirstRow() ? $report->getFirstRow()->getColumn('nb_conversions') : 0;
    }

    /**
     * @return array[] the conversions of a goal without what tells one conversion of a visit from another, which the
     *                 tracker picks at random for a goal that counts every time
     */
    private function conversions(int $idGoal): array
    {
        $rows = Db::fetchAll(
            'SELECT * FROM ' . Common::prefixTable('log_conversion') . ' WHERE idgoal = ? ORDER BY idvisit, idlink_va',
            [$idGoal]
        );

        return array_map(static function (array $row): array {
            $row['idvisitor'] = bin2hex($row['idvisitor']);
            $row['config_id'] = isset($row['config_id']) ? bin2hex($row['config_id']) : null;
            $row['location_ip'] = isset($row['location_ip']) ? bin2hex($row['location_ip']) : null;
            unset($row['buster']);

            return $row;
        }, $rows);
    }

    /**
     * @return array<int, mixed> visit => whether Matomo has it as converted
     */
    private function visits(): array
    {
        return array_column(
            Db::fetchAll('SELECT idvisit, visit_goal_converted FROM ' . Common::prefixTable('log_visit')),
            'visit_goal_converted',
            'idvisit'
        );
    }

    /**
     * Leaves the visits as if the goals had been created after them.
     */
    private function forgetConversions(): void
    {
        Db::query('DELETE FROM ' . Common::prefixTable('log_conversion'));
        Db::query('UPDATE ' . Common::prefixTable('log_visit') . ' SET visit_goal_converted = 0');
    }

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        // the fixture tracks visits of past days, which takes the token of a user
        $fixture->createSuperUser = true;
    }

    public function provideContainerConfig()
    {
        return ['Piwik\Access' => new FakeAccess()];
    }
}

BackfillTest::$fixture = new VisitsAndGoals();
