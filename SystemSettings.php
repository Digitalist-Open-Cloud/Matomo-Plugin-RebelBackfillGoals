<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Config;
use Piwik\Piwik;
use Piwik\Settings\FieldConfig;
use Piwik\Settings\Setting;

class SystemSettings extends \Piwik\Settings\Plugin\SystemSettings
{
    public const DEFAULT_MAX_DAYS = 90;
    private const LIMIT = 3650;

    /** @var Setting */
    public $maxDays;

    protected function init()
    {
        $this->maxDays = $this->makeSetting('maxDays', self::DEFAULT_MAX_DAYS, FieldConfig::TYPE_INT, function (FieldConfig $field) {
            $field->title = Piwik::translate('RebelBackfillGoals_SettingMaxDays');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->description = Piwik::translate('RebelBackfillGoals_SettingMaxDaysHelp');
            $field->validate = function ($value) {
                if (!is_numeric($value) || (int) $value != $value || $value < 1 || $value > self::LIMIT) {
                    throw new \Exception(Piwik::translate('RebelBackfillGoals_SettingMaxDaysInvalid', [self::LIMIT]));
                }
            };
        });
        // a value in the config file decides, so the field would change nothing
        $this->maxDays->setIsWritableByCurrentUser(self::configured() === null && $this->maxDays->isWritableByCurrentUser());
    }

    /**
     * The most days one backfill may cover: `max_days` under `[RebelBackfillGoals]` in the config file when it is
     * set, else the setting.
     */
    public function getMaxDays(): int
    {
        return self::configured() ?? (int) $this->maxDays->getValue();
    }

    private static function configured(): ?int
    {
        $section = Config::getInstance()->RebelBackfillGoals;
        $value = is_array($section) ? ($section['max_days'] ?? null) : null;

        return is_numeric($value) && $value >= 1 ? min((int) $value, self::LIMIT) : null;
    }
}
