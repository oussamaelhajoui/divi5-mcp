<?php
namespace Divi5Mcp\Forms;

/**
 * audit_forms: findings per form, each with a fix and the tool to use, plus the search for where a form is embedded
 * (shortcode or block in post content). Pure.
 */
final class FormAudit
{
    /**
     * The ids of the forms embedded in a piece of post content: [gravityform id="3"] / [gravityforms id=3] shortcodes
     * (also inside Divi 5 block JSON, where quotes are escaped) and gravityforms/form blocks.
     *
     * @return int[]
     */
    public static function embeddedFormIds(string $content): array
    {
        if (stripos($content, 'gravityform') === false) {
            return [];
        }
        $plain = str_replace(['\\u0022', '\\u0026quot;', '&quot;', '\\"', '\\u0027', "\\'"], '"', $content);
        $ids = [];
        if (preg_match_all('/\[gravityforms?\b[^\]]*?\bid\s*=\s*["\']?(\d+)/i', $plain, $m)) {
            $ids = array_merge($ids, $m[1]);
        }
        if (preg_match_all('/wp:gravityforms\/form\s+\{[^}]*?"formId"\s*:\s*"?(\d+)/i', $plain, $m)) {
            $ids = array_merge($ids, $m[1]);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $ids;
    }

    /**
     * @param array $form the form object
     * @param array{embedded: ?array, akismet: bool, captcha_configured: bool, ga_active: bool, ga_feeds: int, site_host: string} $facts
     *        embedded: the posts the form is embedded in, null when that could not be checked
     * @return array<int, array{code: string, severity: string, message: string, fix: string, tool: string}>
     */
    public static function findings(array $form, array $facts): array
    {
        $out = [];
        $fields = FormShape::fields($form);
        $types = array_map(function ($f) {
            return (string) ($f['type'] ?? '');
        }, $fields);
        $active = !array_key_exists('is_active', $form) || !empty($form['is_active']);
        $public = $active && empty($form['requireLogin']);

        $activeNotifications = [];
        foreach (is_array($form['notifications'] ?? null) ? $form['notifications'] : [] as $n) {
            if (is_array($n) && (!array_key_exists('isActive', $n) || !empty($n['isActive']))) {
                $activeNotifications[] = $n;
            }
        }
        if ($active && $activeNotifications === []) {
            $out[] = self::finding('no_notification', 'warning', 'No active notification: nobody gets an e-mail when this form is submitted (entries are only visible in wp-admin).', 'Add a notification to the site admin address.', 'set_form_notification {form_id, notification: {name: "Admin notification", to: {type: "admin"}, subject: "New submission from {form_title}", message: "{all_fields}"}}');
        }
        foreach ($active ? $activeNotifications : [] as $n) {
            foreach (NotificationRules::recipients($n) as $address) {
                $domain = NotificationRules::foreignDomain($address, (string) $facts['site_host']);
                if ($domain !== null) {
                    $out[] = self::finding('external_recipient', 'info', sprintf('Notification "%s" sends form data to an address at %s, a different domain than this site. Check that this recipient is intended.', (string) ($n['name'] ?? ''), $domain), 'Confirm the recipient with the owner; change it when it is wrong.', 'set_form_notification {form_id, notification: {id, to: {...}}}');
                }
            }
        }
        $captcha = in_array('captcha', $types, true) && !empty($facts['captcha_configured']);
        if ($public && empty($form['enableHoneypot']) && !$captcha && empty($facts['akismet'])) {
            $out[] = self::finding('no_antispam', 'warning', 'No spam protection: no honeypot, no working CAPTCHA field and no Akismet check on a form that anyone can submit.', 'Switch the honeypot on (invisible to visitors).', 'update_form {form_id, form: {settings: {honeypot: true, honeypot_action: "spam"}}}');
        }
        if ($active && is_array($facts['embedded']) && $facts['embedded'] === []) {
            $out[] = self::finding('not_embedded', 'info', 'This active form was not found in any page, post or Theme Builder layout (widgets and PHP templates are not searched).', 'Embed it with its shortcode in a Divi code module, or switch the form off when it is not used.', 'get_form (shortcode) / set_form_active {form_id, active: false}');
        }
        $personal = array_values(array_intersect(EntryMask::PERSONAL_TYPES, $types));
        $consent = false;
        foreach ($fields as $field) {
            $consent = $consent || (($field['type'] ?? '') === 'consent' && !empty($field['isRequired']));
        }
        if ($public && $personal !== [] && !$consent) {
            $out[] = self::finding('no_required_consent', 'info', 'The form collects personal data (' . implode(', ', $personal) . ' fields) but has no required consent field. Whether consent is the right legal basis is the owner\'s call; a contact form answering a question may not need it.', 'Add a required consent field that links to the privacy policy, if the owner wants consent.', 'update_form {form_id, form: {fields: [..., {type: "consent", label: "Privacy", required: true, checkbox_label: "I agree to the privacy policy."}]}}');
        }
        if ($active && !empty($facts['ga_active']) && (int) $facts['ga_feeds'] === 0) {
            $out[] = self::finding('no_analytics_feed', 'info', 'The Google Analytics Add-On is active but this form has no active feed, so its submissions are not sent to Google Analytics.', 'Add a feed.', 'set_form_analytics_feed {form_id, feed: {name: "Submission", parameters: [{name: "form_name", value: "{form_title}"}]}}');
        }
        return $out;
    }

    private static function finding(string $code, string $severity, string $message, string $fix, string $tool): array
    {
        return ['code' => $code, 'severity' => $severity, 'message' => $message, 'fix' => $fix, 'tool' => $tool];
    }
}
