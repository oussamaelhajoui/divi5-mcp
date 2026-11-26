<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\Examples;
use Divi5Mcp\Design\HeaderFooterExamples;
use Divi5Mcp\Layout\ArrayCatalog;
use Divi5Mcp\Layout\NodeFactory;
use Divi5Mcp\Layout\Validator;
use PHPUnit\Framework\TestCase;

final class HeaderFooterExamplesTest extends TestCase
{
    private const DS = ['colors' => ['primary' => '#0b3d91', 'dark' => '#0a1a33', 'light' => '#eef2f7', 'accent' => '#ff7800', 'text' => '#222222', 'muted' => '#b8c2d1'], 'fonts' => ['heading' => 'Rubik', 'body' => 'Lato', 'heading_weight' => '800', 'body_weight' => '300'], 'content_width' => '1140px'];

    /** A divi/menu bundle in the shape ModuleMeta::bundle returns; default_attrs shows where this (test) site keeps the menu id. */
    private function provider(bool $withMenu = true): callable
    {
        return static function (string $module) use ($withMenu): ?array {
            if ($module === 'divi/menu' && $withMenu) {
                return ['settings' => ['title' => 'Menu'], 'attributes' => ['module' => [], 'menu' => []], 'default_attrs' => ['menu' => ['advanced' => ['menuId' => ['desktop' => ['value' => '']]]]]];
            }
            return null;
        };
    }

    private function catalog(): ArrayCatalog
    {
        return new ArrayCatalog([
            'divi/section' => [], 'divi/row' => [], 'divi/column' => [], 'divi/text' => ['content', 'module'], 'divi/button' => ['button', 'module'],
            'divi/image' => ['image', 'module'], 'divi/divider' => ['divider', 'module'], 'divi/menu' => ['menu', 'module'],
        ]);
    }

    private function build(string $kind, array $options = [], bool $withMenu = true): array
    {
        return Examples::build($kind, self::DS, $options + ['profile' => ['brand' => 'Bakkerij Test', 'phone' => '+31 20 123 4567']], $this->provider($withMenu));
    }

    /** @dataProvider kinds */
    public function testValidOnceFilledInAndOnlyReplaceInstructionsLeft(string $kind): void
    {
        $example = $this->build($kind);
        $json = (string) json_encode($example['layout'], JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString(Validator::PLACEHOLDER_URL, $json, 'no image placeholder');
        $this->assertStringNotContainsString('example.com', $json);
        $filled = str_replace('REPLACE:', 'Echte tekst:', $json);
        $result = Validator::validate(NodeFactory::listFromSpec(json_decode($filled)), $this->catalog());
        $this->assertSame([], $result->errors, $kind);
        $this->assertSame([], $result->warnings, $kind);
        $this->assertNotEmpty($example['notes']);
        $this->assertSame($kind, $example['kind']);
    }

    public function kinds(): array
    {
        return [['header_solid'], ['header_transparent'], ['header_split'], ['footer_columns']];
    }

    public function testHeaderSolidHouseStyle(): void
    {
        $example = $this->build('header_solid', ['cta_label' => 'Bel ons', 'cta_url' => '/contact/', 'sticky' => true, 'menu_id' => '7']);
        $section = $example['layout'][0];
        $json = (string) json_encode($example['layout'], JSON_UNESCAPED_SLASHES);
        $this->assertSame('#ffffff', $section['attrs']['module']['decoration']['background']['desktop']['value']['color']);
        $this->assertSame('top', $section['attrs']['module']['decoration']['sticky']['desktop']['value']['position']);
        $row = $section['children'][0];
        $this->assertSame('1280px', $row['attrs']['module']['decoration']['sizing']['desktop']['value']['maxWidth']);
        $this->assertSame('80px', $row['attrs']['module']['decoration']['spacing']['desktop']['value']['padding']['left']);
        $modules = array_map(function ($column) {
            return $column['children'][0]['module'];
        }, $row['children']);
        $this->assertSame(['divi/text', 'divi/menu', 'divi/button'], $modules);
        $this->assertStringContainsString('Bakkerij Test', $json, 'site title when there is no logo');
        $this->assertStringContainsString('"text":"Bel ons"', $json);
        $this->assertSame('7', $row['children'][1]['children'][0]['attrs']['menu']['advanced']['menuId'], 'menu id at the path from the metadata');
        $this->assertSame(['cta_label' => 'Bel ons', 'cta_url' => '/contact/', 'sticky' => true, 'menu_id' => '7'], (array) $example['options']);
        $this->assertStringContainsString('letter-spacing', implode(' ', $example['notes']));
    }

    public function testDefaultsFromTheProfileAndLogo(): void
    {
        $json = (string) json_encode($this->build('header_solid')['layout'], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('tel:+31201234567', $json, 'the phone number is the default call to action');
        $logo = Examples::build('header_solid', [], ['profile' => ['brand' => 'X', 'logo_url' => 'https://site.test/logo.svg']], $this->provider());
        $this->assertSame('divi/image', $logo['layout'][0]['children'][0]['children'][0]['children'][0]['module']);
        $this->assertStringNotContainsString('sticky', (string) json_encode($logo['layout']));
    }

    public function testMissingMenuModule(): void
    {
        try {
            $this->build('header_solid', [], false);
            $this->fail('expected a refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('divi/menu', $e->getMessage());
        }
        $footer = $this->build('footer_columns', [], false);
        $this->assertStringContainsString('not registered', implode(' ', $footer['notes']));
    }

    public function testFooterNeverInventsContactDetails(): void
    {
        $none = Examples::build('footer_columns', self::DS, ['profile' => ['brand' => 'X']], $this->provider());
        $json = (string) json_encode($none['layout']);
        $this->assertStringContainsString('REPLACE: contact details', $json);
        $this->assertStringNotContainsString('Phone', $json);
        $full = Examples::build('footer_columns', self::DS, ['profile' => ['brand' => 'X', 'phone' => '020 1', 'address' => "Straat 1\n1000 AA Stad", 'hours' => '']], $this->provider());
        $json = (string) json_encode($full['layout'], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('tel:0201', $json);
        $this->assertStringContainsString('Straat 1<br>', $json);
        $this->assertStringNotContainsString('Opening hours', $json, 'hours only when present');
        $this->assertStringContainsString('&copy; X', $json);
    }

    public function testSplitAndTransparentAndBadOptions(): void
    {
        $split = $this->build('header_split');
        $row = $split['layout'][0]['children'][0];
        $this->assertSame('1_3,2_3', $row['attrs']['module']['advanced']['columnStructure']['desktop']['value']);
        $this->assertSame('#0b3d91', $row['children'][0]['attrs']['module']['decoration']['background']['desktop']['value']['color']);
        $this->assertStringContainsString('same split', implode(' ', $split['notes']));
        $transparent = $this->build('header_transparent');
        $this->assertArrayNotHasKey('background', $transparent['layout'][0]['attrs']['module']['decoration']);
        $this->assertStringContainsString('Position', implode(' ', $transparent['notes']));
        foreach ([['cta_url' => 'javascript:alert(1)'], ['sticky' => 'maybe']] as $bad) {
            try {
                $this->build('header_solid', $bad);
                $this->fail('expected a refusal');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertContains('header_split', Examples::KINDS);
        $this->assertSame(HeaderFooterExamples::KINDS, array_values(array_intersect(Examples::KINDS, HeaderFooterExamples::KINDS)));
    }
}
