<?php
namespace Divi5Mcp\Tests\Forms;

use Divi5Mcp\Forms\AnalyticsRules;
use Divi5Mcp\Forms\Secrets;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class AnalyticsRulesTest extends TestCase
{
    public function testEventNames(): void
    {
        foreach (['gforms_submission', 'generate_lead', 'Contact2', str_repeat('a', 40)] as $name) {
            $this->assertNull(AnalyticsRules::eventNameError($name), $name);
        }
        $bad = [
            '' => 'non-empty',
            str_repeat('a', 41) => 'at most 40',
            '1st_form' => 'starts with a letter',
            '_form' => 'starts with a letter',
            'form-sent' => 'only letters, digits and underscores',
            'form sent' => 'only letters, digits and underscores',
            'ga_form' => 'may not start with "ga_"',
            'Google_form' => 'may not start with "google_"',
            'firebase_x' => 'may not start with "firebase_"',
            'session_start' => 'reserved GA4 event name',
            'first_visit' => 'reserved GA4 event name',
        ];
        foreach ($bad as $name => $needle) {
            $this->assertStringContainsString($needle, (string) AnalyticsRules::eventNameError((string) $name), (string) $name);
        }
        $this->assertNotNull(AnalyticsRules::eventNameError(12));
    }

    public function testParameterNames(): void
    {
        $this->assertNull(AnalyticsRules::parameterNameError('form_name'));
        $this->assertStringContainsString('end with an underscore', (string) AnalyticsRules::parameterNameError('form_'));
        $this->assertStringContainsString('at most 40', (string) AnalyticsRules::parameterNameError(str_repeat('p', 41)));
        $this->assertNull(AnalyticsRules::parameterNameError('session_start'), 'reserved event names are fine as parameter names');
    }

    public function testFeedMetaRoundTrip(): void
    {
        $meta = AnalyticsRules::feedMeta(null, [
            'name' => 'Lead',
            'parameters' => [['name' => 'form_name', 'value' => '{form_title}'], ['name' => 'topic', 'field_id' => 3]],
            'conditional_logic' => ['action' => 'show', 'match' => 'all', 'rules' => [['field_id' => 3, 'operator' => 'isnot', 'value' => '']]],
        ], [1, 2, 3]);
        $this->assertSame('Lead', $meta['feedName']);
        $this->assertSame([
            ['key' => 'gf_custom', 'custom_key' => 'form_name', 'value' => 'gf_custom', 'custom_value' => '{form_title}'],
            ['key' => 'gf_custom', 'custom_key' => 'topic', 'value' => '3', 'custom_value' => ''],
        ], $meta['submission_parameters']);
        $this->assertSame('1', $meta['feed_condition_conditional_logic']);
        $this->assertSame('isnot', $meta['feed_condition_conditional_logic_object']['conditionalLogic']['rules'][0]['operator']);

        $feed = AnalyticsRules::describeFeed(['id' => '4', 'is_active' => '1', 'meta' => $meta], [3 => 'Topic']);
        $this->assertSame(4, $feed['feed_id']);
        $this->assertTrue($feed['active']);
        $this->assertSame('gforms_submission', $feed['event_name']);
        $this->assertSame([['name' => 'form_name', 'value' => '{form_title}'], ['name' => 'topic', 'field_id' => 3, 'field_label' => 'Topic']], $feed['parameters']);
        $this->assertSame(3, $feed['conditional_logic']['rules'][0]['field_id']);

        // The example of the feed meta documentation: the logic object without the conditionalLogic wrapper.
        $documented = ['feedName' => 'Google Analytics Feed 3', 'submission_parameters' => [['key' => 'gf_custom', 'custom_key' => 'parameter_name', 'value' => '1', 'custom_value' => '']], 'feed_condition_conditional_logic_object' => ['actionType' => 'show', 'logicType' => 'all', 'rules' => [['fieldId' => '1', 'operator' => 'isnot', 'value' => '']]], 'feed_condition_conditional_logic' => '1', 'conditionalLogic' => ''];
        $read = AnalyticsRules::describeFeed(['id' => 3, 'is_active' => '0', 'meta' => $documented]);
        $this->assertFalse($read['active']);
        $this->assertSame([['name' => 'parameter_name', 'field_id' => 1]], $read['parameters']);
        $this->assertSame('isnot', $read['conditional_logic']['rules'][0]['operator']);

        // Changing only the name keeps the rest; clearing the logic switches it off.
        $renamed = AnalyticsRules::feedMeta($meta, ['name' => 'Lead 2'], [1, 2, 3]);
        $this->assertSame($meta['submission_parameters'], $renamed['submission_parameters']);
        $cleared = AnalyticsRules::feedMeta($meta, ['conditional_logic' => null], [1, 2, 3]);
        $this->assertSame('0', $cleared['feed_condition_conditional_logic']);
        $this->assertSame([], $cleared['feed_condition_conditional_logic_object']);
        $this->assertNotSame(AnalyticsRules::feedsHash([['id' => 1, 'is_active' => '1', 'meta' => $meta]]), AnalyticsRules::feedsHash([['id' => 1, 'is_active' => '0', 'meta' => $meta]]));
    }

    /** @dataProvider badFeeds */
    public function testFeedRefused($input, string $needle): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($needle);
        AnalyticsRules::feedMeta(null, $input, [1, 2]);
    }

    public function badFeeds(): array
    {
        $many = [];
        for ($i = 0; $i < 26; $i++) {
            $many[] = ['name' => 'p' . $i, 'value' => 'x'];
        }
        return [
            'no name' => [['parameters' => []], 'feed.name is required'],
            'another event name' => [['name' => 'A', 'event_name' => 'generate_lead'], 'no event name per feed'],
            'invalid event name' => [['name' => 'A', 'event_name' => 'ga_lead'], 'may not start with "ga_"'],
            'parameter name' => [['name' => 'A', 'parameters' => [['name' => 'form-name', 'value' => 'x']]], 'only letters, digits and underscores'],
            'parameter twice' => [['name' => 'A', 'parameters' => [['name' => 'a', 'value' => 'x'], ['name' => 'A', 'value' => 'y']]], 'listed twice'],
            'unknown field' => [['name' => 'A', 'parameters' => [['name' => 'a', 'field_id' => 9]]], 'must be a field of this form'],
            'value and field' => [['name' => 'A', 'parameters' => [['name' => 'a', 'field_id' => 1, 'value' => 'x']]], 'either field_id or value'],
            'no value' => [['name' => 'A', 'parameters' => [['name' => 'a']]], 'must be text'],
            'long value' => [['name' => 'A', 'parameters' => [['name' => 'a', 'value' => str_repeat('x', 101)]]], 'at most 100 characters'],
            'too many' => [['name' => 'A', 'parameters' => $many], 'at most 25 parameters'],
            'unknown key' => [['name' => 'A', 'trigger' => 'x'], 'unknown key "trigger"'],
        ];
    }

    public function testDefaultEventNameIsAccepted(): void
    {
        $this->assertSame('A', AnalyticsRules::feedMeta(null, ['name' => 'A', 'event_name' => 'gforms_submission'], [1])['feedName']);
    }

    public function testConnectionNeverGivesSecrets(): void
    {
        $settings = ['mode' => 'gmp', 'ga4_account' => 'G-ABC123DEF4', 'gmp_api_secret' => 'sEcReT-value-1', 'auth_token' => ['token' => 'ya29.TOKEN', 'refresh' => 'REFRESH']];
        $c = AnalyticsRules::connection($settings);
        $this->assertSame('gmp', $c['mode']);
        $this->assertTrue($c['connected']);
        $this->assertSame('G-ABC123DEF4', $c['measurement_id']);
        $this->assertNull($c['container_id']);
        $this->assertSame(['mode', 'ga4_account', 'gmp_api_secret', 'auth_token'], $c['settings_keys']);
        $json = json_encode($c);
        foreach (['sEcReT', 'ya29', 'REFRESH'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame('GTM-ABCD12', AnalyticsRules::connection(['mode' => 'gtm', 'gtm_container' => 'GTM-ABCD12'])['container_id']);
        $empty = AnalyticsRules::connection([]);
        $this->assertFalse($empty['connected']);
        $this->assertNull($empty['mode']);
        $this->assertFalse(AnalyticsRules::connection(['mode' => 'ga'])['connected'], 'a mode without an ID or credential is not connected');
        $this->assertFalse(AnalyticsRules::connection('broken')['connected']);
    }

    public function testSecretRedaction(): void
    {
        foreach (['rg_gforms_key', 'license_key', 'licence', 'api_key', 'apiKey', 'secret_key_v3', 'gmp_api_secret', 'auth_token', 'refresh_token', 'webhook_secret', 'password', 'rg_gforms_captcha_private_key', 'oauth_credentials', 'signature'] as $key) {
            $this->assertTrue(Secrets::isSecretKey($key), $key);
        }
        foreach (['mode', 'currency', 'measurement_id', 'feedName', 'monkey', 'keyboard'] as $key) {
            $this->assertFalse(Secrets::isSecretKey($key), $key);
        }
        $redacted = Secrets::redact(['mode' => 'ga', 'api_key' => 'abc', 'nested' => ['token' => '', 'name' => 'x'], 'list' => [['secret' => 's']]]);
        $this->assertSame(['mode' => 'ga', 'api_key' => ['configured' => true], 'nested' => ['token' => ['configured' => false], 'name' => 'x'], 'list' => [['secret' => ['configured' => true]]]], $redacted);
        $this->assertTrue(Secrets::configured(' x '));
        $this->assertFalse(Secrets::configured('  '));
    }
}
