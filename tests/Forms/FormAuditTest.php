<?php
namespace Divi5Mcp\Tests\Forms;

use Divi5Mcp\Forms\FormAudit;
use Divi5Mcp\Forms\PluginSettingsRules;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Tools\GravityFormsTools;
use PHPUnit\Framework\TestCase;

final class FormAuditTest extends TestCase
{
    const FACTS = ['embedded' => [['post_id' => 5]], 'akismet' => false, 'captcha_configured' => false, 'ga_active' => false, 'ga_feeds' => 0, 'site_host' => 'www.site.test'];

    private function form(array $over = []): array
    {
        return $over + [
            'id' => 1, 'title' => 'Contact', 'is_active' => '1', 'enableHoneypot' => true,
            'fields' => [['id' => 1, 'type' => 'email', 'label' => 'E-mail'], ['id' => 2, 'type' => 'consent', 'label' => 'Privacy', 'isRequired' => true]],
            'notifications' => ['a' => ['id' => 'a', 'name' => 'Admin', 'isActive' => true, 'toType' => 'email', 'to' => '{admin_email}']],
        ];
    }

    private static function codes(array $findings): array
    {
        return array_column($findings, 'code');
    }

    public function testAHealthyFormHasNoFindings(): void
    {
        $this->assertSame([], FormAudit::findings($this->form(), self::FACTS));
    }

    public function testFindings(): void
    {
        $this->assertSame(['no_notification'], self::codes(FormAudit::findings($this->form(['notifications' => []]), self::FACTS)));
        $this->assertSame(['no_notification'], self::codes(FormAudit::findings($this->form(['notifications' => ['a' => ['isActive' => false, 'to' => '{admin_email}']]]), self::FACTS)), 'an inactive notification does not count');
        $external = FormAudit::findings($this->form(['notifications' => ['a' => ['name' => 'Owner', 'toType' => 'email', 'to' => 'owner@gmail.com, info@site.test']]]), self::FACTS);
        $this->assertSame(['external_recipient'], self::codes($external));
        $this->assertStringContainsString('gmail.com', $external[0]['message']);
        $this->assertStringNotContainsString('owner@', $external[0]['message'], 'the finding names the domain, not the address');

        $this->assertSame(['no_antispam'], self::codes(FormAudit::findings($this->form(['enableHoneypot' => false]), self::FACTS)));
        $this->assertSame([], FormAudit::findings($this->form(['enableHoneypot' => false]), ['akismet' => true] + self::FACTS));
        $this->assertSame([], FormAudit::findings($this->form(['enableHoneypot' => false, 'requireLogin' => true]), self::FACTS), 'a form behind a login is not public');
        $withCaptcha = $this->form(['enableHoneypot' => false]);
        $withCaptcha['fields'][] = ['id' => 3, 'type' => 'captcha'];
        $this->assertSame(['no_antispam'], self::codes(FormAudit::findings($withCaptcha, self::FACTS)), 'a captcha field without keys does not protect');
        $this->assertSame([], FormAudit::findings($withCaptcha, ['captcha_configured' => true] + self::FACTS));

        $this->assertSame(['not_embedded'], self::codes(FormAudit::findings($this->form(), ['embedded' => []] + self::FACTS)));
        $this->assertSame([], FormAudit::findings($this->form(), ['embedded' => null] + self::FACTS), 'unknown is not reported as embedded nowhere');

        $noConsent = $this->form();
        $noConsent['fields'][1]['isRequired'] = false;
        $this->assertSame(['no_required_consent'], self::codes(FormAudit::findings($noConsent, self::FACTS)));
        $this->assertSame([], FormAudit::findings($this->form(['fields' => [['id' => 1, 'type' => 'text', 'label' => 'Question']]]), self::FACTS), 'no personal fields: no consent needed');

        $this->assertSame(['no_analytics_feed'], self::codes(FormAudit::findings($this->form(), ['ga_active' => true] + self::FACTS)));
        $this->assertSame([], FormAudit::findings($this->form(), ['ga_active' => true, 'ga_feeds' => 1] + self::FACTS));

        $this->assertSame([], FormAudit::findings($this->form(['is_active' => '0', 'notifications' => [], 'enableHoneypot' => false]), ['embedded' => [], 'ga_active' => true] + self::FACTS), 'an inactive form is not nagged about');
        foreach (FormAudit::findings($this->form(['notifications' => [], 'enableHoneypot' => false]), ['embedded' => [], 'ga_active' => true] + self::FACTS) as $finding) {
            $this->assertNotSame('', $finding['fix']);
            $this->assertNotSame('', $finding['tool']);
        }
    }

    public function testEmbeddedFormIds(): void
    {
        $this->assertSame([3], FormAudit::embeddedFormIds('<p>[gravityform id="3" title="false"]</p>'));
        $this->assertSame([2, 12], FormAudit::embeddedFormIds("[gravityforms id=12 ajax=true] and [gravityform title='false' id='2']"));
        $this->assertSame([7], FormAudit::embeddedFormIds('<!-- wp:gravityforms/form {"formId":"7","title":false} /-->'));
        $this->assertSame([4], FormAudit::embeddedFormIds('<!-- wp:divi/code {"content":{"innerContent":{"desktop":{"value":"[gravityform id=\"4\" title=\"false\"]"}}}} /-->'), 'a shortcode inside Divi 5 block JSON');
        $this->assertSame([5], FormAudit::embeddedFormIds('{"value":"[gravityform id="5"]"}'));
        $this->assertSame([], FormAudit::embeddedFormIds('About gravityforms in general, [gallery id="3"]'));
        $this->assertSame([], FormAudit::embeddedFormIds('[gravityformsx id="3"]'));
    }

    public function testPluginSettingsRules(): void
    {
        $this->assertSame(['currency', 'output_css', 'default_theme', 'html5', 'no_conflict_mode', 'toolbar_menu', 'logging', 'background_updates', 'data_collection', 'akismet'], PluginSettingsRules::keys());
        $this->assertSame(['currency' => 'EUR', 'output_css' => false, 'html5' => true, 'default_theme' => 'orbital'], PluginSettingsRules::validate(['currency' => ' eur ', 'output_css' => false, 'html5' => true, 'default_theme' => 'orbital'], ['EUR', 'USD']));
        $this->assertNull(PluginSettingsRules::read('html5', null), 'never saved');
        $this->assertTrue(PluginSettingsRules::read('html5', '1'));
        $this->assertFalse(PluginSettingsRules::read('html5', ''));
        $this->assertFalse(PluginSettingsRules::read('output_css', '1'), 'the option is "disable CSS"');
        $this->assertTrue(PluginSettingsRules::read('output_css', '0'));
        $this->assertSame('1', PluginSettingsRules::store('output_css', false));
        $this->assertSame('0', PluginSettingsRules::store('logging', false));
        $this->assertSame('EUR', PluginSettingsRules::store('currency', 'EUR'));
        foreach (PluginSettingsRules::SETTINGS as $spec) {
            $this->assertStringNotContainsString('captcha', $spec[0]);
            $this->assertNotSame('rg_gforms_key', $spec[0], 'the licence key is not a setting');
        }
        $this->assertNotSame(PluginSettingsRules::hash(['a' => true]), PluginSettingsRules::hash(['a' => false]));
    }

    /** @dataProvider badSettings */
    public function testPluginSettingsRefused($changes, string $needle): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($needle);
        PluginSettingsRules::validate($changes, ['EUR', 'USD']);
    }

    public function badSettings(): array
    {
        return [
            'empty' => [[], 'must be an object'],
            'licence key' => [['license_key' => 'abc'], 'cannot be set through the MCP'],
            'licence option' => [['rg_gforms_key' => 'abc'], 'cannot be set through the MCP'],
            'recaptcha' => [['recaptcha_site_key' => 'abc'], 'cannot be set through the MCP'],
            'turnstile' => [['turnstile' => true], 'cannot be set through the MCP'],
            'unknown' => [['colour' => 'red'], 'Unknown setting'],
            'switch as text' => [['html5' => 'on'], 'must be true or false'],
            'theme' => [['default_theme' => 'dark'], 'must be one of'],
            'unknown currency' => [['currency' => 'XXX'], 'three-letter currency code'],
            'currency format' => [['currency' => 'euro'], 'three-letter currency code'],
        ];
    }

    public function testSupportedPluginsAndGroups(): void
    {
        $plugins = GravityFormsTools::supportedPlugins();
        $this->assertSame(['gravityforms', 'gravityformsgoogleanalytics'], array_column($plugins, 'slug'));
        $this->assertSame(['3.2.3.1', '2.4.1'], array_column($plugins, 'tested'));
        foreach ($plugins as $plugin) {
            $this->assertSame(['name', 'slug', 'tested', 'verified', 'summary'], array_keys($plugin));
            $this->assertFalse($plugin['verified']);
        }
        $this->assertSame(['forms' => true, 'form_entries' => false], GravityFormsTools::groups());
        $sections = GravityFormsTools::guideSections();
        $this->assertSame('forms', $sections[0]['id']);
        $this->assertStringContainsString('Divi contact form module', $sections[0]['text']);
    }
}
