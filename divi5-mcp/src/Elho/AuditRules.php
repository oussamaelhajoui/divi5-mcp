<?php
namespace Divi5Mcp\Elho;

/**
 * audit_elho: what needs attention in a set-up of "Elho Modules for Divi 5", each with a fix (pure). Every check
 * follows from the plugin's source (version 3.4.12); the comment above a check names where the behaviour lives.
 */
final class AuditRules
{
    const PROBLEM = 'problem';
    const WARNING = 'warning';
    const INFO = 'info';
    const MAX_NAMED = 8;

    /**
     * @param array{
     *   site: array<string, mixed>, provider: array{active: bool, id: ?string, name: ?string, uncertain: string[]},
     *   pages: array<int, array{id: int, title: string, state: array<string, mixed>, elho_prints: bool, canonical_twice: bool, missing_attachments: array<int, string[]>, site_code: int}>,
     *   default_og_image_valid: bool, site_code_site_wide: int,
     *   forms: array<int, array{id: int, title: string, published: bool, path: string, recipient: string}>,
     *   admin_email_valid: bool, quote_hooks: bool, table: bool, requests: array{total: int, older_than_a_year: int},
     *   front_page: array{gtm: string[], gtag: string[]}|null, front_page_error: ?string,
     *   network_delete: bool, version: array{code: string, stored: string}
     * } $ctx
     * @return array<int, array{id: string, severity: string, what: string, fix: string, tool: string}>
     */
    public static function findings(array $ctx): array
    {
        $site = $ctx['site'];
        $provider = $ctx['provider'];
        $active = !empty($provider['active']);
        $name = $active ? (string) $provider['name'] : '';
        $pages = $ctx['pages'];
        $out = [];

        // uninstall.php: with the option on "yes" an uninstall drops the request table and deletes page settings.
        if (!empty($site[SiteRules::UNINSTALL])) {
            $out[] = self::finding('uninstall_deletes_data', self::PROBLEM, 'delete_data_on_uninstall is on: deleting the plugin in wp-admin removes every stored quote request and the page settings for good.', 'Switch it off unless the owner is about to remove the plugin on purpose: set_elho_settings {changes: {delete_data_on_uninstall: false}}.', 'set_elho_settings');
        }
        if (!empty($ctx['network_delete'])) {
            $out[] = self::finding('uninstall_deletes_data_network', self::PROBLEM, 'The network-wide switch "delete all plugin data on uninstall" is on: an uninstall removes the plugin\'s data on every site of the network.', 'The network administrator switches it off in Network Admin > Settings > Elho Modules; it cannot be changed here.', '');
        }

        // should_render_seo(): "always" prints Elho's tags next to the SEO plugin's.
        if ($active && (string) ($site['provider_mode'] ?? 'auto') === 'always') {
            $out[] = self::finding('seo_two_systems_site', self::WARNING, 'provider_mode is "always" while ' . $name . ' is active: on every page with Elho SEO values both print description, canonical and Open Graph tags.', 'Set provider_mode to "auto" so ' . $name . ' prints the tags, unless the owner chose this: set_elho_settings {changes: {provider_mode: "auto"}}.', 'set_elho_settings');
        }
        $always = [];
        $unprinted = [];
        $twice = [];
        $withCode = [];
        $codeTwice = [];
        $missing = [];
        foreach ($pages as $page) {
            $state = $page['state'];
            $label = self::label($page);
            if ($active && (string) ($state['seo_override'] ?? 'auto') === 'always') {
                $always[] = $label;
            }
            $hasSeo = false;
            foreach (['meta_description', 'canonical', 'og_title', 'og_description'] as $key) {
                $hasSeo = $hasSeo || (string) ($state[$key] ?? '') !== '';
            }
            $hasSeo = $hasSeo || (int) ($state['og_image'] ?? 0) > 0 || (string) ($state['robots'] ?? 'default') !== 'default';
            if ($active && $hasSeo && empty($page['elho_prints'])) {
                $unprinted[] = $label;
            }
            if (!empty($page['canonical_twice'])) {
                $twice[] = $label;
            }
            $code = [];
            foreach (PageRules::CODE_ARGS as $argument => $key) {
                if ((string) ($state[$key] ?? '') !== '') {
                    $code[] = $argument;
                }
            }
            if ($code !== []) {
                $withCode[] = $label . ' (' . implode(', ', $code) . ')';
                if ((int) ($page['site_code'] ?? 0) > 0) {
                    $codeTwice[] = $label;
                }
            }
            foreach ($page['missing_attachments'] as $id => $settings) {
                $missing[] = $label . ': attachment ' . (int) $id . ' in ' . implode(', ', $settings);
            }
        }
        if ($always !== []) {
            $out[] = self::finding('seo_two_systems_pages', self::WARNING, self::count($always, 'page') . ' set to "always" while ' . $name . ' is active, so Elho and ' . $name . ' both print SEO tags there: ' . self::names($always) . '.', 'Set seo_override back to "auto" on these pages, unless the owner chose this: set_elho_page_settings.', 'set_elho_page_settings');
        }
        if ($unprinted !== []) {
            $out[] = self::finding('seo_values_not_printed', self::INFO, self::count($unprinted, 'page') . ' with Elho SEO values that are not printed, because ' . $name . ' prints the SEO tags: ' . self::names($unprinted) . '.', 'Keep the values in one place: write them in ' . $name . ' with set_seo and clear the Elho fields, or leave them as a fallback. get_elho_page_settings shows who prints each tag; audit_seo names the fields where both hold another value.', 'get_elho_page_settings');
        }
        // seo_provider_active(): Site Kit and three others count as an SEO plugin only where is_plugin_active() exists.
        if (!$active && $provider['uncertain'] !== [] && (string) ($site['provider_mode'] ?? 'auto') === 'auto') {
            $out[] = self::finding('seo_provider_uncertain', self::WARNING, implode(' and ', $provider['uncertain']) . ' is active. The plugin treats it as an SEO plugin only on requests where WordPress has its plugin functions loaded, so in mode "auto" its SEO tags may be printed on one request and left out on another.', 'Choose it explicitly: provider_mode "always" when Elho should print the SEO tags (no SEO plugin is active), or install one SEO plugin and keep "auto".', 'set_elho_settings');
        }
        // render_head(): seo_value() falls back to the site default, also for the canonical.
        if ((string) ($site['canonical'] ?? '') !== '') {
            $out[] = self::finding('default_canonical', self::WARNING, 'The site-wide default canonical is set (' . (string) $site['canonical'] . '): every page without its own Elho canonical points search engines to that one address when Elho prints the SEO tags.', 'Clear it: set_elho_settings {changes: {canonical: ""}}. Set a canonical per page only where a page really duplicates another.', 'set_elho_settings');
        }
        if ($twice !== []) {
            $out[] = self::finding('canonical_two_tags', self::WARNING, self::count($twice, 'page') . ' with an Elho canonical that differs from the canonical WordPress prints itself, so two different canonical tags are in the head: ' . self::names($twice) . '.', 'Clear the Elho canonical (set_elho_page_settings {changes: {canonical: ""}}) or use an SEO plugin, which replaces WordPress\'s own tag.', 'set_elho_page_settings');
        }
        // filter_robots(): only the page's own value is used.
        if ((string) ($site['robots'] ?? 'default') !== 'default') {
            $out[] = self::finding('default_robots_unused', self::INFO, 'The site-wide default robots value "' . (string) $site['robots'] . '" is stored, but the plugin never prints it as a robots tag (only a page\'s own value is printed).', 'Set robots per page with set_elho_page_settings, or in the SEO plugin; reset the default with set_elho_settings {changes: {robots: "default"}}.', 'set_elho_settings');
        }
        if ((int) ($site['og_image'] ?? 0) > 0 && empty($ctx['default_og_image_valid'])) {
            $out[] = self::finding('default_og_image_missing', self::PROBLEM, 'The site-wide default Open Graph image is attachment ' . (int) $site['og_image'] . ', which is not an image in the media library: nothing is printed for it.', 'Pick an existing image (list_media) or clear it: set_elho_settings {changes: {og_image: 0}}.', 'set_elho_settings');
        }

        // render_head(), render_body_open(), render_footer(): the code fields are printed as they are stored.
        if ($withCode !== []) {
            $out[] = self::finding('page_code', self::INFO, self::count($withCode, 'page') . ' with its own code in the head, after <body> or before </body>: ' . self::names($withCode) . '.', 'Read it with get_elho_page_settings and check that the owner knows each script; remove one with set_elho_code {post_id, head: ""}.', 'get_elho_page_settings');
        }
        if ($codeTwice !== []) {
            $out[] = self::finding('page_code_two_mechanisms', self::WARNING, self::count($codeTwice, 'page') . ' where both an Elho code field and a site code snippet of this server (set_site_code) print code: ' . self::names($codeTwice) . '.', 'Keep each script in one place so it is not loaded twice: compare get_elho_page_settings with list_site_code.', 'list_site_code');
        }
        if ((string) ($site['head_code'] ?? '') !== '') {
            $out[] = (int) ($ctx['site_code_site_wide'] ?? 0) > 0
                ? self::finding('default_head_code', self::WARNING, 'The plugin\'s site-wide head code is set and this server has site-wide code snippets too (set_site_code): two mechanisms print code in the head of every page.', 'Keep each script in one place: compare get_elho_settings with list_site_code.', 'list_site_code')
                : self::finding('default_head_code', self::INFO, 'The plugin\'s site-wide head code is set: it is printed on every page that has no head code of its own.', 'Read it with get_elho_settings and check that the owner knows each script; remove it with set_elho_code {head: ""}.', 'get_elho_settings');
        }
        // valid_image_id(): a rule for something that is not an image is skipped without a word.
        if ($missing !== []) {
            $out[] = self::finding('image_missing', self::PROBLEM, self::count($missing, 'image setting') . ' pointing at an attachment that is not an image in the media library, so no preload and no loading rule is applied: ' . self::names($missing) . '.', 'Pick the image again (list_media) with set_elho_page_settings, or remove the rule.', 'set_elho_page_settings');
        }

        // Quote forms (QuoteModule).
        $forms = $ctx['forms'];
        $published = array_values(array_filter($forms, static function (array $form): bool {
            return !empty($form['published']);
        }));
        if ($published !== [] && empty($ctx['quote_hooks'])) {
            // Modules.php: the submit handler is registered only when Divi 5's module interface is loaded.
            $out[] = self::finding('quote_cannot_submit', self::PROBLEM, 'A quote form is on a published page, but the plugin has not registered its submit handler (it does so only when Divi 5 is loaded): visitors cannot send the form.', 'Activate Divi 5, then test the form on the page.', '');
        }
        if (($published !== [] || (int) $ctx['requests']['total'] > 0 || !empty($ctx['quote_hooks'])) && empty($ctx['table'])) {
            // install_table() runs on activation and on a version change, both only with Divi 5 loaded.
            $out[] = self::finding('quote_table_missing', self::PROBLEM, 'The table for quote requests does not exist: requests are mailed but not stored, and wp-admin > Elho Offertes stays empty.', 'With Divi 5 active, deactivate and activate the plugin once so it creates its table.', '');
        }
        $empty = [];
        $invalid = [];
        $recipients = [];
        foreach ($published as $form) {
            $label = self::label($form) . ' at ' . $form['path'];
            $recipient = (string) $form['recipient'];
            if ($recipient === '') {
                $empty[] = $label;
            } elseif (preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $recipient) !== 1) {
                $invalid[] = $label;
            } else {
                $recipients[strtolower($recipient)] = true;
            }
        }
        // config_from_attrs(): an empty or unusable recipient falls back to the WordPress admin address.
        if ($empty !== []) {
            $out[] = empty($ctx['admin_email_valid'])
                ? self::finding('quote_no_recipient', self::PROBLEM, self::count($empty, 'quote form') . ' without a recipient, and the WordPress admin address is not a valid e-mail address: requests are mailed nowhere. ' . self::names($empty) . '.', 'Ask the owner for the address and set recipientEmail on the form with update_module {confirm_recipient_change: true}.', 'update_module')
                : self::finding('quote_no_recipient', self::WARNING, self::count($empty, 'quote form') . ' without a recipient: requests go to the WordPress admin address, which is often not the owner\'s. ' . self::names($empty) . '.', 'Ask the owner which address should get the requests and set recipientEmail on the form with update_module {confirm_recipient_change: true}.', 'update_module');
        }
        if ($invalid !== []) {
            $out[] = self::finding('quote_recipient_invalid', self::PROBLEM, self::count($invalid, 'quote form') . ' whose recipient is not an e-mail address; the plugin then mails the WordPress admin address instead. ' . self::names($invalid) . '.', 'Ask the owner for the address and set recipientEmail with update_module {confirm_recipient_change: true}.', 'update_module');
        }
        ksort($recipients);
        if (count($recipients) > 1) {
            $out[] = self::finding('quote_recipients_differ', self::WARNING, 'The quote forms on published pages mail ' . count($recipients) . ' different addresses: ' . implode(', ', array_keys($recipients)) . '.', 'Ask the owner whether that is intended; change one with update_module {confirm_recipient_change: true}.', 'update_module');
        }
        // assets/header.js: after a successful submit the form pushes the event elho_quote_submit to the dataLayer.
        if ($published !== []) {
            if ($ctx['front_page'] === null) {
                $out[] = self::finding('quote_event_unchecked', self::INFO, 'The quote form sends the dataLayer event "' . QuoteRules::EVENT . '" after a successful request; whether a tag picks it up could not be checked: ' . (string) ($ctx['front_page_error'] ?? 'the front page could not be read.'), 'Run audit_tracking.', 'audit_tracking');
            } elseif ($ctx['front_page']['gtm'] === [] && $ctx['front_page']['gtag'] === []) {
                $out[] = self::finding('quote_event_no_tag', self::WARNING, 'The quote form pushes the event "' . QuoteRules::EVENT . '" to the dataLayer after a successful request, but the front page has no Tag Manager container and no Google tag: nothing measures the requests.', 'Add a container (get_gtm_settings / set_gtm_settings, or Site Kit) and a trigger on the custom event "' . QuoteRules::EVENT . '"; then audit_tracking.', 'audit_tracking');
            } elseif ($ctx['front_page']['gtm'] === []) {
                $out[] = self::finding('quote_event_gtag_only', self::INFO, 'The quote form pushes the event "' . QuoteRules::EVENT . '" to the dataLayer. The site has a Google tag but no Tag Manager container: a plain dataLayer push is not a gtag event, so Analytics does not record it by itself.', 'Use a Tag Manager container with a trigger on the custom event "' . QuoteRules::EVENT . '".', 'audit_tracking');
            }
        }
        // The plugin has no clean-up: a request stays until someone deletes it in wp-admin > Elho Offertes.
        if ((int) $ctx['requests']['older_than_a_year'] > 0) {
            $out[] = self::finding('old_requests', self::INFO, (int) $ctx['requests']['older_than_a_year'] . ' of ' . (int) $ctx['requests']['total'] . ' stored quote requests are older than a year. The plugin never deletes requests by itself.', 'Personal data should not be kept longer than needed: the owner removes old requests in wp-admin > Elho Offertes. Requests cannot be deleted through this server.', '');
        }
        // maybe_upgrade(): the stored version follows the code only with Divi 5 loaded.
        if ($ctx['version']['stored'] !== '' && $ctx['version']['stored'] !== $ctx['version']['code']) {
            $out[] = self::finding('upgrade_not_run', self::INFO, 'The plugin code is version ' . $ctx['version']['code'] . ' but its stored version is ' . $ctx['version']['stored'] . ': its upgrade step (which creates or updates the request table) has not run, which happens while Divi 5 is not loaded.', 'Open any page with Divi 5 active; the plugin then runs the step itself.', '');
        }
        return $out;
    }

    /** @param array{id: int, title: string} $post */
    private static function label(array $post): string
    {
        return ((string) $post['title'] !== '' ? '"' . (string) $post['title'] . '"' : 'untitled') . ' (' . (int) $post['id'] . ')';
    }

    /** @param string[] $items */
    private static function count(array $items, string $noun): string
    {
        return count($items) . ' ' . $noun . (count($items) === 1 ? '' : 's');
    }

    /** @param string[] $items */
    private static function names(array $items): string
    {
        $shown = array_slice($items, 0, self::MAX_NAMED);
        return implode('; ', $shown) . (count($items) > count($shown) ? '; and ' . (count($items) - count($shown)) . ' more' : '');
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
