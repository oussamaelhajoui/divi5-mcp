<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\LocalBusinessSchema;
use Divi5Mcp\Seo\Snapshots;

/** The business profile (own option, autoload off) with a ring buffer of earlier states. */
final class LocalBusinessStore
{
    const OPTION = 'divi5_mcp_local_business';
    const HISTORY = 'divi5_mcp_local_business_history';
    /** Autoloaded copy of the "pages" setting, so a front-end request need not read the (non-autoloaded) profile on other pages. */
    const SCOPE_OPTION = 'divi5_mcp_local_business_scope';

    /** @return array<string, mixed> */
    public static function get(): array
    {
        $stored = get_option(self::OPTION, []);
        return is_array($stored) ? $stored : [];
    }

    public static function isConfigured(): bool
    {
        $p = self::get();
        return isset($p['name'], $p['type']) && $p['name'] !== '' && $p['type'] !== '';
    }

    /** @return array<string, mixed> */
    public static function view(): array
    {
        $p = self::get();
        return [
            'configured' => self::isConfigured(),
            'profile' => (object) $p,
            'missing_for_complete' => LocalBusinessSchema::missing($p),
            'schema_node' => self::isConfigured() ? LocalBusinessSchema::build(self::context($p)) : null,
            'pages' => isset($p['pages']) ? $p['pages'] : 'front',
            'history' => Snapshots::summary(Snapshots::normalize(get_option(self::HISTORY, []))),
            'valid_types' => LocalBusinessSchema::TYPES,
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed> profile plus the context keys build() uses
     */
    public static function context(array $p, array $graph = []): array
    {
        $p['site_url'] = home_url('/');
        if (!empty($p['image_id'])) {
            $url = wp_get_attachment_url((int) $p['image_id']);
            if (is_string($url) && $url !== '') {
                $p['image_url'] = $url;
            }
        }
        foreach ($graph as $node) {
            if (!is_array($node) || !isset($node['@type'], $node['@id']) || !is_string($node['@id'])) {
                continue;
            }
            $types = (array) $node['@type'];
            if (in_array('Organization', $types, true) && !isset($p['organization_id'])) {
                $p['organization_id'] = $node['@id'];
            }
            if (in_array('WebSite', $types, true) && !isset($p['website_id'])) {
                $p['website_id'] = $node['@id'];
            }
        }
        return $p;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws ToolException
     */
    public static function set(array $args): array
    {
        $given = array_intersect_key($args, array_flip(LocalBusinessSchema::FIELDS));
        if (count($given) === 0) {
            throw new ToolException('Nothing to change: pass at least one of ' . implode(', ', LocalBusinessSchema::FIELDS) . '.');
        }
        try {
            $clean = LocalBusinessSchema::validate($given);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        if (!empty($clean['image_id']) && !wp_attachment_is_image((int) $clean['image_id'])) {
            throw new ToolException('"image_id" is not an image in the media library. Use list_media or import_media.');
        }
        $before = self::get();
        $new = $before;
        foreach ($clean as $key => $value) {
            if ($value === '' || $value === [] || $value === 0) {
                unset($new[$key]);
            } else {
                $new[$key] = $value;
            }
        }
        if (empty($new['name']) || empty($new['type'])) {
            throw new ToolException('A business profile needs at least "name" and "type" (' . implode(', ', LocalBusinessSchema::TYPES) . ').');
        }
        $changed = [];
        foreach (array_keys($clean) as $key) {
            if ((isset($before[$key]) ? $before[$key] : null) !== (isset($new[$key]) ? $new[$key] : null)) {
                $changed[] = $key;
            }
        }
        $saved = false;
        if (count($changed) > 0) {
            self::snapshot($before);
            $result = update_option(self::OPTION, $new, false);
            self::syncScope($new);
            $saved = $result === true || self::reread() === LocalBusinessSchema::canonical($new);
        }
        $verified = self::reread() === LocalBusinessSchema::canonical($new);
        return [
            'saved' => $saved,
            'verified' => $verified,
            'changed_fields' => $changed,
            'unchanged_fields' => array_values(array_diff(array_keys($clean), $changed)),
            'profile' => (object) self::get(),
            'missing_for_complete' => LocalBusinessSchema::missing(self::get()),
            'note' => 'The schema is added to the front page' . ((isset($new['pages']) ? $new['pages'] : 'front') === 'all' ? ' and all pages' : '') . ' once the plugin wiring (FeatureBoot) is active. Run audit_site_seo, and purge_cache if the page is cached. The previous state is kept: restore_business_profile {index: 0}.',
        ];
    }

    /** @return array<string, mixed> */
    public static function restore(int $index): array
    {
        try {
            $entry = Snapshots::entry(Snapshots::normalize(get_option(self::HISTORY, [])), $index);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        self::snapshot(self::get());
        update_option(self::OPTION, $entry['data'], false);
        self::syncScope($entry['data']);
        return ['restored_index' => $index, 'restored_from' => $entry['time'], 'verified' => self::reread() === LocalBusinessSchema::canonical($entry['data']), 'profile' => (object) self::get()];
    }

    /** @param array<string, mixed> $profile */
    private static function syncScope(array $profile): void
    {
        update_option(self::SCOPE_OPTION, isset($profile['pages']) && $profile['pages'] === 'all' ? 'all' : 'front', true);
    }

    /** The stored profile read again from the database (both option caches dropped), in canonical form for a strict comparison. */
    private static function reread(): array
    {
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        return LocalBusinessSchema::canonical(self::get());
    }

    /** @param array<string, mixed> $state */
    private static function snapshot(array $state): void
    {
        $history = Snapshots::normalize(get_option(self::HISTORY, []));
        $user = wp_get_current_user();
        update_option(self::HISTORY, Snapshots::push($history, $state, gmdate('Y-m-d\TH:i:s\Z'), $user && $user->exists() ? (string) $user->user_login : ''), false);
    }
}
