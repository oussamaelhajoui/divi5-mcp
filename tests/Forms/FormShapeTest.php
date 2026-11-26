<?php
namespace Divi5Mcp\Tests\Forms;

use Divi5Mcp\Forms\FormShape;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class FormShapeTest extends TestCase
{
    private function sample(): array
    {
        return FormShape::create([
            'settings' => ['title' => 'Contact', 'button_text' => 'Send'],
            'fields' => [
                ['type' => 'name', 'label' => 'Name', 'required' => true],
                ['type' => 'email', 'label' => 'E-mail', 'required' => true],
                ['type' => 'checkbox', 'label' => 'Topics', 'choices' => ['Sales', 'Support']],
                ['type' => 'textarea', 'label' => 'Message', 'max_length' => 500],
            ],
        ]) + ['id' => 7];
    }

    public function testCreateBuildsTheGravityFormsObject(): void
    {
        $form = $this->sample();
        $this->assertSame('Contact', $form['title']);
        $this->assertSame(['type' => 'text', 'text' => 'Send', 'imageUrl' => ''], $form['button']);
        $this->assertTrue($form['enableHoneypot'], 'the honeypot is on by default');
        $this->assertSame([1, 2, 3, 4], array_column($form['fields'], 'id'));
        $this->assertSame(['name', 'email', 'checkbox', 'textarea'], array_column($form['fields'], 'type'));
        $this->assertTrue($form['fields'][0]['isRequired']);
        $this->assertSame(['1.3', '1.4', '1.6', '1.8'], array_column($form['fields'][0]['inputs'], 'id'));
        $this->assertSame([false, true, false, true], array_column($form['fields'][0]['inputs'], 'isHidden'), 'first and last name by default');
        $this->assertSame(['3.1', '3.2'], array_column($form['fields'][2]['inputs'], 'id'));
        $this->assertSame(500, $form['fields'][3]['maxLength']);
        $this->assertNull($form['pagination']);
        $this->assertSame([1, 1, 1, 1], array_column($form['fields'], 'pageNumber'));
    }

    public function testDescribeRoundTrip(): void
    {
        $form = $this->sample();
        $fields = array_map([FormShape::class, 'describeField'], FormShape::fields($form));
        $this->assertSame(['id' => 1, 'type' => 'name', 'label' => 'Name', 'required' => true, 'name_parts' => ['first', 'last']], $fields[0]);
        $this->assertSame([['text' => 'Sales'], ['text' => 'Support']], $fields[2]['choices']);
        $this->assertSame(500, $fields[3]['max_length']);
        $settings = FormShape::describeSettings($form);
        $this->assertSame('Contact', $settings['title']);
        $this->assertSame('Send', $settings['button_text']);
        $this->assertTrue($settings['honeypot']);
        $this->assertArrayNotHasKey('progress', $settings);

        // Feeding the description back changes nothing.
        $again = FormShape::update($form, ['fields' => $fields]);
        $this->assertSame([], $again['changed']);
        $this->assertSame([], $again['added']);
        $this->assertSame(FormShape::hash($form), FormShape::hash($again['form']));
    }

    public function testFieldsAsObjectsAreReadLikeArrays(): void
    {
        $form = $this->sample();
        $asObjects = $form;
        $asObjects['fields'] = array_map(function ($f) {
            return (object) $f;
        }, $form['fields']);
        $this->assertSame(FormShape::fields($form), FormShape::fields($asObjects));
    }

    public function testFieldIdsAreStable(): void
    {
        $form = $this->sample();
        $result = FormShape::update($form, ['fields' => [
            ['id' => 4],
            ['type' => 'phone', 'label' => 'Phone'],
            ['id' => 1, 'label' => 'Your name'],
            ['id' => 2],
            ['id' => 3],
        ]]);
        $this->assertSame([4, 5, 1, 2, 3], array_column($result['form']['fields'], 'id'), 'reordering keeps ids; the new field gets the next id');
        $this->assertSame([5], $result['added']);
        $this->assertSame([1], $result['changed']);
        $this->assertSame([], $result['removed']);
        $this->assertSame('Your name', $result['form']['fields'][2]['label']);
        $this->assertSame($form['fields'][0]['inputs'], $result['form']['fields'][2]['inputs'], 'inputs are untouched');
    }

    public function testANewFieldNeverReusesAnIdTheFormHasUsed(): void
    {
        $form = $this->sample();
        $form['nextFieldId'] = 9; // fields 5 to 8 existed once
        $result = FormShape::update($form, ['fields' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['type' => 'text', 'label' => 'Company']]]);
        $this->assertSame([9], $result['added']);
    }

    public function testRemovedFieldsAreReported(): void
    {
        $form = $this->sample();
        $form['fields'][] = ['id' => 5, 'type' => 'html', 'label' => '', 'content' => '<p>x</p>'];
        $result = FormShape::update($form, ['fields' => [['id' => 1], ['id' => 2]]]);
        $this->assertSame([
            ['id' => 3, 'type' => 'checkbox', 'label' => 'Topics', 'stores_values' => true],
            ['id' => 4, 'type' => 'textarea', 'label' => 'Message', 'stores_values' => true],
            ['id' => 5, 'type' => 'html', 'label' => '', 'stores_values' => false],
        ], $result['removed']);
    }

    public function testCheckboxInputIdsStayWhenChoicesChange(): void
    {
        $form = $this->sample();
        $choices = [];
        for ($i = 1; $i <= 11; $i++) {
            $choices[] = 'C' . $i;
        }
        $result = FormShape::update($form, ['fields' => [['id' => 1], ['id' => 2], ['id' => 3, 'choices' => array_merge(['Support', 'Billing', 'Sales'], $choices)], ['id' => 4]]]);
        $inputs = array_column($result['form']['fields'][2]['inputs'], 'id', 'label');
        $this->assertSame('3.2', $inputs['Support'], 'an existing choice keeps its input id');
        $this->assertSame('3.1', $inputs['Sales']);
        $this->assertSame('3.3', $inputs['Billing'], 'a new choice gets the next free number');
        $this->assertNotContains('3.10', $inputs, 'input numbers never end in 0');
        $this->assertSame('3.11', $inputs['C7']);
    }

    public function testUnsupportedTypesAreKeptButNotChanged(): void
    {
        $form = $this->sample();
        $form['fields'][] = ['id' => 5, 'type' => 'product', 'label' => 'Shirt', 'basePrice' => '10'];
        $this->assertSame(['id' => 5, 'type' => 'product', 'label' => 'Shirt', 'required' => false, 'supported' => false], FormShape::describeField($form['fields'][4]));
        $kept = FormShape::update($form, ['fields' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]]]);
        $this->assertSame('10', $kept['form']['fields'][4]['basePrice']);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('which these tools do not change');
        FormShape::update($form, ['fields' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5, 'label' => 'Trousers']]]);
    }

    public function testPagesAndPagination(): void
    {
        $form = FormShape::create(['settings' => ['title' => 'Steps', 'progress' => 'percentage', 'page_names' => ['You', 'Question']], 'fields' => [
            ['type' => 'text', 'label' => 'A'],
            ['type' => 'page', 'next_button' => 'Further'],
            ['type' => 'text', 'label' => 'B'],
        ]]);
        $this->assertSame([1, 2, 2], array_column($form['fields'], 'pageNumber'));
        $this->assertSame(['type' => 'percentage', 'pages' => ['You', 'Question']], $form['pagination']);
        $this->assertSame('Previous', $form['lastPageButton']['text']);
        $this->assertSame('Further', $form['fields'][1]['nextButton']['text']);
        $settings = FormShape::describeSettings($form);
        $this->assertSame('percentage', $settings['progress']);
        $single = FormShape::update($form, ['fields' => [['id' => 1], ['id' => 3]]]);
        $this->assertNull($single['form']['pagination'], 'no page field: no pagination');
    }

    public function testConditionalLogic(): void
    {
        $form = $this->sample();
        $logic = ['action' => 'show', 'match' => 'any', 'rules' => [['field_id' => 3, 'operator' => 'is', 'value' => 'Sales']]];
        $result = FormShape::update($form, ['fields' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4, 'conditional_logic' => $logic]]]);
        $this->assertSame(['actionType' => 'show', 'logicType' => 'any', 'rules' => [['fieldId' => '3', 'operator' => 'is', 'value' => 'Sales']]], $result['form']['fields'][3]['conditionalLogic']);
        $this->assertSame([4], $result['changed']);
        $this->assertSame($logic, FormShape::describeField($result['form']['fields'][3])['conditional_logic']);
        $cleared = FormShape::update($result['form'], ['fields' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4, 'conditional_logic' => null]]]);
        $this->assertSame('', $cleared['form']['fields'][3]['conditionalLogic']);
    }

    public function testSchedule(): void
    {
        $this->assertSame(['scheduleStart' => '12/31/2026', 'scheduleStartHour' => 12, 'scheduleStartMinute' => 5, 'scheduleStartAmpm' => 'am'], FormShape::scheduleWrite('2026-12-31 00:05', 'Start'));
        $this->assertSame(['scheduleEnd' => '01/02/2027', 'scheduleEndHour' => 1, 'scheduleEndMinute' => 30, 'scheduleEndAmpm' => 'pm'], FormShape::scheduleWrite('2027-01-02 13:30', 'End'));
        foreach (['2026-12-31 00:05', '2027-01-02 13:30', '2027-01-02 12:00', '2027-01-02 23:59'] as $moment) {
            $this->assertSame($moment, FormShape::scheduleRead(FormShape::scheduleWrite($moment, 'Start'), 'Start'));
        }
        $this->assertSame('', FormShape::scheduleRead([], 'Start'));
        $form = FormShape::update($this->sample(), ['settings' => ['schedule' => ['enabled' => true, 'start' => '2026-12-01 09:00', 'end' => '2026-12-24 17:00'], 'limit_entries' => ['enabled' => true, 'count' => 50, 'period' => 'day']]])['form'];
        $settings = FormShape::describeSettings($form);
        $this->assertSame('2026-12-24 17:00', $settings['schedule']['end']);
        $this->assertSame(['enabled' => true, 'count' => 50, 'period' => 'day', 'message' => ''], $settings['limit_entries']);
    }

    public function testSettingsChangeOnlyWhatIsGiven(): void
    {
        $form = $this->sample();
        $after = FormShape::update($form, ['settings' => ['honeypot' => false, 'require_login' => ['enabled' => true], 'save_and_continue' => ['enabled' => true]]])['form'];
        $this->assertFalse($after['enableHoneypot']);
        $this->assertTrue($after['requireLogin']);
        $this->assertSame(['enabled' => true, 'button' => ['type' => 'link', 'text' => 'Save and Continue Later']], $after['save']);
        $this->assertSame('Contact', $after['title']);
        $this->assertSame($form['fields'], $after['fields']);
    }

    public function testHtmlCleanerIsUsedForTextsThatMayHoldHtml(): void
    {
        $form = FormShape::create(['settings' => ['title' => 'H'], 'fields' => [['type' => 'html', 'content' => '<p>Hi</p><script>x</script>']]], 'strip_tags');
        $this->assertSame('Hix', $form['fields'][0]['content']);
    }

    public function testHashChangesWithTheForm(): void
    {
        $form = $this->sample();
        $this->assertSame(16, strlen(FormShape::hash($form)));
        $reordered = array_reverse($form, true);
        $this->assertSame(FormShape::hash($form), FormShape::hash($reordered), 'key order does not matter');
        $form['fields'][0]['label'] = 'Other';
        $this->assertNotSame(FormShape::hash($this->sample()), FormShape::hash($form));
    }

    /** @dataProvider refused */
    public function testRefused($input, string $needle, bool $create = true): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($needle);
        if ($create) {
            FormShape::create($input);
        } else {
            FormShape::update($this->sample(), $input);
        }
    }

    public function refused(): array
    {
        $f = function (array $fields, array $settings = ['title' => 'T']) {
            return ['settings' => $settings, 'fields' => $fields];
        };
        return [
            'no title' => [['settings' => [], 'fields' => [['type' => 'text', 'label' => 'A']]], 'settings.title is required'],
            'no fields' => [['settings' => ['title' => 'T'], 'fields' => []], 'at least one field'],
            'unknown type' => [$f([['type' => 'creditcard', 'label' => 'Card']]), 'is not supported'],
            'unknown key' => [$f([['type' => 'text', 'label' => 'A', 'colour' => 'red']]), 'unknown key "colour"'],
            'key of another type' => [$f([['type' => 'text', 'label' => 'A', 'choices' => ['x']]]), 'unknown key "choices"'],
            'no label' => [$f([['type' => 'text']]), 'needs a "label"'],
            'no choices' => [$f([['type' => 'select', 'label' => 'A']]), 'needs "choices"'],
            'duplicate choice' => [$f([['type' => 'radio', 'label' => 'A', 'choices' => ['x', 'x']]]), 'used twice'],
            'required on html' => [$f([['type' => 'html', 'content' => 'x', 'required' => true]]), 'unknown key "required"'],
            'bool as text' => [$f([['type' => 'text', 'label' => 'A', 'required' => 'yes']]), 'must be true or false'],
            'html in label' => [$f([['type' => 'text', 'label' => '<b>A</b>']]), 'may not contain HTML'],
            'bad enum' => [$f([['type' => 'date', 'label' => 'A', 'date_format' => 'iso']]), 'must be one of'],
            'min above max' => [$f([['type' => 'number', 'label' => 'A', 'min' => 5, 'max' => 2]]), 'min is larger than max'],
            'logic to unknown field' => [$f([['type' => 'text', 'label' => 'A', 'conditional_logic' => ['rules' => [['field_id' => 9, 'operator' => 'is', 'value' => 'x']]]]]), 'is not another field'],
            'logic to itself' => [$f([['type' => 'text', 'label' => 'A', 'conditional_logic' => ['rules' => [['field_id' => 1, 'operator' => 'is', 'value' => 'x']]]]]), 'is not another field'],
            'logic operator' => [$f([['type' => 'text', 'label' => 'A'], ['type' => 'text', 'label' => 'B', 'conditional_logic' => ['rules' => [['field_id' => 1, 'operator' => 'equals', 'value' => 'x']]]]]), 'operator must be one of'],
            'unknown setting' => [$f([['type' => 'text', 'label' => 'A']], ['title' => 'T', 'theme' => 'dark']), 'unknown key "theme"'],
            'limit without count' => [$f([['type' => 'text', 'label' => 'A']], ['title' => 'T', 'limit_entries' => ['enabled' => true]]), 'at least 1'],
            'schedule order' => [$f([['type' => 'text', 'label' => 'A']], ['title' => 'T', 'schedule' => ['enabled' => true, 'start' => '2026-05-02', 'end' => '2026-05-01']]), 'must be after'],
            'schedule format' => [$f([['type' => 'text', 'label' => 'A']], ['title' => 'T', 'schedule' => ['start' => '02/05/2026']]), 'YYYY-MM-DD HH:MM'],
            'update: unknown id' => [['fields' => [['id' => 99]]], 'does not exist in this form', false],
            'update: id twice' => [['fields' => [['id' => 1], ['id' => 1]]], 'listed twice', false],
            'update: type change' => [['fields' => [['id' => 1, 'type' => 'text'], ['id' => 2], ['id' => 3], ['id' => 4]]], 'cannot change because entries depend on it', false],
            'update: empty title' => [['settings' => ['title' => ' ']], 'may not be empty', false],
            'update: empty list' => [['fields' => []], 'at least one field', false],
        ];
    }
}
