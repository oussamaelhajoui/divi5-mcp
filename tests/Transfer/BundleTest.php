<?php
namespace Divi5Mcp\Tests\Transfer;

use Divi5Mcp\Transfer\Bundle;
use PHPUnit\Framework\TestCase;

final class BundleTest extends TestCase
{
    private function payload(?array $parts = null): array
    {
        return [
            'created' => '2026-11-28T10:00:00Z',
            'source' => ['plugin_version' => '0.14.0', 'divi_version' => '5.18.2', 'wordpress_version' => '6.8'],
            'parts' => $parts ?? [
                'variables' => ['version' => 1, 'data' => [
                    'colors' => [['id' => 'gcid-brand', 'label' => 'Brand / Primary', 'color' => '#ff0000']],
                    'variables' => ['numbers' => [['id' => 'gvid-space', 'label' => 'Space / Section', 'value' => '4rem']]],
                ]],
                'presets' => ['version' => 1, 'data' => [
                    ['kind' => 'element', 'module_or_group' => 'divi/button', 'id' => '11111111-2222-4333-8444-555555555555', 'name' => 'Button / Primary', 'attrs' => ['button' => ['x' => 'y']], 'default' => true],
                ]],
                'library' => ['version' => 1, 'data' => [
                    ['ref' => 12, 'title' => 'Hero', 'type' => 'section', 'scope' => 'global', 'layout' => [['module' => 'divi/section', 'attrs' => ['empty_list' => [], 'empty_object' => new \stdClass(), 'text' => "Caf\u{e9}"]]]],
                ]],
            ],
            'media' => [],
            'notes' => ['a note'],
        ];
    }

    private function refusedText(string $text, string $needle): void
    {
        try {
            Bundle::unpack($text);
            $this->fail('expected a refusal: ' . $needle);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    private function refusedPayload(array $parts, string $needle, array $more = []): void
    {
        $payload = json_decode((string) json_encode($more + $this->payload($parts)));
        try {
            Bundle::inspect($payload);
            $this->fail('expected a refusal: ' . $needle);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testPackAndUnpackKeepEverythingAndCheckTheHash(): void
    {
        $text = Bundle::pack($this->payload());

        $this->assertSame(1, preg_match('/^\{"format":"divi5-mcp-bundle","format_version":1,"sha256":"([0-9a-f]{64})","payload":\{/', $text, $m));
        $this->assertSame(0, preg_match('/[^\x20-\x7E]/', $text), 'the text form is plain ASCII');
        $payloadJson = substr($text, strpos($text, '"payload":') + 10, -1);
        $this->assertSame($m[1], hash('sha256', $payloadJson));

        $bundle = Bundle::unpack($text);
        $this->assertSame($m[1], $bundle['sha256']);
        $this->assertSame(strlen($text), $bundle['bytes']);
        $attrs = $bundle['payload']->parts->library->data[0]->layout[0]->attrs;
        $this->assertSame([], $attrs->empty_list, 'an empty list stays a list');
        $this->assertInstanceOf(\stdClass::class, $attrs->empty_object, 'an empty object stays an object');
        $this->assertSame("Caf\u{e9}", $attrs->text);

        $info = Bundle::inspect($bundle['payload']);
        $this->assertSame(['variables' => 2, 'presets' => 1, 'library' => 1], $info['parts']);
        $this->assertSame('5.18.2', $info['source']['divi_version']);
        $this->assertSame(['a note'], $info['notes']);
    }

    public function testAChangedOrIncompleteBundleIsRefused(): void
    {
        $text = Bundle::pack($this->payload());

        $this->refusedText(str_replace('Brand / Primary', 'Brand / Primaru', $text), 'does not match its SHA-256');
        $this->refusedText(substr($text, 0, -40) . '}', 'does not match its SHA-256');
        $this->refusedText(substr($text, 0, -41) . '"', 'not a design bundle');
        $this->refusedText(substr($text, 40), 'not a design bundle');
        $this->refusedText(str_replace('"format_version":1', '"format_version":2', $text), 'format version 2');
        $this->refusedText(str_replace('divi5-mcp-bundle', 'other-bundle', $text), 'Unknown bundle format');
        $this->refusedText(str_replace('4rem', "4r\u{e9}m", $text), 'outside plain ASCII');
        $this->refusedText($text . str_repeat(' ', Bundle::MAX_BYTES), 'at most ' . Bundle::MAX_BYTES);

        $deep = 'x';
        for ($i = 0; $i < Bundle::MAX_DEPTH + 5; $i++) {
            $deep = [$deep];
        }
        $this->refusedText(Bundle::pack(['parts' => ['library' => $deep]]), 'nested deeper');
    }

    public function testChunksJoinBackToTheText(): void
    {
        $text = Bundle::pack($this->payload());
        $size = Bundle::chunkSize(10);
        $this->assertSame(Bundle::CHUNK_MIN, $size);
        $this->assertSame(Bundle::CHUNK_MAX, Bundle::chunkSize(10000000));
        $this->assertSame(Bundle::CHUNK_DEFAULT, Bundle::chunkSize(null));

        $long = str_repeat($text, 5);
        $count = Bundle::chunkCount($long, $size);
        $this->assertSame((int) ceil(strlen($long) / $size), $count);
        $joined = '';
        for ($i = 0; $i < $count; $i++) {
            $chunk = Bundle::chunk($long, $size, $i);
            $this->assertSame(16, strlen(Bundle::chunkHash((string) $chunk)));
            $joined .= $chunk;
        }
        $this->assertSame($long, $joined);
        $this->assertNull(Bundle::chunk($long, $size, $count));
        $this->assertNull(Bundle::chunk($long, $size, -1));
    }

    public function testExportNeutralisesAddressesEmailsAndCredentials(): void
    {
        $report = ['emails' => 0, 'secrets' => 0];
        $value = [
            'src' => 'https://shop.example/wp-content/uploads/2026/01/hero.webp',
            'srcset' => 'http://shop.example/wp-content/uploads/2026/01/hero-300x200.webp 300w, https://shop.example/wp-content/uploads/2026/01/hero@2x.webp 2x',
            'escaped' => 'url(https:\/\/shop.example\/wp-content\/uploads\/a.png)',
            'link' => 'https://shop.example/contact/',
            'elsewhere' => 'https://other.example/x.png',
            'text' => 'Mail owner@shop.example or call us',
            'api_key' => 'sk-live-123',
            'nested' => (object) ['accessToken' => ['abc'], 'label' => 'Token colour'],
        ];
        $neutral = Bundle::neutral($value, ['https://shop.example', 'http://shop.example'], $report);

        $this->assertSame('{{site_url}}/wp-content/uploads/2026/01/hero.webp', $neutral['src']);
        $this->assertStringNotContainsString('shop.example', (string) json_encode($neutral));
        $this->assertSame('https://other.example/x.png', $neutral['elsewhere']);
        $this->assertSame('Mail {{email}} or call us', $neutral['text']);
        $this->assertSame('', $neutral['api_key']);
        $this->assertSame([''], $neutral['nested']->accessToken);
        $this->assertSame('Token colour', $neutral['nested']->label);
        $this->assertSame(['emails' => 1, 'secrets' => 2], $report);
        $this->assertStringContainsString('hero@2x.webp', $neutral['srcset'], 'a file name with @ is not an e-mail address');

        $this->assertSame([
            '{{site_url}}/wp-content/uploads/2026/01/hero-300x200.webp',
            '{{site_url}}/wp-content/uploads/2026/01/hero.webp',
            '{{site_url}}/wp-content/uploads/2026/01/hero@2x.webp',
        ], Bundle::mediaRefs($neutral));
    }

    public function testImportResolvesPlaceholdersAndMapsMediaAndIds(): void
    {
        $value = (object) [
            'src' => '{{site_url}}/wp-content/uploads/2026/01/hero.webp',
            'other' => '{{site_url}}/wp-content/uploads/2026/01/logo.svg',
            'link' => '{{site_url}}/contact/',
            'color' => '$variable({"type":"color","value":{"name":"gcid-brand","settings":{}}})$',
            'css' => 'color: var(--gcid-brand); gap: var(--gvid-space-large); margin: var(--gvid-space)',
            'modulePreset' => ['11111111-2222-4333-8444-555555555555'],
            'globalModule' => '12',
            'count' => '12',
        ];
        $resolved = Bundle::resolve($value, 'https://new.example/', ['{{site_url}}/wp-content/uploads/2026/01/hero.webp' => 'https://new.example/wp-content/uploads/2026/11/hero-1.webp']);
        $this->assertSame('https://new.example/wp-content/uploads/2026/11/hero-1.webp', $resolved->src);
        $this->assertSame('https://new.example/wp-content/uploads/2026/01/logo.svg', $resolved->other);
        $this->assertSame('https://new.example/contact/', $resolved->link);

        $mapped = Bundle::rewriteIds($resolved, ['gcid-brand' => 'gcid-new1', 'gvid-space' => 'gvid-new2'], ['11111111-2222-4333-8444-555555555555' => 'preset-here'], ['12' => '345']);
        $this->assertStringContainsString('"name":"gcid-new1"', $mapped->color);
        $this->assertSame('color: var(--gcid-new1); gap: var(--gvid-space-large); margin: var(--gvid-new2)', $mapped->css, 'only whole ids are replaced');
        $this->assertSame(['preset-here'], $mapped->modulePreset);
        $this->assertSame('345', $mapped->globalModule);
        $this->assertSame('12', $mapped->count, 'a number elsewhere is not a component id');
        $this->assertSame(['12'], Bundle::componentRefs($value));
        $this->assertSame($value, Bundle::rewriteIds($value, [], [], []));
    }

    public function testOutlineBecomesALayoutSpec(): void
    {
        $outline = [[
            'path' => '0', 'module' => 'divi/section', 'hash' => 'abc', 'attrs' => (object) ['builderVersion' => '5.18.2'],
            'children' => [['path' => '0.0', 'module' => 'divi/row', 'hash' => 'def', 'attrs' => new \stdClass()]],
        ]];
        $spec = Bundle::specFromOutline($outline);
        $this->assertSame('{"module":"divi/section","attrs":{"builderVersion":"5.18.2"},"children":[{"module":"divi/row"}]}', json_encode($spec[0], JSON_UNESCAPED_SLASHES));
    }

    public function testAnUntrustedPayloadIsCheckedPartByPart(): void
    {
        $base = $this->payload()['parts'];
        $with = static function (string $part, $data) use ($base): array {
            return [$part => ['version' => 1, 'data' => $data]] + $base;
        };

        $this->refusedPayload($with('library', [['ref' => 1, 'title' => 'X', 'type' => 'section', 'scope' => 'global', 'layout' => [['attrs' => ['v' => 'O:8:"stdClass":0:{}']]]]]), 'serialized PHP');
        $this->refusedPayload($with('design_system', ['tone' => 'a:1:{i:0;s:1:"x";}']), 'serialized PHP');
        $this->refusedPayload($with('variables', ['colors' => [['id' => 'not-an-id', 'label' => 'L', 'color' => '#fff']], 'variables' => new \stdClass()]), 'every colour must be');
        $this->refusedPayload($with('variables', ['colors' => [], 'variables' => ['users' => []]]), 'unknown variable group');
        $this->refusedPayload($with('variables', ['colors' => [], 'variables' => ['numbers' => [['id' => 'gcid-wrong-prefix', 'label' => 'L', 'value' => '1px']]]]), 'every variable must be');
        $this->refusedPayload($with('presets', [['kind' => 'element', 'module_or_group' => 'divi/button', 'id' => '../etc', 'name' => 'N', 'attrs' => ['a' => 'b']]]), 'every preset must be');
        $this->refusedPayload($with('presets', [['kind' => 'element', 'module_or_group' => 'divi/button', 'id' => 'ok-id', 'name' => 'N', 'attrs' => ['a' => str_repeat('x', 21000)]]]), 'every preset must be');
        $this->refusedPayload($with('library', [['ref' => -1, 'title' => 'X', 'type' => 'section', 'scope' => 'global', 'layout' => []]]), 'every library item must be');
        $this->refusedPayload($with('library', [['ref' => 1, 'title' => 'X', 'type' => 'php', 'scope' => 'global', 'layout' => []]]), 'every library item must be');
        $this->refusedPayload($with('library', [['ref' => 1, 'title' => 'X', 'type' => 'section', 'scope' => 'global', 'layout' => []], ['ref' => 1, 'title' => 'Y', 'type' => 'section', 'scope' => 'global', 'layout' => []]]), 'every library item must be');
        $this->refusedPayload($with('theme_builder', [['title' => 'T', 'default' => true, 'enabled' => true, 'use_on' => [], 'exclude_from' => [], 'areas' => ['sidebar' => ['mode' => 'custom', 'layout' => []]]]]), 'every area must be');
        $this->refusedPayload($with('theme_builder', [['title' => 'T', 'default' => true, 'enabled' => true, 'use_on' => [], 'exclude_from' => [], 'areas' => ['header' => ['mode' => 'custom']]]]), 'every area must be');
        $this->refusedPayload($with('theme_builder', [['title' => 'T', 'default' => 'yes', 'enabled' => true, 'use_on' => [], 'exclude_from' => [], 'areas' => new \stdClass()]]), 'every template must be');
        $this->refusedPayload($with('acf_field_groups', [['key' => 'group_../x', 'title' => 'T']]), 'every field group must be');
        $this->refusedPayload(['library' => ['data' => []]], 'must be {"version"');
        $this->refusedPayload($with('library', array_fill(0, Bundle::LIMITS['library'] + 1, ['ref' => 1, 'title' => 'X', 'type' => 'section', 'scope' => 'global', 'layout' => []])), 'at most ' . Bundle::LIMITS['library']);
        $this->refusedPayload($with('design_system', ['tone' => str_repeat('x', Bundle::MAX_STRING + 1)]), 'longer than');
    }

    public function testUnknownAndNewerPartsAreSkippedNotRefused(): void
    {
        $parts = $this->payload()['parts'] + ['canvases' => ['version' => 1, 'data' => [['title' => 'A canvas']]]];
        $parts['presets']['version'] = 9;
        $info = Bundle::inspect(json_decode((string) json_encode(['parts' => $parts] + $this->payload())));

        $this->assertSame(['canvases'], $info['unknown_parts']);
        $this->assertSame(['presets'], $info['newer_parts']);
        $this->assertSame(['variables', 'library'], array_keys($info['parts']));
    }

    public function testInspectListsMediaAndCleansTheSourceInfo(): void
    {
        $parts = ['design_system' => ['version' => 1, 'data' => ['logo' => '{{site_url}}/wp-content/uploads/logo.svg', 'tone' => 'calm']]];
        $payload = json_decode((string) json_encode(['source' => ['plugin_version' => '<script>', 'divi_version' => '5.18.2'], 'parts' => $parts, 'created' => 'yesterday <b>']));
        $info = Bundle::inspect($payload);

        $this->assertSame(['{{site_url}}/wp-content/uploads/logo.svg'], $info['media']);
        $this->assertSame('', $info['source']['plugin_version']);
        $this->assertSame('5.18.2', $info['source']['divi_version']);
        $this->assertSame('', $info['created']);
        $this->assertSame(['design_system' => 2], $info['parts']);
        $this->assertSame(['a' => ['b' => [1, 2]]], Bundle::toArray((object) ['a' => (object) ['b' => [1, 2]]]));
    }
}
