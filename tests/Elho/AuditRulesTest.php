<?php
namespace Divi5Mcp\Tests\Elho;

use Divi5Mcp\Elho\AuditRules;
use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\SiteRules;
use PHPUnit\Framework\TestCase;

final class AuditRulesTest extends TestCase
{
    const YOAST = ['active' => true, 'id' => 'yoast', 'name' => 'Yoast SEO', 'uncertain' => []];

    /** A set-up with nothing to report. */
    private function ctx(array $over = []): array
    {
        return $over + [
            'site' => SiteRules::state([], 'no'),
            'provider' => ['active' => false, 'id' => null, 'name' => null, 'uncertain' => []],
            'pages' => [],
            'default_og_image_valid' => false,
            'site_code_site_wide' => 0,
            'forms' => [],
            'admin_email_valid' => true,
            'quote_hooks' => true,
            'table' => true,
            'requests' => ['total' => 0, 'older_than_a_year' => 0],
            'front_page' => null,
            'front_page_error' => null,
            'network_delete' => false,
            'version' => ['code' => '3.4.12', 'stored' => '3.4.12'],
        ];
    }

    private function page(array $state = [], array $over = []): array
    {
        return $over + ['id' => 7, 'title' => 'Diensten', 'state' => $state + PageRules::DEFAULTS, 'elho_prints' => true, 'canonical_twice' => false, 'missing_attachments' => [], 'site_code' => 0];
    }

    private function form(array $over = []): array
    {
        return $over + ['id' => 9, 'title' => 'Offerte', 'published' => true, 'path' => '0.0.0.0', 'recipient' => 'info@bedrijf.test'];
    }

    /** @return array<string, array{id: string, severity: string, what: string, fix: string, tool: string}> */
    private function byId(array $ctx): array
    {
        $out = [];
        foreach (AuditRules::findings($ctx) as $finding) {
            $out[$finding['id']] = $finding;
        }
        return $out;
    }

    public function testACleanSetUpHasNoFindings(): void
    {
        $this->assertSame([], AuditRules::findings($this->ctx()));
        $this->assertSame([], AuditRules::findings($this->ctx(['pages' => [$this->page(['meta_description' => 'x', 'design_style' => 'editorial'])]])));
        $this->assertSame(['problem' => 0, 'warning' => 0, 'info' => 0], AuditRules::counts([]));
    }

    public function testEveryFindingHasAFix(): void
    {
        $ctx = $this->ctx([
            'site' => SiteRules::state(['provider_mode' => 'always', 'canonical' => 'https://example.test/', 'robots' => 'noindex,follow', 'head_code' => '<meta name="a" content="b">', 'og_image' => 44], 'yes'),
            'provider' => self::YOAST,
            'network_delete' => true,
            'site_code_site_wide' => 1,
            'pages' => [$this->page(['seo_override' => 'always', 'head_code' => '<script></script>'], ['missing_attachments' => [5 => ['og_image']], 'site_code' => 2, 'canonical_twice' => true])],
            'forms' => [$this->form(['recipient' => '']), $this->form(['id' => 10, 'recipient' => 'nope'])],
            'quote_hooks' => false,
            'table' => false,
            'requests' => ['total' => 5, 'older_than_a_year' => 2],
            'version' => ['code' => '3.4.12', 'stored' => '3.4.11'],
        ]);
        $findings = AuditRules::findings($ctx);
        $this->assertGreaterThan(12, count($findings));
        foreach ($findings as $finding) {
            $this->assertNotSame('', $finding['what'], $finding['id']);
            $this->assertNotSame('', $finding['fix'], $finding['id']);
            $this->assertContains($finding['severity'], ['problem', 'warning', 'info'], $finding['id']);
        }
        $counts = AuditRules::counts($findings);
        $this->assertSame(count($findings), array_sum($counts));
    }

    public function testTheUninstallSwitch(): void
    {
        $found = $this->byId($this->ctx(['site' => SiteRules::state([], 'yes'), 'network_delete' => true]));
        $this->assertSame('problem', $found['uninstall_deletes_data']['severity']);
        $this->assertSame('set_elho_settings', $found['uninstall_deletes_data']['tool']);
        $this->assertSame('problem', $found['uninstall_deletes_data_network']['severity']);
    }

    public function testSeoPrintedByTwoSystems(): void
    {
        $site = $this->byId($this->ctx(['site' => SiteRules::state(['provider_mode' => 'always'], 'no'), 'provider' => self::YOAST]));
        $this->assertSame('warning', $site['seo_two_systems_site']['severity']);
        $this->assertStringContainsString('Yoast SEO', $site['seo_two_systems_site']['what']);
        // "always" without an SEO plugin is how Elho is meant to print: nothing to report.
        $this->assertSame([], AuditRules::findings($this->ctx(['site' => SiteRules::state(['provider_mode' => 'always'], 'no')])));

        $pages = $this->byId($this->ctx(['provider' => self::YOAST, 'pages' => [$this->page(['seo_override' => 'always', 'og_title' => 'x'])]]));
        $this->assertStringContainsString('1 page set to "always"', $pages['seo_two_systems_pages']['what']);
        $this->assertStringContainsString('"Diensten" (7)', $pages['seo_two_systems_pages']['what']);
        $this->assertArrayNotHasKey('seo_values_not_printed', $pages);

        $ignored = $this->byId($this->ctx(['provider' => self::YOAST, 'pages' => [$this->page(['meta_description' => 'x'], ['elho_prints' => false]), $this->page(['design_style' => 'bold'], ['id' => 8, 'elho_prints' => false])]]));
        $this->assertSame('info', $ignored['seo_values_not_printed']['severity']);
        $this->assertStringContainsString('1 page with Elho SEO values', $ignored['seo_values_not_printed']['what']);
    }

    public function testAnUncertainProvider(): void
    {
        $provider = ['active' => false, 'id' => null, 'name' => null, 'uncertain' => ['Site Kit by Google']];
        $this->assertSame('warning', $this->byId($this->ctx(['provider' => $provider]))['seo_provider_uncertain']['severity']);
        $this->assertSame([], AuditRules::findings($this->ctx(['provider' => $provider, 'site' => SiteRules::state(['provider_mode' => 'always'], 'no')])));
    }

    public function testCanonicalRobotsAndImageDefaults(): void
    {
        $found = $this->byId($this->ctx(['site' => SiteRules::state(['canonical' => 'https://example.test/', 'robots' => 'noindex,follow', 'og_image' => 4], 'no')]));
        $this->assertSame('warning', $found['default_canonical']['severity']);
        $this->assertSame('info', $found['default_robots_unused']['severity']);
        $this->assertSame('problem', $found['default_og_image_missing']['severity']);
        $this->assertArrayNotHasKey('default_og_image_missing', $this->byId($this->ctx(['site' => SiteRules::state(['og_image' => 4], 'no'), 'default_og_image_valid' => true])));
        $twice = $this->byId($this->ctx(['pages' => [$this->page(['canonical' => 'https://example.test/x/'], ['canonical_twice' => true])]]));
        $this->assertSame('warning', $twice['canonical_two_tags']['severity']);
    }

    public function testCodeFields(): void
    {
        $found = $this->byId($this->ctx(['pages' => [$this->page(['head_code' => '<meta name="a" content="b">', 'footer_code' => '<script></script>'])]]));
        $this->assertSame('info', $found['page_code']['severity']);
        $this->assertStringContainsString('"Diensten" (7) (head, footer)', $found['page_code']['what']);
        $this->assertArrayNotHasKey('page_code_two_mechanisms', $found);
        $both = $this->byId($this->ctx(['pages' => [$this->page(['body_open_code' => '<noscript></noscript>'], ['site_code' => 1])]]));
        $this->assertSame('warning', $both['page_code_two_mechanisms']['severity']);
        $this->assertSame('list_site_code', $both['page_code_two_mechanisms']['tool']);

        $site = SiteRules::state(['head_code' => '<meta name="a" content="b">'], 'no');
        $this->assertSame('info', $this->byId($this->ctx(['site' => $site]))['default_head_code']['severity']);
        $this->assertSame('warning', $this->byId($this->ctx(['site' => $site, 'site_code_site_wide' => 2]))['default_head_code']['severity']);
    }

    public function testAnImageRuleForAMissingImage(): void
    {
        $found = $this->byId($this->ctx(['pages' => [$this->page([], ['missing_attachments' => [31 => ['image_rules[0]', 'mobile_image_id']]])]]));
        $this->assertSame('problem', $found['image_missing']['severity']);
        $this->assertStringContainsString('attachment 31 in image_rules[0], mobile_image_id', $found['image_missing']['what']);
    }

    public function testQuoteFormRecipients(): void
    {
        $this->assertSame(['quote_event_unchecked'], array_keys($this->byId($this->ctx(['forms' => [$this->form()]]))));
        $empty = $this->byId($this->ctx(['forms' => [$this->form(['recipient' => ''])]]));
        $this->assertSame('warning', $empty['quote_no_recipient']['severity']);
        $this->assertStringContainsString('confirm_recipient_change', $empty['quote_no_recipient']['fix']);
        $nowhere = $this->byId($this->ctx(['forms' => [$this->form(['recipient' => ''])], 'admin_email_valid' => false]));
        $this->assertSame('problem', $nowhere['quote_no_recipient']['severity']);
        $invalid = $this->byId($this->ctx(['forms' => [$this->form(['recipient' => 'kantoor'])]]));
        $this->assertSame('problem', $invalid['quote_recipient_invalid']['severity']);
        $differ = $this->byId($this->ctx(['forms' => [$this->form(), $this->form(['id' => 11, 'recipient' => 'Sales@bedrijf.test']), $this->form(['id' => 12, 'recipient' => 'INFO@bedrijf.test'])]]));
        $this->assertStringContainsString('2 different addresses: info@bedrijf.test, sales@bedrijf.test', $differ['quote_recipients_differ']['what']);
        // A draft is not counted.
        $this->assertSame([], AuditRules::findings($this->ctx(['forms' => [$this->form(['published' => false, 'recipient' => ''])]])));
    }

    public function testAFormThatCannotSubmitOrStore(): void
    {
        $found = $this->byId($this->ctx(['forms' => [$this->form()], 'quote_hooks' => false, 'table' => false]));
        $this->assertSame('problem', $found['quote_cannot_submit']['severity']);
        $this->assertSame('problem', $found['quote_table_missing']['severity']);
        // Without a form and without the handler the missing table is not a problem yet.
        $this->assertSame([], AuditRules::findings($this->ctx(['quote_hooks' => false, 'table' => false])));
        $this->assertArrayHasKey('quote_table_missing', $this->byId($this->ctx(['table' => false])));
    }

    public function testTheDataLayerEvent(): void
    {
        $forms = [$this->form()];
        $none = $this->byId($this->ctx(['forms' => $forms, 'front_page' => ['gtm' => [], 'gtag' => []]]));
        $this->assertSame('warning', $none['quote_event_no_tag']['severity']);
        $this->assertStringContainsString('elho_quote_submit', $none['quote_event_no_tag']['what']);
        $gtag = $this->byId($this->ctx(['forms' => $forms, 'front_page' => ['gtm' => [], 'gtag' => ['G-ABC']]]));
        $this->assertSame('info', $gtag['quote_event_gtag_only']['severity']);
        $this->assertSame([], AuditRules::findings($this->ctx(['forms' => $forms, 'front_page' => ['gtm' => ['GTM-ABC'], 'gtag' => []]])));
        $unread = $this->byId($this->ctx(['forms' => $forms, 'front_page_error' => 'HTTP 500.']));
        $this->assertStringContainsString('HTTP 500.', $unread['quote_event_unchecked']['what']);
        // No published form: the event does not matter.
        $this->assertSame([], AuditRules::findings($this->ctx(['front_page' => ['gtm' => [], 'gtag' => []]])));
    }

    public function testOldRequestsAndAStaleVersion(): void
    {
        $found = $this->byId($this->ctx(['requests' => ['total' => 9, 'older_than_a_year' => 4], 'version' => ['code' => '3.4.12', 'stored' => '3.4.0']]));
        $this->assertStringContainsString('4 of 9 stored quote requests', $found['old_requests']['what']);
        $this->assertSame('', $found['old_requests']['tool']);
        $this->assertSame('info', $found['upgrade_not_run']['severity']);
        // A version that was never stored (Divi never loaded) is reported through the missing table instead.
        $this->assertArrayNotHasKey('upgrade_not_run', $this->byId($this->ctx(['version' => ['code' => '3.4.12', 'stored' => '']])));
    }

    public function testLongListsAreCut(): void
    {
        $pages = [];
        for ($i = 1; $i <= 12; $i++) {
            $pages[] = $this->page(['head_code' => '<meta name="a" content="b">'], ['id' => $i, 'title' => 'P' . $i]);
        }
        $what = $this->byId($this->ctx(['pages' => $pages]))['page_code']['what'];
        $this->assertStringContainsString('12 pages', $what);
        $this->assertStringContainsString('and 4 more', $what);
    }
}
