<?php
namespace Divi5Mcp\Forms;

use Divi5Mcp\Mcp\ToolException;

/**
 * The Gravity Forms Google Analytics Add-On in the compact shape: GA4 naming rules, the feed meta
 * (docs.gravityforms.com/google-analytics-feed-meta: feedName, submission_parameters, feed_condition_*) and what may be
 * told about the connection. Pure.
 */
final class AnalyticsRules
{
    const SLUG = 'gravityformsgoogleanalytics';
    /** The add-on's event name; only its filter gform_googleanalytics_submission_event_name changes it. */
    const DEFAULT_EVENT = 'gforms_submission';
    const MAX_PARAMETERS = 25;
    const MODES = ['ga' => 'Google Analytics (the add-on sends the event from the page)', 'gmp' => 'Measurement Protocol (sent by the server)', 'gtm' => 'Google Tag Manager'];
    const RESERVED_PREFIXES = ['firebase_', 'google_', 'ga_'];
    const RESERVED_EVENTS = ['ad_activeview', 'ad_click', 'ad_exposure', 'ad_query', 'ad_reward', 'adunit_exposure', 'app_clear_data', 'app_exception', 'app_remove', 'app_store_refund', 'app_store_subscription_cancel', 'app_store_subscription_convert', 'app_store_subscription_renew', 'app_update', 'app_upgrade', 'dynamic_link_app_open', 'dynamic_link_app_update', 'dynamic_link_first_open', 'error', 'first_open', 'first_visit', 'in_app_purchase', 'notification_dismiss', 'notification_foreground', 'notification_open', 'notification_receive', 'os_update', 'session_start', 'session_start_with_rollout', 'user_engagement'];
    const FEED_KEYS = ['feed_id', 'name', 'event_name', 'parameters', 'conditional_logic', 'active'];

    /** Why a name is not a valid GA4 event name, or null when it is. */
    public static function eventNameError($name): ?string
    {
        $error = self::nameError($name, 'An event name');
        if ($error === null && in_array($name, self::RESERVED_EVENTS, true)) {
            return sprintf('"%s" is a reserved GA4 event name.', $name);
        }
        return $error;
    }

    /** Why a name is not a valid GA4 event parameter name for this add-on, or null when it is. */
    public static function parameterNameError($name): ?string
    {
        $error = self::nameError($name, 'A parameter name');
        if ($error === null && substr($name, -1) === '_') {
            return 'A parameter name may not end with an underscore.';
        }
        return $error;
    }

    private static function nameError($name, string $what): ?string
    {
        if (!is_string($name) || $name === '') {
            return $what . ' must be a non-empty text.';
        }
        if (strlen($name) > 40) {
            return $what . ' may be at most 40 characters.';
        }
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name)) {
            return $what . ' starts with a letter and holds only letters, digits and underscores.';
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (stripos($name, $prefix) === 0) {
                return sprintf('%s may not start with "%s" (reserved by Google).', $what, $prefix);
            }
        }
        return null;
    }

    // ------------------------------------------------------------------------------------------------- feeds

    /** @param array<int, string> $fieldLabels field id => label */
    public static function describeFeed(array $feed, array $fieldLabels = []): array
    {
        $meta = is_array($feed['meta'] ?? null) ? $feed['meta'] : [];
        $parameters = [];
        foreach (is_array($meta['submission_parameters'] ?? null) ? $meta['submission_parameters'] : [] as $row) {
            $name = (string) ($row['key'] ?? '') === 'gf_custom' ? (string) ($row['custom_key'] ?? '') : (string) ($row['key'] ?? '');
            $value = (string) ($row['value'] ?? '');
            if ($value === 'gf_custom') {
                $parameters[] = ['name' => $name, 'value' => (string) ($row['custom_value'] ?? '')];
            } else {
                $id = (int) $value;
                $parameters[] = ['name' => $name, 'field_id' => ctype_digit($value) ? $id : $value] + (isset($fieldLabels[$id]) ? ['field_label' => $fieldLabels[$id]] : []);
            }
        }
        $logic = null;
        if (!empty($meta['feed_condition_conditional_logic'])) {
            $object = $meta['feed_condition_conditional_logic_object'] ?? null;
            $logic = FormShape::logicFromGf(is_array($object) && isset($object['conditionalLogic']) ? $object['conditionalLogic'] : $object);
        }
        return [
            'feed_id' => (int) ($feed['id'] ?? 0),
            'name' => (string) ($meta['feedName'] ?? ''),
            'active' => !empty($feed['is_active']),
            'event_name' => self::DEFAULT_EVENT,
            'parameters' => $parameters,
            'conditional_logic' => $logic,
        ];
    }

    /**
     * The feed meta for the compact input; keys of an existing feed that are not given stay.
     *
     * @param mixed $input
     * @param int[] $valueFieldIds
     */
    public static function feedMeta(?array $existing, $input, array $valueFieldIds): array
    {
        if (!is_array($input)) {
            throw new ToolException('"feed" must be an object {name, parameters, conditional_logic, active}.');
        }
        FormShape::onlyKeys($input, self::FEED_KEYS, '"feed"');
        $meta = $existing ?? ['feedName' => '', 'submission_parameters' => [], 'feed_condition_conditional_logic' => '0', 'feed_condition_conditional_logic_object' => [], 'conditionalLogic' => ''];
        if (array_key_exists('event_name', $input)) {
            $error = self::eventNameError($input['event_name']);
            if ($error !== null) {
                throw new ToolException('feed.event_name: ' . $error);
            }
            if ($input['event_name'] !== self::DEFAULT_EVENT) {
                throw new ToolException(sprintf('The add-on has no event name per feed: every feed sends the event "%s". Only its PHP filter gform_googleanalytics_submission_event_name changes that (Google Analytics and Measurement Protocol modes), which the site owner or developer adds in code. Leave event_name out and tell feeds apart with a parameter.', self::DEFAULT_EVENT));
            }
        }
        if (array_key_exists('name', $input)) {
            $meta['feedName'] = trim(FormShape::text($input['name'], 'feed.name', 200));
        }
        if (trim((string) ($meta['feedName'] ?? '')) === '') {
            throw new ToolException('feed.name is required.');
        }
        if (array_key_exists('parameters', $input)) {
            if (!is_array($input['parameters']) || count($input['parameters']) > self::MAX_PARAMETERS) {
                throw new ToolException(sprintf('feed.parameters must be a list of at most %d parameters {name, value} or {name, field_id}.', self::MAX_PARAMETERS));
            }
            $rows = [];
            $names = [];
            foreach ($input['parameters'] as $i => $parameter) {
                $what = 'feed.parameters[' . $i . ']';
                if (!is_array($parameter)) {
                    throw new ToolException($what . ' must be {name, value} or {name, field_id}.');
                }
                FormShape::onlyKeys($parameter, ['name', 'value', 'field_id'], $what);
                $error = self::parameterNameError($parameter['name'] ?? null);
                if ($error !== null) {
                    throw new ToolException($what . ': ' . $error);
                }
                if (isset($names[strtolower($parameter['name'])])) {
                    throw new ToolException(sprintf('%s: the parameter "%s" is listed twice.', $what, $parameter['name']));
                }
                $names[strtolower($parameter['name'])] = true;
                $row = ['key' => 'gf_custom', 'custom_key' => $parameter['name'], 'value' => '', 'custom_value' => ''];
                if (array_key_exists('field_id', $parameter)) {
                    if (array_key_exists('value', $parameter) || !is_int($parameter['field_id']) || !in_array($parameter['field_id'], $valueFieldIds, true)) {
                        throw new ToolException(sprintf('%s: field_id must be a field of this form that stores a value (%s); give either field_id or value.', $what, implode(', ', $valueFieldIds) ?: 'none'));
                    }
                    $row['value'] = (string) $parameter['field_id'];
                } else {
                    $value = FormShape::text($parameter['value'] ?? null, $what . '.value', 500);
                    if ($value === '') {
                        throw new ToolException($what . ': give "value" (text, merge tags such as {form_title} allowed) or "field_id".');
                    }
                    if (strpos($value, '{') === false && strlen($value) > 100) {
                        throw new ToolException($what . '.value: GA4 keeps at most 100 characters of a parameter value.');
                    }
                    $row['value'] = 'gf_custom';
                    $row['custom_value'] = $value;
                }
                $rows[] = $row;
            }
            $meta['submission_parameters'] = $rows;
        }
        if (array_key_exists('conditional_logic', $input)) {
            $logic = FormShape::logicToGf($input['conditional_logic'], $valueFieldIds, 'feed');
            $meta['feed_condition_conditional_logic'] = $logic === '' ? '0' : '1';
            $meta['feed_condition_conditional_logic_object'] = $logic === '' ? [] : ['conditionalLogic' => $logic];
        }
        return $meta;
    }

    /** @param array<int, array> $feeds */
    public static function feedsHash(array $feeds): string
    {
        $rows = [];
        foreach ($feeds as $feed) {
            $rows[] = [(int) ($feed['id'] ?? 0), !empty($feed['is_active']), $feed['meta'] ?? null];
        }
        return substr(sha1((string) json_encode($rows)), 0, 16);
    }

    // ------------------------------------------------------------------------------------------------- connection

    /**
     * What may be told about the add-on's stored settings: the mode, whether it looks connected, the public
     * measurement ID (G-...) or container ID (GTM-...), and the names of the stored keys. Never a value of a key that
     * can hold a secret.
     *
     * @param mixed $settings the add-on's plugin settings
     * @return array{mode: ?string, mode_label: ?string, connected: bool, measurement_id: ?string, container_id: ?string, settings_keys: string[]}
     */
    public static function connection($settings): array
    {
        $settings = is_array($settings) ? $settings : [];
        $mode = is_string($settings['mode'] ?? null) && $settings['mode'] !== '' ? $settings['mode'] : null;
        $found = ['measurement' => null, 'container' => null, 'credential' => false];
        self::scan($settings, $found);
        return [
            'mode' => $mode,
            'mode_label' => $mode === null ? null : (self::MODES[$mode] ?? $mode),
            'connected' => $mode !== null && ($found['measurement'] !== null || $found['container'] !== null || $found['credential']),
            'measurement_id' => $found['measurement'],
            'container_id' => $found['container'],
            'settings_keys' => array_values(array_map('strval', array_keys($settings))),
        ];
    }

    private static function scan(array $settings, array &$found): void
    {
        foreach ($settings as $key => $value) {
            if (is_array($value)) {
                self::scan($value, $found);
                continue;
            }
            if (!is_scalar($value) || (string) $value === '') {
                continue;
            }
            if (Secrets::isSecretKey((string) $key)) {
                $found['credential'] = true;
                continue;
            }
            $text = trim((string) $value);
            if ($found['measurement'] === null && preg_match('/^G-[A-Z0-9]{4,20}$/', $text)) {
                $found['measurement'] = $text;
            } elseif ($found['container'] === null && preg_match('/^GTM-[A-Z0-9]{4,20}$/', $text)) {
                $found['container'] = $text;
            }
        }
    }
}
