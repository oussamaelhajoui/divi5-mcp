<?php
namespace Divi5Mcp\Seo;

/**
 * Pure builder of the set_seo answer. Every outcome (all stored, partly
 * stored, nothing stored, read-back failed) has the same keys with the same
 * types, and a one-sentence summary generated from the lists.
 */
final class SeoReport
{
    const NOTE_ROBOTS_DEFAULT = 'Set "use site default robots" to off so the noindex/nofollow choice takes effect.';
    const NOTE_CREATED = 'This post had no All in One SEO record yet, so one was created with this save; its other columns had no earlier values to compare with.';
    const WARNING_READBACK = 'The result could not be read back, so it is unknown what was stored (saved is false only because nothing could be confirmed). Call get_seo to check what is stored.';

    /**
     * Raw model columns (outside SeoRecord::KEYS) whose value changed. A record
     * that did not exist before has nothing to compare with: none are reported.
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return string[]
     */
    public static function otherColumns(array $before, array $after, bool $existed): array
    {
        if (!$existed) {
            return [];
        }
        $changed = [];
        foreach ($before as $name => $value) {
            if (array_key_exists($name, $after) && $after[$name] !== $value) {
                $changed[] = (string) $name;
            }
        }
        foreach ($after as $name => $value) {
            if (!array_key_exists($name, $before)) {
                $changed[] = (string) $name;
            }
        }
        return $changed;
    }

    /**
     * @param array<string, mixed> $outcome SeoRecord::outcome()
     * @param string[] $otherColumns
     * @param bool $robotsSideEffect "use site default robots" was switched off along with noindex/nofollow
     * @param string[] $warnings warnings gathered while saving
     * @param string[] $notes
     * @param array<string, mixed> $fields record after everything
     * @param string $plugin name of the SEO plugin that stores the record
     * @return array<string, mixed>
     */
    public static function result(int $postId, array $outcome, array $otherColumns, bool $created, bool $robotsSideEffect, array $warnings, array $notes, array $fields, string $plugin = 'All in One SEO'): array
    {
        if ($robotsSideEffect && !in_array('robots_use_site_default', $outcome['side_effects_not_stored'], true)) {
            $notes[] = self::NOTE_ROBOTS_DEFAULT;
        }
        if ($created) {
            $notes[] = str_replace('All in One SEO', $plugin, self::NOTE_CREATED);
        }
        $unrestoredNames = array_map(static function (array $f): string {
            return $f['field'];
        }, $outcome['unrestored_fields']);
        if (count($outcome['restored_fields']) > 0) {
            $warnings[] = $plugin . ' changed field(s) that were not part of this change and they were put back: ' . implode(', ', $outcome['restored_fields']) . '.';
        }
        if (count($unrestoredNames) > 0) {
            $warnings[] = 'Field(s) that were not part of this change now differ from before and could not be put back: ' . implode(', ', $unrestoredNames) . ' (see unrestored_fields). Check them with get_seo.';
        }
        if (in_array('robots_use_site_default', $outcome['side_effects_not_stored'], true)) {
            $warnings[] = '"Use site default robots" could not be switched off, so the noindex/nofollow choice may not take effect.';
        }
        if (count($otherColumns) > 0) {
            $warnings[] = 'Other ' . $plugin . ' columns changed during the save (' . implode(', ', $otherColumns) . '). They are not readable through this tool and were not restored; check the page in the ' . $plugin . ' editor.';
        }
        return [
            'post_id' => $postId,
            'saved' => (bool) $outcome['saved'],
            'verified' => (bool) $outcome['verified'] && count($otherColumns) === 0,
            'stored_fields' => array_values($outcome['stored_fields']),
            'unchanged_fields' => array_values($outcome['unchanged_fields']),
            'not_stored_fields' => array_values($outcome['not_stored_fields']),
            'restored_fields' => array_values($outcome['restored_fields']),
            'unrestored_fields' => array_values($outcome['unrestored_fields']),
            'other_columns_changed' => array_values($otherColumns),
            'created_record' => $created,
            'warnings' => array_values($warnings),
            'notes' => array_values($notes),
            'fields' => count($fields) > 0 ? $fields : new \stdClass(),
            'summary' => self::summary($outcome, $otherColumns, $plugin),
        ];
    }

    /**
     * The answer when the record could not be read back after the save.
     *
     * @param string[] $warnings
     * @param string[] $notes
     * @return array<string, mixed>
     */
    public static function readBackFailed(int $postId, bool $created, array $warnings, array $notes): array
    {
        if ($created) {
            $notes[] = self::NOTE_CREATED;
        }
        $warnings[] = self::WARNING_READBACK;
        return [
            'post_id' => $postId,
            'saved' => false,
            'verified' => false,
            'stored_fields' => [],
            'unchanged_fields' => [],
            'not_stored_fields' => [],
            'restored_fields' => [],
            'unrestored_fields' => [],
            'other_columns_changed' => [],
            'created_record' => $created,
            'warnings' => array_values($warnings),
            'notes' => array_values($notes),
            'fields' => new \stdClass(),
            'summary' => 'The save was sent, but the record could not be read back, so it is unknown what was stored; call get_seo to check.',
        ];
    }

    /**
     * One sentence stating what happened, built only from the lists.
     *
     * @param array<string, mixed> $outcome SeoRecord::outcome()
     * @param string[] $otherColumns
     */
    public static function summary(array $outcome, array $otherColumns, string $plugin = 'All in One SEO'): string
    {
        $stored = count($outcome['stored_fields']);
        $unchanged = $outcome['unchanged_fields'];
        $notStored = $outcome['not_stored_fields'];
        $total = $stored + count($unchanged) + count($notStored);

        $parts = [];
        if (count($notStored) === 0 && count($unchanged) === 0) {
            $parts[] = $total === 1 ? 'Stored the 1 field' : sprintf('Stored all %d fields', $total);
        } elseif (count($notStored) === 0 && $stored === 0) {
            $parts[] = $total === 1 ? 'Nothing needed to change: the field already had the requested value' : sprintf('Nothing needed to change: all %d fields already had the requested value', $total);
        } else {
            $parts[] = sprintf('Stored %d of %d field%s', $stored, $total, $total === 1 ? '' : 's');
            if (count($unchanged) > 0) {
                $parts[] = self::names($unchanged) . ' already had the requested value';
            }
        }
        foreach ($notStored as $f) {
            $parts[] = sprintf('"%s" was not stored (%s)', $f['field'], self::reason($f, $plugin));
        }
        if (in_array('robots_use_site_default', $outcome['side_effects_not_stored'], true)) {
            $parts[] = '"use site default robots" could not be switched off, so noindex/nofollow may not take effect';
        }
        if (count($outcome['restored_fields']) > 0) {
            $parts[] = self::names($outcome['restored_fields']) . ' changed unexpectedly and ' . (count($outcome['restored_fields']) === 1 ? 'was' : 'were') . ' put back';
        }
        if (count($outcome['unrestored_fields']) > 0) {
            $names = array_map(static function (array $f): string {
                return $f['field'];
            }, $outcome['unrestored_fields']);
            $parts[] = self::names($names) . ' changed unexpectedly and could not be put back';
        }
        if (count($otherColumns) > 0) {
            $parts[] = 'other ' . $plugin . ' columns changed (' . implode(', ', $otherColumns) . ')';
        }
        return implode('; ', $parts) . '.';
    }

    /** @param array<string, mixed> $f a not_stored_fields entry */
    private static function reason(array $f, string $plugin): string
    {
        if ($f['hint'] === SeoValue::HINT_DEFAULT_FORMAT) {
            return sprintf('%s keeps a %s equal to its default format empty, or rejected the text', $plugin, str_replace('_', ' ', $f['field']));
        }
        return 'the stored value differs from what was sent';
    }

    /** @param string[] $names */
    private static function names(array $names): string
    {
        return implode(', ', array_map(static function ($n): string {
            return '"' . $n . '"';
        }, $names));
    }
}
