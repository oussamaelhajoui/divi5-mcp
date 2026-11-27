<?php
namespace Divi5Mcp\Site;

/**
 * Removes personal data from texts that other plugins wrote (error messages, activity log messages): e-mail addresses,
 * IP addresses and browser user agents. Pure: no WordPress functions.
 */
final class PrivateText
{
    const EMAIL = '[e-mail removed]';
    const IP = '[IP removed]';
    const AGENT = '[user agent removed]';

    /** Replaces every e-mail address, also "name at host" without a dot, URL-encoded (%40) and HTML-encoded (&#64;) ones. */
    public static function stripEmails(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = str_ireplace(['&#64;', '&#x40;', '&commat;', '%40', '＠'], '@', $text);
        // Quoted local part: "john doe"@example.com
        $text = (string) preg_replace('/"[^"\r\n]{1,64}"@[A-Za-z0-9.\-\[\]:]+/u', self::EMAIL, $text);
        $not = '\s<>()\[\]{},;:"\'`|=&?#\/\\\\@'; // characters that end an address
        $out = preg_replace('/(?:mailto:)?[^' . $not . ']+@(?:\[[0-9A-Fa-f:.]+\]|[^' . $not . ']*[^' . $not . '.!])/u', self::EMAIL, $text);
        return is_string($out) ? $out : self::EMAIL;
    }

    /** Replaces IPv4 and IPv6 addresses (also with a port or a /mask). Version numbers such as 5.7.0 are kept. */
    public static function stripIps(string $text): string
    {
        if ($text === '') {
            return '';
        }
        // IPv6 first (it may end in an IPv4 part): every run of hex digits, colons and dots with two or more colons
        // that really is an address. Times (12:30:45) and MAC addresses are not, and stay.
        $out = preg_replace_callback('/(?<![0-9A-Za-z:.])[0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*(?:\/[0-9]{1,3})?/', function (array $m): string {
            $candidate = (string) preg_replace('/\/[0-9]{1,3}$/', '', $m[0]);
            $tail = '';
            while ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false && in_array(substr($candidate, -1), ['.', ':'], true)) {
                $tail = substr($candidate, -1) . $tail;
                $candidate = substr($candidate, 0, -1);
            }
            return filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? self::IP . $tail : $m[0];
        }, $text);
        $text = is_string($out) ? $out : self::IP;
        $octet = '(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])';
        $out = preg_replace('/(?<![0-9.])(?:' . $octet . '\.){3}' . $octet . '(?:\/[0-9]{1,2}|:[0-9]{1,5})?(?![0-9]|\.[0-9])/', self::IP, $text);
        return is_string($out) ? $out : self::IP;
    }

    /** Replaces browser and bot user-agent strings ("Mozilla/5.0 (...) ...", "curl/8.1", "WordPress/6.5; https://...") . */
    public static function stripUserAgents(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $out = preg_replace('/\b(?:Mozilla|Opera)\/[0-9][^\r\n]*/', self::AGENT, $text);
        $text = is_string($out) ? $out : self::AGENT;
        $out = preg_replace('/\b(?:curl|Wget|python-requests|Go-http-client|okhttp|Java|libwww-perl|WordPress|PostmanRuntime|axios|node-fetch|Googlebot|bingbot)\/[0-9][0-9A-Za-z.\-]*(?:; *https?:\/\/\S+)?/i', self::AGENT, $text);
        return is_string($out) ? $out : self::AGENT;
    }

    /** E-mail addresses, IP addresses and user agents removed. */
    public static function scrub(string $text): string
    {
        return self::stripIps(self::stripEmails(self::stripUserAgents($text)));
    }

    /**
     * Plain one-line text from HTML: tags and scripts removed, entities decoded, whitespace collapsed, cut to $max bytes.
     */
    public static function plain(string $html, int $max = 600): string
    {
        $text = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html);
        $text = (string) preg_replace('/<br\s*\/?>|<\/(p|div|li|tr|h[1-6])>/i', ' ', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
        if (strlen($text) > $max) {
            $cut = function_exists('mb_strcut') ? mb_strcut($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
            $text = rtrim($cut) . '...';
        }
        return $text;
    }

    /** "j***@example.com": first letter and domain only. Returns "" for something that is not an address. */
    public static function maskEmail(string $email): string
    {
        $email = trim($email);
        $at = strrpos($email, '@');
        if ($at === false || $at === 0 || $at === strlen($email) - 1) {
            return '';
        }
        $first = function_exists('mb_substr') ? mb_substr($email, 0, 1, 'UTF-8') : substr($email, 0, 1);
        return $first . '***@' . strtolower(substr($email, $at + 1));
    }

    /** The domain of an address in lower case, or "". */
    public static function emailDomain(string $email): string
    {
        $at = strrpos($email, '@');
        return $at === false ? '' : strtolower(trim(substr($email, $at + 1)));
    }
}
