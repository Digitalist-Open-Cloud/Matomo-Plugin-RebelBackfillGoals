<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\tests\Fixtures;

use Piwik\Common;
use Piwik\Db;

/**
 * The visits and goals of VisitsAndGoals, as if the goals had been created after the visits: without conversions.
 */
class VisitsBeforeGoals extends VisitsAndGoals
{
    public function setUp(): void
    {
        parent::setUp();

        Db::query('DELETE FROM ' . Common::prefixTable('log_conversion'));
        Db::query('UPDATE ' . Common::prefixTable('log_visit') . ' SET visit_goal_converted = 0');
    }
}
