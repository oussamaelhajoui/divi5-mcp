<?php
namespace Divi5Mcp\Tests\Acf;

use Divi5Mcp\Acf\ValueRules;
use PHPUnit\Framework\TestCase;

final class ValueRulesTest extends TestCase
{
    private function field(string $type, array $extra = []): array
    {
        return $extra + ['key' => 'field_' . $type, 'name' => 'f_' . $type, 'label' => ucfirst($type), 'type' => $type];
    }

    private function refused(array $field, $value, string $needle): void
    {
        try {
            ValueRules::coerce($field, $value);
            $this->fail('expected a refusal for ' . $field['type'] . ': ' . $needle);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testUserAndPasswordValuesAreNeverShown(): void
    {
        foreach (['password' => 'hunter2-secret', 'user' => ['3', '7']] as $type => $raw) {
            $row = ValueRules::shown($this->field($type), $raw);
            $this->assertTrue($row['hidden']);
            $this->assertTrue($row['has_value']);
            $this->assertArrayNotHasKey('value', $row);
            $this->assertStringNotContainsString('hunter2', (string) json_encode($row));
            $this->assertStringNotContainsString('"7"', (string) json_encode($row));
        }
        $this->assertFalse(ValueRules::shown($this->field('password'), '')['has_value']);

        // Also inside a group.
        $group = $this->field('group', ['sub_fields' => [$this->field('text'), $this->field('password'), $this->field('message')]]);
        $row = ValueRules::shown($group, ['field_text' => 'visible', 'field_password' => 'hunter2-secret']);
        $this->assertSame('visible', $row['sub_fields'][0]['value']);
        $this->assertTrue($row['sub_fields'][1]['hidden']);
        $this->assertCount(2, $row['sub_fields']);
        $this->assertStringNotContainsString('hunter2', (string) json_encode($row));
    }

    public function testShownValuesAreCapped(): void
    {
        $this->assertNull(ValueRules::shown($this->field('tab'), null));

        $row = ValueRules::shown($this->field('textarea'), str_repeat('a', 5000));
        $this->assertTrue($row['truncated']);
        $this->assertLessThan(2010, strlen($row['value']));

        $row = ValueRules::shown($this->field('relationship'), range(1, 80));
        $this->assertTrue($row['truncated']);
        $this->assertCount(ValueRules::SHOW_ITEMS, $row['value']);

        $row = ValueRules::shown($this->field('repeater'), [['a' => [['b' => [['c' => ['deep']]]]]]]);
        $this->assertFalse($row['writable']);
        $this->assertTrue($row['truncated']);

        $row = ValueRules::shown($this->field('text'), '');
        $this->assertFalse($row['is_set']);
        $this->assertArrayNotHasKey('truncated', $row);
    }

    public function testCoercesValuesToWhatAcfStores(): void
    {
        $choices = ['choices' => ['a' => 'A', 'b' => 'B']];
        $this->assertSame('Hello', ValueRules::coerce($this->field('text'), 'Hello'));
        $this->assertSame(5, ValueRules::coerce($this->field('number', ['min' => 1, 'max' => 10]), '5'));
        $this->assertSame(1, ValueRules::coerce($this->field('true_false'), true));
        $this->assertSame('b', ValueRules::coerce($this->field('select', $choices), 'b'));
        $this->assertSame(['a', 'b'], ValueRules::coerce($this->field('select', $choices + ['multiple' => 1]), ['a', 'b']));
        $this->assertSame(['a'], ValueRules::coerce($this->field('checkbox', $choices), ['a']));
        $this->assertSame(12, ValueRules::coerce($this->field('image'), '12'));
        $this->assertSame([4, 5], ValueRules::coerce($this->field('relationship'), [4, '5']));
        $this->assertSame(9, ValueRules::coerce($this->field('taxonomy'), 9));
        $this->assertSame([9], ValueRules::coerce($this->field('taxonomy', ['field_type' => 'checkbox']), [9]));
        $this->assertSame('20260131', ValueRules::coerce($this->field('date_picker'), '2026-01-31'));
        $this->assertSame('2026-01-31 09:30:00', ValueRules::coerce($this->field('date_time_picker'), '2026-01-31T09:30'));
        $this->assertSame('09:30:00', ValueRules::coerce($this->field('time_picker'), '09:30'));
        $this->assertSame('#ff0000', ValueRules::coerce($this->field('color_picker'), '#ff0000'));
        $this->assertSame(['title' => 'Go', 'url' => '/contact/', 'target' => ''], ValueRules::coerce($this->field('link'), ['url' => '/contact/', 'title' => 'Go']));
        $this->assertSame('info@example.org', ValueRules::coerce($this->field('email'), 'info@example.org'));

        $group = $this->field('group', ['sub_fields' => [$this->field('text'), $this->field('number')]]);
        $this->assertSame(['field_text' => 'x', 'field_number' => ''], ValueRules::coerce($group, ['f_text' => 'x', 'f_number' => null]));
    }

    public function testRefusesWrongValues(): void
    {
        $choices = ['choices' => ['a' => 'A']];
        $this->refused($this->field('password'), 'x', 'does not write password fields');
        $this->refused($this->field('user'), 3, 'does not write user fields');
        $this->refused($this->field('message'), 'x', 'holds no value');
        $this->refused($this->field('repeater'), [], 'not supported');
        $this->refused($this->field('text'), ['a'], 'must be text');
        $this->refused($this->field('text'), str_repeat('a', ValueRules::WRITE_TEXT + 1), 'at most');
        $this->refused($this->field('text'), "a\x00b", 'control characters');
        $this->refused($this->field('number', ['max' => 10]), 11, 'at most 10');
        $this->refused($this->field('number', ['min' => 2]), 1, 'at least 2');
        $this->refused($this->field('number'), 'many', 'must be a number');
        $this->refused($this->field('true_false'), 'yes', 'true or false');
        $this->refused($this->field('select', $choices), 'z', 'one of the choices: a');
        $this->refused($this->field('checkbox', $choices), 'a', 'list of choice values');
        $this->refused($this->field('image'), 'photo.jpg', 'attachment ID');
        $this->refused($this->field('image'), -3, 'attachment ID');
        $this->refused($this->field('relationship'), 5, 'list of post IDs');
        $this->refused($this->field('date_picker'), '2026-02-31', 'YYYY-MM-DD');
        $this->refused($this->field('date_time_picker'), 'tomorrow', 'YYYY-MM-DD HH:MM:SS');
        $this->refused($this->field('time_picker'), '25:00', 'HH:MM:SS');
        $this->refused($this->field('color_picker'), 'red;}', 'hex colour');
        $this->refused($this->field('url'), 'javascript:alert(1)', 'http(s) URL');
        $this->refused($this->field('email'), 'nobody', 'email');
        $this->refused($this->field('link'), ['url' => 'javascript:alert(1)'], 'url must be');
        $this->refused($this->field('link'), ['url' => '/x', 'onclick' => 'x'], '{url, title, target}');
        $this->refused($this->field('group', ['sub_fields' => [$this->field('text')]]), ['nope' => 'x'], 'has no sub field "nope"');
        $this->refused($this->field('group', ['sub_fields' => [$this->field('number')]]), ['f_number' => 'x'], 'f_number: must be a number');
    }

    public function testBindingTokenHasDivisShape(): void
    {
        $this->assertSame(
            '$variable({"type":"content","value":{"name":"custom_meta_subtitle","settings":{"before":"","after":""}}})$',
            ValueRules::bindingToken('subtitle')
        );
        $token = ValueRules::bindingToken('hero_text', 'By ', '', true);
        $decoded = json_decode(substr($token, strlen('$variable('), -2), true);
        $this->assertSame(['before' => 'By ', 'after' => '', 'enable_html' => 'on'], $decoded['value']['settings']);
        $this->assertStringContainsString('image URL', ValueRules::bindingNote('image'));
        $this->assertStringContainsString('<group name>_<sub field name>', ValueRules::bindingNote('group'));
        $this->assertStringContainsString('stored text', ValueRules::bindingNote('text'));
    }
}
