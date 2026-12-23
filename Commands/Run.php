<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\Commands;

use Piwik\Access;
use Piwik\Container\StaticContainer;
use Piwik\Piwik;
use Piwik\Plugin\ConsoleCommand;
use Piwik\Plugins\Goals\API as GoalsAPI;
use Piwik\Plugins\RebelBackfillGoals\Backfill;
use Piwik\Plugins\RebelBackfillGoals\Model;

/**
 * Backfills a goal without the time limit of a request, and shows what a backfill would add.
 */
class Run extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('rebelbackfillgoals:run');
        $this->setDescription('Adds the conversions that earlier visits would have had to a goal, or takes them away again.');
        $this->addRequiredValueOption('idsite', null, 'ID of the website');
        $this->addRequiredValueOption('idgoal', null, 'ID of the goal to backfill');
        $this->addRequiredValueOption('start', null, 'First day, YYYY-MM-DD');
        $this->addRequiredValueOption('end', null, 'Last day, YYYY-MM-DD');
        $this->addNoValueOption('dry-run', null, 'Show what would be added, and change nothing');
        $this->addRequiredValueOption('run', null, 'ID of a run to go on with');
        $this->addNoValueOption('undo', null, 'Take away what the run given with --run has added');
        $this->setHelp('Examples:
  ./console rebelbackfillgoals:run --idsite=<id> --idgoal=<id> --start=<day> --end=<day> --dry-run
  ./console rebelbackfillgoals:run --idsite=<id> --idgoal=<id> --start=<day> --end=<day>
  ./console rebelbackfillgoals:run --idsite=<id> --run=<id> --undo');
    }

    protected function doExecute(): int
    {
        $input = $this->getInput();
        $output = $this->getOutput();
        $idSite = (int) $input->getOption('idsite');
        $idRun = (int) $input->getOption('run');
        $backfill = StaticContainer::get(Backfill::class);
        $model = StaticContainer::get(Model::class);

        if (!$idSite || ($input->getOption('undo') && !$idRun) || ($input->getOption('dry-run') && $idRun)) {
            $output->writeln('<error>Give --idsite and either --idgoal, --start and --end, or --run. --undo needs --run, --dry-run cannot have it.</error>');

            return self::FAILURE;
        }

        try {
            if (!$idRun) {
                $goal = Access::doAsSuperUser(function () use ($idSite, $input) {
                    return GoalsAPI::getInstance()->getGoal($idSite, (int) $input->getOption('idgoal'));
                });
                if (empty($goal)) {
                    throw new \Exception('The website has no such goal.');
                }
                $start = (string) $input->getOption('start');
                $end = (string) $input->getOption('end');
                if ($input->getOption('dry-run')) {
                    return $this->dryRun($backfill, $idSite, $goal, $start, $end);
                }
                $idRun = (int) $backfill->start($idSite, $goal, $start, $end, 'console')['idrun'];
                // the audit log hears of API calls only
                Piwik::postEvent('RebelBackfillGoals.run.started', [$idSite, $idRun, $goal['name'], $start, $end]);
                $output->writeln("Run $idRun started.");
            } elseif ($model->find($idSite, $idRun) === null) {
                throw new \Exception('The website has no such run.');
            } elseif ($input->getOption('undo')) {
                $run = $model->find($idSite, $idRun);
                $backfill->undo($run);
                Piwik::postEvent('RebelBackfillGoals.run.undone', [$idSite, $idRun, $run['goal_name']]);
            }
        } catch (\Exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }

        // the goal is read again in every step, which needs access to the website
        Access::doAsSuperUser(function () use ($backfill, $model, $idSite, $idRun, $output) {
            $before = null;
            while ($backfill->advance($idSite, $idRun, 10)) {
                $run = $model->find($idSite, $idRun);
                if ($run == $before) {
                    sleep(2); // another process is working on the website
                }
                $before = $run;
                $output->writeln("  {$run['status']}: {$run['conversions']} conversions, at {$run['cursor_time']} UTC");
            }
        });
        $run = $model->find($idSite, $idRun);
        if ($run['error'] !== null && $run['status'] !== Model::STOPPED) {
            $output->writeln("<error>Stopped: {$run['error']}</error> Go on with --idsite=$idSite --run=$idRun");

            return self::FAILURE;
        }
        $output->writeln("Run $idRun is {$run['status']}: {$run['conversions']} conversions, revenue {$run['revenue']}." . ($run['error'] ? ' ' . $run['error'] : ''));

        return self::SUCCESS;
    }

    private function dryRun(Backfill $backfill, int $idSite, array $goal, string $start, string $end): int
    {
        $output = $this->getOutput();
        $reached = '';
        $result = $backfill->dryRun($idSite, $goal, $start, $end, function (string $day) use ($output, &$reached) {
            if ($day !== $reached) {
                $reached = $day;
                $output->writeln("  searching $day");
            }
        });
        $this->renderTable(['Day', 'Conversions', 'Revenue'], array_map('array_values', $result['days']));
        $output->writeln("Dry run, nothing was changed. A backfill would add {$result['conversions']} conversions, revenue {$result['revenue']}.");

        return self::SUCCESS;
    }
}
