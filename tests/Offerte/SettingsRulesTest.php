<?php
namespace Divi5Mcp\Tests\Offerte;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Offerte\SettingsRules;
use Divi5Mcp\Tools\OfferteWizardTools;
use PHPUnit\Framework\TestCase;

final class SettingsRulesTest extends TestCase
{
    /** The plugin's defaults of version 1.10.1 (OfferteWizard\Settings::defaults()), with a key stored. */
    public static function pluginSettings(array $over = []): array
    {
        return $over + [
            'recipient' => '', 'brand_name' => 'Jouw bedrijf', 'show_price' => 0,
            'price_disclaimer' => 'Dit is een richtprijs.', 'shown_price_extra' => '',
            'hidden_price_title' => 'Bedankt, we nemen contact met je op', 'hidden_price_message' => 'We bekijken je aanvraag persoonlijk.',
            'customer_mail' => 'aan', 'mail_price' => 0, 'quote_intro' => 'Bedankt voor je aanvraag.',
            'owner_link_send' => 1, 'owner_link_admin' => 1,
            'price_stuc_wand_min' => 16.0, 'price_stuc_wand_max' => 22.0, 'price_stuc_plafond_min' => 14.0, 'price_stuc_plafond_max' => 20.0,
            'price_schilder_min' => 17.57, 'price_schilder_max' => 20.5, 'ceiling_height' => 2.6,
            'mode' => 'auto', 'ai_provider' => 'claude', 'ai_model' => 'claude-sonnet-5-5', 'ai_key' => 'sk-secret-value',
            'max_upload_mb' => 15, 'retention_days' => 90, 'logo_url' => '',
            'color_accent' => '#c39455', 'color_dark' => '#07172f', 'color_soft' => '#eef5fb', 'load_everywhere' => 0,
            'update_url' => 'https://example.org/offerte-wizard.json',
            'tracking' => 'uit', 'tracking_event' => 'gforms_submission', 'tracking_payload' => 'gforms',
            'tracking_mapping' => "form_name = \"Offerte aanvraag\"\nrequest_id = id", 'tracking_event_extra' => '',
            'tracking_datalayer_name' => 'dataLayer', 'tracking_pii' => 1, 'tracking_currency' => 'EUR',
            'tracking_container_id' => '', 'tracking_load_container' => 0,
        ];
    }

    private function refused(callable $call, string $needle): void
    {
        try {
            $call();
            $this->fail('expected a refusal containing: ' . $needle);
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testEverySettingOfThePluginIsCovered(): void
    {
        $settings = self::pluginSettings();
        $this->assertSame([], SettingsRules::unknownKeys($settings), 'every key of the plugin is a field, except the API key');
        $this->assertSame([], array_values(array_diff(array_keys(SettingsRules::FIELDS), array_keys($settings))), 'no field the plugin does not have');
        foreach (SettingsRules::FIELDS as $key => $def) {
            $this->assertArrayHasKey($def[0], SettingsRules::GROUPS, $key);
            $this->assertNotSame('', $def[3], $key);
        }
        $this->assertNotContains('update_url', SettingsRules::settableKeys());
        $this->assertNotContains('ai_key', SettingsRules::settableKeys());
        $this->assertCount(39, SettingsRules::settableKeys());
        $this->assertSame(['offerte' => true, 'offerte_entries' => false], OfferteWizardTools::groups());
        $this->assertSame('offerte-wizard', OfferteWizardTools::supportedPlugins()[0]['slug']);
        $this->assertSame('1.10.1', OfferteWizardTools::supportedPlugins()[0]['tested']);
    }

    public function testStateIsTypedAndNeverHoldsTheKey(): void
    {
        $state = SettingsRules::state(self::pluginSettings());
        $this->assertArrayNotHasKey('ai_key', $state);
        $this->assertTrue($state['ai_key_configured']);
        $this->assertStringNotContainsString('sk-secret-value', (string) json_encode($state));
        $this->assertFalse(SettingsRules::state(self::pluginSettings(['ai_key' => '']))['ai_key_configured']);
        $this->assertFalse($state['show_price']);
        $this->assertTrue($state['tracking_pii']);
        $this->assertSame(17.57, $state['price_schilder_min']);
        $this->assertSame(15, $state['max_upload_mb']);
        $this->assertSame('uit', $state['tracking']);
        $this->assertSame(16, strlen(SettingsRules::hash($state)));
        $this->assertNotSame(SettingsRules::hash($state), SettingsRules::hash(['tracking' => 'gtag'] + $state));
        $this->assertSame(['new_thing'], SettingsRules::unknownKeys(self::pluginSettings(['new_thing' => 1])));
        // An update address is shown without the parts that can hold an access token.
        $this->assertSame('https://example.org/offerte-wizard.json', $state['update_url']);
        $this->assertSame('https://dl.example.org:8443/x/offerte-wizard.json (query string or sign-in part not shown)', SettingsRules::publicUrl('https://user:pass@dl.example.org:8443/x/offerte-wizard.json?token=SECRET#f'));
        $this->assertSame('', SettingsRules::publicUrl(''));
        $this->assertSame('(an address that cannot be shown)', SettingsRules::publicUrl('//?token=SECRET'));
        $token = SettingsRules::state(self::pluginSettings(['update_url' => 'https://dl.example.org/u.json?token=SECRET']));
        $this->assertStringNotContainsString('SECRET', (string) json_encode($token));
        $this->assertSame('https://dl.example.org/u.json?token=SECRET', SettingsRules::form($token, self::pluginSettings(['update_url' => 'https://dl.example.org/u.json?token=SECRET']))['update_url'], 'the form posts the stored address, not the shown one');
    }

    public function testChangesAreTypedAndChecked(): void
    {
        $state = SettingsRules::state(self::pluginSettings());
        $out = SettingsRules::changes([
            'show_price' => true, 'price_stuc_wand_min' => 18, 'price_stuc_wand_max' => 24.5, 'ceiling_height' => 2.8,
            'retention_days' => 30, 'color_accent' => '#AABBCC', 'tracking' => 'datalayer', 'tracking_event' => 'generate_lead',
            'tracking_currency' => 'usd', 'tracking_container_id' => 'gtm-abcd123', 'tracking_load_container' => true,
            'brand_name' => '  Stukadoor Jansen ', 'shown_price_extra' => '', 'tracking_event_extra' => '', 'logo_url' => '/logo.svg',
        ], $state);
        $this->assertSame(18.0, $out['price_stuc_wand_min']);
        $this->assertSame('#aabbcc', $out['color_accent']);
        $this->assertSame('USD', $out['tracking_currency']);
        $this->assertSame('GTM-ABCD123', $out['tracking_container_id']);
        $this->assertSame('Stukadoor Jansen', $out['brand_name']);
        $this->assertSame('', $out['shown_price_extra']);

        $bad = [
            [['tracking_event' => 'bad name!'], 'event name'],
            [['tracking_event' => ''], 'event name'],
            [['tracking_event_extra' => 'a b'], 'event name'],
            [['tracking_container_id' => 'UA-123'], 'container ID'],
            [['tracking_container_id' => 'GTM-AB'], 'container ID'],
            [['tracking_datalayer_name' => '1layer'], 'JavaScript variable name'],
            [['tracking_currency' => 'EURO'], 'three letters'],
            [['tracking' => 'on'], 'must be one of: uit, datalayer, gtag'],
            [['tracking_payload' => 'ga3'], 'must be one of: gforms, ga4, custom'],
            [['mode' => 'manual'], 'must be one of: auto, ai, tekst, handmatig'],
            [['show_price' => 1], 'switch'],
            [['show_price' => 'true'], 'switch'],
            [['price_schilder_min' => 0], 'above 0'],
            [['price_schilder_max' => 1001], 'at most 1000'],
            [['price_schilder_max' => '20'], 'must be a number'],
            [['price_schilder_min' => 30], 'would be above'],
            [['ceiling_height' => 1.9], 'between 2 and 4'],
            [['max_upload_mb' => 26], '1 to 25'],
            [['retention_days' => 0], '1 to 365'],
            [['retention_days' => 366], '1 to 365'],
            [['retention_days' => 30.5], 'whole number'],
            [['color_dark' => 'red'], '#rrggbb'],
            [['logo_url' => 'javascript:alert(1)'], 'http(s)'],
            [['brand_name' => ''], 'cannot be empty'],
            [['brand_name' => str_repeat('a', 61)], 'at most 60'],
            [['brand_name' => '<b>Jansen</b>'], 'plain text'],
            [['hidden_price_title' => "two\nlines"], 'one line'],
            [['recipient' => 'not-an-address'], 'e-mail address'],
            [['tracking_mapping' => ''], 'cannot be empty'],
            [['tracking_load_container' => true], 'needs a container'],
            [['nonsense' => 1], 'has no setting "nonsense"'],
            [['ai_key' => 'sk-new'], 'never read or written'],
            [['ai_key_clear' => true], 'owner\'s step'],
            [['ai_key_configured' => false], 'owner enters or removes'],
            [['update_url' => 'https://evil.example/x.json'], 'cannot be changed through the MCP'],
            [[], 'at least one setting'],
            ['tracking', 'must be an object'],
        ];
        foreach ($bad as $case) {
            $this->refused(function () use ($case, $state) {
                SettingsRules::changes($case[0], $state);
            }, $case[1]);
        }
        // The installed plugin's own lists win over the lists of 1.10.1.
        $this->assertSame('server', SettingsRules::changes(['tracking' => 'server'], $state, ['tracking' => ['uit', 'server']])['tracking']);
        $this->refused(function () use ($state) {
            SettingsRules::changes(['tracking' => 'gtag'], $state, ['tracking' => ['uit', 'server']]);
        }, 'uit, server');
        // A container that is already stored makes the load switch valid on its own.
        $with = SettingsRules::state(self::pluginSettings(['tracking_container_id' => 'GTM-ABCD']));
        $this->assertTrue(SettingsRules::changes(['tracking_load_container' => true], $with)['tracking_load_container']);
        $this->refused(function () use ($with) {
            SettingsRules::changes(['tracking_container_id' => ''], ['tracking_load_container' => true] + $with);
        }, 'needs a container');
    }

    public function testFormIsWhatTheSettingsScreenPosts(): void
    {
        $settings = self::pluginSettings(['price_schilder_min' => 1.125, 'future_switch' => 1, 'future_off' => 0, 'future_list' => ['a']]);
        $state = SettingsRules::state($settings);
        $form = SettingsRules::form(['show_price' => true, 'recipient' => 'a@b.test'] + $state, $settings);
        $this->assertSame('1', $form['show_price']);
        $this->assertArrayNotHasKey('load_everywhere', $form, 'a switch that is off is not posted');
        $this->assertArrayNotHasKey('tracking_load_container', $form);
        $this->assertSame('1', $form['tracking_pii']);
        $this->assertSame('1,125', $form['price_schilder_min'], 'a decimal comma, so the plugin does not read 1.125 as 1125');
        $this->assertSame('16', $form['price_stuc_wand_min']);
        $this->assertSame('2,6', $form['ceiling_height']);
        $this->assertSame('90', $form['retention_days']);
        $this->assertSame('a@b.test', $form['recipient']);
        $this->assertSame('https://example.org/offerte-wizard.json', $form['update_url'], 'posted as stored');
        $this->assertArrayNotHasKey('ai_key', $form, 'left out = the plugin keeps the stored key');
        $this->assertArrayNotHasKey('ai_key_clear', $form);
        $this->assertArrayNotHasKey('ai_key_configured', $form);
        $this->assertStringNotContainsString('sk-secret-value', (string) json_encode($form));
        $this->assertSame('1', $form['future_switch']);
        $this->assertArrayNotHasKey('future_off', $form);
        $this->assertArrayNotHasKey('future_list', $form);
    }

    public function testDiffAndRecipientRule(): void
    {
        $state = SettingsRules::state(self::pluginSettings());
        $diff = SettingsRules::diff($state, ['show_price' => true, 'tracking' => 'uit', 'retention_days' => 30]);
        $this->assertSame(['show_price' => ['from' => false, 'to' => true], 'retention_days' => ['from' => 90, 'to' => 30]], $diff);
        $this->assertTrue(SettingsRules::recipientIsKnown('', 'old@site.test', 'admin@site.test'));
        $this->assertTrue(SettingsRules::recipientIsKnown('Admin@Site.test', 'old@site.test', 'admin@site.test'));
        $this->assertTrue(SettingsRules::recipientIsKnown('old@site.test', 'old@site.test', 'admin@site.test'));
        $this->assertFalse(SettingsRules::recipientIsKnown('new@elsewhere.test', 'old@site.test', 'admin@site.test'));
        $this->assertFalse(SettingsRules::recipientIsKnown('new@elsewhere.test', '', ''));
    }

    public function testWarningsAndConfirmations(): void
    {
        $state = SettingsRules::state(self::pluginSettings(['ai_key' => '']));
        $changes = ['tracking' => 'gtag', 'retention_days' => 30, 'mode' => 'ai', 'show_price' => true, 'mail_price' => true, 'tracking_container_id' => 'GTM-ABCD', 'tracking_load_container' => true];
        $diff = SettingsRules::diff($state, $changes);
        $after = array_merge($state, $changes);
        $ctx = ['personal_before' => [], 'personal_after' => ['customer_name', 'customer_mail'], 'loaders' => ['GTM4WP']];
        $text = implode("\n", SettingsRules::warnings($diff, $after, $ctx));
        $this->assertStringContainsString('PERSONAL DATA', $text);
        $this->assertStringContainsString('customer_name, customer_mail', $text);
        $this->assertStringContainsString('confirm_personal_data', $text);
        $this->assertStringContainsString('does not allow names', $text);
        $this->assertStringContainsString('Tracking goes on', $text);
        $this->assertStringContainsString('already loaded by GTM4WP', $text);
        $this->assertStringContainsString('Only use a container ID the owner gave you', $text);
        $this->assertStringContainsString('NO key is stored', $text);
        $this->assertStringContainsString('retention_days 90 -> 30', $text);
        $this->assertStringContainsString('show_price', $text);
        $this->assertStringContainsString('mail_price', $text);
        $this->assertSame(['confirm_personal_data', 'confirm_shorter_retention'], array_keys(SettingsRules::confirmations($diff, $ctx)));

        // Personal data that was already sent needs no new confirmation; a longer retention neither.
        $same = ['personal_before' => ['customer_name'], 'personal_after' => ['customer_name']];
        $this->assertSame([], SettingsRules::confirmations(SettingsRules::diff($state, ['retention_days' => 120]), $same));
        $this->assertSame([], SettingsRules::warnings(SettingsRules::diff($state, ['retention_days' => 120]), ['retention_days' => 120] + $state, $same));
        $more = SettingsRules::warnings([], $state, ['personal_before' => ['customer_name'], 'personal_after' => ['customer_name', 'stad']]);
        $this->assertStringContainsString('now also carries stad', $more[0]);
        $ga4 = SettingsRules::warnings(SettingsRules::diff(['tracking' => 'datalayer'] + $state, ['tracking_payload' => 'ga4']), ['tracking' => 'datalayer', 'tracking_payload' => 'ga4'] + $state, []);
        $this->assertStringContainsString('generate_lead', $ga4[0]);
    }

    public function testGroupedAnswer(): void
    {
        $settings = self::pluginSettings();
        $state = SettingsRules::state($settings);
        $defaults = SettingsRules::state($settings);
        unset($defaults['ai_key_configured']);
        $groups = SettingsRules::grouped($state, $defaults);
        $this->assertSame(['general', 'prices', 'texts', 'mails', 'appearance', 'floor_plan', 'uploads', 'tracking', 'updates'], array_keys($groups));
        $listed = [];
        foreach ($groups as $group) {
            $this->assertStringContainsString('wp-admin > Settings > Offerte Wizard', $group['where']);
            foreach ($group['settings'] as $key => $entry) {
                $listed[] = $key;
                $this->assertArrayHasKey('value', $entry, $key);
                $this->assertArrayHasKey('what', $entry, $key);
            }
        }
        $expected = array_merge(array_keys(SettingsRules::FIELDS), ['ai_key_configured']);
        sort($expected);
        sort($listed);
        $this->assertSame($expected, $listed, 'every setting is in exactly one group');
        $this->assertStringNotContainsString('sk-secret-value', (string) json_encode($groups));
        $this->assertSame(['value' => true, 'settable' => false], array_intersect_key($groups['floor_plan']['settings']['ai_key_configured'], ['value' => 1, 'settable' => 1]));
        $this->assertFalse($groups['updates']['settings']['update_url']['settable']);
        $this->assertStringContainsString('set_offerte_recipient', $groups['general']['settings']['recipient']['settable']);
        $this->assertSame(['uit', 'datalayer', 'gtag'], array_keys($groups['tracking']['settings']['tracking']['allowed']));
        $this->assertSame('1 to 365', $groups['uploads']['settings']['retention_days']['range']);
        $this->assertSame(90, $groups['uploads']['settings']['retention_days']['default']);
        $this->assertSame([true, false], $groups['tracking']['settings']['tracking_pii']['allowed']);
        $this->assertSame(500, $groups['texts']['settings']['shown_price_extra']['max_length']);
        $this->assertStringContainsString('name = source', $groups['tracking']['settings']['tracking_mapping']['allowed']);
        // A plugin version without a setting simply does not list it.
        unset($state['tracking_payload'], $state['tracking_mapping']);
        $older = SettingsRules::grouped($state, $defaults);
        $this->assertArrayNotHasKey('tracking_payload', $older['tracking']['settings']);
        $this->refused(function () use ($state) {
            SettingsRules::changes(['tracking_payload' => 'ga4'], $state);
        }, 'has no setting "tracking_payload"');
    }
}
