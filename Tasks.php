<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Common;
use Piwik\Container\StaticContainer;

class Tasks extends \Piwik\Plugin\Tasks
{
    public function schedule()
    {
        // before Matomo processes the reports, so that they have the new conversions
        $this->hourly('continueRuns', null, self::HIGH_PRIORITY);
    }

    /**
     * Goes on with the runs nobody has open in a browser.
     */
    public function continueRuns(): void
    {
        // tasks can also run in a request of a browser, which must not take long
        StaticContainer::get(Backfill::class)->advanceAll(Common::isPhpCliMode() ? 300 : 10);
    }
}
