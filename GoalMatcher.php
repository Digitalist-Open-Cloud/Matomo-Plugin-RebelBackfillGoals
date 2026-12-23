<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals;

use Piwik\Common;
use Piwik\Tracker\GoalManager;

/**
 * Tells which stored actions convert a goal, by the rules the tracker uses for new actions.
 */
class GoalMatcher
{
    public const PAGEVIEW = 'pageview';
    public const DOWNLOAD = 'download';
    public const OUTLINK = 'outlink';
    public const EVENT = 'event';

    /** What triggers the goal => the kind of action it looks at, and the column with the value it compares. */
    private const ATTRIBUTES = [
        'url' => [self::PAGEVIEW, 'idaction_url'],
        'title' => [self::PAGEVIEW, 'idaction_name'],
        'file' => [self::DOWNLOAD, 'idaction_url'],
        'external_website' => [self::OUTLINK, 'idaction_url'],
        'event_category' => [self::EVENT, 'idaction_event_category'],
        'event_action' => [self::EVENT, 'idaction_event_action'],
        'event_name' => [self::EVENT, 'idaction_name'],
    ];

    /** The fields of a goal that decide which actions convert it, and with what revenue. */
    private const DECIDING = [
        'match_attribute', 'pattern', 'pattern_type', 'case_sensitive', 'allow_multiple', 'revenue',
        'event_value_as_revenue',
    ];

    public static function isSupported(array $goal): bool
    {
        return isset(self::ATTRIBUTES[$goal['match_attribute'] ?? ''])
            && in_array($goal['pattern_type'] ?? '', ['contains', 'exact', 'regex'], true);
    }

    public static function kind(array $goal): string
    {
        return self::ATTRIBUTES[$goal['match_attribute']][0];
    }

    public static function column(array $goal): string
    {
        return self::ATTRIBUTES[$goal['match_attribute']][1];
    }

    /**
     * @return array<string, string> the deciding fields as text, so that two readings of a goal compare equal
     */
    public static function definition(array $goal): array
    {
        $definition = [];
        foreach (self::DECIDING as $field) {
            $value = $goal[$field] ?? '';
            $definition[$field] = is_numeric($value) ? (string) (float) $value : (string) $value;
        }

        return $definition;
    }

    /**
     * @param string $value a URL, page title or event text as Matomo stores it
     */
    public static function matches(array $goal, string $value): bool
    {
        $value = Common::unsanitizeInputValue($value);
        $pattern = Common::unsanitizeInputValue((string) $goal['pattern']);

        // a pattern may be written URL-encoded
        return self::compare($goal, $pattern, $value) || self::compare($goal, urldecode($pattern), $value);
    }

    private static function compare(array $goal, string $pattern, string $value): bool
    {
        $caseSensitive = !empty($goal['case_sensitive']);

        switch ($goal['pattern_type']) {
            case 'regex':
                return @preg_match(GoalManager::formatRegex($pattern) . ($caseSensitive ? '' : 'i'), $value) === 1;
            case 'contains':
                return ($caseSensitive ? strpos($value, $pattern) : stripos($value, $pattern)) !== false;
            case 'exact':
                return ($caseSensitive ? strcmp($pattern, $value) : strcasecmp($pattern, $value)) === 0;
        }

        return false;
    }
}
