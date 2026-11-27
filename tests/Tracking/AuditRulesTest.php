<?php
namespace Divi5Mcp\Tests\Tracking;

use Divi5Mcp\Tracking\AuditRules;
use Divi5Mcp\Tracking\ConsentPlugins;
use Divi5Mcp\Tracking\PageTagParser;
use PHPUnit\Framework\TestCase;

final class AuditRulesTest extends TestCase
{
    private static function gtm(string $id, string $layer = 'dataLayer'): string
    {
        return "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;})(window,document,'script','" . $layer . "','" . $id . "');</script>";
    }

    private static function noscript(string $id): string
    {
        return '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . $id . '"></iframe></noscript>';
    }

    private static function page(string $head, string $body = ''): array
    {
        return PageTagParser::parse('<html><head>' . $head . '</head><body>' . $body . '<p>Text</p></body></html>');
    }

    private static function siteKit(array $over = []): array
    {
        return $over + ['ga4_id' => null, 'ga4_snippet' => true, 'gtm_id' => null, 'gtm_snippet' => true, 'consent_mode' => false, 'tracking_disabled' => ['loggedinUsers'], 'blocked_environment' => null];
    }

    private static function gtm4wp(array $over = []): array
    {
        return $over + ['containers' => [], 'output' => true, 'placement' => 'footer', 'data_layer' => 'dataLayer', 'consent_mode' => false, 'excluded_roles' => ['administrator']];
    }

    private static function ids(array $findings): array
    {
        return array_column($findings, 'id');
    }

    private static function byId(array $findings, string $id): array
    {
        foreach ($findings as $finding) {
            if ($finding['id'] === $id) {
                return $finding;
            }
        }
        self::fail('no finding ' . $id . ' in ' . json_encode(self::ids($findings)));
    }

    public function testCleanSetupHasNoFindings(): void
    {
        $page = self::page(self::gtm('GTM-ABC1234'), self::noscript('GTM-ABC1234'));
        $findings = AuditRules::findings(['page' => $page, 'site_kit' => null, 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234'], 'placement' => 'body_open_auto']), 'site_code' => [], 'consent_plugins' => []]);
        $this->assertSame([], $findings);
        $this->assertSame(['problem' => 0, 'warning' => 0, 'info' => 0], AuditRules::counts($findings));
    }

    public function testSameContainerFromSiteKitGtm4wpAndSiteCode(): void
    {
        $head = "<!-- Google Tag Manager snippet added by Site Kit -->" . self::gtm('GTM-ABC1234') . "<!-- End Google Tag Manager snippet added by Site Kit -->"
            . "<!-- Google Tag Manager for WordPress by gtm4wp.com -->" . self::gtm('GTM-ABC1234') . "<!-- End Google Tag Manager for WordPress by gtm4wp.com -->"
            . self::gtm('GTM-ABC1234');
        $findings = AuditRules::findings([
            'page' => self::page($head, self::noscript('GTM-ABC1234')),
            'site_kit' => self::siteKit(['gtm_id' => 'GTM-ABC1234']),
            'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234']]),
            'site_code' => ['GTM-ABC1234' => ['gtm-head']],
            'consent_plugins' => [],
        ]);
        $dup = self::byId($findings, 'duplicate_gtm_container');
        $this->assertSame('problem', $dup['severity']);
        $this->assertStringContainsString('GTM-ABC1234 is loaded 3 times', $dup['what']);
        $this->assertSame('Site Kit + GTM4WP + site code snippet "gtm-head"', $dup['where']);
        $this->assertStringContainsString('remove_site_code {"id": "gtm-head"}', $dup['fix']);
        $this->assertStringContainsString('"tagmanager_use_snippet": false', $dup['fix']);
        $this->assertStringContainsString('set_gtm_settings', $dup['fix']);
        $this->assertSame('remove_site_code', $dup['tool']);
        $this->assertCount(1, array_keys(self::ids($findings), 'duplicate_gtm_container'), 'reported once, not again from the settings');
    }

    public function testUnknownSecondCopyIsNamedAsHandPlaced(): void
    {
        $findings = AuditRules::findings(['page' => self::page(self::gtm('GTM-ABC1234') . self::gtm('GTM-ABC1234'), self::noscript('GTM-ABC1234')), 'site_kit' => null, 'gtm4wp' => null, 'site_code' => [], 'consent_plugins' => []]);
        $dup = self::byId($findings, 'duplicate_gtm_container');
        $this->assertStringContainsString('another plugin, the theme or a Divi code field', $dup['where']);
        $this->assertSame('list_site_code', $dup['tool']);
    }

    public function testStrippedCommentsDoNotInventAHandPlacedCopy(): void
    {
        // An HTML minifier removed the marker comments: two copies, two settings that explain them.
        $findings = AuditRules::findings([
            'page' => self::page(self::gtm('GTM-ABC1234') . self::gtm('GTM-ABC1234'), self::noscript('GTM-ABC1234')),
            'site_kit' => self::siteKit(['gtm_id' => 'GTM-ABC1234']),
            'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234']]),
            'site_code' => [],
            'consent_plugins' => [],
        ]);
        $this->assertSame('Site Kit + GTM4WP', self::byId($findings, 'duplicate_gtm_container')['where']);
    }

    public function testDuplicateFromSettingsWhenThePageCannotBeRead(): void
    {
        $findings = AuditRules::findings(['page' => null, 'site_kit' => self::siteKit(['ga4_id' => 'G-ABC1234567']), 'gtm4wp' => null, 'site_code' => ['G-ABC1234567' => ['ga-snippet']], 'consent_plugins' => []]);
        $dup = self::byId($findings, 'duplicate_gtag');
        $this->assertStringContainsString('the front page could not be read', $dup['what']);
        $this->assertStringContainsString('"analytics_use_snippet": false', $dup['fix']);
        $this->assertNotContains('no_tag', self::ids($findings), 'no page, no claim about missing tags');
    }

    public function testSiteKitBlockedByEnvironmentPrintsNothing(): void
    {
        $findings = AuditRules::findings(['page' => self::page(''), 'site_kit' => self::siteKit(['gtm_id' => 'GTM-ABC1234', 'blocked_environment' => 'staging']), 'gtm4wp' => null, 'site_code' => [], 'consent_plugins' => []]);
        $none = self::byId($findings, 'no_tag');
        $this->assertSame('problem', $none['severity']);
        $this->assertStringContainsString('environment type "staging"', $none['what']);
        $this->assertNotContains('site_kit_environment', self::ids($findings));
        $this->assertNotContains('duplicate_gtm_container', self::ids($findings));
    }

    public function testGa4DirectNextToAContainerIsAWarning(): void
    {
        $head = self::gtm('GTM-ABC1234') . '<script src="https://www.googletagmanager.com/gtag/js?id=G-ABC1234567" id="google_gtagjs-js"></script><script id="google_gtagjs-js-after">gtag("config", "G-ABC1234567");</script>';
        $findings = AuditRules::findings(['page' => self::page($head, self::noscript('GTM-ABC1234')), 'site_kit' => self::siteKit(['ga4_id' => 'G-ABC1234567']), 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234']]), 'site_code' => [], 'consent_plugins' => []]);
        $both = self::byId($findings, 'ga4_direct_and_gtm');
        $this->assertSame('warning', $both['severity']);
        $this->assertStringContainsString('cannot be proven', $both['what']);
        $this->assertStringContainsString('direct GA4: Site Kit; container: GTM4WP', $both['where']);
        $this->assertNotContains('duplicate_gtag', self::ids($findings), 'a loader plus its config call is one install');
    }

    public function testNoscriptMissingAndLate(): void
    {
        $missing = AuditRules::findings(['page' => self::page(self::gtm('GTM-ABC1234')), 'site_kit' => null, 'gtm4wp' => null, 'site_code' => ['GTM-ABC1234' => ['gtm']], 'consent_plugins' => []]);
        $finding = self::byId($missing, 'noscript_missing');
        $this->assertSame('set_site_code', $finding['tool']);
        $this->assertStringContainsString('ns.html?id=GTM-ABC1234', $finding['fix']);

        $cut = AuditRules::findings(['page' => self::page(self::gtm('GTM-ABC1234')), 'page_truncated' => true, 'site_kit' => null, 'gtm4wp' => null, 'site_code' => ['GTM-ABC1234' => ['gtm']], 'consent_plugins' => []]);
        $this->assertNotContains('noscript_missing', self::ids($cut), 'no claim about the part of the page that was not read');

        $head = "<!-- Google Tag Manager for WordPress by gtm4wp.com -->" . self::gtm('GTM-ABC1234') . "<!-- End Google Tag Manager for WordPress by gtm4wp.com -->";
        $late = AuditRules::findings(['page' => PageTagParser::parse('<html><head>' . $head . '</head><body><p>Text</p>' . self::noscript('GTM-ABC1234') . '</body></html>'), 'site_kit' => null, 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234']]), 'site_code' => [], 'consent_plugins' => []]);
        $finding = self::byId($late, 'noscript_not_after_body');
        $this->assertSame('info', $finding['severity']);
        $this->assertSame('set_gtm_settings', $finding['tool']);
        $this->assertStringContainsString('body_open_auto', $finding['fix']);
    }

    public function testConsentModeOffWithAConsentPlugin(): void
    {
        $ctx = ['page' => self::page(self::gtm('GTM-ABC1234'), self::noscript('GTM-ABC1234')), 'site_kit' => self::siteKit(), 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234']]), 'site_code' => [], 'consent_plugins' => ['Complianz']];
        $finding = self::byId(AuditRules::findings($ctx), 'consent_mode_off');
        $this->assertSame('warning', $finding['severity']);
        $this->assertStringContainsString('Complianz', $finding['what']);
        $this->assertStringContainsString('"consent_mode_enabled": true', $finding['fix']);
        $this->assertStringContainsString('"integrate-consent-mode": true', $finding['fix']);

        $ctx['gtm4wp']['consent_mode'] = true;
        $this->assertNotContains('consent_mode_off', self::ids(AuditRules::findings($ctx)));
        $ctx['gtm4wp']['consent_mode'] = false;
        $ctx['consent_plugins'] = [];
        $this->assertNotContains('consent_mode_off', self::ids(AuditRules::findings($ctx)), 'no consent tool, no warning');
        $ctx['consent_plugins'] = ['Complianz'];
        $ctx['page'] = self::page(self::gtm('GTM-ABC1234') . "<script>gtag('consent','default',{});</script>", self::noscript('GTM-ABC1234'));
        $this->assertNotContains('consent_mode_off', self::ids(AuditRules::findings($ctx)), 'a consent default on the page counts');
    }

    public function testLoggedInUsersTracked(): void
    {
        $page = self::page(self::gtm('GTM-ABC1234') . '<script src="https://www.googletagmanager.com/gtag/js?id=G-ABC1234567"></script><script>gtag("config","G-ABC1234567");</script>', self::noscript('GTM-ABC1234'));
        $findings = AuditRules::findings(['page' => $page, 'site_kit' => self::siteKit(['ga4_id' => 'G-ABC1234567', 'tracking_disabled' => []]), 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234'], 'excluded_roles' => []]), 'site_code' => [], 'consent_plugins' => []]);
        $this->assertSame('info', self::byId($findings, 'logged_in_tracked_site_kit')['severity']);
        $this->assertStringContainsString('gtm-no-gtm-for-logged-in', self::byId($findings, 'logged_in_tracked_gtm4wp')['fix']);
        $off = AuditRules::findings(['page' => $page, 'site_kit' => self::siteKit(['ga4_id' => 'G-ABC1234567']), 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234']]), 'site_code' => [], 'consent_plugins' => []]);
        $this->assertNotContains('logged_in_tracked_site_kit', self::ids($off));
        $this->assertNotContains('logged_in_tracked_gtm4wp', self::ids($off));
    }

    public function testMoreThanOneDataLayerName(): void
    {
        $page = self::page(self::gtm('GTM-ABC1234', 'gtmLayer') . '<script>function gtag(){dataLayer.push(arguments);}gtag("config","G-ABC1234567");</script>', self::noscript('GTM-ABC1234'));
        $finding = self::byId(AuditRules::findings(['page' => $page, 'site_kit' => null, 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234'], 'data_layer' => 'gtmLayer']), 'site_code' => [], 'consent_plugins' => []]), 'multiple_data_layers');
        $this->assertStringContainsString('gtmLayer, dataLayer', $finding['what']);
        $this->assertStringContainsString('GTM4WP is set to the name "gtmLayer"', $finding['where']);
    }

    public function testNoTagAtAll(): void
    {
        $findings = AuditRules::findings(['page' => self::page('<script>var x = 1;</script>'), 'site_kit' => null, 'gtm4wp' => null, 'site_code' => [], 'consent_plugins' => ['Cookiebot']]);
        $this->assertSame(['no_tag'], self::ids($findings));
        $this->assertSame('problem', $findings[0]['severity']);
        foreach ($findings as $finding) {
            $this->assertSame(['id', 'severity', 'what', 'where', 'fix', 'tool'], array_keys($finding));
        }
        $configured = AuditRules::findings(['page' => self::page(''), 'site_kit' => null, 'gtm4wp' => self::gtm4wp(['containers' => ['GTM-ABC1234']]), 'site_code' => [], 'consent_plugins' => []]);
        $this->assertSame('warning', self::byId($configured, 'no_tag')['severity']);
        $this->assertStringContainsString('page cache', self::byId($configured, 'no_tag')['what']);
    }

    public function testConsentPluginDetection(): void
    {
        $never = function () {
            return false;
        };
        $this->assertSame([], ConsentPlugins::detect([], $never, $never, $never));
        $this->assertSame(['Complianz', 'Cookie Notice'], ConsentPlugins::detect(['complianz-gdpr', 'cookie-notice', 'akismet'], $never, $never, $never));
        $this->assertSame(['Borlabs Cookie'], ConsentPlugins::detect([], function ($name) {
            return $name === 'BORLABS_COOKIE_VERSION';
        }, $never, $never));
        $this->assertSame(['CookieYes'], ConsentPlugins::detect([], $never, function ($name) {
            return $name === 'Cookie_Law_Info';
        }, $never));
        $this->assertSame(['complianz-gdpr', 'cookiebot'], ConsentPlugins::folders(['complianz-gdpr/complianz-gpdr.php', 'hello.php', 'cookiebot/cookiebot.php' => 1700000000]));
        $this->assertSame([], ConsentPlugins::folders(false));
    }
}
