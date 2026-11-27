<?php
namespace Divi5Mcp\Tracking;

use Divi5Mcp\Mcp\ToolException;

/**
 * GTM4WP (Google Tag Manager for WordPress, 2.x) rules (pure). The list of settings comes from the plugin's own
 * settings schema at run time; this class says which of them stay with the owner, how a value must look per field
 * type, and how the container table is shown and changed without ever exposing the environment parameters.
 */
final class GtmRules
{
    const CONTAINERS = 'gtm-containers';
    const PLACEMENT = 'gtm-code-placement';
    const DATA_LAYER = 'gtm-datalayer-variable-name';
    const EXCLUDED_ROLES = 'gtm-no-gtm-for-logged-in';
    const PRODUCTION_ONLY = 'gtm-production-only';
    const LOAD_EARLY = 'gtm-load-gtm-early';
    const CONSENT_MODE = 'integrate-consent-mode';

    /** Stored value => name, as GTM4WP's own status report calls them. */
    const PLACEMENTS = [0 => 'footer', 1 => 'body_open_manual', 2 => 'body_open_auto', 3 => 'off'];

    /** Owner-only settings: why. They link a Google property through a service account key and send order data. */
    const OWNER_ONLY = [
        'gdm-destinations' => 'Google Data Manager destinations name a GA4 property and a service account key; the owner sets them in wp-admin > Settings > Google Tag Manager > Google Data Manager.',
        'gdm-send-refunds' => 'Sending refunds to Google through the Data Manager needs the destinations above; the owner switches it in wp-admin.',
        'gdm-consent-policy' => 'The consent rule for server-side sending belongs to the Data Manager set-up; the owner sets it in wp-admin.',
    ];

    /** Switches that put personal data into the data layer, where every tag in the container can read it. */
    const PERSONAL_DATA = [
        'include-useremail' => 'the e-mail address of the logged-in user',
        'include-username' => 'the login name of the logged-in user',
        'include-userid' => 'the WordPress user ID',
        'include-visitor-ip' => 'the visitor\'s IP address',
        'integrate-woocommerce-customer-data' => 'WooCommerce customer data (name, e-mail, address)',
        'integrate-woocommerce-order-data' => 'WooCommerce order data',
        'integrate-edd-customer-data' => 'Easy Digital Downloads customer data',
        'integrate-edd-order-data' => 'Easy Digital Downloads order data',
    ];

    /** Columns of a container row the tools may show and set; gtm_auth and gtm_preview are never shown or accepted. */
    const ROW_COLUMNS = ['id', 'domain', 'path', 'omit_id'];

    public static function placementName($stored): string
    {
        return self::PLACEMENTS[(int) $stored] ?? 'footer';
    }

    /**
     * Container rows without the environment parameters.
     *
     * @param mixed $rows stored rows
     * @return array<int, array{id: string, environment_configured: bool, custom_domain: string, custom_path: string, omit_id: bool}>
     */
    public static function publicContainers($rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row) || !isset($row['id']) || !is_scalar($row['id']) || trim((string) $row['id']) === '') {
                continue;
            }
            $out[] = [
                'id' => trim((string) $row['id']),
                'environment_configured' => self::cell($row, 'gtm_auth') !== '' && self::cell($row, 'gtm_preview') !== '',
                'custom_domain' => self::cell($row, 'domain'),
                'custom_path' => self::cell($row, 'path'),
                'omit_id' => !in_array(self::cell($row, 'no_id'), ['', '0'], true),
            ];
        }
        return $out;
    }

    private static function cell(array $row, string $column): string
    {
        return isset($row[$column]) && is_scalar($row[$column]) ? trim((string) $row[$column]) : '';
    }

    /**
     * The rows to hand to GTM4WP for a new container list. Environment parameters of a container that stays are
     * carried over from the stored row; a new container starts without them.
     *
     * @param mixed $requested [{id, domain?, path?, omit_id?}] or ["GTM-XXXX", ...]
     * @param mixed $stored the stored rows
     * @return array<int, array<string, string>>
     * @throws ToolException
     */
    public static function containerRows($requested, $stored): array
    {
        if (!is_array($requested)) {
            throw new ToolException('"containers" must be a list: [{"id": "GTM-XXXXXXX"}] (optional per row: "domain" and "path" of a server-side container, "omit_id"). An empty list removes every container.');
        }
        $byId = [];
        foreach (is_array($stored) ? $stored : [] as $row) {
            if (is_array($row) && self::cell($row, 'id') !== '') {
                $byId[self::cell($row, 'id')] = $row;
            }
        }
        $out = [];
        $seen = [];
        foreach ($requested as $item) {
            if (is_object($item)) {
                $item = (array) $item;
            }
            if (is_string($item)) {
                $item = ['id' => $item];
            }
            if (!is_array($item)) {
                throw new ToolException('Each container is {"id": "GTM-XXXXXXX"} or the ID as text.');
            }
            foreach (array_keys($item) as $column) {
                if (in_array($column, ['gtm_auth', 'gtm_preview'], true)) {
                    throw new ToolException('The environment parameters (gtm_auth, gtm_preview) are not set by this tool: the owner enters them in wp-admin > Settings > Google Tag Manager. They stay as they are for a container that keeps its ID.');
                }
                if (!in_array($column, self::ROW_COLUMNS, true)) {
                    throw new ToolException(sprintf('Unknown container field "%s". Allowed: %s.', (string) $column, implode(', ', self::ROW_COLUMNS)));
                }
            }
            $id = isset($item['id']) && is_string($item['id']) ? strtoupper(trim($item['id'])) : '';
            if (!TagIds::isGtm($id)) {
                throw new ToolException(sprintf('%s is not a Tag Manager container ID. It looks like GTM-XXXXXXX (capital letters and digits). A G-... ID is a Google Analytics measurement ID and does not go here.', json_encode($item['id'] ?? null)));
            }
            if (isset($seen[$id])) {
                throw new ToolException(sprintf('Container %s is listed twice.', $id));
            }
            $seen[$id] = true;
            $domain = self::textCell($item, 'domain');
            $path = ltrim(self::textCell($item, 'path'), '/');
            if ($domain !== '' && !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/iD', $domain)) {
                throw new ToolException(sprintf('"%s" is not a host name. Give the custom domain of the server-side container without https:// and without a path.', $domain));
            }
            if (!preg_match('/^[a-zA-Z0-9.\-_\/]*$/D', $path)) {
                throw new ToolException('The custom path may only contain letters, digits and . - _ /');
            }
            $omit = isset($item['omit_id']) && $item['omit_id'] === true;
            if (isset($item['omit_id']) && !is_bool($item['omit_id'])) {
                throw new ToolException('"omit_id" must be true or false.');
            }
            $old = $byId[$id] ?? [];
            $out[] = [
                'id' => $id,
                'gtm_auth' => self::cell($old, 'gtm_auth'),
                'gtm_preview' => self::cell($old, 'gtm_preview'),
                'domain' => array_key_exists('domain', $item) ? $domain : self::cell($old, 'domain'),
                'path' => array_key_exists('path', $item) ? $path : self::cell($old, 'path'),
                'no_id' => array_key_exists('omit_id', $item) ? ($omit && $path !== '' ? '1' : '') : self::cell($old, 'no_id'),
            ];
        }
        return $out;
    }

    private static function textCell(array $item, string $column): string
    {
        if (!isset($item[$column])) {
            return '';
        }
        if (!is_string($item[$column])) {
            throw new ToolException(sprintf('"%s" of a container must be text.', $column));
        }
        return trim($item[$column]);
    }

    /**
     * Checks one new value against its field and returns it in the form GTM4WP's own sanitizer expects.
     *
     * @param array{key: string, type: string, choices?: array} $field
     * @param mixed $value
     * @return mixed
     * @throws ToolException
     */
    public static function value(array $field, $value)
    {
        $key = $field['key'];
        $choices = array_map('strval', array_keys($field['choices'] ?? []));
        if ($key === self::PLACEMENT) {
            $index = is_string($value) ? array_search($value, self::PLACEMENTS, true) : (is_int($value) && isset(self::PLACEMENTS[$value]) ? $value : false);
            if ($index === false) {
                throw new ToolException(sprintf('"%s" must be one of: %s.', $key, implode(', ', self::PLACEMENTS)));
            }
            return (int) $index;
        }
        switch ($field['type']) {
            case 'checkbox':
                if (!is_bool($value)) {
                    throw new ToolException(sprintf('"%s" is a switch: true or false.', $key));
                }
                return $value;
            case 'integer':
                if (!is_int($value) || $value < 0 || $value > 1000000) {
                    throw new ToolException(sprintf('"%s" must be a whole number of 0 or more.', $key));
                }
                return $value;
            case 'select':
                $text = is_int($value) ? (string) $value : $value;
                if (!is_string($text) || ($choices !== [] && !in_array($text, $choices, true))) {
                    throw new ToolException(sprintf('"%s" must be one of: %s.', $key, $choices === [] ? '(text)' : implode(', ', $choices)));
                }
                return $text;
            case 'multiselect':
                if (!is_array($value)) {
                    throw new ToolException(sprintf('"%s" must be a list%s.', $key, $choices === [] ? '' : ' out of: ' . implode(', ', $choices)));
                }
                $list = [];
                foreach ($value as $item) {
                    if (!is_string($item) || ($choices !== [] && !in_array($item, $choices, true))) {
                        throw new ToolException(sprintf('"%s": %s is not allowed. Allowed: %s.', $key, json_encode($item), implode(', ', $choices)));
                    }
                    $list[] = $item;
                }
                return array_values(array_unique($list));
            case 'text':
            case 'textarea':
                if (!is_string($value) || strlen($value) > 2000 || strpos($value, '<') !== false) {
                    throw new ToolException(sprintf('"%s" must be text of at most 2000 characters without HTML.', $key));
                }
                return $value;
            default:
                throw new ToolException(sprintf('"%s" has the field type "%s", which this tool does not set; change it in wp-admin > Settings > Google Tag Manager.', $key, (string) $field['type']));
        }
    }

    /**
     * One comparable form of a stored value per field type (GTM4WP stores "1", true, comma lists and arrays).
     *
     * @param array{key: string, type: string} $field
     * @param mixed $value
     * @return mixed
     */
    public static function normalize(array $field, $value)
    {
        if ($field['key'] === self::PLACEMENT) {
            return self::placementName($value);
        }
        if ($field['key'] === self::CONTAINERS) {
            return self::publicContainers($value);
        }
        switch ($field['type']) {
            case 'checkbox':
                return !in_array($value, [false, 0, '0', '', null, 'false', 'off'], true);
            case 'integer':
                return (int) $value;
            case 'multiselect':
                $list = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');
                return array_values(array_filter(array_map('strval', array_filter($list, 'is_scalar')), 'strlen'));
            case 'table':
                return is_array($value) ? count($value) : 0;
            default:
                return is_scalar($value) ? (string) $value : '';
        }
    }

    /** @param array<string, mixed> $normalized key => normalize()d value */
    public static function hash(array $normalized): string
    {
        ksort($normalized);
        return substr(sha1((string) json_encode($normalized)), 0, 16);
    }

    /**
     * Warnings for a set of changes.
     *
     * @param array<string, array{from: mixed, to: mixed}> $diff
     * @return string[]
     */
    public static function warnings(array $diff): array
    {
        $out = [];
        if (isset($diff[self::CONTAINERS])) {
            $before = array_column((array) $diff[self::CONTAINERS]['from'], 'id');
            $after = array_column((array) $diff[self::CONTAINERS]['to'], 'id');
            $added = array_values(array_diff($after, $before));
            $removed = array_values(array_diff($before, $after));
            if ($added !== [] || $removed !== []) {
                $out[] = 'Container change: ' . ($removed !== [] ? implode(', ', $removed) . ' stops receiving this site\'s data' : 'nothing is removed') . ($added !== [] ? '; ' . implode(', ', $added) . ' starts receiving it (every tag in that container will fire on this site)' : '') . '. Only do this with a container ID the owner gave you.';
            }
        }
        foreach ($diff as $key => $change) {
            if (isset(self::PERSONAL_DATA[$key]) && $change['to'] === true) {
                $out[] = $key . ': puts ' . self::PERSONAL_DATA[$key] . ' into the data layer, where every tag in the container can read it. Only with the owner\'s agreement and a matching privacy policy.';
            }
        }
        if (isset($diff[self::PLACEMENT]) && $diff[self::PLACEMENT]['to'] === 'off') {
            $out[] = self::PLACEMENT . ': "off" stops loading the container; only the data layer stays.';
        }
        if (isset($diff[self::PLACEMENT]) && $diff[self::PLACEMENT]['to'] === 'body_open_manual') {
            $out[] = self::PLACEMENT . ': "body_open_manual" needs a PHP call in the theme; use "body_open_auto" unless the theme already has it.';
        }
        if (isset($diff[self::DATA_LAYER]) && $diff[self::DATA_LAYER]['to'] !== '') {
            $out[] = self::DATA_LAYER . ': a data layer name other than "dataLayer" must match the container set-up and every other snippet on the site.';
        }
        return $out;
    }
}
