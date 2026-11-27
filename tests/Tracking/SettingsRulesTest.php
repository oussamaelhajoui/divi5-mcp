<?php
namespace Divi5Mcp\Tests\Tracking;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Tracking\GtmRules;
use Divi5Mcp\Tracking\ReportRules;
use Divi5Mcp\Tracking\SiteKitRules;
use PHPUnit\Framework\TestCase;

final class SettingsRulesTest extends TestCase
{
    // ------------------------------------------------------------------------------------------------- Site Kit

    public function testSiteKitSettableListIsClosed(): void
    {
        $this->assertSame(
            ['analytics_use_snippet', 'analytics_tracking_disabled', 'tagmanager_use_snippet', 'adsense_use_snippet', 'adsense_auto_ads_disabled', 'consent_mode_enabled', 'consent_mode_regions', 'conversion_tracking_enabled', 'admin_bar_menu_enabled', 'tracking_optin'],
            array_keys(SiteKitRules::SETTABLE)
        );
        foreach (SiteKitRules::SETTABLE as $key => $def) {
            $this->assertContains($def[0], ['bool', 'groups', 'regions'], $key);
            $this->assertDoesNotMatchRegularExpression('/ID|token|secret|credential|owner/i', $def[1], $key . ' never touches an account link or a secret');
        }
        $this->assertSame('analytics-4', SiteKitRules::moduleOf('analytics_use_snippet'));
        $this->assertNull(SiteKitRules::moduleOf('consent_mode_enabled'));
        $this->assertNotEmpty(SiteKitRules::NOT_SETTABLE);
        foreach (SiteKitRules::NOT_SETTABLE as $entry) {
            $this->assertSame(['what', 'where'], array_keys($entry));
        }
    }

    public function testSiteKitModules(): void
    {
        $this->assertSame(['site-verification', 'search-console', 'pagespeed-insights'], SiteKitRules::activeModules(false));
        $this->assertSame(['site-verification', 'search-console', 'analytics-4', 'tagmanager', 'future-module'], SiteKitRules::activeModules(['tagmanager', 'analytics-4', 'future-module']));
        $this->assertSame(['site-verification', 'search-console', 'adsense'], SiteKitRules::activeModules(false, ['adsense']));

        $this->assertFalse(SiteKitRules::connected('analytics-4', ['accountID' => '1', 'propertyID' => '2', 'webDataStreamID' => '', 'measurementID' => 'G-X']));
        $this->assertTrue(SiteKitRules::connected('analytics-4', ['accountID' => '1', 'propertyID' => '2', 'webDataStreamID' => '3', 'measurementID' => 'G-X']));
        $this->assertFalse(SiteKitRules::connected('tagmanager', ['containerID' => '']));
        $this->assertTrue(SiteKitRules::connected('ads', ['conversionID' => '', 'paxConversionID' => 'AW-1']));
        $this->assertFalse(SiteKitRules::connected('ads', []));
        $this->assertTrue(SiteKitRules::connected('pagespeed-insights', []));
        $this->assertFalse(SiteKitRules::connected('adsense', ['accountSetupComplete' => true, 'siteSetupComplete' => false]));
    }

    public function testSiteKitPublicSettingsLeaveOutOwnerAndInternalIds(): void
    {
        $settings = ['ownerID' => 7, 'accountID' => '1', 'propertyID' => '2', 'webDataStreamID' => '3', 'measurementID' => 'G-X', 'useSnippet' => true, 'trackingDisabled' => ['loggedinUsers'], 'googleTagContainerID' => '99', 'googleTagLastSyncedAtMs' => 5, 'availableCustomDimensions' => ['x']];
        $public = SiteKitRules::publicSettings('analytics-4', $settings);
        $this->assertSame(['accountID', 'propertyID', 'webDataStreamID', 'measurementID', 'useSnippet', 'trackingDisabled'], array_keys($public));
        $siwg = SiteKitRules::publicSettings('sign-in-with-google', ['clientID' => 'abc.apps.googleusercontent.com', 'text' => 'signin_with', 'oneTapEnabled' => false]);
        $this->assertSame(['client_id_configured' => true, 'text' => 'signin_with', 'oneTapEnabled' => false], $siwg);
        $this->assertStringNotContainsString('googleusercontent', json_encode($siwg));
        $this->assertSame([], SiteKitRules::publicSettings('unknown', ['a' => 1]));
        foreach (['googlesitekit_credentials', 'googlesitekit_access_token', 'googlesitekit_refresh_token', 'googlesitekit_profile', 'googlesitekit_site_verification_meta'] as $option) {
            $this->assertContains($option, SiteKitRules::SECRET_OPTIONS);
            foreach (SiteKitRules::MODULES as $def) {
                $this->assertNotSame($option, $def[1]);
            }
        }
    }

    public function testSiteKitValidateChanges(): void
    {
        $this->assertSame(
            ['analytics_use_snippet' => false, 'analytics_tracking_disabled' => ['loggedinUsers'], 'adsense_auto_ads_disabled' => ['contentCreators', 'loggedinUsers'], 'consent_mode_regions' => ['NL', 'US-CA']],
            SiteKitRules::validateChanges(['analytics_use_snippet' => false, 'analytics_tracking_disabled' => ['contentCreators', 'loggedinUsers'], 'adsense_auto_ads_disabled' => ['contentCreators', 'loggedinUsers', 'contentCreators'], 'consent_mode_regions' => ['nl', ' us-ca ', 'NL']])
        );
        $this->assertSame(['analytics_tracking_disabled' => []], SiteKitRules::validateChanges((object) ['analytics_tracking_disabled' => []]));
    }

    /** @dataProvider siteKitRefused */
    public function testSiteKitRefused($changes, string $needle): void
    {
        try {
            SiteKitRules::validateChanges($changes);
            $this->fail('accepted ' . json_encode($changes));
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function siteKitRefused(): array
    {
        return [
            'nothing' => [[], 'Pass "changes"'],
            'not an object' => ['x', 'Pass "changes"'],
            'measurement id' => [['measurementID' => 'G-OTHER'], 'cannot be set'],
            'property' => [['analytics_property_id' => '1'], 'owner-only'],
            'container' => [['containerID' => 'GTM-OTHER'], 'cannot be set'],
            'credentials' => [['googlesitekit_credentials' => []], 'cannot be set'],
            'text for a switch' => [['analytics_use_snippet' => 'false'], 'true or false'],
            'number for a switch' => [['consent_mode_enabled' => 1], 'true or false'],
            'unknown group' => [['analytics_tracking_disabled' => ['administrators']], 'unknown user group'],
            'groups not a list' => [['analytics_tracking_disabled' => 'loggedinUsers'], 'must be a list'],
            'empty regions' => [['consent_mode_regions' => []], 'non-empty list'],
            'bad region' => [['consent_mode_regions' => ['Netherlands']], 'not a region code'],
        ];
    }

    public function testSiteKitDiffAndHash(): void
    {
        $current = ['analytics_use_snippet' => true, 'analytics_tracking_disabled' => ['loggedinUsers'], 'consent_mode_enabled' => false];
        $this->assertSame([], SiteKitRules::diff($current, ['analytics_use_snippet' => true, 'analytics_tracking_disabled' => ['loggedinUsers']]));
        $this->assertSame(['consent_mode_enabled' => ['from' => false, 'to' => true]], SiteKitRules::diff($current, ['consent_mode_enabled' => true, 'analytics_use_snippet' => true]));
        $this->assertTrue(SiteKitRules::normalize('analytics_use_snippet', '1'));
        $this->assertSame(16, strlen(SiteKitRules::hash($current)));
        $this->assertSame(SiteKitRules::hash($current), SiteKitRules::hash(array_reverse($current, true)));
        $this->assertNotSame(SiteKitRules::hash($current), SiteKitRules::hash(['consent_mode_enabled' => true] + $current));
    }

    // -------------------------------------------------------------------------------------------------- GTM4WP

    public function testGtmPublicContainersNeverShowEnvironmentParameters(): void
    {
        $rows = [
            ['id' => 'GTM-ABC1234', 'gtm_auth' => 'SeCrEtAuTh_123', 'gtm_preview' => 'env-7', 'domain' => 'sst.example.org', 'path' => 'x/gtm.js', 'no_id' => '1'],
            ['id' => ' GTM-ZZZ9999 ', 'gtm_auth' => 'half', 'gtm_preview' => ''],
            ['id' => ''],
            'junk',
        ];
        $public = GtmRules::publicContainers($rows);
        $this->assertSame([
            ['id' => 'GTM-ABC1234', 'environment_configured' => true, 'custom_domain' => 'sst.example.org', 'custom_path' => 'x/gtm.js', 'omit_id' => true],
            ['id' => 'GTM-ZZZ9999', 'environment_configured' => false, 'custom_domain' => '', 'custom_path' => '', 'omit_id' => false],
        ], $public);
        $this->assertStringNotContainsString('SeCrEtAuTh_123', json_encode($public));
        $this->assertStringNotContainsString('env-7', json_encode($public));
        $this->assertSame([], GtmRules::publicContainers(null));
    }

    public function testGtmContainerRowsKeepEnvironmentOfAContainerThatStays(): void
    {
        $stored = [['id' => 'GTM-ABC1234', 'gtm_auth' => 'SeCrEtAuTh_123', 'gtm_preview' => 'env-7', 'domain' => 'sst.example.org', 'path' => '', 'no_id' => '']];
        $rows = GtmRules::containerRows([['id' => 'GTM-ABC1234'], 'gtm-new0001', ['id' => 'GTM-SRV0002', 'domain' => 'sst.example.org', 'path' => '/load/gtm.js', 'omit_id' => true]], $stored);
        $this->assertSame([
            ['id' => 'GTM-ABC1234', 'gtm_auth' => 'SeCrEtAuTh_123', 'gtm_preview' => 'env-7', 'domain' => 'sst.example.org', 'path' => '', 'no_id' => ''],
            ['id' => 'GTM-NEW0001', 'gtm_auth' => '', 'gtm_preview' => '', 'domain' => '', 'path' => '', 'no_id' => ''],
            ['id' => 'GTM-SRV0002', 'gtm_auth' => '', 'gtm_preview' => '', 'domain' => 'sst.example.org', 'path' => 'load/gtm.js', 'no_id' => '1'],
        ], $rows);
        $this->assertSame([], GtmRules::containerRows([], $stored));
        $this->assertSame('', GtmRules::containerRows([['id' => 'GTM-ABC1234', 'domain' => '']], $stored)[0]['domain'], 'an explicit empty domain clears it');
    }

    /** @dataProvider badContainers */
    public function testGtmContainerRowsRefused($requested, string $needle): void
    {
        try {
            GtmRules::containerRows($requested, []);
            $this->fail('accepted ' . json_encode($requested));
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function badContainers(): array
    {
        return [
            'not a list' => ['GTM-ABC1234', 'must be a list'],
            'ga4 id' => [[['id' => 'G-ABC1234567']], 'not a Tag Manager container ID'],
            'ua id' => [['UA-12345-1'], 'not a Tag Manager container ID'],
            'script' => [[['id' => "GTM-ABC');alert(1);//"]], 'not a Tag Manager container ID'],
            'missing id' => [[['domain' => 'x.example.org']], 'not a Tag Manager container ID'],
            'twice' => [['GTM-ABC1234', ['id' => 'gtm-abc1234']], 'listed twice'],
            'gtm_auth' => [[['id' => 'GTM-ABC1234', 'gtm_auth' => 'abc']], 'environment parameters'],
            'gtm_preview' => [[['id' => 'GTM-ABC1234', 'gtm_preview' => 'env-1']], 'environment parameters'],
            'unknown field' => [[['id' => 'GTM-ABC1234', 'label' => 'x']], 'Unknown container field'],
            'domain with scheme' => [[['id' => 'GTM-ABC1234', 'domain' => 'https://sst.example.org']], 'not a host name'],
            'domain with path' => [[['id' => 'GTM-ABC1234', 'domain' => 'example.org/x']], 'not a host name'],
            'path with quote' => [[['id' => 'GTM-ABC1234', 'path' => "a'b"]], 'custom path'],
            'omit_id as text' => [[['id' => 'GTM-ABC1234', 'omit_id' => 'yes']], 'true or false'],
            'number' => [[5], 'Each container'],
        ];
    }

    public function testGtmValuesPerFieldType(): void
    {
        $placement = ['key' => GtmRules::PLACEMENT, 'type' => 'select', 'choices' => ['0' => 'a', '1' => 'b', '2' => 'c', '3' => 'd']];
        $this->assertSame(2, GtmRules::value($placement, 'body_open_auto'));
        $this->assertSame(3, GtmRules::value($placement, 3));
        $this->assertSame('body_open_auto', GtmRules::normalize($placement, 2));
        $this->assertSame('footer', GtmRules::normalize($placement, '0'));
        $this->assertSame('footer', GtmRules::placementName(99));

        $switch = ['key' => 'include-posttype', 'type' => 'checkbox'];
        $this->assertTrue(GtmRules::value($switch, true));
        foreach ([[true, true], ['1', true], [1, true], ['0', false], ['', false], [false, false], [null, false]] as $case) {
            $this->assertSame($case[1], GtmRules::normalize($switch, $case[0]));
        }
        $roles = ['key' => GtmRules::EXCLUDED_ROLES, 'type' => 'multiselect', 'choices' => ['administrator' => 'A', 'editor' => 'E']];
        $this->assertSame(['administrator', 'editor'], GtmRules::value($roles, ['administrator', 'editor', 'administrator']));
        $this->assertSame(['administrator', 'editor'], GtmRules::normalize($roles, 'administrator,editor'));
        $this->assertSame([], GtmRules::normalize($roles, ''));
        $this->assertSame('myLayer', GtmRules::value(['key' => GtmRules::DATA_LAYER, 'type' => 'text'], 'myLayer'));
        $this->assertSame(30, GtmRules::value(['key' => 'x-age', 'type' => 'integer'], 30));
        $this->assertSame('b', GtmRules::value(['key' => 'x', 'type' => 'select', 'choices' => ['a' => 'A', 'b' => 'B']], 'b'));

        foreach ([
            [$placement, 'header', 'must be one of'],
            [$placement, 7, 'must be one of'],
            [$switch, 'true', 'true or false'],
            [$switch, 1, 'true or false'],
            [$roles, ['subscriber'], 'is not allowed'],
            [$roles, 'administrator', 'must be a list'],
            [['key' => GtmRules::DATA_LAYER, 'type' => 'text'], '<script>', 'without HTML'],
            [['key' => 'x-age', 'type' => 'integer'], -1, 'whole number'],
            [['key' => 'x', 'type' => 'select', 'choices' => ['a' => 'A']], 'z', 'must be one of'],
            [['key' => 'gdm-destinations', 'type' => 'table'], [], 'does not set'],
        ] as $case) {
            try {
                GtmRules::value($case[0], $case[1]);
                $this->fail('accepted ' . json_encode($case[1]) . ' for ' . $case[0]['key']);
            } catch (ToolException $e) {
                $this->assertStringContainsString($case[2], $e->getMessage());
            }
        }
    }

    public function testGtmOwnerOnlyAndWarnings(): void
    {
        $this->assertSame(['gdm-destinations', 'gdm-send-refunds', 'gdm-consent-policy'], array_keys(GtmRules::OWNER_ONLY));
        $this->assertSame(['id', 'domain', 'path', 'omit_id'], GtmRules::ROW_COLUMNS);
        $warnings = GtmRules::warnings([
            GtmRules::CONTAINERS => ['from' => [['id' => 'GTM-OLD0001']], 'to' => [['id' => 'GTM-NEW0001']]],
            'include-useremail' => ['from' => false, 'to' => true],
            GtmRules::PLACEMENT => ['from' => 'footer', 'to' => 'off'],
            GtmRules::DATA_LAYER => ['from' => '', 'to' => 'myLayer'],
            'include-posttype' => ['from' => false, 'to' => true],
        ]);
        $this->assertCount(4, $warnings);
        $this->assertStringContainsString('GTM-OLD0001 stops receiving', $warnings[0]);
        $this->assertStringContainsString('GTM-NEW0001 starts receiving', $warnings[0]);
        $this->assertStringContainsString('e-mail address', $warnings[1]);
        $this->assertSame([], GtmRules::warnings(['include-useremail' => ['from' => true, 'to' => false]]));
        $this->assertSame([], GtmRules::warnings([GtmRules::CONTAINERS => ['from' => [['id' => 'GTM-A', 'custom_domain' => '']], 'to' => [['id' => 'GTM-A', 'custom_domain' => 'x.example.org']]]]));
        $this->assertSame(GtmRules::hash(['a' => 1, 'b' => [2]]), GtmRules::hash(['b' => [2], 'a' => 1]));
    }

    // ------------------------------------------------------------------------------------------------- reports

    public function testReportRange(): void
    {
        $now = strtotime('2026-03-15 12:00:00 UTC');
        $this->assertSame(['start' => '2026-02-15', 'end' => '2026-03-14', 'days' => 28], ReportRules::range([], $now));
        $this->assertSame(['start' => '2025-12-15', 'end' => '2026-03-14', 'days' => 90], ReportRules::range(['days' => 90], $now));
        $this->assertSame(['start' => '2026-01-01', 'end' => '2026-01-31', 'days' => 31], ReportRules::range(['start_date' => '2026-01-01', 'end_date' => '2026-01-31'], $now));
        foreach ([
            [['days' => 91], '1 to 90'],
            [['days' => 0], '1 to 90'],
            [['days' => '28'], '1 to 90'],
            [['start_date' => '2026-01-01'], 'both'],
            [['start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'days' => 3], 'not both'],
            [['start_date' => '2025-10-01', 'end_date' => '2026-01-31'], 'at most 90'],
            [['start_date' => '2026-02-01', 'end_date' => '2026-01-31'], 'must not be after'],
            [['start_date' => '2026-02-30', 'end_date' => '2026-03-01'], 'YYYY-MM-DD'],
            [['start_date' => 'yesterday', 'end_date' => 'today'], 'YYYY-MM-DD'],
            [['start_date' => '2026-03-10', 'end_date' => '2026-03-20'], 'future'],
        ] as $case) {
            try {
                ReportRules::range($case[0], $now);
                $this->fail('accepted ' . json_encode($case[0]));
            } catch (ToolException $e) {
                $this->assertStringContainsString($case[1], $e->getMessage());
            }
        }
    }

    public function testReportListsAndLimit(): void
    {
        $this->assertSame(['query'], ReportRules::listArg(null, ReportRules::SEARCH_DIMENSIONS, 'dimensions', ['query'], 2));
        $this->assertSame(['page', 'device'], ReportRules::listArg(['page', 'device', 'page'], ReportRules::SEARCH_DIMENSIONS, 'dimensions', ['query'], 3));
        $this->assertSame(['country'], ReportRules::listArg('country', ReportRules::SEARCH_DIMENSIONS, 'dimensions', [], 2));
        $this->assertSame(10, ReportRules::limit(null));
        $this->assertSame(50, ReportRules::limit(50));
        foreach ([[51], [0], ['10']] as $case) {
            try {
                ReportRules::limit($case[0]);
                $this->fail('accepted');
            } catch (ToolException $e) {
                $this->assertStringContainsString('1 to 50', $e->getMessage());
            }
        }
        foreach ([[['searchAppearance'], 'is not allowed'], [['query', 'page', 'country'], 'at most 2'], [['userId'], 'is not allowed']] as $case) {
            try {
                ReportRules::listArg($case[0], ReportRules::SEARCH_DIMENSIONS, 'dimensions', [], 2);
                $this->fail('accepted');
            } catch (ToolException $e) {
                $this->assertStringContainsString($case[1], $e->getMessage());
            }
        }
        foreach (['userId', 'user_pseudo_id', 'clientId', 'email'] as $personal) {
            $this->assertNotContains($personal, ReportRules::ANALYTICS_DIMENSIONS);
        }
    }

    public function testReportRowsAreShapedAndMasked(): void
    {
        $rows = [
            ['keys' => ['divi theme'], 'clicks' => 3, 'impressions' => 100, 'ctr' => 0.03, 'position' => 7.456],
            ['keys' => ['jan@example.org contact'], 'clicks' => 9, 'impressions' => 20, 'ctr' => 0.45, 'position' => 1.2],
            ['keys' => ['third'], 'clicks' => 1, 'impressions' => 5, 'ctr' => 0.2, 'position' => 3],
            'junk',
        ];
        $shaped = ReportRules::searchRows($rows, ['query'], 2);
        $this->assertSame([
            ['query' => '[e-mail removed] contact', 'clicks' => 9, 'impressions' => 20, 'ctr_percent' => 45.0, 'position' => 1.2],
            ['query' => 'divi theme', 'clicks' => 3, 'impressions' => 100, 'ctr_percent' => 3.0, 'position' => 7.5],
        ], $shaped['rows']);
        $this->assertSame(['clicks' => 12, 'impressions' => 120], $shaped['totals_of_these_rows']);
        $this->assertSame(['rows' => [], 'totals_of_these_rows' => ['clicks' => 0, 'impressions' => 0]], ReportRules::searchRows(null, ['query'], 10));
        $this->assertSame('/thanks?mail=[e-mail removed]', ReportRules::mask('/thanks?mail=jan%40example.org'));

        $report = [
            'dimensionHeaders' => [['name' => 'pagePath']],
            'metricHeaders' => [['name' => 'totalUsers', 'type' => 'TYPE_INTEGER'], ['name' => 'engagementRate', 'type' => 'TYPE_FLOAT']],
            'rows' => [
                ['dimensionValues' => [['value' => '/']], 'metricValues' => [['value' => '120'], ['value' => '0.612345']]],
                ['dimensionValues' => [['value' => '/contact/?e=piet@example.org']], 'metricValues' => [['value' => '30'], ['value' => '0.5']]],
                ['dimensionValues' => [['value' => '/x']], 'metricValues' => [['value' => '1'], ['value' => '0']]],
            ],
            'totals' => [['dimensionValues' => [['value' => 'RESERVED_TOTAL']], 'metricValues' => [['value' => '151'], ['value' => '0.59']]]],
            'rowCount' => 3,
        ];
        $shaped = ReportRules::analyticsRows($report, 2);
        $this->assertSame([
            ['pagePath' => '/', 'totalUsers' => 120, 'engagementRate' => 0.6123],
            ['pagePath' => '/contact/?e=[e-mail removed]', 'totalUsers' => 30, 'engagementRate' => 0.5],
        ], $shaped['rows']);
        $this->assertSame(['totalUsers' => 151, 'engagementRate' => 0.59], $shaped['totals']);
        $this->assertSame(3, $shaped['row_count']);
        $this->assertSame(['rows' => [], 'totals' => [], 'row_count' => 0], ReportRules::analyticsRows(null, 5));
    }
}
