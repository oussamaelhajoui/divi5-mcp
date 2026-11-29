<?php
namespace Divi5Mcp\Offerte;

use Divi5Mcp\Mcp\ToolException;

/**
 * The settings of the Offerte Wizard plugin (option ow_settings) as the tools show and change them (pure). The names,
 * limits and allowed values follow OfferteWizard\Settings::sanitize() of version 1.10.1; the plugin's own sanitize()
 * still decides what is stored. The lists of choices are replaced by the installed plugin's own constants when the
 * WordPress side passes them in ("live").
 */
final class SettingsRules
{
    const NAME = 'Offerte Wizard';
    const SLUG = 'offerte-wizard';
    const TESTED = '1.10.1';
    const RECIPIENT = 'recipient';
    const RECIPIENT_TOOL = 'set_offerte_recipient';

    /** Groups in the order of the answer: id => [label, where it is in wp-admin > Settings > Offerte Wizard]. */
    const GROUPS = [
        'general' => ['General', 'tab "Aanvragen en mails", card "Aanvragen"; tab "Uiterlijk", card "Laden"'],
        'prices' => ['Prices per square metre', 'tab "Prijzen"'],
        'texts' => ['End screen and its texts', 'tab "Aanvragen en mails", card "1. Eindscherm"'],
        'mails' => ['E-mails', 'tab "Aanvragen en mails", cards "2. Mail naar de klant" and "3. Knoppen in de mail aan jou"'],
        'appearance' => ['Colours and logo', 'tab "Uiterlijk", card "Huisstijl"'],
        'floor_plan' => ['Floor plan reading: mode and AI', 'tab "Bouwplan"'],
        'uploads' => ['Uploads and retention', 'tab "Bouwplan"'],
        'tracking' => ['Tracking (measurement)', 'tab "Meten"'],
        'updates' => ['Updates', 'tab "Over en updates"'],
    ];

    /** Choices as in version 1.10.1; see live(). */
    const CHOICES = [
        'customer_mail' => ['uit', 'aan'],
        'mode' => ['auto', 'ai', 'tekst', 'handmatig'],
        'ai_provider' => ['claude', 'openai'],
        'tracking' => ['uit', 'datalayer', 'gtag'],
        'tracking_payload' => ['gforms', 'ga4', 'custom'],
    ];

    /** What each choice means. */
    const CHOICE_NOTES = [
        'customer_mail' => ['uit' => 'no e-mail to the customer', 'aan' => 'the customer gets a confirmation e-mail'],
        'mode' => ['auto' => 'AI when a key is stored, else the text of a PDF, else attachment only', 'ai' => 'AI only', 'tekst' => 'text layer of a PDF only, no external service', 'handmatig' => 'the floor plan is only attached to the mail'],
        'ai_provider' => ['claude' => 'Claude (Anthropic)', 'openai' => 'OpenAI'],
        'tracking' => ['uit' => 'off: nothing is sent', 'datalayer' => 'push to the Tag Manager data layer', 'gtag' => 'data layer push plus gtag("event") when gtag exists (Site Kit)'],
        'tracking_payload' => ['gforms' => 'Gravity Forms compatible: customer_name, customer_mail, customer_tel, customer_id, customer_value, customer_valuta', 'ga4' => 'standard GA4 lead: form_id, form_name, request_id, value, currency; never personal data', 'custom' => 'own parameters from tracking_mapping'],
    ];

    /**
     * key => [group, type, limits, what it does]. Types: switch, choice, line (one line of text), text (several lines),
     * price, decimal, int, email, color, logo, event, event_optional, layer, currency, container, mapping, readonly.
     */
    const FIELDS = [
        'recipient' => ['general', 'email', [], 'Where every new quote request is mailed, and the reply-to address of quotes sent to customers. Empty = the WordPress admin address. Any other address is set with set_offerte_recipient (asks the user to confirm).'],
        'brand_name' => ['general', 'line', ['max' => 60, 'empty' => false], 'Business name in the e-mails to the customer.'],
        'load_everywhere' => ['general', 'switch', [], 'Load the wizard script on every page. Only needed when the wizard sits in a theme template; on a page or in a module the plugin finds it itself.'],

        'price_stuc_wand_min' => ['prices', 'price', [], 'Plastering walls, from (per m2, including labour, material and VAT).'],
        'price_stuc_wand_max' => ['prices', 'price', [], 'Plastering walls, up to (per m2).'],
        'price_stuc_plafond_min' => ['prices', 'price', [], 'Plastering ceilings, from (per m2).'],
        'price_stuc_plafond_max' => ['prices', 'price', [], 'Plastering ceilings, up to (per m2).'],
        'price_schilder_min' => ['prices', 'price', [], 'Painting, from (per m2 of walls plus ceilings).'],
        'price_schilder_max' => ['prices', 'price', [], 'Painting, up to (per m2).'],

        'show_price' => ['texts', 'switch', [], 'End screen: true shows the calculated price range, false shows a "we will contact you" message. The owner always gets the price in his own mail.'],
        'price_disclaimer' => ['texts', 'text', ['max' => 600, 'empty' => false], 'Explanation under the price range, and at the bottom of a quote mail with the calculated price.'],
        'shown_price_extra' => ['texts', 'text', ['max' => 500, 'empty' => true], 'Optional extra text in a card under the price. Empty = not shown.'],
        'hidden_price_title' => ['texts', 'line', ['max' => 80, 'empty' => false], 'Title of the message shown instead of the price.'],
        'hidden_price_message' => ['texts', 'text', ['max' => 500, 'empty' => false], 'Text of the message shown instead of the price; also at the bottom of the confirmation mail without a price.'],

        'customer_mail' => ['mails', 'choice', [], 'Whether the customer gets an e-mail after a request.'],
        'mail_price' => ['mails', 'switch', [], 'Put the calculated price in the customer mail: the customer then gets the quote at once and the request is marked as sent. Without a calculated price the customer gets the confirmation without a price.'],
        'quote_intro' => ['mails', 'text', ['max' => 1000, 'empty' => false], 'Opening text of a mail that holds a price (a quote).'],
        'owner_link_send' => ['mails', 'switch', [], 'Button "send quote to customer" in the mail to the owner (one click plus a confirmation page).'],
        'owner_link_admin' => ['mails', 'switch', [], 'Button "open request" in the mail to the owner (opens the request in wp-admin).'],

        'logo_url' => ['appearance', 'logo', [], 'Logo in the wizard: an http(s) address or a path from the domain root starting with "/". Empty = no logo.'],
        'color_accent' => ['appearance', 'color', [], 'Accent colour.'],
        'color_dark' => ['appearance', 'color', [], 'Dark colour (text and buttons).'],
        'color_soft' => ['appearance', 'color', [], 'Light background colour.'],

        'mode' => ['floor_plan', 'choice', [], 'How an uploaded floor plan is read by default. A placement can override it with mode="...".'],
        'ai_provider' => ['floor_plan', 'choice', [], 'AI service that reads floor plans (only with the visitor\'s consent and a stored key).'],
        'ai_model' => ['floor_plan', 'line', ['max' => 80, 'empty' => true], 'Model name sent to the AI service. Empty = the plugin\'s default model for the provider.'],
        'ceiling_height' => ['floor_plan', 'decimal', ['min' => 2.0, 'max' => 4.0], 'Ceiling height in metres; walls = perimeter x this height.'],

        'max_upload_mb' => ['uploads', 'int', ['min' => 1, 'max' => 25], 'Largest floor plan upload in MB.'],
        'retention_days' => ['uploads', 'int', ['min' => 1, 'max' => 365], 'Days an uploaded floor plan file is kept; the daily clean-up deletes older files for good. The requests themselves are not deleted by the plugin.'],

        'tracking' => ['tracking', 'choice', [], 'Send one event per successful request.'],
        'tracking_event' => ['tracking', 'event', [], 'Event name: letters, digits, "_" and "-", 1 to 40 characters.'],
        'tracking_payload' => ['tracking', 'choice', [], 'Which parameters the event carries.'],
        'tracking_mapping' => ['tracking', 'mapping', [], 'Own parameters, used when tracking_payload is "custom": one line per parameter, name = source or name = "fixed text".'],
        'tracking_event_extra' => ['tracking', 'event_optional', [], 'Optional second event, sent right after the first with the same parameters. Empty = off.'],
        'tracking_datalayer_name' => ['tracking', 'layer', [], 'Name of the data layer variable (a JavaScript name, at most 41 characters). GTM4WP uses "dataLayer".'],
        'tracking_pii' => ['tracking', 'switch', [], 'Send personal data (name, e-mail, phone; with "custom" also city and postcode when mapped). Never applies to "ga4". Needs confirm_personal_data when it starts sending.'],
        'tracking_currency' => ['tracking', 'currency', [], 'Currency code of the value, three letters. The value is the middle of the calculated price range; without a price, value and currency are left out.'],
        'tracking_container_id' => ['tracking', 'container', [], 'Tag Manager container ID (GTM- plus 4 to 10 letters or digits), or empty. Only used when the plugin loads the container itself.'],
        'tracking_load_container' => ['tracking', 'switch', [], 'Let the wizard load the container itself (only when the page does not hold it yet). Needs tracking_container_id. Leave off when GTM4WP or Site Kit already loads the container.'],

        'update_url' => ['updates', 'readonly', [], 'Address of the update file the plugin installs new versions from. Shown, never changed here.'],
    ];

    /** Keys that are refused in "changes", with the reason. */
    const NEVER = [
        'ai_key' => 'The API key of the AI service is a secret: it is never read or written here. The owner enters it in wp-admin > Settings > Offerte Wizard > Bouwplan.',
        'ai_key_clear' => 'Removing the API key is the owner\'s step, in wp-admin > Settings > Offerte Wizard > Bouwplan.',
        'ai_key_configured' => 'ai_key_configured only reports whether a key is stored. The owner enters or removes the key in wp-admin > Settings > Offerte Wizard > Bouwplan.',
        'update_url' => 'update_url decides where the plugin\'s code comes from, so it cannot be changed through the MCP. The owner changes it in wp-admin > Settings > Offerte Wizard > Over en updates.',
    ];

    /** Price pairs the plugin keeps in order (it swaps a min that is above its max). */
    const PRICE_PAIRS = ['stuc_wand', 'stuc_plafond', 'schilder'];

    /** @return string[] keys the tools can change */
    public static function settableKeys(): array
    {
        $out = [];
        foreach (self::FIELDS as $key => $def) {
            if ($def[1] !== 'readonly') {
                $out[] = $key;
            }
        }
        return $out;
    }

    /**
     * The choices of a field: the installed plugin's own list when given, else the list of 1.10.1.
     *
     * @param array<string, string[]> $live
     * @return string[]
     */
    public static function choices(string $key, array $live = []): array
    {
        $list = isset($live[$key]) && is_array($live[$key]) && $live[$key] !== [] ? $live[$key] : (self::CHOICES[$key] ?? []);
        return array_values(array_map('strval', $list));
    }

    /**
     * The settings in the typed form the tools use: switches as booleans, numbers as numbers. The API key becomes
     * ai_key_configured; it is never part of the state.
     *
     * @param array<string, mixed> $settings the plugin's settings (Settings::get())
     * @return array<string, mixed>
     */
    public static function state(array $settings): array
    {
        $out = [];
        foreach (self::FIELDS as $key => $def) {
            if (!array_key_exists($key, $settings)) {
                continue;
            }
            $out[$key] = $def[1] === 'readonly' ? self::publicUrl(self::typed($def[1], $settings[$key])) : self::typed($def[1], $settings[$key]);
        }
        $out['ai_key_configured'] = isset($settings['ai_key']) && is_string($settings['ai_key']) && $settings['ai_key'] !== '';
        return $out;
    }

    /**
     * An address as it is shown: without a user name, password, query string or fragment, which can hold an access
     * token. The plugin's stored value is not touched.
     */
    public static function publicUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return $url === '' || preg_match('/[?#@]/', $url) !== 1 ? $url : '(an address that cannot be shown)';
        }
        $shown = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '') . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
        return $shown . (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) ? ' (query string or sign-in part not shown)' : '');
    }

    /** @param mixed $value */
    private static function typed(string $type, $value)
    {
        switch ($type) {
            case 'switch':
                return !empty($value);
            case 'price':
            case 'decimal':
                return is_numeric($value) ? (float) $value : 0.0;
            case 'int':
                return is_numeric($value) ? (int) $value : 0;
            default:
                return is_scalar($value) ? (string) $value : '';
        }
    }

    /** @param array<string, mixed> $state */
    public static function hash(array $state): string
    {
        ksort($state);
        return substr(sha1((string) json_encode($state)), 0, 16);
    }

    /** Settings of the installed plugin these tools do not know (a newer version); names only. @return string[] */
    public static function unknownKeys(array $settings): array
    {
        return array_values(array_diff(array_keys($settings), array_keys(self::FIELDS), ['ai_key']));
    }

    /**
     * Checks {setting: value} and returns the typed values. A value the plugin would silently replace by the previous
     * one is refused here with the rule, so the caller knows why.
     *
     * @param mixed $changes
     * @param array<string, mixed> $state current typed state
     * @param array<string, string[]> $live the installed plugin's own choice lists
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function changes($changes, array $state, array $live = []): array
    {
        if (is_object($changes)) {
            $changes = (array) $changes;
        }
        if (!is_array($changes) || $changes === []) {
            throw new ToolException('"changes" must be an object {setting: value} with at least one setting; get_offerte_settings lists them.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (isset(self::NEVER[$key])) {
                throw new ToolException(self::NEVER[$key]);
            }
            if (!isset(self::FIELDS[$key]) || !array_key_exists($key, $state)) {
                throw new ToolException(sprintf('Offerte Wizard has no setting "%s". Valid settings: %s.', $key, implode(', ', array_values(array_intersect(self::settableKeys(), array_keys($state))))));
            }
            $out[$key] = self::value($key, $value, $live);
        }
        $merged = array_merge($state, $out);
        foreach (self::PRICE_PAIRS as $pair) {
            $min = 'price_' . $pair . '_min';
            $max = 'price_' . $pair . '_max';
            if (isset($merged[$min], $merged[$max]) && (isset($out[$min]) || isset($out[$max])) && $merged[$min] > $merged[$max]) {
                throw new ToolException(sprintf('%s (%s) would be above %s (%s); the plugin would swap them. Pass both in the right order.', $min, self::show($merged[$min]), $max, self::show($merged[$max])));
            }
        }
        if (!empty($merged['tracking_load_container']) && (string) ($merged['tracking_container_id'] ?? '') === '' && (isset($out['tracking_load_container']) || isset($out['tracking_container_id']))) {
            throw new ToolException('tracking_load_container needs a container: pass tracking_container_id ("GTM-XXXXXXX") in the same call, or set tracking_load_container to false. Without a valid ID the plugin switches it off.');
        }
        return $out;
    }

    /** @param mixed $value @throws ToolException */
    public static function value(string $key, $value, array $live = [])
    {
        $def = self::FIELDS[$key];
        $limits = $def[2];
        switch ($def[1]) {
            case 'switch':
                if (!is_bool($value)) {
                    throw new ToolException(sprintf('%s is a switch: pass true or false.', $key));
                }
                return $value;
            case 'choice':
                $choices = self::choices($key, $live);
                if (!is_string($value) || !in_array($value, $choices, true)) {
                    throw new ToolException(sprintf('%s must be one of: %s.', $key, implode(', ', $choices)));
                }
                return $value;
            case 'price':
                $number = self::number($key, $value);
                if ($number <= 0 || $number > 1000) {
                    throw new ToolException(sprintf('%s must be a price per m2 above 0 and at most 1000 (the plugin accepts no 0).', $key));
                }
                return $number;
            case 'decimal':
                $number = self::number($key, $value);
                if ($number < $limits['min'] || $number > $limits['max']) {
                    throw new ToolException(sprintf('%s must be between %s and %s.', $key, self::show($limits['min']), self::show($limits['max'])));
                }
                return $number;
            case 'int':
                if (!is_int($value) || $value < $limits['min'] || $value > $limits['max']) {
                    throw new ToolException(sprintf('%s must be a whole number from %d to %d.', $key, $limits['min'], $limits['max']));
                }
                return $value;
            case 'readonly':
                throw new ToolException(sprintf('%s cannot be changed here.', $key));
        }
        if (!is_string($value)) {
            throw new ToolException(sprintf('%s must be text.', $key));
        }
        $text = trim(str_replace("\r\n", "\n", $value));
        switch ($def[1]) {
            case 'line':
            case 'text':
                if ($def[1] === 'line' && preg_match('/[\r\n]/', $text)) {
                    throw new ToolException(sprintf('%s is one line of text.', $key));
                }
                if ($text === '' && !$limits['empty']) {
                    throw new ToolException(sprintf('%s cannot be empty (the plugin would keep the previous text).', $key));
                }
                if (self::length($text) > $limits['max']) {
                    throw new ToolException(sprintf('%s is %d characters; at most %d.', $key, self::length($text), $limits['max']));
                }
                if ($text !== strip_tags($text)) {
                    throw new ToolException(sprintf('%s is plain text: the plugin removes HTML tags. Pass it without tags.', $key));
                }
                return $text;
            case 'email':
                if ($text !== '' && filter_var($text, FILTER_VALIDATE_EMAIL) === false) {
                    throw new ToolException(sprintf('%s must be one e-mail address, or "" for the WordPress admin address.', $key));
                }
                return $text;
            case 'color':
                if (!preg_match('/^#[0-9a-fA-F]{6}$/D', $text)) {
                    throw new ToolException(sprintf('%s must be a colour as #rrggbb.', $key));
                }
                return strtolower($text);
            case 'logo':
                if ($text !== '' && !preg_match('#^(/|https?://)[^\s"\'<>]+$#D', $text)) {
                    throw new ToolException(sprintf('%s must be an http(s) address or a path starting with "/", without spaces or quotes; "" removes the logo.', $key));
                }
                return $text;
            case 'event':
            case 'event_optional':
                if ($text === '' && $def[1] === 'event_optional') {
                    return '';
                }
                if (!preg_match('/^[A-Za-z0-9_\-]{1,40}$/D', $text)) {
                    throw new ToolException(sprintf('%s must be an event name of 1 to 40 letters, digits, "_" or "-" (for example generate_lead)%s.', $key, $def[1] === 'event_optional' ? ', or "" for none' : ''));
                }
                return $text;
            case 'layer':
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/D', $text)) {
                    throw new ToolException(sprintf('%s must be a JavaScript variable name (letters, digits, "_", not starting with a digit, at most 41 characters), for example dataLayer.', $key));
                }
                return $text;
            case 'currency':
                $text = strtoupper($text);
                if (!preg_match('/^[A-Z]{3}$/D', $text)) {
                    throw new ToolException(sprintf('%s must be a currency code of three letters, for example EUR.', $key));
                }
                return $text;
            case 'container':
                $text = strtoupper($text);
                if ($text !== '' && !preg_match('/^GTM-[A-Z0-9]{4,10}$/D', $text)) {
                    throw new ToolException(sprintf('%s must be a Tag Manager container ID: "GTM-" plus 4 to 10 letters or digits, or "" for none.', $key));
                }
                return $text;
            default: // mapping: the installed plugin's own parser decides (see MappingRules); here only the type
                if ($text === '') {
                    throw new ToolException(sprintf('%s cannot be empty (the plugin would put its default mapping back).', $key));
                }
                return $text;
        }
    }

    /** @param mixed $value @throws ToolException */
    private static function number(string $key, $value): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new ToolException(sprintf('%s must be a number (for example 17.5), not text.', $key));
        }
        $number = (float) $value;
        if (round($number, 4) !== $number) {
            throw new ToolException(sprintf('%s: at most 4 decimals.', $key));
        }
        return $number;
    }

    private static function length(string $text): int
    {
        return function_exists('mb_strlen') ? (int) mb_strlen($text, 'UTF-8') : strlen($text);
    }

    /** @param mixed $value */
    private static function show($value): string
    {
        return is_float($value) ? self::decimalText($value, '.') : (string) $value;
    }

    private static function decimalText(float $value, string $point): string
    {
        $text = number_format($value, 4, $point, '');
        return rtrim(rtrim($text, '0'), $point);
    }

    /**
     * The settings as the plugin's settings form would post them: every known field, switches that are off left out,
     * numbers with a decimal comma (the plugin's number parser reads "1.125" as 1125 but "1,125" as 1.125). The API key
     * field is left out, which the plugin reads as "unchanged"; update_url is posted as it is stored.
     *
     * @param array<string, mixed> $state typed state with the changes merged in
     * @param array<string, mixed> $settings the plugin's current settings (for update_url and settings these tools do not know)
     * @return array<string, string>
     */
    public static function form(array $state, array $settings): array
    {
        $form = [];
        foreach (self::FIELDS as $key => $def) {
            if (!array_key_exists($key, $state)) {
                continue;
            }
            $value = $state[$key];
            switch ($def[1]) {
                case 'switch':
                    if ($value) {
                        $form[$key] = '1';
                    }
                    break;
                case 'price':
                case 'decimal':
                    $form[$key] = self::decimalText((float) $value, ',');
                    break;
                default:
                    $form[$key] = (string) $value;
            }
        }
        if (isset($settings['update_url']) && is_scalar($settings['update_url'])) {
            $form['update_url'] = (string) $settings['update_url'];
        }
        // Settings of a newer plugin version: carried over as they are stored, as far as a form field can.
        foreach (self::unknownKeys($settings) as $key) {
            if ($key === 'ai_key_clear' || !is_scalar($settings[$key]) || $settings[$key] === false || $settings[$key] === 0 || $settings[$key] === '') {
                continue;
            }
            $form[$key] = is_float($settings[$key]) ? self::decimalText($settings[$key], ',') : (string) $settings[$key];
        }
        return $form;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $changes
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $state, array $changes): array
    {
        $diff = [];
        foreach ($changes as $key => $value) {
            if (!array_key_exists($key, $state) || $state[$key] !== $value) {
                $diff[$key] = ['from' => $state[$key] ?? null, 'to' => $value];
            }
        }
        return $diff;
    }

    /** A recipient that needs no confirmation: the admin address (empty = the plugin falls back to it) or no change. */
    public static function recipientIsKnown(string $recipient, string $current, string $adminEmail): bool
    {
        return $recipient === '' || strcasecmp($recipient, $current) === 0 || ($adminEmail !== '' && strcasecmp($recipient, $adminEmail) === 0);
    }

    /**
     * What a set of changes means, for the dry run.
     *
     * @param array<string, array{from: mixed, to: mixed}> $diff
     * @param array<string, mixed> $after typed state after the change
     * @param array{personal_before?: string[], personal_after?: string[], loaders?: string[]} $ctx
     * @return string[]
     */
    public static function warnings(array $diff, array $after, array $ctx = []): array
    {
        $out = [];
        $on = (string) ($after['tracking'] ?? 'uit') !== 'uit';
        $before = $ctx['personal_before'] ?? [];
        $personal = $ctx['personal_after'] ?? [];
        if ($personal !== [] && $before === []) {
            $out[] = 'PERSONAL DATA: from now on every successful request puts ' . implode(', ', $personal) . ' (the customer\'s own details) into the data layer, where every tag in the container can read them'
                . ((string) ($after['tracking'] ?? '') === 'gtag' ? ', and sends them to Google through gtag' : '')
                . '. Only with the owner\'s agreement, a consent set-up and a matching privacy policy. This needs confirm_personal_data: true.';
        } elseif ($personal !== [] && array_diff($personal, $before) !== []) {
            $out[] = 'PERSONAL DATA: the event now also carries ' . implode(', ', array_values(array_diff($personal, $before))) . '.';
        }
        if ($on && $personal !== [] && (string) ($after['tracking'] ?? '') === 'gtag' && (isset($diff['tracking']) || isset($diff['tracking_pii']) || isset($diff['tracking_payload']) || isset($diff['tracking_mapping']))) {
            $out[] = 'tracking "gtag" sends the parameters straight to Google Analytics, which does not allow names, e-mail addresses or phone numbers. Use tracking_payload "ga4", or switch tracking_pii off.';
        }
        if (isset($diff['tracking']) && $diff['tracking']['from'] === 'uit') {
            $out[] = 'Tracking goes on: one event "' . (string) ($after['tracking_event'] ?? '') . '" per successful request. get_offerte_tracking_preview shows exactly what is sent.';
        }
        if ($on && isset($diff['tracking_payload']) && $diff['tracking_payload']['to'] === 'ga4' && (string) ($after['tracking_event'] ?? '') === 'gforms_submission') {
            $out[] = 'With the GA4 lead parameters the plugin advises the event name "generate_lead" instead of "gforms_submission".';
        }
        if (isset($diff['tracking_container_id']) && $diff['tracking_container_id']['to'] !== '') {
            $out[] = 'Container ' . $diff['tracking_container_id']['to'] . ': when the plugin loads it, every tag in that container fires on the wizard pages and reads the data layer. Only use a container ID the owner gave you.';
        }
        if (!empty($after['tracking_load_container']) && !empty($ctx['loaders']) && (isset($diff['tracking_load_container']) || isset($diff['tracking_container_id']) || isset($diff['tracking']))) {
            $out[] = 'Container ' . (string) ($after['tracking_container_id'] ?? '') . ' is already loaded by ' . implode(' and ', $ctx['loaders']) . '. Leave tracking_load_container off: the wizard only skips its own copy when the other one is already in the page at that moment, otherwise the container loads twice and every tag counts double.';
        }
        if (isset($diff['tracking_datalayer_name']) && $diff['tracking_datalayer_name']['to'] !== 'dataLayer') {
            $out[] = 'A data layer name other than "dataLayer" must match the container snippet on the site.';
        }
        if (isset($diff['show_price']) && $diff['show_price']['to'] === true) {
            $out[] = 'show_price: visitors see the calculated price range on the end screen. Check the prices per m2 with the owner first.';
        }
        if (isset($diff['mail_price']) && $diff['mail_price']['to'] === true) {
            $out[] = 'mail_price: the customer gets the quote with the calculated price at once, without the owner looking at it first.';
        }
        if (isset($diff['customer_mail']) && $diff['customer_mail']['to'] === 'aan') {
            $out[] = 'customer_mail: the site starts e-mailing every customer a confirmation.';
        }
        if (isset($diff['mode']) && $diff['mode']['to'] === 'ai') {
            $out[] = 'mode "ai": floor plans are sent to the AI service (with the visitor\'s consent) and need a stored API key' . (empty($after['ai_key_configured']) ? '; NO key is stored, so plans would only be attached' : '') . '.';
        }
        if (isset($diff['retention_days']) && $diff['retention_days']['to'] < $diff['retention_days']['from']) {
            $out[] = sprintf('retention_days %d -> %d: at the next daily clean-up every floor plan file older than %d days is deleted for good. This needs confirm_shorter_retention: true.', $diff['retention_days']['from'], $diff['retention_days']['to'], $diff['retention_days']['to']);
        }
        return $out;
    }

    /**
     * The confirmations a change needs: argument => why.
     *
     * @param array<string, array{from: mixed, to: mixed}> $diff
     * @param array{personal_before?: string[], personal_after?: string[]} $ctx
     * @return array<string, string>
     */
    public static function confirmations(array $diff, array $ctx = []): array
    {
        $out = [];
        if (($ctx['personal_after'] ?? []) !== [] && ($ctx['personal_before'] ?? []) === []) {
            $out['confirm_personal_data'] = 'the event would start carrying personal data (' . implode(', ', $ctx['personal_after']) . ')';
        }
        if (isset($diff['retention_days']) && $diff['retention_days']['to'] < $diff['retention_days']['from']) {
            $out['confirm_shorter_retention'] = 'a shorter retention deletes older floor plan files for good';
        }
        return $out;
    }

    /**
     * The answer of get_offerte_settings per group.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $defaults the plugin's defaults, typed
     * @param array<string, string[]> $live
     * @return array<string, array{label: string, where: string, settings: array<string, array>}>
     */
    public static function grouped(array $state, array $defaults, array $live = []): array
    {
        $out = [];
        foreach (self::GROUPS as $id => $group) {
            $out[$id] = ['label' => $group[0], 'where' => 'wp-admin > Settings > Offerte Wizard, ' . $group[1], 'settings' => []];
        }
        foreach (self::FIELDS as $key => $def) {
            if (!array_key_exists($key, $state)) {
                continue;
            }
            $entry = ['value' => $state[$key]] + self::allowed($key, $live) + ['what' => $def[3]];
            if (array_key_exists($key, $defaults)) {
                $entry['default'] = $defaults[$key];
            }
            if ($def[1] === 'readonly' || $key === self::RECIPIENT) {
                $entry['settable'] = $def[1] === 'readonly' ? false : 'with ' . self::RECIPIENT_TOOL . ' (set_offerte_settings only accepts "" or the WordPress admin address)';
            }
            $out[$def[0]]['settings'][$key] = $entry;
            if ($key === 'ai_model') {
                $out[$def[0]]['settings']['ai_key_configured'] = ['value' => !empty($state['ai_key_configured']), 'settable' => false, 'what' => 'Whether an API key for the AI service is stored. The key itself is never shown or set here; the owner enters it in wp-admin.'];
            }
        }
        return array_filter($out, function (array $group): bool {
            return $group['settings'] !== [];
        });
    }

    /** The allowed values or range of a field, for the read answer. @return array<string, mixed> */
    public static function allowed(string $key, array $live = []): array
    {
        $def = self::FIELDS[$key];
        $limits = $def[2];
        switch ($def[1]) {
            case 'switch':
                return ['type' => 'switch', 'allowed' => [true, false]];
            case 'choice':
                $notes = [];
                foreach (self::choices($key, $live) as $choice) {
                    $notes[$choice] = self::CHOICE_NOTES[$key][$choice] ?? '';
                }
                return ['type' => 'choice', 'allowed' => $notes];
            case 'price':
                return ['type' => 'number', 'range' => 'above 0, at most 1000'];
            case 'decimal':
                return ['type' => 'number', 'range' => self::show($limits['min']) . ' to ' . self::show($limits['max'])];
            case 'int':
                return ['type' => 'whole number', 'range' => $limits['min'] . ' to ' . $limits['max']];
            case 'line':
            case 'text':
                return ['type' => $def[1] === 'line' ? 'one line of plain text' : 'plain text', 'max_length' => $limits['max'], 'may_be_empty' => $limits['empty']];
            case 'email':
                return ['type' => 'e-mail address', 'allowed' => 'one address, or "" for the WordPress admin address'];
            case 'color':
                return ['type' => 'colour', 'allowed' => '#rrggbb'];
            case 'logo':
                return ['type' => 'address', 'allowed' => 'http(s) address, a path starting with "/", or ""'];
            case 'event':
                return ['type' => 'event name', 'allowed' => '1-40 characters: letters, digits, "_", "-"'];
            case 'event_optional':
                return ['type' => 'event name', 'allowed' => '1-40 characters: letters, digits, "_", "-"; or ""'];
            case 'layer':
                return ['type' => 'JavaScript name', 'allowed' => 'letters, digits, "_", not starting with a digit, at most 41 characters'];
            case 'currency':
                return ['type' => 'currency code', 'allowed' => 'three letters, for example EUR'];
            case 'container':
                return ['type' => 'container ID', 'allowed' => 'GTM- plus 4-10 letters or digits; or ""'];
            case 'mapping':
                return ['type' => 'mapping', 'allowed' => MappingRules::SYNTAX];
            default:
                return ['type' => 'read-only'];
        }
    }
}
