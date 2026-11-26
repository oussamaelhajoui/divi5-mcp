<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\SeoRecord;
use Divi5Mcp\Seo\SeoReport;
use Divi5Mcp\Seo\SeoValue;
use PHPUnit\Framework\TestCase;

final class SeoReportTest extends TestCase
{
    const KEYS = ['post_id', 'saved', 'verified', 'stored_fields', 'unchanged_fields', 'not_stored_fields', 'restored_fields', 'unrestored_fields', 'other_columns_changed', 'created_record', 'warnings', 'notes', 'fields', 'summary'];

    private function record(): array
    {
        return ['title' => 'T', 'description' => 'D', 'focus_keyphrase' => 'tegels', 'additional_keyphrases' => ['a'], 'canonical_url' => '', 'og_title' => '', 'og_description' => '', 'og_image_url' => '', 'twitter_title' => '', 'twitter_description' => '', 'noindex' => false, 'nofollow' => false, 'robots_use_site_default' => true];
    }

    /** @param array<string, mixed> $r */
    private function assertShape(array $r): void
    {
        $this->assertSame(self::KEYS, array_keys($r));
        $this->assertIsInt($r['post_id']);
        $this->assertIsBool($r['saved']);
        $this->assertIsBool($r['verified']);
        $this->assertIsBool($r['created_record']);
        $this->assertIsString($r['summary']);
        foreach (['stored_fields', 'unchanged_fields', 'not_stored_fields', 'restored_fields', 'unrestored_fields', 'other_columns_changed', 'warnings', 'notes'] as $list) {
            $this->assertIsArray($r[$list]);
            $this->assertSame(array_values($r[$list]), $r[$list], $list . ' is a list');
        }
        $this->assertTrue(is_array($r['fields']) || $r['fields'] instanceof \stdClass);
        $this->assertStringStartsWith('{', (string) json_encode($r['fields']));
    }

    public function testAllStored(): void
    {
        $before = $this->record();
        $after = ['title' => 'Nieuw', 'description' => 'Nieuwe tekst'] + $before;
        $o = SeoRecord::outcome($before, $after, $after, ['title' => 'Nieuw', 'description' => 'Nieuwe tekst']);
        $r = SeoReport::result(5, $o, [], false, false, [], [], $after);

        $this->assertShape($r);
        $this->assertTrue($r['saved']);
        $this->assertTrue($r['verified']);
        $this->assertSame('Stored all 2 fields.', $r['summary']);
        $this->assertSame([], $r['warnings']);
    }

    public function testPartialSummaryNamesTheFieldAndReason(): void
    {
        $before = ['title' => ''] + $this->record();
        $after = ['description' => 'Nieuw', 'og_title' => 'O', 'twitter_title' => 'X'] + $before;
        $expected = ['title' => '#post_title #separator_sa #site_title', 'description' => 'Nieuw', 'og_title' => 'O', 'twitter_title' => 'X'];
        $o = SeoRecord::outcome($before, $after, $after, $expected);
        $r = SeoReport::result(5, $o, [], false, false, [], [], $after);

        $this->assertShape($r);
        $this->assertTrue($r['saved']);
        $this->assertFalse($r['verified']);
        $this->assertSame('Stored 3 of 4 fields; "title" was not stored (All in One SEO keeps a title equal to its default format empty, or rejected the text).', $r['summary']);
    }

    public function testNoneStoredReturnsInsteadOfThrowing(): void
    {
        $before = $this->record();
        $o = SeoRecord::outcome($before, $before, $before, ['canonical_url' => 'https://example.nl/x']);
        $r = SeoReport::result(5, $o, [], false, false, [], [], $before);

        $this->assertShape($r);
        $this->assertFalse($r['saved']);
        $this->assertFalse($r['verified']);
        $this->assertSame(SeoValue::HINT_DIFFERENT, $r['not_stored_fields'][0]['hint']);
        $this->assertSame('Stored 0 of 1 field; "canonical_url" was not stored (the stored value differs from what was sent).', $r['summary']);
    }

    public function testAlreadyEqual(): void
    {
        $before = $this->record();
        $o = SeoRecord::outcome($before, $before, $before, ['title' => 'T']);
        $r = SeoReport::result(5, $o, [], false, false, [], [], $before);

        $this->assertTrue($r['saved']);
        $this->assertTrue($r['verified']);
        $this->assertSame(['title'], $r['unchanged_fields']);
        $this->assertSame('Nothing needed to change: the field already had the requested value.', $r['summary']);
    }

    public function testUnexpectedChangeRestoredAndNotRestored(): void
    {
        $before = $this->record();
        $first = ['title' => 'Nieuw', 'canonical_url' => 'https://evil.example/', 'og_title' => 'weg'] + $before;
        $final = ['title' => 'Nieuw', 'og_title' => 'weg'] + $before;
        $o = SeoRecord::outcome($before, $first, $final, ['title' => 'Nieuw']);
        $r = SeoReport::result(5, $o, [], false, false, [], [], $final);

        $this->assertShape($r);
        $this->assertTrue($r['saved']);
        $this->assertFalse($r['verified']);
        $this->assertSame(['canonical_url'], $r['restored_fields']);
        $this->assertSame('og_title', $r['unrestored_fields'][0]['field']);
        $this->assertSame('Stored the 1 field; "canonical_url" changed unexpectedly and was put back; "og_title" changed unexpectedly and could not be put back.', $r['summary']);
        $this->assertCount(2, $r['warnings']);
    }

    public function testRestoreSaveIntroducedChangeMakesVerifiedFalse(): void
    {
        $before = $this->record();
        $first = ['title' => 'Nieuw', 'canonical_url' => 'https://evil.example/'] + $before;
        $final = ['title' => 'Nieuw', 'description' => 'kapot'] + $before;
        $r = SeoReport::result(5, SeoRecord::outcome($before, $first, $final, ['title' => 'Nieuw']), [], false, false, [], [], $final);

        $this->assertFalse($r['verified']);
        $this->assertSame('description', $r['unrestored_fields'][0]['field']);
        $this->assertStringContainsString('"description" changed unexpectedly and could not be put back', $r['summary']);
    }

    public function testOtherColumnsChangedMakesVerifiedFalse(): void
    {
        $before = $this->record();
        $after = ['title' => 'Nieuw'] + $before;
        $other = SeoReport::otherColumns(['schema' => '{}', 'priority' => '"0.5"'], ['schema' => '{"x":1}', 'priority' => '"0.5"'], true);
        $this->assertSame(['schema'], $other);

        $r = SeoReport::result(5, SeoRecord::outcome($before, $after, $after, ['title' => 'Nieuw']), $other, false, false, [], [], $after);
        $this->assertShape($r);
        $this->assertTrue($r['saved']);
        $this->assertFalse($r['verified']);
        $this->assertSame(['schema'], $r['other_columns_changed']);
        $this->assertSame('Stored the 1 field; other All in One SEO columns changed (schema).', $r['summary']);
    }

    public function testCreatedRecordRaisesNoOtherColumnsAlarm(): void
    {
        $other = SeoReport::otherColumns([], ['schema' => '{}', 'priority' => '"0.5"'], false);
        $this->assertSame([], $other);

        $before = $this->record();
        $after = ['title' => 'Nieuw'] + $before;
        $r = SeoReport::result(5, SeoRecord::outcome($before, $after, $after, ['title' => 'Nieuw']), $other, true, false, [], [], $after);
        $this->assertShape($r);
        $this->assertTrue($r['created_record']);
        $this->assertTrue($r['verified']);
        $this->assertSame([], $r['other_columns_changed']);
        $this->assertSame([SeoReport::NOTE_CREATED], $r['notes']);
    }

    public function testRobotsSideEffectIsANoteNotAField(): void
    {
        $before = $this->record();
        $after = ['noindex' => true, 'robots_use_site_default' => false] + $before;
        $o = SeoRecord::outcome($before, $after, $after, ['noindex' => true], ['robots_use_site_default' => false]);
        $r = SeoReport::result(5, $o, [], false, true, [], [], $after);

        $this->assertSame(['noindex'], $r['stored_fields']);
        $this->assertSame([SeoReport::NOTE_ROBOTS_DEFAULT], $r['notes']);
        $this->assertTrue($r['verified']);
        $this->assertSame('Stored the 1 field.', $r['summary']);
    }

    public function testRobotsNoteOnlyWhenTheSideEffectWasStored(): void
    {
        $before = $this->record();
        $after = ['noindex' => true] + $before; // the site default stayed on
        $o = SeoRecord::outcome($before, $after, $after, ['noindex' => true], ['robots_use_site_default' => false]);
        $r = SeoReport::result(5, $o, [], false, true, [], [], $after);

        $this->assertNotContains(SeoReport::NOTE_ROBOTS_DEFAULT, $r['notes']);
        $this->assertFalse($r['verified']);
        $this->assertStringContainsString('could not be switched off', implode(' ', $r['warnings']));
    }

    public function testReadBackFailureShape(): void
    {
        $r = SeoReport::readBackFailed(5, true, ['All in One SEO returned an unexpected result from the save; the read-back is what counts.'], []);

        $this->assertShape($r);
        $this->assertFalse($r['saved']);
        $this->assertFalse($r['verified']);
        $this->assertInstanceOf(\stdClass::class, $r['fields']);
        $this->assertSame('{}', json_encode($r['fields']));
        $this->assertContains(SeoReport::WARNING_READBACK, $r['warnings']);
        $this->assertCount(2, $r['warnings']);
        $this->assertContains(SeoReport::NOTE_CREATED, $r['notes']);
        $this->assertNotContains(SeoReport::NOTE_ROBOTS_DEFAULT, $r['notes']);
        $this->assertSame([SeoReport::NOTE_CREATED], $r['notes']);
        $this->assertTrue($r['created_record']);
    }
}
