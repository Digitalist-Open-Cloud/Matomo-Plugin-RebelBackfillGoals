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

class RebelBackfillGoals extends \Piwik\Plugin
{
    public function registerEvents()
    {
        return [
            'Db.getTablesInstalled' => 'getTablesInstalled',
            'SitesManager.deleteSite.end' => 'deleteSite',
            'AssetManager.getStylesheetFiles' => 'getStylesheetFiles',
            'AssetManager.getJavaScriptFiles' => 'getJavaScriptFiles',
        ];
    }

    public function install()
    {
        Model::install();
    }

    public function uninstall()
    {
        Model::uninstall();
    }

    public function getTablesInstalled(&$tables)
    {
        $tables[] = Common::prefixTable(Model::RUNS);
        $tables[] = Common::prefixTable(Model::ADDED);
    }

    public function getStylesheetFiles(&$stylesheets)
    {
        $stylesheets[] = 'plugins/RebelBackfillGoals/stylesheets/backfill.less';
    }

    public function getJavaScriptFiles(&$files)
    {
        $files[] = 'plugins/RebelBackfillGoals/javascripts/backfillPage.js';
    }

    public function deleteSite($idSite)
    {
        StaticContainer::get(Model::class)->deleteSite((int) $idSite);
    }
}
