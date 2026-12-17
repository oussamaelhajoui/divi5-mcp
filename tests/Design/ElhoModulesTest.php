<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\ElhoModules;
use Divi5Mcp\Design\ModuleDescriptors;
use PHPUnit\Framework\TestCase;

/**
 * The built-in descriptions of "Elho Modules for Divi 5". tests/fixtures/elho-module-names.json holds the names of
 * that plugin's module definitions (names only). When the plugin's source is on disk, point the environment variable
 * DIVI5_MCP_ELHO_PLUGIN_DIR at it and the second half compares every entry with the module.json files.
 */
final class ElhoModulesTest extends TestCase
{
    private const LEGACY = ['oedh/content-item', 'oedh/hero-card-item'];

    /** @return string[] */
    private function names(): array
    {
        $names = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/elho-module-names.json'), true);
        $this->assertIsArray($names);
        return $names;
    }

    private function parsed(array $names): array
    {
        return ModuleDescriptors::parse([], [ElhoModules::set()], static function (string $name) use ($names): bool {
            return in_array($name, $names, true);
        });
    }

    public function testEveryModuleDefinitionHasAnEntryAndNothingElseHas(): void
    {
        $names = $this->names();
        $this->assertCount(51, $names);
        $described = array_keys(ElhoModules::set()['modules']);
        sort($described);
        $this->assertSame([], array_values(array_diff($names, $described)), 'module definitions without a built-in entry');
        $this->assertSame([], array_values(array_diff($described, $names)), 'built-in entries for modules the plugin does not have');
    }

    public function testTheSetPassesTheContractWithoutAnythingLeftOut(): void
    {
        $names = $this->names();
        $out = $this->parsed($names);
        $this->assertSame([], $out['notes']);
        $this->assertCount(51, $out['modules']);
        $this->assertSame(ElhoModules::NAME, $out['sets'][0]['set']);
        $this->assertSame('built_in', $out['sets'][0]['source']);
        $this->assertNotSame('', $out['sets'][0]['summary']);
        $this->assertSame(ElhoModules::set()['summary'], $out['sets'][0]['summary'], 'the summary fits its limit');
        foreach (ElhoModules::set()['modules'] as $name => $entry) {
            $clean = $out['modules'][$name];
            foreach (['purpose', 'use_when', 'avoid_when'] as $key) {
                if (isset($entry[$key])) {
                    $this->assertSame($entry[$key], $clean[$key], $name . '.' . $key . ' is plain text within its limit');
                }
            }
            if (isset($entry['fields'])) {
                $this->assertSame($entry['fields'], $clean['fields'], $name . ': every field note is kept as written');
            }
            $this->assertSame(isset($entry['example']), isset($clean['example']), $name . ': example accepted');
        }
        foreach (ElhoModules::set()['native_attributes'] as $key => $note) {
            $this->assertSame($note, $out['native_attributes'][$key]['note']);
        }
    }

    public function testLegacyChildrenAreMarkedAndNeverTheNamedChild(): void
    {
        $modules = ElhoModules::set()['modules'];
        foreach ($modules as $name => $entry) {
            $this->assertSame(in_array($name, self::LEGACY, true), !empty($entry['legacy']), $name);
            if (isset($entry['child'])) {
                $this->assertNotContains($entry['child'], self::LEGACY, $name . ' names a legacy child');
                $this->assertArrayHasKey($entry['child'], $modules);
                $this->assertArrayHasKey('example', $entry, $name . ': a parent has an example');
                $this->assertNotEmpty($entry['example']['children'], $name . ': the example shows children');
                foreach ($entry['example']['children'] as $child) {
                    $this->assertSame($entry['child'], $child['module'], $name . ': the example uses the named child');
                }
            }
        }
        $this->assertSame('oedh/hero-item', $modules['oedh/hero-card-item']['replaced_by']);
    }

    public function testNothingAppliesOnASiteWithoutThePlugin(): void
    {
        $out = $this->parsed([]);
        $this->assertSame(['sets' => [], 'modules' => [], 'native_attributes' => [], 'notes' => []], $out);
    }

    public function testEntriesMatchThePluginSourceWhenItIsOnDisk(): void
    {
        $dir = getenv('DIVI5_MCP_ELHO_PLUGIN_DIR');
        if (!is_string($dir) || $dir === '' || !is_dir($dir . '/modules-json')) {
            $this->markTestSkipped('Set DIVI5_MCP_ELHO_PLUGIN_DIR to the source folder of Elho Modules for Divi 5 to compare with its module.json files.');
        }
        $definitions = [];
        foreach ((array) glob($dir . '/modules-json/*/module.json') as $file) {
            $json = json_decode((string) file_get_contents($file), true);
            $this->assertIsArray($json, $file);
            $definitions[$json['name']] = $json;
        }
        $names = array_keys($definitions);
        sort($names);
        $this->assertSame($names, $this->names(), 'tests/fixtures/elho-module-names.json is out of date');

        $modules = ElhoModules::set()['modules'];
        foreach ($definitions as $name => $json) {
            $this->assertArrayHasKey($name, $modules);
            $entry = $modules[$name];
            $attributes = array_keys($json['attributes']);
            $children = isset($json['childrenName']) && is_array($json['childrenName']) ? $json['childrenName'] : [];
            $this->assertSame(($json['category'] ?? '') !== 'child-module' && count($children) > 0, isset($entry['child']), $name . ': a parent names its child, nothing else does');
            if (isset($entry['child'])) {
                $this->assertContains($entry['child'], $children, $name . ': child is not in childrenName');
                $this->assertSame($json['childModuleName'], $entry['child'], $name . ': child is the definition\'s childModuleName');
            }
            foreach (array_keys($entry['fields'] ?? []) as $path) {
                $parts = explode('.', $path);
                $this->assertContains($parts[0], $attributes, $name . ': field ' . $path . ' is not an attribute');
                if (isset($parts[1])) {
                    $this->assertArrayHasKey($parts[1], $json['attributes'][$parts[0]]['settings'] ?? [], $name . ': ' . $path);
                }
            }
            foreach ($entry['example']['attrs'] ?? [] as $key => $value) {
                $this->assertContains($key, $attributes, $name . ': example attribute ' . $key);
            }
            foreach ($entry['example']['children'] ?? [] as $child) {
                $this->assertContains($child['module'], $children, $name . ': example child');
                foreach ($child['attrs'] ?? [] as $key => $value) {
                    $this->assertArrayHasKey($key, $definitions[$child['module']]['attributes'], $child['module'] . ': example attribute ' . $key);
                }
            }
        }
        $main = (string) file_get_contents($dir . '/oussama-divi5-header.php');
        $this->assertSame(1, preg_match('/^\s*\*\s*Plugin Name:\s*(.+)$/m', $main, $name));
        $this->assertSame(ElhoModules::NAME, trim($name[1]));
        $this->assertSame(1, preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $main, $version));
        $this->assertSame(ElhoModules::TESTED, $version[1]);
    }
}
