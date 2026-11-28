<?php
namespace Divi5Mcp\Tests\Acf;

use Divi5Mcp\Acf\FieldGroupRules;
use PHPUnit\Framework\TestCase;

final class FieldGroupRulesTest extends TestCase
{
    private function keys(): callable
    {
        $n = 0;
        return static function (string $prefix) use (&$n): string {
            return $prefix . 'new' . (++$n);
        };
    }

    private function definition(array $extra = []): array
    {
        return $extra + [
            'title' => 'Page extras',
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'page']]],
            'fields' => [
                ['label' => 'Subtitle', 'name' => 'subtitle', 'type' => 'text', 'maxlength' => 80],
                ['label' => 'Mood', 'name' => 'mood', 'type' => 'select', 'choices' => ['calm' => 'Calm', 'loud' => 'Loud'], 'default_value' => 'calm'],
                ['label' => 'Hero', 'name' => 'hero', 'type' => 'group', 'sub_fields' => [
                    ['label' => 'Image', 'name' => 'image', 'type' => 'image', 'return_format' => 'id'],
                ]],
                ['label' => 'Tab', 'type' => 'tab'],
            ],
        ];
    }

    private function refused(array $definition, ?array $existing, string ...$needles): void
    {
        try {
            FieldGroupRules::build($definition, $existing, $this->keys());
            $this->fail('expected a refusal: ' . implode(' / ', $needles));
        } catch (\InvalidArgumentException $e) {
            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
            $this->assertStringContainsString('Nothing was saved', $e->getMessage());
        }
    }

    public function testBuildsANewGroupWithGeneratedKeys(): void
    {
        $built = FieldGroupRules::build($this->definition(['active' => true, 'position' => 'side']), null, $this->keys());
        $group = $built['group'];

        $this->assertSame('group_new1', $group['key']);
        $this->assertSame('Page extras', $group['title']);
        $this->assertSame(1, $group['active']);
        $this->assertSame('side', $group['position']);
        $this->assertSame([[['param' => 'post_type', 'operator' => '==', 'value' => 'page']]], $group['location']);
        $this->assertSame(['field_new2', 'field_new3', 'field_new4', 'field_new6'], array_column($group['fields'], 'key'));
        $this->assertSame(80, $group['fields'][0]['maxlength']);
        $this->assertSame(['calm' => 'Calm', 'loud' => 'Loud'], $group['fields'][1]['choices']);
        $this->assertSame('field_new5', $group['fields'][2]['sub_fields'][0]['key']);
        $this->assertSame('', $group['fields'][3]['name']);
        $this->assertSame(['create', 'create', 'create', 'create', 'create'], array_column($built['fields'], 'action'));
    }

    public function testRefusesUnsafeTypesUnknownKeysAndBadShapes(): void
    {
        $with = function (array $field): array {
            return $this->definition(['fields' => [$field]]);
        };
        $this->refused($with(['label' => 'P', 'name' => 'p', 'type' => 'password']), null, 'type "password" is not supported', 'secret');
        $this->refused($with(['label' => 'U', 'name' => 'u', 'type' => 'user']), null, 'personal data');
        $this->refused($with(['label' => 'R', 'name' => 'r', 'type' => 'repeater']), null, 'PRO field type');
        $this->refused($with(['label' => 'X', 'name' => 'x', 'type' => 'php_code']), null, 'is not supported', 'Supported: text');
        $this->refused($with(['label' => 'T', 'name' => 't', 'type' => 'text', 'render_callback' => 'system']), null, 'unknown setting(s) render_callback');
        $this->refused($with(['label' => 'T', 'name' => '_edit_lock', 'type' => 'text']), null, 'name "_edit_lock" is not valid');
        $this->refused($with(['label' => '<b>T</b>', 'name' => 't', 'type' => 'text']), null, '"label" is required');
        $this->refused($with(['label' => 'T', 'name' => 't', 'type' => 'select']), null, '"choices" is required');
        $this->refused($with(['label' => 'T', 'name' => 't', 'type' => 'text', 'maxlength' => 'many']), null, 'maxlength: must be a whole number');
        $this->refused($with(['label' => 'T', 'name' => 't', 'type' => 'image', 'return_format' => 'path']), null, 'return_format: must be one of');
        $this->refused($with(['label' => 'T', 'name' => 't', 'type' => 'text', 'key' => 'field_../x']), null, 'is not a field key');
        $this->refused($with(['label' => 'T', 'name' => 't', 'type' => 'text', 'sub_fields' => []]), null, 'only type "group" has sub_fields');
        $this->refused($this->definition(['fields' => [['label' => 'A', 'name' => 'a', 'type' => 'text'], ['label' => 'B', 'name' => 'a', 'type' => 'text']]]), null, 'used twice at this level');
        $this->refused($this->definition(['key' => 'group_BAD KEY']), null, 'is not a field group key');
        $this->refused($this->definition(['title' => '']), null, '"title" is required');
        $this->refused($this->definition(['local' => 'php']), null, 'Unknown key(s) local');
        $this->refused($this->definition(['location' => [[['param' => 'options_page', 'operator' => '==', 'value' => 'x']]]]), null, 'location must be');
        $this->refused($this->definition(['location' => [[['param' => 'post_type', 'operator' => '>=', 'value' => 'x']]]]), null, 'location must be');
        $this->refused($this->definition(['hide_on_screen' => ['everything']]), null, 'hide_on_screen must be');
        $this->refused(['title' => 'No fields'], null, '"location" is required', '"fields" is required');
        $this->expectException(\InvalidArgumentException::class);
        FieldGroupRules::build('group_x', null, $this->keys());
    }

    public function testNestingAndSizeLimits(): void
    {
        $deep = ['label' => 'L', 'name' => 'l', 'type' => 'text'];
        for ($i = 0; $i < 4; $i++) {
            $deep = ['label' => 'G' . $i, 'name' => 'g' . $i, 'type' => 'group', 'sub_fields' => [$deep]];
        }
        $this->refused($this->definition(['fields' => [$deep]]), null, 'nested');

        $many = [];
        for ($i = 0; $i <= FieldGroupRules::MAX_FIELDS; $i++) {
            $many[] = ['label' => 'F' . $i, 'name' => 'f' . $i, 'type' => 'text'];
        }
        $this->refused($this->definition(['fields' => $many]), null, 'At most 100 fields');
    }

    public function testConditionalLogicMustPointAtFieldsOfTheGroup(): void
    {
        $fields = [
            ['key' => 'field_a', 'label' => 'A', 'name' => 'a', 'type' => 'true_false'],
            ['key' => 'field_b', 'label' => 'B', 'name' => 'b', 'type' => 'text', 'conditional_logic' => [[['field' => 'field_a', 'operator' => '==', 'value' => 1]]]],
        ];
        $built = FieldGroupRules::build($this->definition(['fields' => $fields]), null, $this->keys());
        $this->assertSame([[['field' => 'field_a', 'operator' => '==', 'value' => '1']]], $built['group']['fields'][1]['conditional_logic']);

        $fields[1]['conditional_logic'][0][0]['field'] = 'field_elsewhere';
        $this->refused($this->definition(['fields' => $fields]), null, 'which is not a field of this group');
        $fields[1]['conditional_logic'] = [[['field' => 'field_a', 'operator' => 'eval']]];
        $this->refused($this->definition(['fields' => $fields]), null, 'conditional_logic must be');
    }

    public function testUpdateMatchesFieldsByKeyOrNameKeepsUnsupportedAndReportsRemovals(): void
    {
        $existing = [
            'key' => 'group_old',
            'title' => 'Old title',
            'position' => 'side',
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'fields' => [
                ['key' => 'field_sub', 'label' => 'Subtitle', 'name' => 'subtitle', 'type' => 'text'],
                ['key' => 'field_gone', 'label' => 'Gone', 'name' => 'gone', 'type' => 'text'],
                ['key' => 'field_rep', 'label' => 'Rows', 'name' => 'rows', 'type' => 'repeater', 'sub_fields' => []],
                ['key' => 'field_num', 'label' => 'Number', 'name' => 'number', 'type' => 'number'],
            ],
        ];
        $definition = ['key' => 'group_old', 'fields' => [
            ['label' => 'Subtitle 2', 'name' => 'subtitle', 'type' => 'textarea'],
            ['key' => 'field_num', 'label' => 'Number', 'name' => 'amount', 'type' => 'number'],
            ['label' => 'New', 'name' => 'new', 'type' => 'url'],
        ]];
        $built = FieldGroupRules::build($definition, $existing, $this->keys());

        $this->assertSame('Old title', $built['group']['title']);
        $this->assertSame('side', $built['group']['position']);
        $this->assertSame($existing['location'], $built['group']['location']);
        $this->assertSame(['field_sub', 'field_num', 'field_new1', 'field_rep'], array_column($built['group']['fields'], 'key'));
        $this->assertSame('repeater', $built['group']['fields'][3]['type']);
        $actions = array_column($built['fields'], 'action', 'key');
        $this->assertStringContainsString('type changes from text', $actions['field_sub']);
        $this->assertSame('update', $actions['field_num']);
        $this->assertSame('create', $actions['field_new1']);
        $this->assertStringContainsString('kept as it is', $actions['field_rep']);
        $this->assertStringContainsString('remove', $actions['field_gone']);

        // A definition without fields or location keeps what is stored.
        $kept = FieldGroupRules::build(['key' => 'group_old', 'title' => 'Renamed'], $existing, $this->keys());
        $this->assertSame('Renamed', $kept['group']['title']);
        $this->assertSame($existing['fields'], $kept['group']['fields']);
    }

    public function testViewAndDefinitionRoundTrip(): void
    {
        $built = FieldGroupRules::build($this->definition(['active' => false, 'hide_on_screen' => ['excerpt']]), null, $this->keys());
        $stored = $built['group'];
        $stored['fields'][] = ['key' => 'field_pw', 'label' => 'Secret', 'name' => 'secret', 'type' => 'password', 'placeholder' => 'x'];

        $view = FieldGroupRules::view($stored);
        $this->assertSame('Page extras', $view['title']);
        $this->assertTrue($view['fields'][0]['supported']);
        $this->assertSame(80, $view['fields'][0]['maxlength']);
        $last = $view['fields'][count($view['fields']) - 1];
        $this->assertFalse($last['supported']);
        $this->assertArrayNotHasKey('placeholder', $last);
        $this->assertStringContainsString('secret', $last['note']);

        $export = FieldGroupRules::definition($stored);
        $this->assertSame(['secret (password)'], $export['left_out']);
        $again = FieldGroupRules::build($export['definition'], null, $this->keys());
        $this->assertSame($built['group'], $again['group']);
        $this->assertSame(FieldGroupRules::hash($built['group']), FieldGroupRules::hash($again['group']));
    }
}
