<?php
namespace Divi5Mcp\Admin;

use Divi5Mcp\Mcp\ToolException;

/** The allow-list of site settings the MCP may change, with a validator per option. Pure. */
final class SettingsRules
{
    const ALLOWED = [
        'blogname', 'blogdescription', 'timezone_string', 'date_format', 'time_format', 'start_of_week', 'WPLANG',
        'posts_per_page', 'default_comment_status', 'comment_moderation', 'blog_public', 'permalink_structure', 'home',
        'show_on_front', 'page_on_front', 'page_for_posts',
    ];

    const PERMALINK_TAGS = ['%year%', '%monthnum%', '%day%', '%hour%', '%minute%', '%second%', '%post_id%', '%postname%', '%category%', '%author%'];

    /** Refuses any key outside the allow-list. */
    public static function checkKeys(array $keys): void
    {
        $refused = [];
        foreach ($keys as $key) {
            if (!in_array((string) $key, self::ALLOWED, true)) {
                $refused[] = (string) $key;
            }
        }
        if ($refused !== []) {
            throw new ToolException(sprintf(
                'Refused: %s cannot be changed through the MCP (siteurl, admin_email, users_can_register, default_role, role and capability options and anything else outside the allow-list stay off-limits). Allowed options: %s.',
                implode(', ', $refused),
                implode(', ', self::ALLOWED)
            ));
        }
    }

    /**
     * The normalized value to store, or a ToolException saying what is valid.
     *
     * @param mixed $value
     * @param array{languages?: string[]} $context installed language codes
     * @return mixed
     */
    public static function validate(string $option, $value, array $context = [])
    {
        self::checkKeys([$option]);
        switch ($option) {
            case 'blogname':
            case 'blogdescription':
                return self::text($option, $value, 0, 200);
            case 'date_format':
            case 'time_format':
                return self::text($option, $value, 1, 40);
            case 'timezone_string':
                $zone = self::text($option, $value, 1, 64);
                if (!in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
                    throw new ToolException(sprintf('timezone_string "%s" is not a known time zone; use a name such as Europe/Amsterdam or UTC.', $zone));
                }
                return $zone;
            case 'start_of_week':
                return self::integer($option, $value, 0, 6);
            case 'posts_per_page':
                return self::integer($option, $value, 1, 100);
            case 'page_on_front':
            case 'page_for_posts':
                return self::integer($option, $value, 0, PHP_INT_MAX);
            case 'WPLANG':
                $lang = self::text($option, $value, 0, 20);
                if ($lang === '' || $lang === 'en_US') {
                    return '';
                }
                $languages = isset($context['languages']) ? (array) $context['languages'] : [];
                if (!in_array($lang, $languages, true)) {
                    throw new ToolException(sprintf('WPLANG "%s" is not installed on this site. Installed: en_US (empty)%s. Install a language in wp-admin first.', $lang, $languages === [] ? '' : ', ' . implode(', ', $languages)));
                }
                return $lang;
            case 'default_comment_status':
                return self::oneOf($option, $value, ['open', 'closed']);
            case 'show_on_front':
                return self::oneOf($option, $value, ['posts', 'page']);
            case 'comment_moderation':
            case 'blog_public':
                return self::flag($option, $value);
            case 'permalink_structure':
                return self::permalink($value);
            case 'home':
                return self::home($value);
        }
        throw new ToolException(sprintf('No validator for "%s".', $option));
    }

    const FRONT_PAGE_OPTIONS = ['show_on_front', 'page_on_front', 'page_for_posts'];

    /**
     * The same refusal rules as set_front_page, over the resulting front-page settings (current values overlaid with
     * the requested ones): a static front page needs a page, and the posts page must be another page.
     *
     * @param array{show_on_front: string, page_on_front: int, page_for_posts: int} $result
     */
    public static function frontPage(array $result): void
    {
        if ($result['show_on_front'] === 'page' && (int) $result['page_on_front'] <= 0) {
            throw new ToolException('show_on_front "page" needs page_on_front (a published page); use "posts" for no static page.');
        }
        if ((int) $result['page_for_posts'] > 0 && (int) $result['page_for_posts'] === (int) $result['page_on_front']) {
            throw new ToolException('page_for_posts and page_on_front must be different pages.');
        }
    }

    /**
     * Warnings shown in the preview of a change from $old to $new.
     *
     * @param mixed $old
     * @param mixed $new
     * @return string[]
     */
    public static function warnings(string $option, $old, $new): array
    {
        switch ($option) {
            case 'blog_public':
                return (int) $new === 0
                    ? ['WARNING: search engines will be asked NOT to index the whole site. Rankings and traffic can drop until this is switched back on.']
                    : ['Search engines will be allowed to index the site again.'];
            case 'permalink_structure':
                return ['WARNING: every post and page URL changes. Old links, bookmarks and search results may stop working; rewrite rules are flushed after the change.'];
            case 'home':
                return [
                    sprintf('WARNING: the site address changes from %s to %s. ALL visitors are redirected to the new address. A wrong value makes the site unreachable for visitors and can break logins and links.', (string) $old, (string) $new),
                    'Confirm only after the user has agreed to exactly this address in the chat.',
                    'Recovery if it goes wrong: restore_settings with the snapshot index from the response, or set WP_HOME in wp-config.php, or fix the "home" row in the options table through the hosting control panel.',
                ];
            case 'WPLANG':
                return ['The language of wp-admin and of WordPress texts on the site changes.'];
            case 'show_on_front':
            case 'page_on_front':
            case 'page_for_posts':
                return ['The front page or posts page of the site changes for every visitor.'];
            case 'default_comment_status':
            case 'comment_moderation':
                return ['Comment handling changes for new posts and comments.'];
        }
        return [];
    }

    /** @param mixed $value */
    private static function text(string $option, $value, int $min, int $max): string
    {
        if (!is_string($value)) {
            throw new ToolException(sprintf('"%s" must be text.', $option));
        }
        $value = trim($value);
        if (preg_match('/[\x00-\x1f\x7f<>]/', $value) === 1) {
            throw new ToolException(sprintf('"%s" may not contain HTML or control characters.', $option));
        }
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if ($length < $min || $length > $max) {
            throw new ToolException(sprintf('"%s" must be %d to %d characters long.', $option, $min, $max));
        }
        return $value;
    }

    /** @param mixed $value */
    private static function integer(string $option, $value, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ToolException(sprintf('"%s" must be a whole number from %d to %s.', $option, $min, $max === PHP_INT_MAX ? 'up' : (string) $max));
        }
        return $value;
    }

    /** @param mixed $value */
    private static function oneOf(string $option, $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new ToolException(sprintf('"%s" must be one of: %s.', $option, implode(', ', $allowed)));
        }
        return $value;
    }

    /** @param mixed $value */
    private static function flag(string $option, $value): int
    {
        if ($value === true || $value === 1 || $value === '1') {
            return 1;
        }
        if ($value === false || $value === 0 || $value === '0') {
            return 0;
        }
        throw new ToolException(sprintf('"%s" must be true or false.', $option));
    }

    /** @param mixed $value */
    private static function permalink($value): string
    {
        if (!is_string($value)) {
            throw new ToolException('"permalink_structure" must be text such as "/%postname%/" (or "" for plain ?p=123 links).');
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('#^/[A-Za-z0-9_\-/%.]*$#', $value) !== 1 || strlen($value) > 100) {
            throw new ToolException('"permalink_structure" must start with "/" and contain only letters, digits, "-", "_", "/", "." and %tags%, for example "/%postname%/".');
        }
        preg_match_all('/%[a-z_]+%/', $value, $m);
        if ($m[0] === []) {
            throw new ToolException('"permalink_structure" needs at least one tag such as %postname% or %post_id%.');
        }
        foreach ($m[0] as $tag) {
            if (!in_array($tag, self::PERMALINK_TAGS, true)) {
                throw new ToolException(sprintf('Unknown permalink tag %s. Known tags: %s.', $tag, implode(' ', self::PERMALINK_TAGS)));
            }
        }
        if (substr_count($value, '%') !== 2 * count($m[0])) {
            throw new ToolException('"permalink_structure" has a stray "%"; tags look like %postname%.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function home($value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new ToolException('"home" must be a full https URL such as https://www.example.com.');
        }
        $value = trim($value);
        $parts = parse_url($value);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            throw new ToolException('"home" must be an https URL with a host, such as https://www.example.com.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ToolException('"home" may not contain a user name, password, query string or #fragment.');
        }
        if (preg_match('/^[A-Za-z0-9.\-]+$/', (string) $parts['host']) !== 1 || preg_match('/\s/', $value) === 1) {
            throw new ToolException('"home" has an invalid host name.');
        }
        return rtrim($value, '/');
    }
}
