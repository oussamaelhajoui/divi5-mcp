<?php
namespace Divi5Mcp\Tracking;

use Divi5Mcp\Mcp\ToolException;

/**
 * Site Kit by Google (pure): its modules, which stored settings may be shown, the closed list of settings the tools
 * may change, and the things only the owner does in wp-admin. Read from Site Kit 1.192.0.
 */
final class SiteKitRules
{
    const ACTIVE_MODULES_OPTION = 'googlesitekit_active_modules';
    const LEGACY_ACTIVE_MODULES_OPTION = 'googlesitekit-active-modules';
    const USER_GROUPS = ['loggedinUsers', 'contentCreators'];

    /**
     * slug => [name, settings option or null, always active, keys that must all be filled for "connected" (a list in
     * a list means: any one of them), keys that may be shown].
     */
    const MODULES = [
        'site-verification' => ['Site Verification', null, true, [], []],
        'search-console' => ['Search Console', 'googlesitekit_search-console_settings', true, ['propertyID'], ['propertyID']],
        'analytics-4' => ['Analytics 4', 'googlesitekit_analytics-4_settings', false, ['accountID', 'propertyID', 'webDataStreamID', 'measurementID'], ['accountID', 'propertyID', 'webDataStreamID', 'measurementID', 'googleTagID', 'useSnippet', 'trackingDisabled', 'adsConversionID', 'adSenseLinked', 'adsLinked', 'detectedEvents']],
        'tagmanager' => ['Tag Manager', 'googlesitekit_tagmanager_settings', false, ['containerID'], ['accountID', 'containerID', 'ampContainerID', 'useSnippet']],
        'adsense' => ['AdSense', 'googlesitekit_adsense_settings', false, ['accountSetupComplete', 'siteSetupComplete'], ['accountID', 'clientID', 'accountStatus', 'siteStatus', 'useSnippet', 'autoAdsDisabled', 'useAdBlockingRecoverySnippet', 'useAdBlockingRecoveryErrorSnippet', 'webStoriesAdUnit']],
        'ads' => ['Ads', 'googlesitekit_ads_settings', false, [['conversionID', 'paxConversionID', 'extCustomerID']], ['conversionID', 'paxConversionID']],
        'pagespeed-insights' => ['PageSpeed Insights', 'googlesitekit_pagespeed-insights_settings', false, [], []],
        'sign-in-with-google' => ['Sign in with Google', 'googlesitekit_sign-in-with-google_settings', false, ['clientID'], ['text', 'theme', 'shape', 'oneTapEnabled', 'showNextToCommentsEnabled']],
        'reader-revenue-manager' => ['Reader Revenue Manager', 'googlesitekit_reader-revenue-manager_settings', false, ['publicationID'], ['publicationID', 'publicationOnboardingState', 'snippetMode', 'postTypes', 'paymentOption']],
    ];

    /**
     * The settings the tools may change: key => [type, where it is stored, what it does]. Types: bool, groups (a list
     * out of USER_GROUPS), regions. Stores: "module:<slug>:<key>", "option:<name>:<key or empty>", "user:<name>".
     */
    const SETTABLE = [
        'analytics_use_snippet' => ['bool', 'module:analytics-4:useSnippet', 'Site Kit prints the Google tag (gtag.js) for the connected Analytics property. Off: Site Kit keeps its reports but prints nothing (use it when Tag Manager or another plugin already sends to this property).'],
        'analytics_tracking_disabled' => ['groups', 'module:analytics-4:trackingDisabled', 'Who is NOT tracked in Analytics: "loggedinUsers" (everyone logged in) or "contentCreators" (users who can edit posts); an empty list tracks everybody.'],
        'tagmanager_use_snippet' => ['bool', 'module:tagmanager:useSnippet', 'Site Kit prints the Tag Manager container (head script and noscript iframe). Off when GTM4WP or a hand-placed snippet already loads the same container.'],
        'adsense_use_snippet' => ['bool', 'module:adsense:useSnippet', 'Site Kit prints the AdSense code.'],
        'adsense_auto_ads_disabled' => ['groups', 'module:adsense:autoAdsDisabled', 'Who sees no auto ads: "loggedinUsers" and/or "contentCreators".'],
        'consent_mode_enabled' => ['bool', 'option:googlesitekit_consent_mode:enabled', 'Google consent mode: Site Kit sets every consent type to denied for the listed regions until a consent tool that supports the WP Consent API grants it.'],
        'consent_mode_regions' => ['regions', 'option:googlesitekit_consent_mode:regions', 'Regions consent mode applies to: ISO 3166 codes such as "NL" or "US-CA". Site Kit\'s default is the EEA, the UK and Switzerland.'],
        'conversion_tracking_enabled' => ['bool', 'option:googlesitekit_conversion_tracking:enabled', 'Enhanced conversion tracking: Site Kit adds events (form submits, add to cart, purchases) for the plugins it supports.'],
        'admin_bar_menu_enabled' => ['bool', 'option:googlesitekit_admin_bar_menu_enabled:', 'The Site Kit menu with page statistics in the WordPress admin bar.'],
        'tracking_optin' => ['bool', 'user:googlesitekit_tracking_optin', 'Lets Site Kit send anonymous usage data about wp-admin to Google, for the WordPress user these tools run as only.'],
    ];

    const NOT_SETTABLE = [
        ['what' => 'Connecting Site Kit to a Google account, or signing in again', 'where' => 'wp-admin > Site Kit (the owner signs in with Google)'],
        ['what' => 'Linking or changing the Analytics account, property or web data stream', 'where' => 'wp-admin > Site Kit > Settings > Connected Services > Analytics > Edit'],
        ['what' => 'Linking or changing the Tag Manager account or container', 'where' => 'wp-admin > Site Kit > Settings > Connected Services > Tag Manager > Edit'],
        ['what' => 'Changing the Search Console property', 'where' => 'wp-admin > Site Kit > Settings > Connected Services > Search Console > Edit'],
        ['what' => 'Connecting or disconnecting a module (Analytics, Tag Manager, AdSense, Ads, Sign in with Google, Reader Revenue Manager)', 'where' => 'wp-admin > Site Kit > Settings > Connect More Services / Connected Services'],
        ['what' => 'AdSense account and client, Ads conversion ID, Sign in with Google client ID', 'where' => 'wp-admin > Site Kit > Settings > Connected Services'],
        ['what' => 'Enhanced measurement of the web data stream (it is stored at Google, not on the site)', 'where' => 'wp-admin > Site Kit > Settings > Analytics, or analytics.google.com > Admin > Data streams'],
        ['what' => 'Dashboard sharing (which roles see the reports)', 'where' => 'wp-admin > Site Kit > dashboard > share icon'],
        ['what' => 'Resetting Site Kit', 'where' => 'wp-admin > Site Kit > Settings > Admin Settings > Reset Site Kit'],
    ];

    /** Option and user-option names that hold secrets or personal data: never read into an answer. */
    const SECRET_OPTIONS = [
        'googlesitekit_credentials', 'googlesitekit_access_token', 'googlesitekit_refresh_token', 'googlesitekit_profile',
        'googlesitekit_site_verification_meta', 'googlesitekit_site_verification_file', 'googlesitekit_connected_proxy_url',
        'googlesitekit_proxy_access_code', 'googlesitekit_siwg_existing_client_id',
    ];

    /**
     * @param mixed $stored the active-modules option (false when missing)
     * @param mixed $legacy the pre-1.0 option
     * @return string[] slugs, the always-active ones included
     */
    public static function activeModules($stored, $legacy = false): array
    {
        $list = is_array($stored) ? $stored : (is_array($legacy) ? $legacy : ['pagespeed-insights']);
        $out = [];
        foreach (self::MODULES as $slug => $def) {
            if ($def[2] || in_array($slug, $list, true)) {
                $out[] = $slug;
            }
        }
        foreach ($list as $slug) {
            if (is_string($slug) && $slug !== '' && !in_array($slug, $out, true)) {
                $out[] = $slug; // a module this catalogue does not know yet
            }
        }
        return $out;
    }

    /** Site Kit's own "connected" rule for a module, from its stored settings. */
    public static function connected(string $slug, array $settings): bool
    {
        foreach (self::MODULES[$slug][3] ?? [] as $need) {
            $filled = false;
            foreach ((array) $need as $key) {
                $filled = $filled || !empty($settings[$key]);
            }
            if (!$filled) {
                return false;
            }
        }
        return true;
    }

    /** The settings of a module that may be shown; everything else (owner ID, internal IDs, sync times) is left out. */
    public static function publicSettings(string $slug, array $settings): array
    {
        $out = [];
        foreach (self::MODULES[$slug][4] ?? [] as $key) {
            if (array_key_exists($key, $settings)) {
                $out[$key] = $settings[$key];
            }
        }
        if ($slug === 'sign-in-with-google') {
            $out = ['client_id_configured' => !empty($settings['clientID'])] + $out;
        }
        return $out;
    }

    /**
     * @param mixed $changes
     * @return array<string, mixed> validated: bool, or a list of strings
     * @throws ToolException
     */
    public static function validateChanges($changes): array
    {
        if (is_object($changes)) {
            $changes = (array) $changes;
        }
        if (!is_array($changes) || $changes === []) {
            throw new ToolException('Pass "changes": {setting: value}. Settable: ' . implode(', ', array_keys(self::SETTABLE)) . '. get_site_kit_settings lists them with their current values.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            if (!isset(self::SETTABLE[$key])) {
                throw new ToolException(sprintf('"%s" cannot be set by this tool. Settable: %s. Accounts, properties, containers and connecting modules are owner-only: get_site_kit_settings lists where under "not_settable".', (string) $key, implode(', ', array_keys(self::SETTABLE))));
            }
            $type = self::SETTABLE[$key][0];
            if ($type === 'bool') {
                if (!is_bool($value)) {
                    throw new ToolException(sprintf('"%s" must be true or false.', $key));
                }
                $out[$key] = $value;
            } elseif ($type === 'groups') {
                if (!is_array($value)) {
                    throw new ToolException(sprintf('"%s" must be a list out of: %s (an empty list excludes nobody).', $key, implode(', ', self::USER_GROUPS)));
                }
                $list = [];
                foreach ($value as $item) {
                    if (!in_array($item, self::USER_GROUPS, true)) {
                        throw new ToolException(sprintf('"%s": unknown user group %s. Allowed: %s.', $key, json_encode($item), implode(', ', self::USER_GROUPS)));
                    }
                    $list[] = $item;
                }
                $list = array_values(array_unique($list));
                // Site Kit itself reduces the Analytics list to loggedinUsers when that is in it (it covers the other).
                $out[$key] = in_array('loggedinUsers', $list, true) && $key === 'analytics_tracking_disabled' ? ['loggedinUsers'] : $list;
            } else {
                if (!is_array($value) || $value === []) {
                    throw new ToolException(sprintf('"%s" must be a non-empty list of region codes such as "NL" or "US-CA".', $key));
                }
                $list = [];
                foreach ($value as $item) {
                    $code = is_string($item) ? strtoupper(trim($item)) : '';
                    if (!preg_match('/^[A-Z]{2}(-[A-Z]{2})?$/D', $code)) {
                        throw new ToolException(sprintf('"%s": %s is not a region code (two letters, or two letters, a dash and two letters).', $key, json_encode($item)));
                    }
                    $list[] = $code;
                }
                $out[$key] = array_values(array_unique($list));
            }
        }
        return $out;
    }

    /** One comparable form per type, so "1", 1 and true do not count as a change. */
    public static function normalize(string $key, $value)
    {
        if (self::SETTABLE[$key][0] === 'bool') {
            return (bool) $value;
        }
        return array_values(array_map('strval', array_filter((array) $value, 'is_scalar')));
    }

    /**
     * @param array<string, mixed> $current settable key => value (keys of inactive modules are missing)
     * @param array<string, mixed> $changes
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $current, array $changes): array
    {
        $out = [];
        foreach ($changes as $key => $value) {
            if (!array_key_exists($key, $current) || self::normalize($key, $current[$key]) !== self::normalize($key, $value)) {
                $out[$key] = ['from' => $current[$key] ?? null, 'to' => $value];
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $values */
    public static function hash(array $values): string
    {
        ksort($values);
        return substr(sha1((string) json_encode($values)), 0, 16);
    }

    /** The module a settable key belongs to, or null for a site-wide or user setting. */
    public static function moduleOf(string $key): ?string
    {
        $parts = explode(':', self::SETTABLE[$key][1]);
        return $parts[0] === 'module' ? $parts[1] : null;
    }
}
