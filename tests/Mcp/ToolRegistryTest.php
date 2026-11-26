<?php
namespace Divi5Mcp\Tests\Mcp;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use PHPUnit\Framework\TestCase;

final class ToolRegistryTest extends TestCase
{
    private function tool(string $name, array $properties = [], array $required = []): Tool
    {
        return new Tool($name, 'desc', $properties, $required, 'site', Tool::RISK_READ, 'read', function (array $args) {
            return 'ok';
        });
    }

    public function testRegisteredToolCanBeFetchedByName(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->tool('site_info'));

        $this->assertSame('site_info', $registry->get('site_info')->name);
        $this->assertNull($registry->get('missing'));
    }

    public function testAllReturnsToolsInRegistrationOrder(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->tool('b'));
        $registry->register($this->tool('a'));

        $names = array_map(function (Tool $t) {
            return $t->name;
        }, $registry->all());

        $this->assertSame(['b', 'a'], $names);
    }

    public function testRegisteringDuplicateNameThrows(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->tool('a'));

        $this->expectException(\InvalidArgumentException::class);
        $registry->register($this->tool('a'));
    }

    public function testEmptySchemaSerializesPropertiesAsJsonObject(): void
    {
        $json = json_encode($this->tool('a')->inputSchema());

        $this->assertSame('{"type":"object","properties":{}}', $json);
    }

    public function testSchemaIncludesPropertiesAndRequired(): void
    {
        $schema = $this->tool('a', ['post_id' => ['type' => 'integer']], ['post_id'])->inputSchema();

        $this->assertSame(['type' => 'integer'], $schema['properties']['post_id']);
        $this->assertSame(['post_id'], $schema['required']);
    }
}
