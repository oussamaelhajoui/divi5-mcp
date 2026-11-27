<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Mcp\StrictFlag;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\RedirectRules;
use Divi5Mcp\Seo\SeoPluginChoice;

/**
 * list_seo_redirects, save_seo_redirect and delete_seo_redirect: the redirects of Rank Math's Redirections module
 * (free), through its own classes (RankMath\Redirections\DB and Redirection), checked against Rank Math 1.0.283.
 * With another SEO plugin the tools say why they cannot work.
 */
final class RankMathRedirects
{
    const DB = 'RankMath\\Redirections\\DB';
    const REDIRECTION = 'RankMath\\Redirections\\Redirection';
    const YOAST = 'Redirects are a Yoast SEO Premium feature. Yoast SEO Premium cannot be tested with this plugin, so its redirects are not read or changed here: manage them in wp-admin > Yoast SEO > Redirects.';
    const AIOSEO = 'Redirects are a feature of All in One SEO Pro (its Redirects add-on), which this plugin does not support: manage them in wp-admin > All in One SEO > Redirects.';
    const MODULE_OFF = 'The Redirections module of Rank Math is switched off. Switch it on with set_seo_settings {"changes": {"module_redirections": true}} (dry_run first), or in wp-admin > Rank Math > Dashboard > Modules.';

    /** @throws ToolException when redirects cannot be managed on this site */
    private static function requireModule(): void
    {
        $id = SeoPlugins::detect()['id'];
        if ($id === SeoPluginChoice::YOAST) {
            throw new ToolException(self::YOAST);
        }
        if ($id === SeoPluginChoice::AIOSEO) {
            throw new ToolException(self::AIOSEO);
        }
        if ($id !== SeoPluginChoice::RANKMATH || SeoPlugins::backend() === null) {
            throw new ToolException(SeoPlugins::missing());
        }
        if (!RankMathOptions::moduleActive('redirections')) {
            throw new ToolException(self::MODULE_OFF);
        }
        if (!class_exists(self::DB) || !class_exists(self::REDIRECTION)) {
            throw new ToolException('The redirect classes of this Rank Math version could not be found, so redirects cannot be managed here. Use wp-admin > Rank Math > Redirections.');
        }
    }

    private static function host(): string
    {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        return is_string($host) ? $host : '';
    }

    /**
     * @param mixed $row a row of the redirections table
     * @return array<string, mixed>
     */
    private static function view($row): array
    {
        $row = is_array($row) ? $row : [];
        $sources = isset($row['sources']) ? maybe_unserialize($row['sources']) : [];
        $list = [];
        foreach (is_array($sources) ? $sources : [] as $source) {
            if (is_array($source) && isset($source['pattern'])) {
                $list[] = ['source' => (string) $source['pattern'], 'comparison' => isset($source['comparison']) ? (string) $source['comparison'] : 'exact'];
            }
        }
        return [
            'id' => isset($row['id']) ? (int) $row['id'] : 0,
            'sources' => $list,
            'destination' => isset($row['url_to']) ? (string) $row['url_to'] : '',
            'code' => isset($row['header_code']) ? (int) $row['header_code'] : 0,
            'status' => isset($row['status']) ? (string) $row['status'] : '',
            'hits' => isset($row['hits']) ? (int) $row['hits'] : 0,
            'created' => isset($row['created']) ? (string) $row['created'] : '',
            'updated' => isset($row['updated']) ? (string) $row['updated'] : '',
            'last_hit' => isset($row['last_accessed']) && (string) $row['last_accessed'] !== '0000-00-00 00:00:00' ? (string) $row['last_accessed'] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function find(int $id): ?array
    {
        $row = call_user_func([self::DB, 'get_redirection_by_id'], $id);
        return is_array($row) && isset($row['id']) ? $row : null;
    }

    /** @param array<string, mixed> $args */
    public static function listAll(array $args): array
    {
        self::requireModule();
        StrictFlag::onlyArgs($args, ['status', 'search', 'per_page', 'page']);
        $status = isset($args['status']) && is_string($args['status']) && $args['status'] !== '' ? $args['status'] : 'any';
        if (!in_array($status, ['any', 'active', 'inactive', 'trashed'], true)) {
            throw new ToolException('"status" must be one of: any (everything except the trash), active, inactive, trashed.');
        }
        $perPage = isset($args['per_page']) ? (int) $args['per_page'] : 50;
        if ($perPage < 1 || $perPage > 100) {
            throw new ToolException('"per_page" must be between 1 and 100.');
        }
        $page = isset($args['page']) ? max(1, (int) $args['page']) : 1;
        $search = isset($args['search']) && is_string($args['search']) ? sanitize_text_field($args['search']) : '';
        try {
            $result = call_user_func([self::DB, 'get_redirections'], ['limit' => $perPage, 'paged' => $page, 'search' => $search, 'status' => $status, 'orderby' => 'id', 'order' => 'DESC']);
        } catch (\Throwable $e) {
            error_log('divi5-mcp RankMathRedirects list: ' . get_class($e));
            throw new ToolException('The redirects of Rank Math could not be read.');
        }
        $rows = isset($result['redirections']) && is_array($result['redirections']) ? $result['redirections'] : [];
        return [
            'seo_plugin' => SeoPlugins::field(),
            'total' => isset($result['count']) ? (int) $result['count'] : count($rows),
            'page' => $page,
            'per_page' => $perPage,
            'status' => $status,
            'redirects' => array_map([self::class, 'view'], $rows),
            'note' => 'source is a path on this site without the leading slash. hits = how often Rank Math used the redirect. Change with save_seo_redirect {id, ...}; delete_seo_redirect moves one to Rank Math\'s trash.',
        ];
    }

    /** @param array<string, mixed> $args */
    public static function save(array $args): array
    {
        self::requireModule();
        StrictFlag::onlyArgs($args, ['id', 'source', 'comparison', 'destination', 'code', 'status', 'dry_run']);
        $dryRun = StrictFlag::arg($args, 'dry_run');
        $existing = null;
        $id = 0;
        if (isset($args['id'])) {
            if (!is_int($args['id']) || $args['id'] < 1) {
                throw new ToolException('"id" must be the ID of an existing redirect (list_seo_redirects); leave it out for a new one.');
            }
            $id = $args['id'];
            $existing = self::find($id);
            if ($existing === null) {
                throw new ToolException(sprintf('No redirect with ID %d. list_seo_redirects shows them.', $id));
            }
        }
        $old = $existing === null ? null : self::view($existing);
        if ($old !== null && count($old['sources']) !== 1 && (isset($args['source']) || isset($args['comparison']))) {
            throw new ToolException(sprintf('Redirect %d has %d sources; this tool only changes the source of a redirect with one source. Change it in wp-admin > Rank Math > Redirections, or pass only destination, code or status.', $id, count($old['sources'])));
        }
        $text = static function (string $key, ?string $default) use ($args): string {
            if (!array_key_exists($key, $args) || $args[$key] === null) {
                if ($default === null) {
                    throw new ToolException(sprintf('"%s" is required for a new redirect.', $key));
                }
                return $default;
            }
            if (!is_string($args[$key]) && !is_int($args[$key])) {
                throw new ToolException(sprintf('"%s" must be text.', $key));
            }
            return (string) $args[$key];
        };
        $oneSource = $old !== null && count($old['sources']) === 1 ? $old['sources'][0] : null;
        try {
            $source = RedirectRules::source($text('source', $oneSource === null ? null : $oneSource['source']), self::host());
            $comparison = RedirectRules::comparison($text('comparison', $oneSource === null ? 'exact' : $oneSource['comparison']), $source);
            $code = RedirectRules::code(array_key_exists('code', $args) && $args['code'] !== null ? $args['code'] : ($old === null ? 301 : $old['code']));
            $destination = RedirectRules::destination($text('destination', $old === null ? '' : $old['destination']), $code);
            $status = RedirectRules::status($text('status', $old === null || !in_array($old['status'], RedirectRules::STATUSES, true) ? 'active' : $old['status']));
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        // Only the single source this tool manages is checked; a redirect with more sources keeps them untouched.
        $changesSource = $old === null || $oneSource !== null;
        if ($changesSource) {
            $rest = trim((string) wp_parse_url(rest_url(), PHP_URL_PATH), '/');
            $hit = RedirectRules::protectedMatch($source, $comparison, $rest === '' ? [] : [$rest]);
            if ($hit !== null) {
                throw new ToolException(sprintf('Refused, nothing was changed: this source would redirect %s, which can make the site or this connection unreachable.', $hit));
            }
            if (RedirectRules::loops($source, $comparison, $destination, self::host())) {
                throw new ToolException('Refused, nothing was changed: the destination matches the source, so the redirect would loop.');
            }
        }
        $data = [
            'id' => $id > 0 ? $id : '',
            'sources' => $changesSource ? [['pattern' => $source, 'comparison' => $comparison]] : (is_array(maybe_unserialize($existing['sources'])) ? maybe_unserialize($existing['sources']) : []),
            'url_to' => $destination,
            'header_code' => (string) $code,
            'status' => $status,
        ];
        $preview = ['source' => $source, 'comparison' => $comparison, 'destination' => $destination, 'code' => $code, 'status' => $status];
        if ($dryRun) {
            return ['dry_run' => true, 'seo_plugin' => SeoPlugins::field(), 'would_' . ($id > 0 ? 'update' : 'create') => $preview, 'before' => $old, 'next_step' => 'Nothing was changed. Call again without dry_run to save it.'];
        }
        try {
            $redirection = call_user_func([self::REDIRECTION, 'from'], $data);
            if ($redirection->is_infinite_loop()) {
                throw new ToolException('Refused by Rank Math, nothing was changed: the redirect would cause an infinite loop.');
            }
            $savedId = $redirection->save();
            if ($savedId === false || (int) $savedId < 1) {
                throw new ToolException('Rank Math did not accept the source of this redirect (it must be a path on this site). Nothing was saved.');
            }
            do_action('rank_math/redirection/saved', $redirection, $data);
        } catch (ToolException $e) {
            throw $e;
        } catch (\Throwable $e) {
            error_log('divi5-mcp RankMathRedirects save: ' . get_class($e));
            throw new ToolException('Rank Math raised an error while saving the redirect (' . get_class($e) . '); call list_seo_redirects to see what is stored.');
        }
        $stored = self::find((int) $savedId);
        $now = $stored === null ? null : self::view($stored);
        $verified = $now !== null
            && (int) $now['code'] === $code
            && $now['status'] === $status
            && ($destination === '' ? $now['destination'] === '' : untrailingslashit($now['destination']) === untrailingslashit($destination) || untrailingslashit($now['destination']) === untrailingslashit(home_url($destination)))
            && (!$changesSource || (count($now['sources']) === 1 && $now['sources'][0]['source'] === $source && $now['sources'][0]['comparison'] === $comparison));
        $out = [
            'seo_plugin' => SeoPlugins::field(),
            'saved' => $now !== null,
            'verified' => $verified,
            'action' => $id > 0 ? 'updated' : 'created',
            'redirect' => $now,
            'before' => $old,
            'undo' => $id > 0 ? 'save_seo_redirect with the values under "before".' : 'delete_seo_redirect {"id": ' . (int) $savedId . '}.',
        ];
        if ($id === 0 && $now !== null && (string) $now['created'] !== (string) $now['updated']) {
            $out['action'] = 'updated';
            $out['note'] = 'Rank Math already had a redirect with this source and updated that one (ID ' . (int) $savedId . ') instead of making a second.';
        }
        if (!$verified) {
            $out['hint'] = 'The stored redirect differs from what was sent (Rank Math cleans sources and makes a relative destination absolute); compare "redirect" with what you meant.';
        }
        return $out;
    }

    /** @param array<string, mixed> $args */
    public static function delete(array $args): array
    {
        self::requireModule();
        StrictFlag::onlyArgs($args, ['id']);
        if (!isset($args['id']) || !is_int($args['id']) || $args['id'] < 1) {
            throw new ToolException('"id" is required: the ID of a redirect (list_seo_redirects).');
        }
        $existing = self::find($args['id']);
        if ($existing === null) {
            throw new ToolException(sprintf('No redirect with ID %d. list_seo_redirects shows them.', $args['id']));
        }
        $old = self::view($existing);
        if ($old['status'] === 'trashed') {
            return ['seo_plugin' => SeoPlugins::field(), 'trashed' => true, 'redirect' => $old, 'note' => 'This redirect was already in Rank Math\'s trash.'];
        }
        try {
            // Rank Math's own "Move to Trash": the redirect stops working and Rank Math empties its trash after 30 days.
            call_user_func([self::DB, 'change_status'], [$args['id']], 'trashed');
            $cache = 'RankMath\\Redirections\\Cache';
            if (class_exists($cache) && method_exists($cache, 'purge')) {
                call_user_func([$cache, 'purge'], [$args['id']]);
            }
        } catch (\Throwable $e) {
            error_log('divi5-mcp RankMathRedirects delete: ' . get_class($e));
            throw new ToolException('Rank Math raised an error while moving the redirect to the trash (' . get_class($e) . ').');
        }
        $stored = self::find($args['id']);
        $now = $stored === null ? null : self::view($stored);
        return [
            'seo_plugin' => SeoPlugins::field(),
            'trashed' => $now !== null && $now['status'] === 'trashed',
            'redirect' => $now,
            'before' => $old,
            'undo' => 'save_seo_redirect {"id": ' . $args['id'] . ', "status": "' . (in_array($old['status'], RedirectRules::STATUSES, true) ? $old['status'] : 'active') . '"} takes it out of the trash. Rank Math empties its trash after 30 days.',
        ];
    }
}
