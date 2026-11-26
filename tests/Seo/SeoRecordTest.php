<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\SeoRecord;
use Divi5Mcp\Seo\SeoValue;
use PHPUnit\Framework\TestCase;

final class SeoRecordTest extends TestCase
{
    private function record(): array
    {
        return ['title' => 'T', 'description' => 'D', 'focus_keyphrase' => 'tegels', 'additional_keyphrases' => ['a'], 'canonical_url' => '', 'og_title' => '', 'og_description' => '', 'og_image_url' => '', 'twitter_title' => '', 'twitter_description' => '', 'noindex' => false, 'nofollow' => false, 'robots_use_site_default' => true];
    }

    public function testMergeKeepsFocusScoreWhenPhraseUnchanged(): void
    {
        $existing = ['focus' => ['keyphrase' => 'tegels', 'score' => 80, 'analysis' => ['x' => 1]], 'extra' => 'keep'];
        $merged = SeoRecord::mergeKeyphrases($existing, 'tegels', null);

        $this->assertSame(80, $merged['focus']['score']);
        $this->assertSame('keep', $merged['extra']);
    }

    public function testMergeDropsFocusScoreAndAnalysisWhenPhraseChanges(): void
    {
        $existing = ['focus' => ['keyphrase' => 'tegels', 'score' => 80, 'analysis' => ['x' => 1]], 'additional' => [['keyphrase' => 'a', 'score' => 5]]];
        $merged = SeoRecord::mergeKeyphrases($existing, 'badkamer', null);

        $this->assertSame(['keyphrase' => 'badkamer'], $merged['focus']);
        $this->assertSame($existing['additional'], $merged['additional']); // untouched when not passed
    }

    public function testMergeAdditionalKeepsKnownEntriesAndAddsNewOnes(): void
    {
        $existing = ['focus' => ['keyphrase' => 'x'], 'additional' => [['keyphrase' => 'a', 'score' => 5]]];
        $merged = SeoRecord::mergeKeyphrases($existing, null, ['A', 'b']);

        $this->assertSame(5, $merged['additional'][0]['score']);
        $this->assertSame('A', $merged['additional'][0]['keyphrase']);
        $this->assertSame(0, $merged['additional'][1]['score']);
        $this->assertSame(['keyphrase' => 'x'], $merged['focus']);
        $this->assertSame([], SeoRecord::mergeKeyphrases($existing, null, [])['additional']);
    }

    public function testMergeOnEmptyExistingBuildsStructure(): void
    {
        $merged = SeoRecord::mergeKeyphrases([], 'tegels', ['b']);

        $this->assertSame('tegels', $merged['focus']['keyphrase']);
        $this->assertSame('b', $merged['additional'][0]['keyphrase']);
    }

    public function testCompareFindsUnexpectedChangesAndFieldsThatDidNotStick(): void
    {
        $before = $this->record();
        $after = $before;
        $after['title'] = 'Nieuw';
        $after['og_title'] = 'Gewist?';   // not passed, changed
        $after['description'] = 'Anders'; // passed, but differs
        $result = SeoRecord::compare($before, $after, ['title' => 'Nieuw', 'description' => 'Verwacht']);

        $this->assertSame(['og_title'], $result['unexpected']);
        $this->assertSame(['description'], $result['not_stuck']);
    }

    public function testCompareIsCleanWhenOnlyPassedFieldsChanged(): void
    {
        $before = $this->record();
        $after = $before;
        $after['noindex'] = true;
        $after['robots_use_site_default'] = false;
        $result = SeoRecord::compare($before, $after, ['noindex' => true, 'robots_use_site_default' => false]);

        $this->assertSame([], $result['unexpected']);
        $this->assertSame([], $result['not_stuck']);
    }

    public function testRestoreDataMapsKeysBackToSavePostFields(): void
    {
        $record = $this->record();
        $record['canonical_url'] = 'https://example.nl/x';
        $record['og_image_url'] = 'https://example.nl/i.jpg';
        $kp = ['focus' => ['keyphrase' => 'tegels', 'score' => 80]];
        $data = SeoRecord::restoreData($record, $kp, ['title', 'canonical_url', 'og_image_url', 'robots_use_site_default', 'focus_keyphrase']);

        $this->assertSame('T', $data['title']);
        $this->assertSame('https://example.nl/x', $data['canonicalUrl']);
        $this->assertSame('custom_image', $data['og_image_type']);
        $this->assertSame('https://example.nl/i.jpg', $data['og_image_custom_url']);
        $this->assertTrue($data['default']);
        $this->assertSame($kp, $data['keyphrases']);
        $this->assertSame('tegels', $data['focus_keyword']);
        $this->assertArrayNotHasKey('description', $data);
    }

    public function testRestoreAfterFocusChangeKeepsTheNewFocusAndRestoresAdditional(): void
    {
        $before = $this->record();
        $before['focus_keyphrase'] = 'oud';
        $before['additional_keyphrases'] = ['a'];
        $beforeKp = ['focus' => ['keyphrase' => 'oud', 'score' => 70], 'additional' => [['keyphrase' => 'a', 'score' => 3]]];
        $expected = ['focus_keyphrase' => 'nieuw'];
        $intended = SeoRecord::mergeKeyphrases($beforeKp, 'nieuw', null);

        // AIOSEO changed additional_keyphrases unexpectedly.
        $after = SeoRecord::expectedRecord($before, $expected);
        $after['additional_keyphrases'] = ['kapot'];
        $diff = SeoRecord::compare($before, $after + $before, $expected);
        $this->assertSame(['additional_keyphrases'], $diff['unexpected']);

        $data = SeoRecord::restoreData(SeoRecord::expectedRecord($before, $expected), $intended, $diff['unexpected']);

        $this->assertSame('nieuw', $data['focus_keyword']);
        $this->assertSame('nieuw', $data['keyphrases']['focus']['keyphrase']);
        $this->assertArrayNotHasKey('score', $data['keyphrases']['focus']);
        $this->assertSame('a', $data['keyphrases']['additional'][0]['keyphrase']);
    }

    public function testRestoreAfterAdditionalChangeKeepsTheNewAdditionalAndRestoresFocus(): void
    {
        $before = $this->record();
        $before['focus_keyphrase'] = 'oud';
        $beforeKp = ['focus' => ['keyphrase' => 'oud', 'score' => 70]];
        $expected = ['additional_keyphrases' => ['x', 'y']];
        $intended = SeoRecord::mergeKeyphrases($beforeKp, null, ['x', 'y']);

        // AIOSEO changed the focus phrase unexpectedly.
        $afterRecord = SeoRecord::expectedRecord($before, $expected);
        $afterRecord['focus_keyphrase'] = 'weg';
        $diff = SeoRecord::compare($before, $afterRecord, $expected);
        $this->assertSame(['focus_keyphrase'], $diff['unexpected']);

        $data = SeoRecord::restoreData(SeoRecord::expectedRecord($before, $expected), $intended, $diff['unexpected']);

        $this->assertSame('oud', $data['focus_keyword']);
        $this->assertSame(70, $data['keyphrases']['focus']['score']);
        $this->assertSame(['x', 'y'], array_column($data['keyphrases']['additional'], 'keyphrase'));
    }

    public function testRestoreOnlyContainsTheUnexpectedKeyNotThePassedOne(): void
    {
        $before = $this->record();
        $expected = ['title' => 'Nieuw'];
        $afterRecord = SeoRecord::expectedRecord($before, $expected);
        $afterRecord['canonical_url'] = 'https://evil.example/';
        $diff = SeoRecord::compare($before, $afterRecord, $expected);

        $data = SeoRecord::restoreData(SeoRecord::expectedRecord($before, $expected), [], $diff['unexpected']);

        $this->assertSame(['canonicalUrl' => ''], $data);
    }

    public function testOutcomeAllStored(): void
    {
        $before = $this->record();
        $after = ['title' => 'Nieuw', 'noindex' => true] + $before;
        $o = SeoRecord::outcome($before, $after, $after, ['title' => 'Nieuw', 'noindex' => true]);

        $this->assertSame(['title', 'noindex'], $o['stored_fields']);
        $this->assertTrue($o['saved']);
        $this->assertTrue($o['verified']);
        $this->assertSame([], $o['not_stored_fields']);
    }

    public function testOutcomePartialListsWhatDidNotStick(): void
    {
        $before = $this->record();
        $after = ['title' => 'Nieuw'] + $before;
        $o = SeoRecord::outcome($before, $after, $after, ['title' => 'Nieuw', 'description' => 'Gewenst']);

        $this->assertSame(['title'], $o['stored_fields']);
        $this->assertSame([['field' => 'description', 'sent' => 'Gewenst', 'stored' => 'D', 'hint' => SeoValue::HINT_DIFFERENT]], $o['not_stored_fields']);
        $this->assertTrue($o['saved']);
        $this->assertFalse($o['verified']);
    }

    public function testOutcomeNoneStoredIsNotSavedAndHasHints(): void
    {
        $before = $this->record();
        $o = SeoRecord::outcome($before, $before, $before, ['title' => 'Nieuw', 'description' => 'X']);

        $this->assertFalse($o['saved']);
        $this->assertFalse($o['verified']);
        $this->assertSame([], $o['stored_fields']);
        $this->assertCount(2, $o['not_stored_fields']);
        $this->assertSame(SeoValue::HINT_DIFFERENT, $o['not_stored_fields'][0]['hint']);
    }

    public function testOutcomeDefaultFormatTitleStoredEmptyGetsHint(): void
    {
        $before = ['title' => ''] + $this->record();
        $o = SeoRecord::outcome($before, $before, $before, ['title' => '#post_title #separator_sa #site_title']);

        $this->assertFalse($o['saved']);
        $this->assertSame('title', $o['not_stored_fields'][0]['field']);
        $this->assertSame('', $o['not_stored_fields'][0]['stored']);
        $this->assertSame(SeoValue::HINT_DEFAULT_FORMAT, $o['not_stored_fields'][0]['hint']);
    }

    public function testOutcomeTreatsNormalisedValuesAsStored(): void
    {
        $before = $this->record();
        $final = ['canonical_url' => 'https://example.nl/pagina/', 'og_image_url' => 'HTTPS://Example.nl/a%20b.jpg', 'title' => 'Tegels &amp;  badkamer ', 'additional_keyphrases' => [' x ', 'y&#039;s']] + $before;
        $expected = ['canonical_url' => 'https://example.nl/pagina', 'og_image_url' => 'https://example.nl/a b.jpg', 'title' => 'Tegels & badkamer', 'additional_keyphrases' => ['x', "y's"]];
        $o = SeoRecord::outcome($before, $final, $final, $expected);

        $this->assertSame([], $o['not_stored_fields']);
        $this->assertSame(['canonical_url', 'og_image_url', 'title', 'additional_keyphrases'], $o['stored_fields']);
        $this->assertTrue($o['verified']);
    }

    public function testOutcomeChangeIntroducedByTheRestoreIsUnrestored(): void
    {
        $before = $this->record();
        $first = ['title' => 'Nieuw', 'canonical_url' => 'https://evil.example/'] + $before;
        $final = ['title' => 'Nieuw', 'og_title' => 'Door restore'] + $before; // canonical back, og_title broken by the restore save
        $o = SeoRecord::outcome($before, $first, $final, ['title' => 'Nieuw']);

        $this->assertSame(['canonical_url'], $o['restored_fields']);
        $this->assertSame([['field' => 'og_title', 'before' => '', 'now' => 'Door restore']], $o['unrestored_fields']);
        $this->assertTrue($o['saved']);
        $this->assertFalse($o['verified']);
    }

    public function testOutcomeRobotsSideEffectIsNotACallerField(): void
    {
        $before = $this->record();
        $final = ['noindex' => true, 'robots_use_site_default' => false] + $before;
        $o = SeoRecord::outcome($before, $final, $final, ['noindex' => true], ['robots_use_site_default' => false]);

        $this->assertSame(['noindex'], $o['stored_fields']);
        $this->assertSame([], $o['unrestored_fields']);
        $this->assertSame([], $o['side_effects_not_stored']);
        $this->assertTrue($o['verified']);

        $stuck = ['noindex' => true] + $before; // the site default stayed on
        $o2 = SeoRecord::outcome($before, $stuck, $stuck, ['noindex' => true], ['robots_use_site_default' => false]);
        $this->assertSame(['noindex'], $o2['stored_fields']);
        $this->assertSame(['robots_use_site_default'], $o2['side_effects_not_stored']);
        $this->assertFalse($o2['verified']);
    }

    public function testOutcomeRobotsDefaultChangedWithoutNoindexIsUnexpected(): void
    {
        $before = $this->record();
        $first = ['title' => 'Nieuw', 'robots_use_site_default' => false] + $before;
        $o = SeoRecord::outcome($before, $first, $first, ['title' => 'Nieuw']);

        $this->assertSame('robots_use_site_default', $o['unrestored_fields'][0]['field']);
        $this->assertFalse($o['verified']);
    }

    public function testOutcomeAlreadyEqualValuesAreSavedAndUnchanged(): void
    {
        $before = $this->record();
        $o = SeoRecord::outcome($before, $before, $before, ['title' => 'T']);

        $this->assertSame(['title'], $o['unchanged_fields']);
        $this->assertSame([], $o['stored_fields']);
        $this->assertTrue($o['saved']);
        $this->assertTrue($o['verified']);

        $mixed = SeoRecord::outcome($before, $before, $before, ['title' => 'T', 'description' => 'Anders']);
        $this->assertFalse($mixed['saved']);
    }

    public function testOutcomeUnexpectedChangeThatWasRestored(): void
    {
        $before = $this->record();
        $first = ['title' => 'Nieuw', 'canonical_url' => 'https://evil.example/'] + $before;
        $final = ['title' => 'Nieuw'] + $before;
        $o = SeoRecord::outcome($before, $first, $final, ['title' => 'Nieuw']);

        $this->assertSame(['canonical_url'], $o['restored_fields']);
        $this->assertSame([], $o['unrestored_fields']);
        $this->assertTrue($o['verified']);
    }

    public function testOutcomeUnexpectedChangeThatCouldNotBeRestored(): void
    {
        $before = $this->record();
        $first = ['title' => 'Nieuw', 'canonical_url' => 'https://evil.example/'] + $before;
        $o = SeoRecord::outcome($before, $first, $first, ['title' => 'Nieuw']);

        $this->assertSame([['field' => 'canonical_url', 'before' => '', 'now' => 'https://evil.example/']], $o['unrestored_fields']);
        $this->assertSame([], $o['restored_fields']);
        $this->assertTrue($o['saved']);
        $this->assertFalse($o['verified']);
    }
}
