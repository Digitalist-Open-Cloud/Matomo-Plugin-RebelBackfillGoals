<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\Widgets;

use Piwik\API\Request as ApiRequest;
use Piwik\Common;
use Piwik\Piwik;
use Piwik\Plugins\RebelBackfillGoals\Categories\BackfillSubcategory;
use Piwik\Request;
use Piwik\Site;
use Piwik\Widget\Widget;
use Piwik\Widget\WidgetConfig;

/**
 * The page to backfill a goal. It holds the goals and the days to pick from; its script asks the API for the rest.
 */
class BackfillPage extends Widget
{
    private const TEXTS = [
        'ConversionsFound', 'NothingToAdd', 'PreviewIncomplete', 'AddForDays', 'NoRuns', 'ConversionsAdded', 'By',
        'Undo', 'StopAndUndo', 'ConfirmUndo', 'StatusAdding', 'StatusDone', 'StatusStopped', 'StatusUndoing',
        'StatusUndone',
    ];

    public static function configure(WidgetConfig $config)
    {
        $config->setCategoryId('Goals_Goals');
        $config->setSubcategoryId(BackfillSubcategory::ID);
        $config->setName(BackfillSubcategory::ID);
        $config->setIsWide();
        $config->setIsNotWidgetizable();
        $config->setIsEnabled(Piwik::isUserHasAdminAccess(Request::fromRequest()->getIntegerParameter('idSite', 0)));
    }

    public function render()
    {
        $idSite = Request::fromRequest()->getIntegerParameter('idSite', 0);
        Piwik::checkUserHasAdminAccess($idSite);

        $goals = ApiRequest::processRequest('RebelBackfillGoals.getGoals', ['idSite' => $idSite], []);
        foreach ($goals as &$goal) {
            $goal['name'] = Common::unsanitizeInputValue($goal['name']);
        }
        $texts = ['revenue' => Piwik::translate('General_ColumnRevenue')];
        foreach (self::TEXTS as $key) {
            $texts[lcfirst($key)] = Piwik::translate('RebelBackfillGoals_' . $key);
        }

        return $this->renderTemplate('backfillPage', [
            'idSite' => $idSite,
            'goals' => $goals,
            'period' => ApiRequest::processRequest('RebelBackfillGoals.getPeriod', ['idSite' => $idSite], []),
            'currency' => Site::getCurrencySymbolFor($idSite),
            'texts' => $texts,
        ]);
    }
}
