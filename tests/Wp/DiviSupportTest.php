<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\DiviSupport;
use Divi5Mcp\Wp\PageStore;
use PHPUnit\Framework\TestCase;

final class DiviSupportTest extends TestCase
{
    /** @dataProvider versions */
    public function testEvaluate(?string $version, bool $available): void
    {
        $result = DiviSupport::evaluate($version);
        $this->assertSame($available, $result['available']);
        $this->assertNotSame('', $result['reason']);
    }

    public function versions(): array
    {
        return [[null, false], ['', false], ['4.27.4', false], ['5.0.0', false], ['5.1', true], ['5.18.2', true], ['6.0', true]];
    }

    public function testRevisionLimit(): void
    {
        $this->assertFalse(PageStore::revisionLimitAllowsRestore(0));
        $this->assertFalse(PageStore::revisionLimitAllowsRestore(1));
        $this->assertTrue(PageStore::revisionLimitAllowsRestore(2));
        $this->assertTrue(PageStore::revisionLimitAllowsRestore(-1));
    }

    public function testPostTypes(): void
    {
        foreach (['page', 'post', 'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout'] as $type) {
            $this->assertTrue(PageStore::isAllowedType($type), $type);
        }
        foreach (['et_template', 'et_theme_builder', 'attachment', 'revision'] as $type) {
            $this->assertFalse(PageStore::isAllowedType($type), $type);
        }
        $this->assertTrue(PageStore::canCreateType('et_pb_layout'));
        $this->assertFalse(PageStore::canCreateType('et_header_layout'));
        $this->assertStringContainsString('"et_pb_layout"', PageStore::typeRefusal('et_template', 'created', true));
        $this->assertStringContainsString('Theme Builder templates', PageStore::typeRefusal('et_template', 'created', true));
    }
}
