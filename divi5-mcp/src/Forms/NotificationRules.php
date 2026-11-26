<?php
namespace Divi5Mcp\Forms;

use Divi5Mcp\Mcp\ToolException;

/**
 * Notifications and confirmations of a Gravity Forms form in the compact shape (docs.gravityforms.com: notifications
 * object, confirmations object), and the rule that decides whether a recipient is new for the site. Pure.
 */
final class NotificationRules
{
    const ADMIN_TOKEN = '{admin_email}';
    const EVENTS = ['form_submission', 'form_saved', 'form_save_email_requested'];
    const NOTIFICATION_KEYS = ['id', 'name', 'active', 'event', 'to', 'bcc', 'subject', 'message', 'from', 'from_name', 'reply_to', 'conditional_logic'];
    const CONFIRMATION_KEYS = ['id', 'name', 'type', 'message', 'page_id', 'url', 'query_string', 'conditional_logic'];

    public static function isEmail(string $value): bool
    {
        return strlen($value) <= 254 && preg_match('/^[^@\s,;<>"\'(){}]+@[a-z0-9-]+(\.[a-z0-9-]+)+$/i', $value) === 1;
    }

    /** @return string[] the literal addresses in a comma separated value, lowercase; merge tags are skipped */
    public static function literals(string $value): array
    {
        $out = [];
        foreach (explode(',', $value) as $part) {
            $part = strtolower(trim($part));
            if ($part !== '' && strpos($part, '{') === false && self::isEmail($part)) {
                $out[] = $part;
            }
        }
        return $out;
    }

    /** @return string[] every literal address a notification can send to (to, bcc, cc, routing), lowercase */
    public static function recipients(array $notification): array
    {
        $out = [];
        if (in_array((string) ($notification['toType'] ?? 'email'), ['email', ''], true)) {
            $out = self::literals((string) ($notification['to'] ?? ''));
        }
        foreach (['bcc', 'cc'] as $key) {
            $out = array_merge($out, self::literals((string) ($notification[$key] ?? '')));
        }
        foreach (is_array($notification['routing'] ?? null) ? $notification['routing'] : [] as $rule) {
            $out = array_merge($out, self::literals((string) ($rule['email'] ?? '')));
        }
        return array_values(array_unique($out));
    }

    /**
     * @param array<int, array> $forms form objects
     * @return string[] every literal address used by a notification of these forms, plus the site admin address
     */
    public static function knownAddresses(array $forms, string $adminEmail): array
    {
        $out = $adminEmail !== '' ? [strtolower($adminEmail)] : [];
        foreach ($forms as $form) {
            foreach (is_array($form['notifications'] ?? null) ? $form['notifications'] : [] as $notification) {
                if (is_array($notification)) {
                    $out = array_merge($out, self::recipients($notification));
                }
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Turns the compact recipient into Gravity Forms' to / toType and says what kind it is.
     *
     * @param mixed $to {type: "admin"} | {type: "field", field_id} | {type: "email", address}
     * @param int[] $emailFieldIds ids of the form's e-mail fields
     * @param string[] $known lowercase addresses already used on the site
     * @return array{to: string, toType: string, kind: string, new_addresses: string[]} kind: admin | field | known_address | new_address
     */
    public static function classify($to, array $emailFieldIds, array $known): array
    {
        $shape = '"to" must be {"type": "admin"} (the site admin e-mail), {"type": "field", "field_id": N} (an e-mail field of the form) or {"type": "email", "address": "name@example.com"}.';
        if (!is_array($to) || !is_string($to['type'] ?? null)) {
            throw new ToolException($shape);
        }
        switch ($to['type']) {
            case 'admin':
                return ['to' => self::ADMIN_TOKEN, 'toType' => 'email', 'kind' => 'admin', 'new_addresses' => []];
            case 'field':
                $id = $to['field_id'] ?? null;
                if (!is_int($id) || !in_array($id, $emailFieldIds, true)) {
                    throw new ToolException(sprintf('"to".field_id %s is not an e-mail field of this form (e-mail fields: %s).', json_encode($id), $emailFieldIds === [] ? 'none' : implode(', ', $emailFieldIds)));
                }
                return ['to' => (string) $id, 'toType' => 'field', 'kind' => 'field', 'new_addresses' => []];
            case 'email':
                $new = self::newAddresses($to['address'] ?? null, $known, '"to".address');
                return ['to' => implode(', ', self::addresses($to['address'], '"to".address')), 'toType' => 'email', 'kind' => $new === [] ? 'known_address' : 'new_address', 'new_addresses' => $new];
        }
        throw new ToolException($shape);
    }

    /** @return string[] the addresses of a comma separated value, each checked */
    public static function addresses($value, string $what): array
    {
        if (!is_string($value) || trim($value) === '') {
            throw new ToolException($what . ' must be an e-mail address (several: comma separated).');
        }
        $out = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if (!self::isEmail($part)) {
                throw new ToolException(sprintf('%s: %s is not an e-mail address. Merge tags are not accepted here; use {"type": "admin"} or {"type": "field"} for "to".', $what, json_encode($part)));
            }
            $out[] = $part;
        }
        return $out;
    }

    /** @return string[] the addresses in the value that no notification of this site uses yet */
    public static function newAddresses($value, array $known, string $what): array
    {
        $new = [];
        foreach (self::addresses($value, $what) as $address) {
            if (!in_array(strtolower($address), $known, true)) {
                $new[] = strtolower($address);
            }
        }
        return array_values(array_unique($new));
    }

    /** The domain of an address when it differs from the site's domain (www. ignored), else null. */
    public static function foreignDomain(string $address, string $siteHost): ?string
    {
        $domain = strtolower((string) substr((string) strrchr($address, '@'), 1));
        $site = preg_replace('/^www\./', '', strtolower($siteHost));
        if ($domain === '' || $site === '') {
            return null;
        }
        return $domain === $site || substr($domain, -strlen('.' . $site)) === '.' . $site ? null : $domain;
    }

    // ------------------------------------------------------------------------------------------------- notifications

    public static function describeTo(array $n): array
    {
        $type = (string) ($n['toType'] ?? 'email');
        $to = (string) ($n['to'] ?? '');
        if ($type === 'field') {
            return ['type' => 'field', 'field_id' => (int) $to];
        }
        if ($type === 'routing') {
            $rules = [];
            foreach (is_array($n['routing'] ?? null) ? $n['routing'] : [] as $rule) {
                $rules[] = ['field_id' => (string) ($rule['fieldId'] ?? ''), 'operator' => (string) ($rule['operator'] ?? ''), 'value' => (string) ($rule['value'] ?? ''), 'email' => (string) ($rule['email'] ?? '')];
            }
            return ['type' => 'routing', 'rules' => $rules];
        }
        if ($type === 'hidden') {
            return ['type' => 'hidden'];
        }
        return trim($to) === self::ADMIN_TOKEN ? ['type' => 'admin'] : ['type' => 'email', 'address' => $to];
    }

    public static function describeNotification(array $n): array
    {
        $out = [
            'id' => (string) ($n['id'] ?? ''),
            'name' => (string) ($n['name'] ?? ''),
            'active' => !array_key_exists('isActive', $n) || !empty($n['isActive']),
            'event' => (string) ($n['event'] ?? 'form_submission'),
            'to' => self::describeTo($n),
            'subject' => (string) ($n['subject'] ?? ''),
            'message' => (string) ($n['message'] ?? ''),
            'from' => (string) ($n['from'] ?? ''),
        ];
        foreach (['bcc' => 'bcc', 'cc' => 'cc', 'from_name' => 'fromName', 'reply_to' => 'replyTo'] as $key => $gf) {
            if ((string) ($n[$gf] ?? '') !== '') {
                $out[$key] = (string) $n[$gf];
            }
        }
        if ((string) ($n['service'] ?? 'wordpress') !== 'wordpress') {
            $out['service'] = (string) $n['service'];
        }
        if (!empty($n['enableAttachments'])) {
            $out['attaches_uploaded_files'] = true;
        }
        $logic = FormShape::logicFromGf($n['conditionalLogic'] ?? null);
        if ($logic !== null) {
            $out['conditional_logic'] = $logic;
        }
        return $out;
    }

    /**
     * Applies the compact notification to an existing one (or builds a new one).
     *
     * @param array|null $existing the stored notification, null for a new one
     * @param mixed $input
     * @param int[] $emailFieldIds
     * @param int[] $valueFieldIds
     * @param string[] $known
     * @return array{notification: array, new_addresses: string[]}
     */
    public static function applyNotification(?array $existing, $input, string $id, array $emailFieldIds, array $valueFieldIds, array $known, ?callable $html = null): array
    {
        if (!is_array($input)) {
            throw new ToolException('"notification" must be an object {name, to, subject, message, ...}.');
        }
        FormShape::onlyKeys($input, self::NOTIFICATION_KEYS, '"notification"');
        $n = $existing ?? ['id' => $id, 'isActive' => true, 'name' => '', 'service' => 'wordpress', 'event' => 'form_submission', 'to' => self::ADMIN_TOKEN, 'toType' => 'email', 'subject' => 'New submission from {form_title}', 'message' => '{all_fields}', 'from' => self::ADMIN_TOKEN, 'disableAutoformat' => false, 'enableAttachments' => false];
        $n['id'] = $id;
        $new = [];
        foreach ($input as $key => $value) {
            switch ($key) {
                case 'id':
                    break;
                case 'name':
                    $n['name'] = FormShape::text($value, 'notification.name', 200);
                    break;
                case 'active':
                    if (!is_bool($value)) {
                        throw new ToolException('notification.active must be true or false.');
                    }
                    $n['isActive'] = $value;
                    break;
                case 'event':
                    if (!in_array($value, self::EVENTS, true)) {
                        throw new ToolException('notification.event must be one of: ' . implode(', ', self::EVENTS) . '.');
                    }
                    $n['event'] = $value;
                    break;
                case 'to':
                    $to = self::classify($value, $emailFieldIds, $known);
                    $n['to'] = $to['to'];
                    $n['toType'] = $to['toType'];
                    unset($n['routing']);
                    $new = array_merge($new, $to['new_addresses']);
                    break;
                case 'bcc':
                    $n['bcc'] = $value === '' || $value === null ? '' : implode(', ', self::addresses($value, 'notification.bcc'));
                    $new = array_merge($new, $n['bcc'] === '' ? [] : self::newAddresses($value, $known, 'notification.bcc'));
                    break;
                case 'subject':
                    $n['subject'] = FormShape::text($value, 'notification.subject', 500);
                    break;
                case 'message':
                    $text = FormShape::text($value, 'notification.message');
                    $n['message'] = $html !== null ? (string) $html($text) : $text;
                    break;
                case 'from':
                case 'reply_to':
                    $text = trim(FormShape::text($value, 'notification.' . $key, 300));
                    if ($text !== '' && !self::isEmail($text) && !preg_match('/^\{[^{}]+\}$/', $text)) {
                        throw new ToolException(sprintf('notification.%s must be an e-mail address or one merge tag such as {admin_email} or {Email:3}.', $key));
                    }
                    $n[$key === 'from' ? 'from' : 'replyTo'] = $text;
                    break;
                case 'from_name':
                    $n['fromName'] = FormShape::text($value, 'notification.from_name', 200);
                    break;
                case 'conditional_logic':
                    $n['conditionalLogic'] = FormShape::logicToGf($value, $valueFieldIds, 'notification');
                    break;
            }
        }
        if (trim((string) $n['name']) === '') {
            throw new ToolException('notification.name is required.');
        }
        if (trim((string) ($n['subject'] ?? '')) === '' || trim((string) ($n['message'] ?? '')) === '') {
            throw new ToolException('A notification needs a subject and a message (for example "{all_fields}").');
        }
        return ['notification' => $n, 'new_addresses' => array_values(array_unique($new))];
    }

    // ------------------------------------------------------------------------------------------------- confirmations

    public static function describeConfirmation(array $c): array
    {
        $type = (string) ($c['type'] ?? 'message');
        $out = ['id' => (string) ($c['id'] ?? ''), 'name' => (string) ($c['name'] ?? ''), 'default' => !empty($c['isDefault']), 'type' => $type];
        if ($type === 'message') {
            $out['message'] = (string) ($c['message'] ?? '');
        } elseif ($type === 'page') {
            $out['page_id'] = (int) ($c['pageId'] ?? 0);
        } else {
            $out['url'] = (string) ($c['url'] ?? '');
        }
        if ($type !== 'message' && (string) ($c['queryString'] ?? '') !== '') {
            $out['query_string'] = (string) $c['queryString'];
        }
        if ((string) ($c['event'] ?? '') !== '') {
            $out['event'] = (string) $c['event'];
        }
        $logic = FormShape::logicFromGf($c['conditionalLogic'] ?? null);
        if ($logic !== null) {
            $out['conditional_logic'] = $logic;
        }
        return $out;
    }

    /**
     * @param array|null $existing
     * @param mixed $input
     * @param int[] $valueFieldIds
     */
    public static function applyConfirmation(?array $existing, $input, string $id, array $valueFieldIds, ?callable $html = null): array
    {
        if (!is_array($input)) {
            throw new ToolException('"confirmation" must be an object {name, type, message | page_id | url}.');
        }
        FormShape::onlyKeys($input, self::CONFIRMATION_KEYS, '"confirmation"');
        $c = $existing ?? ['id' => $id, 'name' => '', 'isDefault' => false, 'type' => 'message', 'message' => '', 'url' => '', 'pageId' => '', 'queryString' => '', 'disableAutoformat' => false];
        $c['id'] = $id;
        foreach ($input as $key => $value) {
            switch ($key) {
                case 'name':
                    $c['name'] = FormShape::text($value, 'confirmation.name', 200);
                    break;
                case 'type':
                    if (!in_array($value, ['message', 'page', 'redirect'], true)) {
                        throw new ToolException('confirmation.type must be "message", "page" or "redirect".');
                    }
                    $c['type'] = $value;
                    break;
                case 'message':
                    $text = FormShape::text($value, 'confirmation.message');
                    $c['message'] = $html !== null ? (string) $html($text) : $text;
                    break;
                case 'page_id':
                    if (!is_int($value) || $value < 1) {
                        throw new ToolException('confirmation.page_id must be the ID of a page.');
                    }
                    $c['pageId'] = $value;
                    break;
                case 'url':
                    $url = trim(FormShape::text($value, 'confirmation.url', 2000));
                    if (!preg_match('#^https?://[^\s<>"\']+$#i', $url)) {
                        throw new ToolException('confirmation.url must be a full http(s) address.');
                    }
                    $c['url'] = $url;
                    break;
                case 'query_string':
                    $c['queryString'] = ltrim(FormShape::text($value, 'confirmation.query_string', 2000), '?');
                    break;
                case 'conditional_logic':
                    if (!empty($c['isDefault']) && $value !== null && $value !== false && $value !== []) {
                        throw new ToolException('The default confirmation cannot have conditional logic; add another confirmation with the condition.');
                    }
                    $c['conditionalLogic'] = FormShape::logicToGf($value, $valueFieldIds, 'confirmation');
                    break;
            }
        }
        if (trim((string) $c['name']) === '') {
            throw new ToolException('confirmation.name is required.');
        }
        if ($c['type'] === 'message' && trim((string) ($c['message'] ?? '')) === '') {
            throw new ToolException('A confirmation of type "message" needs a "message".');
        }
        if ($c['type'] === 'page' && (int) ($c['pageId'] ?? 0) < 1) {
            throw new ToolException('A confirmation of type "page" needs "page_id".');
        }
        if ($c['type'] === 'redirect' && (string) ($c['url'] ?? '') === '') {
            throw new ToolException('A confirmation of type "redirect" needs "url".');
        }
        if (empty($c['isDefault']) && $existing === null && empty($c['conditionalLogic'])) {
            throw new ToolException('An extra confirmation needs "conditional_logic" (without it Gravity Forms never uses it); to change what every visitor sees, change the default confirmation (pass its id).');
        }
        return $c;
    }
}
