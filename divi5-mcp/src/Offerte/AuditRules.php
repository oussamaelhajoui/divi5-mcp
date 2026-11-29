<?php
namespace Divi5Mcp\Offerte;

/**
 * audit_offerte: what needs attention in an Offerte Wizard set-up, each with a fix (pure). Every check follows from
 * the plugin's source (version 1.10.1); the class named in a comment is where the behaviour lives.
 */
final class AuditRules
{
    const PROBLEM = 'problem';
    const WARNING = 'warning';
    const INFO = 'info';
    /** Requests older than this are reported: the plugin never deletes a request. */
    const OLD_REQUEST_DAYS = 365;

    /**
     * Which other plugins load a Tag Manager container, from the inputs the tracking audit already builds
     * (SiteKit::auditInput(), Gtm4wp::auditInput()).
     *
     * @param array|null $siteKit null when Site Kit is not active
     * @param array|null $gtm4wp null when GTM4WP is not active
     * @return string[] plugin names
     */
    public static function containerLoaders(string $containerId, ?array $siteKit, ?array $gtm4wp): array
    {
        $out = [];
        if ($containerId === '') {
            return $out;
        }
        if ($siteKit !== null && !empty($siteKit['gtm_snippet']) && (string) ($siteKit['gtm_id'] ?? '') === $containerId && ($siteKit['blocked_environment'] ?? null) === null) {
            $out[] = 'Site Kit by Google';
        }
        if ($gtm4wp !== null && !empty($gtm4wp['output']) && in_array($containerId, (array) ($gtm4wp['containers'] ?? []), true)) {
            $out[] = 'GTM4WP';
        }
        return $out;
    }

    /**
     * @param array{
     *   state: array<string, mixed>, defaults: array<string, mixed>, default_update_url: string,
     *   admin_email_valid: bool, personal_parameters: string[],
     *   placements: array{published: int, other: int, unloaded: string[], ai_without_key: string[]},
     *   page: array|null, page_error: string|null, site_kit: array|null, gtm4wp: array|null, consent_plugins: string[],
     *   cleanup_scheduled: bool, requests: array{total: int, older_than_limit: int}
     * } $ctx
     * @return array<int, array{id: string, severity: string, what: string, fix: string, tool: string}>
     */
    public static function findings(array $ctx): array
    {
        $s = $ctx['state'];
        $d = $ctx['defaults'];
        $out = [];
        $tracking = (string) ($s['tracking'] ?? 'uit');
        $on = $tracking !== 'uit';

        // Rest::submit(): an empty recipient falls back to the WordPress admin address.
        if ((string) ($s['recipient'] ?? '') === '') {
            $out[] = empty($ctx['admin_email_valid'])
                ? self::finding('no_recipient', self::PROBLEM, 'No recipient is set and the WordPress admin address is not a valid e-mail address: new quote requests are mailed nowhere (they are still stored).', 'Set the address that should get the requests.', SettingsRules::RECIPIENT_TOOL)
                : self::finding('no_recipient', self::WARNING, 'No recipient is set: new quote requests go to the WordPress admin address, which is often the web builder and not the business.', 'Ask the owner which address should get the requests and set it.', SettingsRules::RECIPIENT_TOOL);
        }
        // Mailer::composeConfirmation() / composeQuote() sign with brand_name.
        if (isset($d['brand_name']) && (string) ($s['brand_name'] ?? '') === (string) $d['brand_name'] && (string) ($s['customer_mail'] ?? '') === 'aan') {
            $out[] = self::finding('brand_name_default', self::WARNING, 'The business name is still the plugin\'s placeholder "' . (string) $d['brand_name'] . '", and customers get e-mails signed with it.', 'Set brand_name to the real business name.', 'set_offerte_settings');
        }
        // Pricing::compute() multiplies the m2 by these prices.
        $showsPrice = !empty($s['show_price']) || (!empty($s['mail_price']) && (string) ($s['customer_mail'] ?? '') === 'aan');
        $where = !empty($s['show_price']) ? 'on the end screen' : 'in the customer mail';
        $zero = [];
        $unchanged = true;
        foreach ($s as $key => $value) {
            if (strpos((string) $key, 'price_') !== 0 || !is_float($value)) {
                continue;
            }
            if ($value <= 0) {
                $zero[] = $key;
            }
            if (!isset($d[$key]) || (float) $d[$key] !== $value) {
                $unchanged = false;
            }
        }
        if ($showsPrice && $zero !== []) {
            $out[] = self::finding('price_shown_without_prices', self::PROBLEM, 'A price is shown ' . $where . ' but ' . implode(', ', $zero) . ' is 0: the price indication is wrong.', 'Set the prices per m2 with the owner, or switch show_price and mail_price off.', 'set_offerte_settings');
        } elseif ($showsPrice && $unchanged) {
            $out[] = self::finding('price_shown_with_default_prices', self::WARNING, 'A price is shown ' . $where . ' while every price per m2 is still the plugin\'s example value: customers get a price the owner never set.', 'Ask the owner for the real prices and set them, or switch show_price and mail_price off until then.', 'set_offerte_settings');
        }
        if (!empty($s['mail_price']) && (string) ($s['customer_mail'] ?? '') !== 'aan') {
            $out[] = self::finding('mail_price_without_mail', self::INFO, 'mail_price is on but customer_mail is "uit": no mail goes to the customer, so the switch does nothing.', 'Set customer_mail to "aan", or switch mail_price off.', 'set_offerte_settings');
        }
        // ModeResolver::chain('ai', false, ...) is empty: the plan is only attached.
        if ((string) ($s['mode'] ?? '') === 'ai' && empty($s['ai_key_configured'])) {
            $out[] = self::finding('ai_mode_without_key', self::PROBLEM, 'The floor plan mode is "ai" but no API key is stored: uploaded plans are not read, only attached to the mail.', 'The owner enters the key in wp-admin > Settings > Offerte Wizard > Bouwplan; or set mode to "auto" or "tekst".', 'set_offerte_settings');
        }
        foreach ($ctx['placements']['ai_without_key'] ?? [] as $title) {
            $out[] = self::finding('placement_ai_without_key', self::WARNING, 'The wizard on "' . $title . '" asks for mode="ai" but no API key is stored: plans uploaded there are only attached.', 'The owner enters the key in wp-admin, or change the mode attribute of that placement.', 'find_offerte_wizard');
        }

        // Shortcode::maybeEnqueue() / render().
        $placements = $ctx['placements'];
        if ((int) $placements['published'] === 0) {
            $out[] = self::finding(
                'wizard_not_placed',
                !empty($s['load_everywhere']) ? self::INFO : self::WARNING,
                'No published page, post or layout holds the wizard' . ((int) $placements['other'] > 0 ? ' (' . (int) $placements['other'] . ' unpublished one(s) do)' : '') . (!empty($s['load_everywhere']) ? '; load_everywhere is on, so it may sit in a theme template these tools cannot see.' : ': visitors cannot request a quote.'),
                'Place [offerte_wizard] on a page (get_authoring_guide {topic: "offerte"}) and publish it.',
                'find_offerte_wizard'
            );
        }
        foreach ($placements['unloaded'] ?? [] as $title) {
            $out[] = self::finding('wizard_script_not_loaded', self::PROBLEM, 'The bare <offerte-wizard> element is in "' . $title . '", which is not a single page or post: the plugin does not load its script there, so nothing shows.', 'Use the shortcode [offerte_wizard] there instead, or switch load_everywhere on.', 'set_offerte_settings');
        }

        // Tracking: assets/wizard.js (track, loadContainer) and Rest::config().
        $personal = $on ? $ctx['personal_parameters'] : [];
        $page = $ctx['page'];
        $containerId = (string) ($s['tracking_container_id'] ?? '');
        $loadsSelf = $on && !empty($s['tracking_load_container']) && $containerId !== '';
        if ($loadsSelf) {
            $loaders = self::containerLoaders($containerId, $ctx['site_kit'], $ctx['gtm4wp']);
            if ($loaders === [] && $page !== null && in_array($containerId, array_column($page['gtm'], 'id'), true)) {
                $loaders[] = 'a snippet on the front page';
            }
            if ($loaders !== []) {
                $out[] = self::finding('container_loaded_twice', self::WARNING, 'Container ' . $containerId . ' is loaded by ' . implode(' and ', $loaders) . ' and the wizard is set to load it too. The wizard skips its own copy only when the other one is already in the page at that moment; otherwise the container runs twice and every tag counts double.', 'Switch tracking_load_container off.', 'set_offerte_settings');
            }
        }
        if ($on && $page !== null) {
            $layer = (string) ($s['tracking_datalayer_name'] ?? 'dataLayer');
            if ($page['gtm'] === [] && !$loadsSelf && ($tracking === 'datalayer' || $page['gtag'] === [])) {
                $out[] = self::finding('tracking_without_tag', self::WARNING, $tracking === 'gtag'
                    ? 'Tracking is "gtag" but the front page loads no gtag.js and no Tag Manager container: the event is only pushed into "' . $layer . '", where nothing reads it.'
                    : 'Tracking is "datalayer" but the front page loads no Tag Manager container: the event is pushed into "' . $layer . '", where nothing reads it.', 'Load a container (GTM4WP, Site Kit, set_site_code, or tracking_container_id with tracking_load_container), or switch tracking off. audit_tracking shows what the front page loads.', 'audit_tracking');
            } elseif ($tracking === 'gtag' && $page['gtag'] === []) {
                $out[] = self::finding('gtag_missing', self::INFO, 'Tracking is "gtag" but the front page has no gtag.js: the wizard falls back to the data layer push only.', 'Set tracking to "datalayer", or let Site Kit place the Analytics snippet.', 'set_offerte_settings');
            }
            $names = array_values(array_unique(array_filter(array_map(function (array $tag) {
                return isset($tag['data_layer']) ? (string) $tag['data_layer'] : '';
            }, $page['gtm']))));
            if ($names !== [] && !in_array($layer, $names, true)) {
                $out[] = self::finding('data_layer_name_differs', self::WARNING, 'The wizard pushes into "' . $layer . '" but the container on the front page reads "' . implode('", "', $names) . '": the event never reaches it.', 'Set tracking_datalayer_name to "' . $names[0] . '".', 'set_offerte_settings');
            }
        } elseif ($on && $ctx['page_error'] !== null) {
            $out[] = self::finding('front_page_not_checked', self::INFO, 'Whether a tag reads the event could not be checked: ' . $ctx['page_error'], 'Run audit_tracking, or look at the page with Tag Assistant.', 'audit_tracking');
        }
        if ($personal !== []) {
            // TrackingPayload::build(): "ga4" never carries personal data because Google does not allow it.
            if ($tracking === 'gtag') {
                $out[] = self::finding('personal_data_to_google', self::PROBLEM, 'Tracking is "gtag" and the event carries ' . implode(', ', $personal) . ': names, e-mail addresses and phone numbers are sent straight to Google Analytics, which its terms do not allow.', 'Set tracking_payload to "ga4" or switch tracking_pii off.', 'set_offerte_settings');
            }
            $consent = (!empty($ctx['site_kit']['consent_mode'])) || (!empty($ctx['gtm4wp']['consent_mode'])) || ($page !== null && !empty($page['consent_default'])) || $ctx['consent_plugins'] !== [];
            if (!$consent) {
                $out[] = self::finding('personal_data_without_consent', self::PROBLEM, 'The event carries personal data (' . implode(', ', $personal) . ') but the site shows no consent set-up: no consent plugin, no consent mode in Site Kit or GTM4WP and no consent default on the front page.', 'Switch tracking_pii off, or have the owner set up consent first.', 'set_offerte_settings');
            }
        }
        if ($on && (string) ($s['tracking_payload'] ?? '') === 'ga4' && isset($d['tracking_event']) && (string) ($s['tracking_event'] ?? '') === (string) $d['tracking_event']) {
            $out[] = self::finding('ga4_event_name', self::INFO, 'The parameters are a GA4 lead but the event is still called "' . (string) $s['tracking_event'] . '"; the plugin advises "generate_lead" there.', 'Set tracking_event to "generate_lead" if the container expects that name.', 'set_offerte_settings');
        }

        // Plugin::activate() schedules ow_cleanup; Uploads::cleanup() deletes floor plans after retention_days.
        if (empty($ctx['cleanup_scheduled'])) {
            $out[] = self::finding('cleanup_not_scheduled', self::WARNING, 'The daily clean-up (ow_cleanup) is not scheduled: uploaded floor plans are never deleted, whatever retention_days says.', 'Deactivate and activate the plugin once in wp-admin > Plugins; that schedules it again.', '');
        }
        // Storage: requests are private posts; nothing in the plugin deletes them (uninstall.php keeps them too).
        if ((int) ($ctx['requests']['older_than_limit'] ?? 0) > 0) {
            $out[] = self::finding('old_requests_kept', self::INFO, (int) $ctx['requests']['older_than_limit'] . ' request(s) are older than ' . self::OLD_REQUEST_DAYS . ' days. The plugin never deletes requests (retention_days only covers floor plan files), so names, addresses and phone numbers stay until someone removes them.', 'The owner removes old requests in wp-admin > Offerte-aanvragen; these tools cannot delete them.', '');
        }
        // Updater: an empty update_url switches the plugin's own updates off.
        $updateUrl = (string) ($s['update_url'] ?? '');
        if ($updateUrl === '') {
            $out[] = self::finding('updates_off', self::INFO, 'update_url is empty: the plugin does not look for new versions.', 'The owner fills it in under wp-admin > Settings > Offerte Wizard > Over en updates, or updates by uploading the zip.', '');
        } elseif ($ctx['default_update_url'] !== '' && $updateUrl !== $ctx['default_update_url']) {
            $out[] = self::finding('update_url_changed', self::WARNING, 'update_url is not the plugin\'s own release address but points at ' . self::host($updateUrl) . ': new plugin code would be installed from there.', 'Ask the owner whether that is intended; it is changed in wp-admin > Settings > Offerte Wizard > Over en updates.', '');
        }
        return $out;
    }

    private static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : 'another address';
    }

    /** @return array{id: string, severity: string, what: string, fix: string, tool: string} */
    private static function finding(string $id, string $severity, string $what, string $fix, string $tool): array
    {
        return ['id' => $id, 'severity' => $severity, 'what' => $what, 'fix' => $fix, 'tool' => $tool];
    }

    /** @return array{problem: int, warning: int, info: int} */
    public static function counts(array $findings): array
    {
        $out = [self::PROBLEM => 0, self::WARNING => 0, self::INFO => 0];
        foreach ($findings as $finding) {
            $out[$finding['severity']]++;
        }
        return $out;
    }
}
