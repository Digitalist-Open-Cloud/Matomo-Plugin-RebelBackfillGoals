<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\Tracker\LogTable;

use Piwik\Plugins\RebelBackfillGoals\Model;
use Piwik\Tracker\LogTable;

/**
 * Has Matomo delete the record of an added conversion with its visit: when old raw data is deleted, and when the
 * data of a visitor is deleted on request.
 */
class Added extends LogTable
{
    public function getName()
    {
        return Model::ADDED;
    }

    public function getColumnToJoinOnIdVisit()
    {
        return 'idvisit';
    }

    public function getPrimaryKey()
    {
        return ['idvisit', 'idgoal', 'buster'];
    }
}
