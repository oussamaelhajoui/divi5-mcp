<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Layout\Node;
use Divi5Mcp\Seo\StructuredData;
use PHPUnit\Framework\TestCase;

final class StructuredDataTest extends TestCase
{
    private const CTX = ['page_url' => 'https://example.test/tegels/', 'page_title' => 'Tegels zetten', 'provider_id' => 'https://example.test/#localbusiness'];

    private function item(string $q, string $a): Node
    {
        return Node::block('divi/accordion-item', json_decode(json_encode(['title' => ['innerContent' => ['desktop' => ['value' => $q]]], 'content' => ['innerContent' => ['desktop' => ['value' => $a]]]])));
    }

    public function testFaqBuilder(): void
    {
        $n = StructuredData::build('faq', ['questions' => [['question' => 'Hoe lang duurt het?', 'answer' => '<p>Twee <b>dagen</b>.</p>']]], self::CTX);
        $this->assertSame('FAQPage', $n['@type']);
        $this->assertSame('https://example.test/tegels/#faq', $n['@id']);
        $this->assertSame('Question', $n['mainEntity'][0]['@type']);
        $this->assertSame('Twee dagen.', $n['mainEntity'][0]['acceptedAnswer']['text']);
        $this->assertSame([], StructuredData::problems($n));
        $this->expectException(\InvalidArgumentException::class);
        StructuredData::build('faq', ['questions' => [['question' => 'Leeg?', 'answer' => '']]], self::CTX);
    }

    public function testServiceLinksTheProvider(): void
    {
        $n = StructuredData::build('service', ['description' => 'Vloeren en wanden', 'service_type' => 'Tegelwerk', 'area_served' => ['Eindhoven', 'Veldhoven']], self::CTX);
        $this->assertSame('Tegels zetten', $n['name'], 'the page title by default');
        $this->assertSame(['@id' => 'https://example.test/#localbusiness'], $n['provider']);
        $this->assertSame(['Eindhoven', 'Veldhoven'], $n['areaServed']);
        $this->assertSame('https://example.test/tegels/', $n['url']);
        $single = StructuredData::build('service', ['area_served' => ['Eindhoven']], ['page_title' => 'X']);
        $this->assertSame('Eindhoven', $single['areaServed']);
        $this->assertArrayNotHasKey('provider', $single);
    }

    public function testHowToAndArticle(): void
    {
        $h = StructuredData::build('howto', ['name' => 'Tegels leggen', 'steps' => [['name' => 'Meten', 'text' => 'Meet de ruimte.'], 'Leg de tegels.'], 'total_time' => 'PT4H'], self::CTX);
        $this->assertSame(2, $h['step'][1]['position']);
        $this->assertSame('PT4H', $h['totalTime']);
        $a = StructuredData::build('article', ['article_type' => 'BlogPosting'], self::CTX + ['date_published' => '2026-01-01T00:00:00+00:00']);
        $this->assertSame('BlogPosting', $a['@type']);
        $this->assertSame('Tegels zetten', $a['headline']);
        $this->assertSame(['@id' => 'https://example.test/#localbusiness'], $a['publisher']);
        $this->expectException(\InvalidArgumentException::class);
        StructuredData::build('howto', ['steps' => [['text' => 'a'], ['text' => 'b']], 'total_time' => '4 uur'], self::CTX);
    }

    public function testCustomValidation(): void
    {
        $ok = StructuredData::custom('{"@context":"https://schema.org","@type":"Event","name":"Open dag"}');
        $this->assertSame('Event', $ok['@type']);
        $this->assertArrayNotHasKey('@context', $ok, 'the context is added at output');
        $graph = StructuredData::custom(['@graph' => [['@type' => 'Event', 'name' => 'A'], ['@type' => 'Offer', 'price' => '10']]]);
        $this->assertSame('Event+Offer', StructuredData::typeOf($graph));
        foreach ([
            'not json' => '{"@type":',
            'a list' => '[{"@type":"Event"}]',
            'no type' => '{"name":"x"}',
            'script breakout' => '{"@type":"Event","name":"</script><script>alert(1)</script>"}',
            'other context' => '{"@context":"https://evil.test","@type":"Event"}',
            'seo plugin type' => '{"@type":"BreadcrumbList"}',
            'graph without types' => '{"@graph":[{"name":"x"}]}',
            'too big' => json_encode(['@type' => 'Event', 'description' => str_repeat('x', 21000)]),
        ] as $label => $input) {
            try {
                StructuredData::custom($input);
                $this->fail('accepted: ' . $label);
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $label);
            }
        }
    }

    public function testEncodeCannotBreakOutOfTheScriptTag(): void
    {
        $json = StructuredData::encode(['@type' => 'Thing', 'name' => '</script><!-- x & y']);
        $this->assertStringNotContainsString('<', $json);
        $this->assertStringNotContainsString('>', $json);
        $this->assertSame('</script><!-- x & y', json_decode($json, true)['name']);
    }

    public function testFaqFromLayoutAndOnPage(): void
    {
        $roots = [Node::block('divi/section', null, [Node::block('divi/accordion', null, [$this->item('Wat kost het?', '<p>Vanaf 40 euro per m2.</p>'), $this->item('Leeg', '')]), Node::block('divi/toggle', json_decode('{"title":{"innerContent":{"desktop":{"value":"Garantie?"}}},"content":{"innerContent":{"desktop":{"value":"Vijf jaar."}}}}'))])];
        $qa = StructuredData::faqFromLayout($roots);
        $this->assertSame(['Wat kost het?', 'Garantie?'], array_column($qa, 'question'));
        $this->assertSame('Vanaf 40 euro per m2.', $qa[0]['answer']);
        $this->assertSame('0.0.0', $qa[0]['path']);
        $this->assertTrue(StructuredData::onPage('wat KOST het?', '<h2>Wat kost   het?</h2>'));
        $this->assertFalse(StructuredData::onPage('Bestaat niet', 'Andere tekst'));
    }

    public function testMergeWithGraphSkipsTypesAndLinksTheOrganization(): void
    {
        $graph = [['@type' => 'Organization', '@id' => 'https://example.test/#organization'], ['@type' => ['WebPage'], '@id' => 'x'], ['@type' => 'FAQPage']];
        $nodes = [StructuredData::build('faq', ['questions' => [['question' => 'a?', 'answer' => 'b']]], self::CTX), StructuredData::build('service', [], self::CTX)];
        $m = StructuredData::mergeWithGraph($nodes, $graph);
        $this->assertSame(['FAQPage'], $m['skipped']);
        $this->assertCount(1, $m['nodes']);
        $this->assertSame(['@id' => 'https://example.test/#organization'], $m['nodes'][0]['provider']);
    }

    public function testAudit(): void
    {
        $byId = function (array $checks) {
            return array_column($checks, 'status', 'id');
        };
        $this->assertSame(['faq_schema' => 'warn'], $byId(StructuredData::audit([], 3, 'page', false)));
        $faq = ['type' => 'faq', 'from_page' => true];
        $this->assertSame(['faq_schema' => 'pass', 'structured_data_valid' => 'pass'], $byId(StructuredData::audit([$faq], 3, 'page', false)));
        $this->assertSame('fail', $byId(StructuredData::audit([$faq], 0, 'page', false))['faq_schema'], 'FAQ schema without visible questions');
        $this->assertSame('warn', $byId(StructuredData::audit([], 0, 'service', true))['service_schema']);
        $bad = ['type' => 'service', 'node' => ['@type' => 'Service']];
        $this->assertSame('fail', $byId(StructuredData::audit([$bad], 0, 'service', true))['structured_data_valid']);
    }
    /** @return array<string, string> label => hostile text */
    private static function hostile(): array
    {
        return [
            'encoded script end' => '&lt;/script&gt;&lt;script&gt;alert(document.cookie)&lt;/script&gt;',
            'double-encoded' => 'Tegels &amp;lt;/script&amp;gt;&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;',
            'comment opener' => 'Voor <!-- en na',
            'encoded comment' => 'Voor &lt;!-- en na',
            'line separators' => "Regel een\u{2028}regel twee\u{2029}einde",
        ];
    }

    /** Encoded the way a careless SEO plugin might print it: no JSON_HEX_TAG, slashes and unicode unescaped. */
    private static function assertSafeJson(array $node, string $label): void
    {
        $json = (string) json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        self::assertStringNotContainsString('<', $json, $label);
        self::assertStringNotContainsString('>', $json, $label);
        self::assertStringNotContainsString("\u{2028}", $json, $label);
        self::assertStringNotContainsString("\u{2029}", $json, $label);
    }

    public function testTypedBuildersStripEncodedMarkup(): void
    {
        foreach (self::hostile() as $label => $text) {
            self::assertSafeJson(StructuredData::build('service', ['name' => $text, 'description' => $text, 'area_served' => [$text], 'service_type' => $text], self::CTX), 'service: ' . $label);
            self::assertSafeJson(StructuredData::build('faq', ['questions' => [['question' => $text, 'answer' => $text]]], self::CTX), 'faq: ' . $label);
            self::assertSafeJson(StructuredData::build('howto', ['name' => $text, 'steps' => [['name' => $text, 'text' => $text], $text]], self::CTX), 'howto: ' . $label);
            self::assertSafeJson(StructuredData::build('article', ['headline' => mb_substr($text, 0, 100), 'description' => $text, 'author' => $text], self::CTX), 'article: ' . $label);
            if (strpos($text, '<') !== false) {
                continue; // a literal "<" in a custom object is refused outright (testCustomValidation)
            }
            self::assertSafeJson(StructuredData::build('custom', ['custom' => ['@type' => 'Event', 'name' => $text, 'location' => ['@type' => 'Place', 'name' => $text], 'keywords' => [$text]]], self::CTX), 'custom: ' . $label);
        }
        $n = StructuredData::build('service', ['name' => '&lt;/script&gt;Tegels'], self::CTX);
        $this->assertSame('Tegels', $n['name'], 'decoded first, so the tag is stripped');
        $this->assertSame('Regel een regel twee einde', StructuredData::plain("Regel een\u{2028}regel twee\u{2029}einde"));
        $this->assertSame('Twee dagen.', StructuredData::plain('<p>Twee <b>dagen</b>.</p>'));
    }

    public function testSafeTreeCleansStoredNodes(): void
    {
        $old = ['@type' => 'Event', 'name' => '</script><script>x</script>', 'sub' => ['&lt;!--' => 'a &lt;b&gt;'], 'position' => 2];
        $safe = StructuredData::safeTree($old);
        self::assertSafeJson($safe, 'stored node');
        $this->assertSame(2, $safe['position']);
        $this->assertSame('Event', $safe['@type']);
    }

    public function testCustomOfATypedSchemaTypeIsRefused(): void
    {
        foreach (['FAQPage' => 'faq', 'Service' => 'service', 'HowTo' => 'howto', 'BlogPosting' => 'article'] as $type => $use) {
            try {
                StructuredData::custom(['@type' => $type, 'name' => 'x']);
                $this->fail('accepted custom ' . $type);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('"' . $use . '"', $e->getMessage());
            }
        }
    }
}
