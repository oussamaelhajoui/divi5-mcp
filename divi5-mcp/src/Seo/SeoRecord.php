<?php
namespace Divi5Mcp\Seo;

/**
 * Pure helpers for writing All in One SEO data safely: merging keyphrases,
 * comparing a record before and after a save, and building the data needed
 * to put back fields that changed although nobody asked for it.
 */
final class SeoRecord
{
    /** Keys of the record SeoStore reads, that a save is verified against. */
    const KEYS = ['title', 'description', 'focus_keyphrase', 'additional_keyphrases', 'canonical_url', 'og_title', 'og_description', 'og_image_url', 'twitter_title', 'twitter_description', 'noindex', 'nofollow', 'robots_use_site_default'];

    /**
     * Overlays the focus keyphrase and/or the additional list onto the existing
     * keyphrases structure, keeping everything else. When the focus phrase
     * changes, its score and analysis belong to the old phrase and are dropped;
     * when it is unchanged they stay. Additional entries keep their score and
     * analysis when the same phrase stays in the list.
     *
     * @param array<string, mixed> $existing
     * @param string[]|null $additional
     * @return array<string, mixed>
     */
    public static function mergeKeyphrases(array $existing, ?string $focus, ?array $additional): array
    {
        $result = $existing;
        if ($focus !== null) {
            $old = isset($existing['focus']) && is_array($existing['focus']) ? $existing['focus'] : [];
            $oldPhrase = isset($old['keyphrase']) && is_string($old['keyphrase']) ? $old['keyphrase'] : '';
            if (trim($oldPhrase) === trim($focus)) {
                $old['keyphrase'] = $focus;
                $result['focus'] = $old;
            } else {
                unset($old['score'], $old['analysis']);
                $old['keyphrase'] = $focus;
                $result['focus'] = $old;
            }
        }
        if ($additional !== null) {
            $byPhrase = [];
            if (isset($existing['additional']) && is_array($existing['additional'])) {
                foreach ($existing['additional'] as $item) {
                    if (is_array($item) && isset($item['keyphrase']) && is_string($item['keyphrase'])) {
                        $byPhrase[Str::lower(trim($item['keyphrase']))] = $item;
                    }
                }
            }
            $list = [];
            foreach ($additional as $phrase) {
                $key = Str::lower(trim($phrase));
                if (isset($byPhrase[$key])) {
                    $entry = $byPhrase[$key];
                    $entry['keyphrase'] = $phrase;
                    $list[] = $entry;
                } else {
                    $list[] = ['keyphrase' => $phrase, 'score' => 0, 'analysis' => new \stdClass()];
                }
            }
            $result['additional'] = $list;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $before fields before the save (SeoStore::read() shape)
     * @param array<string, mixed> $after fields after the save
     * @param array<string, mixed> $expected key => value that was sent (the keys that were meant to change)
     * @return array{unexpected: string[], not_stuck: string[]} unexpected = keys that were not passed but changed; not_stuck = passed keys whose stored value differs from what was sent
     */
    public static function compare(array $before, array $after, array $expected): array
    {
        $unexpected = [];
        $notStuck = [];
        foreach (self::KEYS as $key) {
            $b = array_key_exists($key, $before) ? $before[$key] : null;
            $a = array_key_exists($key, $after) ? $after[$key] : null;
            if (array_key_exists($key, $expected)) {
                if (self::norm($a) !== self::norm($expected[$key])) {
                    $notStuck[] = $key;
                }
            } elseif (self::norm($a) !== self::norm($b)) {
                $unexpected[] = $key;
            }
        }
        return ['unexpected' => $unexpected, 'not_stuck' => $notStuck];
    }

    /**
     * The record as it should be after a save that did what the caller asked:
     * the snapshot with the caller's fields applied.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $expected
     * @return array<string, mixed>
     */
    public static function expectedRecord(array $before, array $expected): array
    {
        return $expected + $before;
    }

    /**
     * savePost data that puts the given (unexpectedly changed) keys back to
     * their values in the expected record. It never contains a field the
     * caller passed: those keys are not "unexpected". Keyphrases are sent as
     * the intended structure (the old structure with the caller's focus and
     * additional applied), so a restore cannot bring back an old focus phrase.
     *
     * @param array<string, mixed> $expectedRecord see expectedRecord()
     * @param array<string, mixed> $intendedKeyphrases full keyphrases structure that was meant to be stored
     * @param string[] $keys
     * @return array<string, mixed>
     */
    public static function restoreData(array $expectedRecord, array $intendedKeyphrases, array $keys): array
    {
        $direct = ['title' => 'title', 'description' => 'description', 'og_title' => 'og_title', 'og_description' => 'og_description', 'twitter_title' => 'twitter_title', 'twitter_description' => 'twitter_description', 'noindex' => 'noindex', 'nofollow' => 'nofollow', 'robots_use_site_default' => 'default'];
        $data = [];
        foreach ($keys as $key) {
            $value = array_key_exists($key, $expectedRecord) ? $expectedRecord[$key] : null;
            if (isset($direct[$key])) {
                $data[$direct[$key]] = $value;
            } elseif ($key === 'canonical_url') {
                $data['canonicalUrl'] = (string) $value;
            } elseif ($key === 'og_image_url') {
                $data['og_image_custom_url'] = (string) $value;
                $data['og_image_type'] = (string) $value === '' ? 'default' : 'custom_image';
            } elseif ($key === 'focus_keyphrase' || $key === 'additional_keyphrases') {
                $data['keyphrases'] = $intendedKeyphrases;
                $data['focus_keyword'] = isset($expectedRecord['focus_keyphrase']) ? (string) $expectedRecord['focus_keyphrase'] : '';
            }
        }
        return $data;
    }

    /**
     * Classifies what a save did, from the record before it, right after it,
     * and after an optional restore.
     *
     * - stored_fields: passed fields whose stored value now equals what was sent (SeoValue::equals) and that changed;
     * - unchanged_fields: passed fields that already had the requested value;
     * - not_stored_fields: passed fields that did not stick, each {field, sent, stored, hint};
     * - restored_fields: fields that were not passed, changed right after the save and are back at their old value;
     * - unrestored_fields: fields that were not passed whose FINAL value differs from BEFORE (also when only
     *   the restore save changed them), each {field, before, now};
     * - side_effects_not_stored: keys written only as a side effect (see $sideEffects) that did not stick;
     * - saved: at least one passed field is stored, or nothing is not stored and every passed field already had the requested value;
     * - verified: nothing in not_stored_fields, unrestored_fields or side_effects_not_stored.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $first record right after the save
     * @param array<string, mixed> $final record after the restore (the same as $first without a restore)
     * @param array<string, mixed> $expected key => value the caller passed
     * @param array<string, mixed> $sideEffects key => value written along with the caller's fields (not a caller field)
     * @return array{saved: bool, verified: bool, stored_fields: string[], unchanged_fields: string[], not_stored_fields: array<int, array{field: string, sent: mixed, stored: mixed, hint: string}>, restored_fields: string[], unrestored_fields: array<int, array{field: string, before: mixed, now: mixed}>, side_effects_not_stored: string[]}
     */
    public static function outcome(array $before, array $first, array $final, array $expected, array $sideEffects = []): array
    {
        $stored = [];
        $unchanged = [];
        $notStored = [];
        foreach ($expected as $key => $sent) {
            $key = (string) $key;
            $now = self::at($final, $key);
            if (!SeoValue::equals($key, $sent, $now)) {
                $notStored[] = ['field' => $key, 'sent' => $sent, 'stored' => $now, 'hint' => SeoValue::hint($key, $sent, $now)];
            } elseif (SeoValue::equals($key, $sent, self::at($before, $key))) {
                $unchanged[] = $key;
            } else {
                $stored[] = $key;
            }
        }
        $sideNotStored = [];
        foreach ($sideEffects as $key => $sent) {
            $key = (string) $key;
            if (!array_key_exists($key, $expected) && !SeoValue::equals($key, $sent, self::at($final, $key))) {
                $sideNotStored[] = $key;
            }
        }
        $restored = [];
        $unrestored = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $expected) || array_key_exists($key, $sideEffects)) {
                continue;
            }
            $b = self::at($before, $key);
            $now = self::at($final, $key);
            if (self::norm($now) !== self::norm($b)) {
                $unrestored[] = ['field' => $key, 'before' => $b, 'now' => $now];
            } elseif (self::norm(self::at($first, $key)) !== self::norm($b)) {
                $restored[] = $key;
            }
        }
        return [
            'saved' => count($stored) > 0 || (count($notStored) === 0 && count($unchanged) > 0),
            'verified' => count($notStored) === 0 && count($unrestored) === 0 && count($sideNotStored) === 0,
            'stored_fields' => $stored,
            'unchanged_fields' => $unchanged,
            'not_stored_fields' => $notStored,
            'restored_fields' => $restored,
            'unrestored_fields' => $unrestored,
            'side_effects_not_stored' => $sideNotStored,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return mixed
     */
    private static function at(array $record, string $key)
    {
        return array_key_exists($key, $record) ? $record[$key] : null;
    }

    /** @param mixed $value */
    public static function norm($value): string
    {
        if (is_array($value)) {
            return implode("\n", array_map(static function ($v): string {
                return is_scalar($v) ? trim((string) $v) : '';
            }, $value));
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return $value === null ? '' : trim((string) $value);
    }
}
