<?php
namespace Divi5Mcp\Tests\Offerte;

use Divi5Mcp\Offerte\AuditRules;
use Divi5Mcp\Offerte\SettingsRules;
use PHPUnit\Framework\TestCase;

final class AuditRulesTest extends TestCase
{
    const UPDATE_URL = 'https://example.org/offerte-wizard.json';

    /** A set-up with nothing to report: recipient and business name set, wizard placed, tracking off. */
    private function ctx(array $settings = [], array $over = []): array
    {
        $defaults = SettingsRules::state(SettingsRulesTest::pluginSettings());
        $state = SettingsRules::state(SettingsRulesTest::pluginSettings($settings + ['recipient' => 'info@bedrijf.test', 'brand_name' => 'Stukadoor Jansen']));
        return $over + [
            'state' => $state,
            'defaults' => $defaults,
            'default_update_url' => self::UPDATE_URL,
            'admin_email_valid' => true,
            'personal_parameters' => [],
            'placements' => ['published' => 1, 'other' => 0, 'unloaded' => [], 'ai_without_key' => []],
            'page' => null,
            'page_error' => null,
            'site_kit' => null,
            'gtm4wp' => null,
            'consent_plugins' => [],
            'cleanup_scheduled' => true,
            'requests' => ['total' => 3, 'older_than_limit' => 0],
        ];
    }

    private function ids(array $ctx): array
    {
        return array_column(AuditRules::findings($ctx), 'id');
    }

    private function page(array $over = []): array
    {
        return $over + ['gtm' => [['id' => 'GTM-ABCD123', 'source' => 'other', 'data_layer' => 'dataLayer']], 'gtag' => [], 'consent_default' => false];
    }

    public function testCleanSetUpHasNoFindings(): void
    {
        $this->assertSame([], AuditRules::findings($this->ctx()));
        $this->assertSame(['problem' => 0, 'warning' => 0, 'info' => 0], AuditRules::counts([]));
    }

    public function testEveryFindingHasAFix(): void
    {
        $findings = AuditRules::findings($this->ctx(
            ['recipient' => '', 'brand_name' => 'Jouw bedrijf', 'show_price' => 1, 'mode' => 'ai', 'ai_key' => '', 'update_url' => ''],
            ['placements' => ['published' => 0, 'other' => 2, 'unloaded' => [], 'ai_without_key' => []], 'cleanup_scheduled' => false, 'requests' => ['total' => 9, 'older_than_limit' => 4]]
        ));
        $this->assertSame(['no_recipient', 'brand_name_default', 'price_shown_with_default_prices', 'ai_mode_without_key', 'wizard_not_placed', 'cleanup_not_scheduled', 'old_requests_kept', 'updates_off'], array_column($findings, 'id'));
        foreach ($findings as $finding) {
            $this->assertSame(['id', 'severity', 'what', 'fix', 'tool'], array_keys($finding));
            $this->assertContains($finding['severity'], ['problem', 'warning', 'info']);
            $this->assertNotSame('', $finding['what']);
            $this->assertNotSame('', $finding['fix']);
        }
        $this->assertSame(['problem' => 1, 'warning' => 5, 'info' => 2], AuditRules::counts($findings));
        $this->assertStringContainsString('2 unpublished', $findings[4]['what']);
        $this->assertStringContainsString('4 request(s)', $findings[6]['what']);
    }

    public function testRecipientBrandAndPrices(): void
    {
        $noAdmin = AuditRules::findings($this->ctx(['recipient' => ''], ['admin_email_valid' => false]));
        $this->assertSame('problem', $noAdmin[0]['severity']);
        $this->assertSame('set_offerte_recipient', $noAdmin[0]['tool']);
        // The placeholder name only matters while customers get mail.
        $this->assertSame([], $this->ids($this->ctx(['brand_name' => 'Jouw bedrijf', 'customer_mail' => 'uit'])));
        $this->assertSame(['price_shown_without_prices'], $this->ids($this->ctx(['show_price' => 1, 'price_schilder_min' => 0.0])));
        $this->assertSame([], $this->ids($this->ctx(['show_price' => 1, 'price_stuc_wand_min' => 17.0])), 'one changed price: the owner set them');
        $this->assertSame(['price_shown_with_default_prices'], $this->ids($this->ctx(['mail_price' => 1])));
        $this->assertStringContainsString('in the customer mail', AuditRules::findings($this->ctx(['mail_price' => 1]))[0]['what']);
        $this->assertSame(['mail_price_without_mail'], $this->ids($this->ctx(['mail_price' => 1, 'customer_mail' => 'uit'])));
        $this->assertSame([], $this->ids($this->ctx(['mode' => 'ai'])), 'a key is stored');
        $this->assertSame([], $this->ids($this->ctx(['mode' => 'auto', 'ai_key' => ''])), 'auto falls back by itself');
    }

    public function testPlacement(): void
    {
        $everywhere = AuditRules::findings($this->ctx(['load_everywhere' => 1], ['placements' => ['published' => 0, 'other' => 0, 'unloaded' => [], 'ai_without_key' => []]]));
        $this->assertSame('info', $everywhere[0]['severity']);
        $this->assertStringContainsString('theme template', $everywhere[0]['what']);
        $ids = $this->ids($this->ctx([], ['placements' => ['published' => 2, 'other' => 0, 'unloaded' => ['Header'], 'ai_without_key' => ['Offerte']]]));
        $this->assertSame(['placement_ai_without_key', 'wizard_script_not_loaded'], $ids);
    }

    public function testContainerLoaders(): void
    {
        $siteKit = ['gtm_id' => 'GTM-ABCD123', 'gtm_snippet' => true, 'blocked_environment' => null];
        $gtm = ['containers' => ['GTM-ABCD123', 'GTM-OTHER1'], 'output' => true];
        $this->assertSame(['Site Kit by Google', 'GTM4WP'], AuditRules::containerLoaders('GTM-ABCD123', $siteKit, $gtm));
        $this->assertSame([], AuditRules::containerLoaders('GTM-ZZZZ999', $siteKit, $gtm));
        $this->assertSame([], AuditRules::containerLoaders('', $siteKit, $gtm));
        $this->assertSame([], AuditRules::containerLoaders('GTM-ABCD123', null, null));
        $this->assertSame([], AuditRules::containerLoaders('GTM-ABCD123', ['gtm_snippet' => false] + $siteKit, ['output' => false] + $gtm), 'a plugin that prints no snippet loads nothing');
        $this->assertSame([], AuditRules::containerLoaders('GTM-ABCD123', ['blocked_environment' => 'local'] + $siteKit, null));
    }

    public function testTrackingFindings(): void
    {
        $on = ['tracking' => 'datalayer', 'tracking_pii' => 0];
        // Tracking on, a container on the front page with the same data layer: fine.
        $this->assertSame([], $this->ids($this->ctx($on, ['page' => $this->page()])));
        $this->assertSame(['tracking_without_tag'], $this->ids($this->ctx($on, ['page' => $this->page(['gtm' => []])])));
        $this->assertSame(['front_page_not_checked'], $this->ids($this->ctx($on, ['page_error' => 'HTTP 503.'])));
        $this->assertSame(['data_layer_name_differs'], $this->ids($this->ctx($on + ['tracking_datalayer_name' => 'owLayer'], ['page' => $this->page()])));
        $this->assertSame(['gtag_missing'], $this->ids($this->ctx(['tracking' => 'gtag'] + $on, ['page' => $this->page()])));
        $this->assertSame(['tracking_without_tag'], $this->ids($this->ctx(['tracking' => 'gtag'] + $on, ['page' => $this->page(['gtm' => []])])));
        $this->assertSame([], $this->ids($this->ctx(['tracking' => 'gtag'] + $on, ['page' => $this->page(['gtm' => [], 'gtag' => [['id' => 'G-ABCD1234']]])])));
        $this->assertSame(['ga4_event_name'], $this->ids($this->ctx($on + ['tracking_payload' => 'ga4'], ['page' => $this->page()])));
        $this->assertSame([], $this->ids($this->ctx($on + ['tracking_payload' => 'ga4', 'tracking_event' => 'generate_lead'], ['page' => $this->page()])));

        // The wizard loads the container itself: no tag on the page is needed, but a second loader is a warning.
        $self = $on + ['tracking_container_id' => 'GTM-ABCD123', 'tracking_load_container' => 1];
        $this->assertSame([], $this->ids($this->ctx($self, ['page' => $this->page(['gtm' => []])])));
        $this->assertSame(['container_loaded_twice'], $this->ids($this->ctx($self, ['page' => $this->page(['gtm' => []]), 'gtm4wp' => ['containers' => ['GTM-ABCD123'], 'output' => true, 'consent_mode' => false]])));
        $twice = AuditRules::findings($this->ctx($self, ['page' => $this->page()]));
        $this->assertSame(['container_loaded_twice'], array_column($twice, 'id'));
        $this->assertStringContainsString('a snippet on the front page', $twice[0]['what']);
        // With tracking off nothing about tags is reported, whatever is stored.
        $this->assertSame([], $this->ids($this->ctx(['tracking' => 'uit'] + $self, ['page' => $this->page(), 'personal_parameters' => []])));
    }

    public function testPersonalData(): void
    {
        $on = ['tracking' => 'datalayer'];
        $personal = ['customer_name', 'customer_mail', 'customer_tel'];
        $noConsent = AuditRules::findings($this->ctx($on, ['page' => $this->page(), 'personal_parameters' => $personal]));
        $this->assertSame(['personal_data_without_consent'], array_column($noConsent, 'id'));
        $this->assertSame('problem', $noConsent[0]['severity']);
        $this->assertStringContainsString('customer_name, customer_mail, customer_tel', $noConsent[0]['what']);
        foreach ([['consent_plugins' => ['Complianz']], ['site_kit' => ['consent_mode' => true]], ['gtm4wp' => ['consent_mode' => true, 'containers' => [], 'output' => true]], ['page' => $this->page(['consent_default' => true])]] as $consent) {
            $this->assertSame([], $this->ids($this->ctx($on, $consent + ['page' => $this->page(), 'personal_parameters' => $personal])), json_encode(array_keys($consent)));
        }
        $google = $this->ids($this->ctx(['tracking' => 'gtag'], ['page' => $this->page(['gtag' => [['id' => 'G-ABCD1234']]]), 'personal_parameters' => $personal, 'consent_plugins' => ['Complianz']]));
        $this->assertSame(['personal_data_to_google'], $google);
    }

    public function testUpdateAddress(): void
    {
        $changed = AuditRules::findings($this->ctx(['update_url' => 'https://downloads.elsewhere.test/offerte-wizard.json?token=abc']));
        $this->assertSame(['update_url_changed'], array_column($changed, 'id'));
        $this->assertStringContainsString('downloads.elsewhere.test', $changed[0]['what']);
        $this->assertStringNotContainsString('token=abc', $changed[0]['what'], 'only the host is named');
        $this->assertSame([], $this->ids($this->ctx(['update_url' => self::UPDATE_URL])));
    }
}
