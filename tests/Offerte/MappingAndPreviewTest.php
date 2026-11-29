<?php
namespace Divi5Mcp\Tests\Offerte;

use Divi5Mcp\Offerte\MappingRules;
use Divi5Mcp\Offerte\PreviewRules;
use PHPUnit\Framework\TestCase;

final class MappingAndPreviewTest extends TestCase
{
    const SOURCES = ['name', 'email', 'id', 'value', 'currency', 'city'];

    /** Stands in for the plugin's own parser (TrackingPayload::parseMapping on one line). */
    private function parser(): callable
    {
        return function (string $line): bool {
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]{0,39})\s*=\s*(.+)$/', $line, $m)) {
                return false;
            }
            $rhs = trim($m[2]);
            return preg_match('/^"([^"<>\\\\]{1,80})"$/', $rhs) === 1 || in_array($rhs, self::SOURCES, true);
        };
    }

    public function testLines(): void
    {
        $this->assertSame(['a = id', 'b = "x"'], MappingRules::lines("  a = id \r\n\r\n\tb = \"x\"\n"));
        $this->assertSame([], MappingRules::lines(" \n \n"));
    }

    public function testValidMapping(): void
    {
        $check = MappingRules::check("form_name = \"Offerte aanvraag\"\nrequest_id = id\nbedrag=value\nstad = city", $this->parser(), self::SOURCES);
        $this->assertSame(['lines' => 4, 'errors' => [], 'duplicates' => []], $check);
    }

    public function testRefusedLinesSayWhy(): void
    {
        $text = "request_id = id\nno equals sign\n9lives = id\nstad = town\nlabel = \"with <b>\"\nempty =\nrequest_id = value";
        $check = MappingRules::check($text, $this->parser(), self::SOURCES);
        $this->assertSame(7, $check['lines']);
        $this->assertSame([2, 3, 4, 5, 6], array_column($check['errors'], 'line'));
        $problems = array_column($check['errors'], 'problem');
        $this->assertStringContainsString('no "="', $problems[0]);
        $this->assertStringContainsString('parameter name "9lives" is not valid', $problems[1]);
        $this->assertStringContainsString('"town" is not a source', $problems[2]);
        $this->assertStringContainsString('name, email, id, value, currency, city', $problems[2]);
        $this->assertStringContainsString('fixed text is not valid', $problems[3]);
        $this->assertStringContainsString('nothing after "="', $problems[4]);
        $this->assertSame(['request_id'], $check['duplicates']);
        $this->assertSame('stad = town', $check['errors'][2]['text']);
    }

    public function testTooManyLinesAndUnexplainedRefusal(): void
    {
        $lines = [];
        for ($i = 1; $i <= 21; $i++) {
            $lines[] = 'p' . $i . ' = id';
        }
        $check = MappingRules::check(implode("\n", $lines), $this->parser(), self::SOURCES, 20);
        $this->assertCount(1, $check['errors']);
        $this->assertSame(21, $check['errors'][0]['line']);
        $this->assertStringContainsString('at most 20', $check['errors'][0]['problem']);
        // The plugin decides: a line this class finds nothing wrong with is still refused when the plugin refuses it.
        $strict = MappingRules::check('a = id', function (): bool {
            return false;
        }, self::SOURCES);
        $this->assertSame('the plugin does not accept this line.', $strict['errors'][0]['problem']);
        $long = MappingRules::check(str_repeat('x', 200), $this->parser(), self::SOURCES);
        $this->assertSame(83, strlen($long['errors'][0]['text']), 'a long line is clipped in the answer');
    }

    public function testSources(): void
    {
        $this->assertSame(
            ['email' => ['description' => 'E-mailadres', 'personal_data' => true], 'id' => ['description' => 'Aanvraagnummer', 'personal_data' => false]],
            MappingRules::sources(['email' => ['E-mailadres', true], 'id' => ['Aanvraagnummer', false]])
        );
    }

    public function testSampleLooksLikeAStoredRequest(): void
    {
        $sample = PreviewRules::sample();
        foreach (['type_woning', 'onderdelen', 'm2_keuze', 'wand', 'plafond', 'daktype', 'schilderen', 'periode_keuze', 'first_name', 'last_name', 'email', 'phone_number', 'locality', 'post_code', 'pricing'] as $key) {
            $this->assertArrayHasKey($key, $sample);
        }
        $this->assertSame('example.com', substr($sample['email'], -11), 'a reserved example domain');
        $this->assertNull($sample['pricing']);
        $without = PreviewRules::sample(false);
        $this->assertSame('nee', $without['m2_keuze']);
        $this->assertNull($without['wand']);
        $this->assertNull($without['plafond']);
    }

    public function testCalls(): void
    {
        $parameters = ['customer_id' => '123', 'customer_value' => 2580.0];
        $settings = ['tracking' => 'datalayer', 'tracking_event' => 'gforms_submission', 'tracking_event_extra' => '', 'tracking_datalayer_name' => 'dataLayer'];
        $this->assertSame([], PreviewRules::calls(['tracking' => 'uit'] + $settings, $parameters));
        $this->assertSame(
            [['call' => 'window.dataLayer.push', 'arguments' => ['customer_id' => '123', 'customer_value' => 2580.0, 'event' => 'gforms_submission']]],
            PreviewRules::calls($settings, $parameters)
        );
        $gtag = PreviewRules::calls(['tracking' => 'gtag', 'tracking_event_extra' => 'generate_lead', 'tracking_datalayer_name' => 'owLayer'] + $settings, $parameters);
        $this->assertCount(4, $gtag);
        $this->assertSame('window.owLayer.push', $gtag[0]['call']);
        $this->assertSame(['event', 'gforms_submission', $parameters], $gtag[1]['arguments']);
        $this->assertSame('generate_lead', $gtag[2]['arguments']['event']);
        $this->assertSame(['event', 'generate_lead', $parameters], $gtag[3]['arguments']);
        // The extra event is not repeated when it has the same name.
        $this->assertCount(1, PreviewRules::calls(['tracking_event_extra' => 'gforms_submission'] + $settings, $parameters));
    }

    public function testPersonalParametersAndNotes(): void
    {
        $this->assertSame(['customer_name', 'customer_mail'], PreviewRules::personal(['customer_name' => 'Jan', 'customer_mail' => 'j@e.test', 'customer_id' => '1'], ['customer_id' => '1']));
        $this->assertSame([], PreviewRules::personal(['request_id' => '1'], ['request_id' => '1']));
        $this->assertStringContainsString('Tracking is OFF', PreviewRules::notes(['tracking' => 'uit'])[0]);
        $this->assertStringContainsString('exactly once', PreviewRules::notes(['tracking' => 'datalayer'])[0]);
        $this->assertStringContainsString('gtag("event"', implode(' ', PreviewRules::notes(['tracking' => 'gtag'])));
    }
}
