<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelBackfillGoals\tests\Fixtures;

use Piwik\Plugins\Goals\API as GoalsApi;
use Piwik\Tests\Framework\Fixture;

/**
 * A website one hour ahead of UTC with a goal of every kind, and visits that were tracked while the goals existed.
 * The conversions the tracker stored are what a backfill has to arrive at once they are deleted.
 *
 * - Visit A, 4 March: /home, /signup twice, /pricing twice.
 * - Visit B, 4 March: /home, a PDF download, an outlink to the partner, the page "Thank you".
 * - Visit C, 5 March: /home, the events Form / submit-newsletter / Newsletter with the value 7.5 and Form / open.
 * - Visit D, late on 4 March in UTC, which is 5 March for the website: /signup.
 * - Visit E, 6 March: /home and /search?a=1&b=2.
 *
 * A second website has one visit to /signup and no goals.
 */
class VisitsAndGoals extends Fixture
{
    public const DAY_1 = '2024-03-04';
    public const DAY_2 = '2024-03-05';
    public const DAY_3 = '2024-03-06';

    public const SIGNUP = 1;
    public const THANKS = 2;
    public const PDF = 3;
    public const PARTNER = 4;
    public const FORM = 5;
    public const SUBMIT = 6;
    public const NEWS = 7;
    public const MANUAL = 8;
    public const PRICING = 9;
    public const SEARCH = 10;

    public function setUp(): void
    {
        if (!self::siteCreated(1)) {
            self::createWebsite('2023-01-01 00:00:00', 0, 'Backfill', 'http://example.org', 1, null, null, 'UTC+1');
            self::createWebsite('2023-01-01 00:00:00', 0, 'Other', 'http://other.example');
        }

        $goals = GoalsApi::getInstance();
        if (!$goals->getGoals(1)) {
            $goals->addGoal(1, 'Signed up', 'url', '/signup', 'contains', false, 10);
            $goals->addGoal(1, 'Thanked', 'title', 'Thank you', 'exact', true);
            $goals->addGoal(1, 'PDF', 'file', '\.pdf$', 'regex');
            $goals->addGoal(1, 'Partner', 'external_website', 'partner.example', 'contains');
            $goals->addGoal(1, 'Form', 'event_category', 'Form', 'exact', false, 2, true, '', true);
            $goals->addGoal(1, 'Submitted', 'event_action', 'submit', 'contains');
            $goals->addGoal(1, 'News', 'event_name', '^news', 'regex');
            $goals->addGoal(1, 'By hand', 'manually', '', '');
            $goals->addGoal(1, 'Pricing', 'url', '/pricing', 'contains', false, 5, true);
            $goals->addGoal(1, 'Searched', 'url', 'a=1&b=2', 'contains');
        }

        $a = self::visit(1);
        self::page($a, self::DAY_1 . ' 10:00:00', '/home', 'Home');
        self::page($a, self::DAY_1 . ' 10:01:00', '/signup', 'Sign up');
        self::page($a, self::DAY_1 . ' 10:02:00', '/signup', 'Sign up');
        self::page($a, self::DAY_1 . ' 10:03:00', '/pricing', 'Pricing');
        self::page($a, self::DAY_1 . ' 10:04:00', '/pricing?plan=big', 'Pricing');

        $b = self::visit(2);
        self::page($b, self::DAY_1 . ' 11:00:00', '/home', 'Home');
        $b->setForceVisitDateTime(self::DAY_1 . ' 11:01:00');
        self::checkResponse($b->doTrackAction('http://example.org/files/report.pdf', 'download'));
        $b->setForceVisitDateTime(self::DAY_1 . ' 11:02:00');
        self::checkResponse($b->doTrackAction('https://partner.example/offer', 'link'));
        self::page($b, self::DAY_1 . ' 11:03:00', '/thanks', 'Thank you');

        $c = self::visit(3);
        self::page($c, self::DAY_2 . ' 12:00:00', '/home', 'Home');
        $c->setForceVisitDateTime(self::DAY_2 . ' 12:01:00');
        self::checkResponse($c->doTrackEvent('Form', 'submit-newsletter', 'Newsletter', 7.5));
        $c->setForceVisitDateTime(self::DAY_2 . ' 12:02:00');
        self::checkResponse($c->doTrackEvent('Form', 'open'));

        self::page(self::visit(4), self::DAY_1 . ' 23:30:00', '/signup', 'Sign up');

        $e = self::visit(5);
        self::page($e, self::DAY_3 . ' 09:00:00', '/home', 'Home');
        self::page($e, self::DAY_3 . ' 09:01:00', '/search?a=1&b=2', 'Search');

        self::page(self::visit(6, 2), self::DAY_1 . ' 10:00:00', '/signup', 'Sign up');
    }

    public function tearDown(): void
    {
    }

    private static function visit(int $visitor, int $idSite = 1): \MatomoTracker
    {
        $tracker = self::getTracker($idSite, self::DAY_1, true, true);
        $tracker->setTokenAuth(self::getTokenAuth());
        $tracker->setVisitorId(str_pad((string) $visitor, 16, '0', STR_PAD_LEFT));
        $tracker->setIp('10.0.0.' . $visitor);

        return $tracker;
    }

    /**
     * @param string $time UTC
     */
    private static function page(\MatomoTracker $tracker, string $time, string $path, string $title): void
    {
        $tracker->setForceVisitDateTime($time);
        $tracker->setUrl('http://example.org' . $path);
        self::checkResponse($tracker->doTrackPageView($title));
    }
}
