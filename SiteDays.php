<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Date;
use Piwik\Db;
use Piwik\Common;
use Piwik\Plugins\PrivacyManager\PrivacyManager;
use Piwik\SettingsPiwik;
use Piwik\Site;

/**
 * The days of a website, which are in its time zone, and the days of it that can be backfilled.
 */
class SiteDays
{
    /** Days kept clear of the deletion of raw data, so that a run and the reports after it have time to finish. */
    private const DAYS_OF_MARGIN = 2;

    /** @var int */
    private $idSite;
    /** @var string */
    private $timezone;

    public function __construct(int $idSite)
    {
        $this->idSite = $idSite;
        $this->timezone = Site::getTimezoneFor($idSite);
    }

    /**
     * @param string $day YYYY-MM-DD
     * @return string the first moment of the day, in UTC
     */
    public function startOf(string $day): string
    {
        return Date::factory($day)->setTimezone($this->timezone)->getDatetime();
    }

    /**
     * @return string the first moment after the day, in UTC
     */
    public function endOf(string $day): string
    {
        return $this->startOf(self::shift($day, 1));
    }

    /**
     * @param string $time UTC
     */
    public function dayOf(string $time): string
    {
        return Date::factory($time, $this->timezone)->toString();
    }

    /**
     * @param string $time UTC
     * @return string the same moment on the clock of the website
     */
    public function localTime(string $time): string
    {
        return Date::factory($time, $this->timezone)->getDatetime();
    }

    public function yesterday(): string
    {
        return self::shift($this->dayOf(Date::now()->getDatetime()), -1);
    }

    /**
     * The first day that can be backfilled, or null when the website has no visits in the raw data.
     *
     * Matomo counts the unique visitors of a week and a month from the raw data. Where it deletes old raw data, a day
     * is only safe when its whole week and month are still there: processing their reports again would otherwise
     * lower those numbers.
     */
    public function earliest(): ?string
    {
        $oldest = Db::fetchOne(
            'SELECT MIN(visit_last_action_time) FROM ' . Common::prefixTable('log_visit') . ' WHERE idsite = ?',
            [$this->idSite]
        );
        if (!$oldest) {
            return null;
        }

        $day = $this->dayOf($oldest);
        $purge = PrivacyManager::getPurgeDataSettings();
        if (empty($purge['delete_logs_enable']) || empty($purge['delete_logs_older_than'])) {
            return $day;
        }

        $kept = gmdate('Y-m-d', Date::now()->getTimestamp() - ((int) $purge['delete_logs_older_than'] - self::DAYS_OF_MARGIN) * 86400);

        return self::firstWithWholePeriods(max(self::shift($day, 1), $kept), SettingsPiwik::isUniqueVisitorsEnabled('year'));
    }

    /**
     * @param string $complete the first day with all of its raw data
     * @return string the first day whose week and month, and year if asked, begin on that day or later
     */
    public static function firstWithWholePeriods(string $complete, bool $wholeYear = false): string
    {
        for ($day = $complete;; $day = self::shift($day, 1)) {
            $date = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
            $starts = [$date->modify('monday this week'), $date->modify('first day of this month')];
            if ($wholeYear) {
                $starts[] = $date->modify('first day of january this year');
            }
            if (min($starts)->format('Y-m-d') >= $complete) {
                return $day;
            }
        }
    }

    public static function shift(string $day, int $days): string
    {
        return gmdate('Y-m-d', (int) strtotime($day . ' 12:00:00 UTC') + $days * 86400);
    }

    public static function isDay(string $day): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $date !== false && $date->format('Y-m-d') === $day;
    }
}
