<?php
namespace Divi5Mcp\Seo;

/**
 * Shared rules for the closed lists of SEO plugin settings (YoastSettingsCatalog, RankMathSettingsCatalog): value
 * validation per type, comparing a stored value with what was sent, the answer shape and the state hash. Pure.
 *
 * A catalogue is key => definition. Definition keys: group, type, what, and optionally: allowed (enum / list),
 * min, max (int: range; text: length), rec (recommended value for a local-business Divi site; absent = it depends
 * on the site), why (reason for rec, or what to fill in), risk (RISK_*), plus whatever the plugin's driver needs.
 */
final class SettingsCatalog
{
    const BOOL = 'bool';
    const TEXT = 'text';
    const TEXTAREA = 'textarea';
    const URL = 'url';
    const INT = 'int';
    const ENUM = 'enum';
    const ID = 'id';
    const LIST = 'list';
    const URL_LIST = 'url_list';
    const ID_LIST = 'id_list';
    const HANDLE = 'handle';
    const CODE = 'code';

    const RISK_SAFE = 'safe';
    /** Changes the URLs of existing pages or archives: old links need redirects. */
    const RISK_URLS = 'changes_urls';
    /** Can take content out of the search results when switched on. */
    const RISK_HIDES = 'hides_from_search';

    const TEXT_MAX = 500;
    const TEXTAREA_MAX = 5000;
    const LIST_MAX = 50;

    const TYPE_HINTS = [
        self::BOOL => 'true or false',
        self::TEXT => 'text on one line',
        self::TEXTAREA => 'text',
        self::URL => 'a full http(s) URL, or "" to clear it',
        self::INT => 'a whole number',
        self::ENUM => 'one of the allowed values',
        self::ID => 'the ID of an item on this site (0 clears it)',
        self::LIST => 'a list of allowed values',
        self::URL_LIST => 'a list of full http(s) URLs',
        self::ID_LIST => 'a list of IDs of items on this site',
        self::HANDLE => 'an account name such as "example" (a profile URL is accepted too), or "" to clear it',
        self::CODE => 'the verification code only (letters, digits, - and _), not the whole meta tag; "" clears it',
    ];

    /**
     * @param array<string, mixed> $def
     * @param mixed $value
     * @return mixed the value in its normal form
     * @throws \InvalidArgumentException with a sentence naming the setting and what is allowed
     */
    public static function validate(string $key, array $def, $value)
    {
        $type = (string) $def['type'];
        $fail = static function (string $why) use ($key, $type): \InvalidArgumentException {
            return new \InvalidArgumentException(sprintf('"%s" %s (%s).', $key, $why, self::TYPE_HINTS[$type]));
        };
        switch ($type) {
            case self::BOOL:
                if (is_bool($value)) {
                    return $value;
                }
                if ($value === 'true' || $value === 'false') {
                    return $value === 'true';
                }
                throw $fail('must be true or false');
            case self::TEXT:
            case self::TEXTAREA:
                if (!is_string($value)) {
                    throw $fail('must be text');
                }
                $text = $type === self::TEXT ? trim((string) preg_replace('/[\r\n\t]+/', ' ', $value)) : trim(str_replace("\r\n", "\n", $value));
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text) === 1) {
                    throw $fail('may not contain control characters');
                }
                $max = isset($def['max']) ? (int) $def['max'] : ($type === self::TEXT ? self::TEXT_MAX : self::TEXTAREA_MAX);
                $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
                if ($length > $max) {
                    throw $fail(sprintf('is too long (%d characters; the maximum is %d)', $length, $max));
                }
                return $text;
            case self::URL:
                if (!is_string($value)) {
                    throw $fail('must be a URL');
                }
                $url = trim($value);
                if ($url !== '' && !self::isUrl($url)) {
                    throw $fail('must be a full http or https URL');
                }
                return $url;
            case self::INT:
                if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d{1,9}$/', $value) === 1)) {
                    throw $fail('must be a whole number');
                }
                $int = (int) $value;
                if ((isset($def['min']) && $int < (int) $def['min']) || (isset($def['max']) && $int > (int) $def['max'])) {
                    throw $fail(sprintf('must be between %d and %d', isset($def['min']) ? (int) $def['min'] : 0, isset($def['max']) ? (int) $def['max'] : PHP_INT_MAX));
                }
                return $int;
            case self::ENUM:
                foreach ((array) $def['allowed'] as $allowed) {
                    if ((is_string($value) || is_int($value)) && (string) $value === (string) $allowed) {
                        return $allowed;
                    }
                }
                throw $fail('must be one of: ' . implode(', ', array_map('strval', (array) $def['allowed'])));
            case self::ID:
                if ((!is_int($value) && !(is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1)) || (int) $value < 0) {
                    throw $fail('must be an ID (a whole number, 0 clears it)');
                }
                return (int) $value;
            case self::LIST:
                $list = self::listArg($value, $fail);
                $out = [];
                foreach ($list as $item) {
                    $found = null;
                    foreach ((array) $def['allowed'] as $allowed) {
                        if ((is_string($item) || is_int($item)) && (string) $item === (string) $allowed) {
                            $found = $allowed;
                        }
                    }
                    if ($found === null) {
                        throw $fail('may only contain: ' . implode(', ', array_map('strval', (array) $def['allowed'])));
                    }
                    $out[] = $found;
                }
                $out = array_values(array_unique($out));
                foreach (isset($def['exclusive']) ? (array) $def['exclusive'] : [] as $pair) {
                    if (count(array_intersect($pair, $out)) > 1) {
                        throw $fail('may not contain both ' . implode(' and ', $pair));
                    }
                }
                return $out;
            case self::URL_LIST:
                $out = [];
                foreach (self::listArg($value, $fail) as $item) {
                    if (!is_string($item) || !self::isUrl(trim($item))) {
                        throw $fail('must contain only full http or https URLs');
                    }
                    $out[] = trim($item);
                }
                return array_values(array_unique($out));
            case self::ID_LIST:
                $out = [];
                foreach (self::listArg($value, $fail) as $item) {
                    if ((!is_int($item) && !(is_string($item) && preg_match('/^\d{1,9}$/', $item) === 1)) || (int) $item <= 0) {
                        throw $fail('must contain only IDs (whole numbers above 0)');
                    }
                    $out[] = (int) $item;
                }
                return array_values(array_unique($out));
            case self::HANDLE:
                if (!is_string($value)) {
                    throw $fail('must be text');
                }
                $handle = SocialProfiles::twitterHandle($value);
                if (trim($value) !== '' && $handle === '') {
                    throw $fail('is not an account name');
                }
                return $handle;
            case self::CODE:
                if (!is_string($value) || preg_match('/^[A-Za-z0-9_\-]{0,100}$/', trim($value)) !== 1) {
                    throw $fail('is not a verification code');
                }
                return trim($value);
        }
        throw new \InvalidArgumentException(sprintf('"%s" has an unknown type.', $key));
    }

    /**
     * @param mixed $value
     * @return array<int, mixed>
     */
    private static function listArg($value, callable $fail): array
    {
        if (!is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw $fail('must be a list');
        }
        if (count($value) > self::LIST_MAX) {
            throw $fail(sprintf('has %d entries; the maximum is %d', count($value), self::LIST_MAX));
        }
        return $value;
    }

    private static function isUrl(string $url): bool
    {
        return preg_match('#^https?://[^\s<>"\']+$#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Whether the value read back is the value that was sent, allowing for the harmless normalisation of the type.
     *
     * @param array<string, mixed> $def
     * @param mixed $sent
     * @param mixed $stored
     */
    public static function same(array $def, $sent, $stored): bool
    {
        switch ((string) $def['type']) {
            case self::BOOL:
                return is_bool($stored) && $sent === $stored;
            case self::INT:
            case self::ID:
                return is_int($stored) && (int) $sent === $stored;
            case self::URL:
                return is_string($stored) && SeoValue::urlEquals((string) $sent, $stored);
            case self::LIST:
            case self::ID_LIST:
                $a = array_map('strval', (array) $sent);
                $b = is_array($stored) ? array_map('strval', $stored) : null;
                sort($a);
                if ($b !== null) {
                    sort($b);
                }
                return $a === $b;
            case self::URL_LIST:
                return is_array($stored) && array_values(array_map('strval', (array) $sent)) === array_values(array_map('strval', $stored));
            case self::ENUM:
                return (is_string($stored) || is_int($stored)) && (string) $sent === (string) $stored;
            case self::TEXTAREA:
                return is_string($stored) && trim(str_replace("\r\n", "\n", (string) $sent)) === trim(str_replace("\r\n", "\n", html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }
        return is_string($stored) && SeoValue::text($sent) === SeoValue::text($stored);
    }

    /**
     * The keys whose current value differs from the wanted one.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, mixed> $current
     * @param array<string, mixed> $changes validated
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $catalog, array $current, array $changes): array
    {
        $out = [];
        foreach ($changes as $key => $value) {
            $now = array_key_exists($key, $current) ? $current[$key] : null;
            if (!self::same($catalog[$key], $value, $now)) {
                $out[$key] = ['from' => $now, 'to' => $value];
            }
        }
        return $out;
    }

    /**
     * Validates {setting: value} against the catalogue.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param mixed $changes
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public static function validateChanges(array $catalog, $changes, string $readTool): array
    {
        if (is_object($changes)) {
            $changes = get_object_vars($changes);
        }
        if (!is_array($changes) || $changes === []) {
            throw new \InvalidArgumentException(sprintf('Pass "changes": {setting: value}; %s lists the settings and their allowed values.', $readTool));
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset($catalog[$key])) {
                $near = self::nearest($key, array_keys($catalog));
                throw new \InvalidArgumentException(sprintf('Unknown setting "%s"%s. %s lists every setting this tool can change; anything else is set in wp-admin.', $key, $near === null ? '' : ' (did you mean "' . $near . '"?)', $readTool));
            }
            $out[$key] = self::validate($key, $catalog[$key], $value);
        }
        return $out;
    }

    /** @param string[] $keys */
    private static function nearest(string $key, array $keys): ?string
    {
        $best = null;
        $bestDistance = 4;
        foreach ($keys as $candidate) {
            if (strlen($candidate) > 200 || strlen($key) > 200) {
                continue;
            }
            $d = levenshtein($key, $candidate);
            if ($d < $bestDistance) {
                $bestDistance = $d;
                $best = $candidate;
            }
        }
        return $best;
    }

    /**
     * Changes that need the caller's explicit confirmation: switching on something that hides content from search.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, array{from: mixed, to: mixed}> $diff
     * @return string[] keys
     */
    public static function hiding(array $catalog, array $diff): array
    {
        $out = [];
        foreach ($diff as $key => $change) {
            $def = $catalog[$key];
            if ((isset($def['risk']) ? $def['risk'] : self::RISK_SAFE) !== self::RISK_HIDES) {
                continue;
            }
            $to = $change['to'];
            if ($to === true || (is_array($to) && in_array('noindex', $to, true))) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /**
     * One setting as the read tool shows it.
     *
     * @param array<string, mixed> $def
     * @param mixed $value
     * @return array<string, mixed>
     */
    public static function entry(array $def, $value): array
    {
        $out = ['value' => $value, 'type' => $def['type']];
        if (isset($def['allowed'])) {
            $out['allowed'] = array_values((array) $def['allowed']);
        }
        if (isset($def['min']) || isset($def['max'])) {
            $out['range'] = [isset($def['min']) ? (int) $def['min'] : null, isset($def['max']) ? (int) $def['max'] : null];
        }
        $out['what'] = (string) $def['what'];
        $why = isset($def['why']) ? (string) $def['why'] : '';
        if (array_key_exists('rec', $def)) {
            $out['recommended'] = ['value' => $def['rec'], 'reason' => $why, 'is_set' => self::same($def, $def['rec'], $value)];
        } else {
            $out['recommended'] = ['value' => null, 'reason' => $why !== '' ? $why : 'Depends on the site: no general recommendation.'];
        }
        $risk = isset($def['risk']) ? (string) $def['risk'] : self::RISK_SAFE;
        if ($risk !== self::RISK_SAFE) {
            $out['risk'] = $risk;
        }
        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, mixed> $values
     * @return array<string, array<string, mixed>> group => key => value (all groups, values only)
     */
    public static function overview(array $catalog, array $values): array
    {
        $out = [];
        foreach ($catalog as $key => $def) {
            $out[(string) $def['group']][$key] = array_key_exists($key, $values) ? $values[$key] : null;
        }
        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, mixed> $values
     * @return array<string, array<string, mixed>> key => entry(), for one group
     */
    public static function group(array $catalog, array $values, string $group): array
    {
        $out = [];
        foreach ($catalog as $key => $def) {
            if ((string) $def['group'] === $group) {
                $out[$key] = self::entry($def, array_key_exists($key, $values) ? $values[$key] : null);
            }
        }
        return $out;
    }

    /**
     * Settings whose value is not the recommended one.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, mixed> $values
     * @return array<string, array{value: mixed, recommended: mixed, reason: string}>
     */
    public static function notRecommended(array $catalog, array $values): array
    {
        $out = [];
        foreach ($catalog as $key => $def) {
            if (array_key_exists('rec', $def) && !self::same($def, $def['rec'], array_key_exists($key, $values) ? $values[$key] : null)) {
                $out[$key] = ['value' => array_key_exists($key, $values) ? $values[$key] : null, 'recommended' => $def['rec'], 'reason' => isset($def['why']) ? (string) $def['why'] : ''];
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $values */
    public static function hash(string $plugin, array $values): string
    {
        ksort($values);
        return substr(sha1($plugin . '|' . (string) json_encode($values)), 0, 16);
    }
}
