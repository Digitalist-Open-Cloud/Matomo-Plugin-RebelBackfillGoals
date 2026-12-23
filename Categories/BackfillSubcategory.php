<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\Categories;

use Piwik\Category\Subcategory;

/**
 * "Backfill" in the Goals menu of Matomo, after "Manage goals".
 */
class BackfillSubcategory extends Subcategory
{
    public const ID = 'RebelBackfillGoals_Backfill';

    protected $categoryId = 'Goals_Goals';
    protected $id = self::ID;
    protected $order = 801;
}
