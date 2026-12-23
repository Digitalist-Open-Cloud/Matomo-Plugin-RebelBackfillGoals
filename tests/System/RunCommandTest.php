<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\tests\System;

use Piwik\Common;
use Piwik\Db;
use Piwik\DI;
use Piwik\Plugins\RebelBackfillGoals\Model;
use Piwik\Plugins\RebelBackfillGoals\tests\Fixtures\VisitsAndGoals;
use Piwik\Tests\Framework\TestCase\ConsoleCommandTestCase;

/**
 * @group RebelBackfillGoals
 * @group Plugins
 */
class RunCommandTest extends ConsoleCommandTestCase
{
    /**
     * @var VisitsAndGoals
     */
    public static $fixture;

    private const PERIOD = [
        '--idsite' => 1,
        '--idgoal' => VisitsAndGoals::FORM,
        '--start' => VisitsAndGoals::DAY_1,
        '--end' => VisitsAndGoals::DAY_3,
    ];

    /** @var array[] what the command told the audit log */
    private static $events = [];

    public static function provideContainerConfigBeforeClass()
    {
        $listeners = [];
        foreach (['started', 'undone'] as $what) {
            $listeners[] = ['RebelBackfillGoals.run.' . $what, DI::value(function (...$told) use ($what) {
                self::$events[] = array_merge([$what], $told);
            })];
        }

        return ['observers.global' => DI::add($listeners)];
    }

    public function testADryRunChangesNothingAndTellsWhatTheBackfillThenAdds(): void
    {
        Db::query('DELETE FROM ' . Common::prefixTable('log_conversion'));
        Db::query('UPDATE ' . Common::prefixTable('log_visit') . ' SET visit_goal_converted = 0');

        $dryRun = $this->console(self::PERIOD + ['--dry-run' => true]);

        $this->assertStringContainsString('nothing was changed', $dryRun);
        $this->assertStringContainsString('would add 2 conversions, revenue 9.5.', $dryRun);
        $this->assertStringContainsString(VisitsAndGoals::DAY_2, $dryRun);
        $this->assertSame(0, $this->rows('log_conversion'));
        $this->assertSame(0, $this->rows(Model::RUNS));
        $this->assertSame(0, $this->converted());

        $this->assertStringContainsString('is done: 2 conversions, revenue 9.5.', $this->console(self::PERIOD));
        $this->assertSame(2, $this->rows('log_conversion'));
        $this->assertSame(1, $this->converted());

        // a dry run changes nothing, so it is not told
        $this->assertEquals([['started', 1, 1, 'Form', VisitsAndGoals::DAY_1, VisitsAndGoals::DAY_3]], self::$events);

        $this->assertStringContainsString('would add 0 conversions', $this->console(self::PERIOD + ['--dry-run' => true]));

        $this->assertStringContainsString('is undone', $this->console(['--idsite' => 1, '--run' => 1, '--undo' => true]));
        $this->assertEquals(['undone', 1, 1, 'Form'], self::$events[1]);
        $this->assertSame(0, $this->rows('log_conversion'));
        $this->assertSame(0, $this->converted());
    }

    /**
     * @dataProvider getRefused
     */
    public function testWhatCannotBeDoneIsRefused(array $options, string $message): void
    {
        $output = $this->console($options, 1);

        $this->assertStringContainsString($message, $output);
        $this->assertSame(0, $this->rows(Model::ADDED));
    }

    public function getRefused(): array
    {
        return [
            'a period longer than allowed' => [['--end' => '2024-07-01'] + self::PERIOD, 'At most 90 days'],
            'a dry run of a period longer than allowed' => [['--end' => '2024-07-01', '--dry-run' => true] + self::PERIOD, 'At most 90 days'],
            'a goal the website does not have' => [['--idgoal' => 99] + self::PERIOD, 'no such goal'],
            'a run the website does not have' => [['--idsite' => 2, '--run' => 1], 'no such run'],
            'undo without a run' => [['--idsite' => 1, '--undo' => true], '--undo needs --run'],
            'no website' => [['--idgoal' => 1], 'Give --idsite'],
        ];
    }

    private function console(array $options, int $expectedCode = 0): string
    {
        $code = $this->applicationTester->run(['command' => 'rebelbackfillgoals:run'] + $options);
        $output = $this->applicationTester->getDisplay();
        $this->assertSame($expectedCode, $code, $output);

        return $output;
    }

    private function rows(string $table): int
    {
        return (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable($table));
    }

    private function converted(): int
    {
        return (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('log_visit') . ' WHERE visit_goal_converted = 1');
    }
}

RunCommandTest::$fixture = new VisitsAndGoals();
