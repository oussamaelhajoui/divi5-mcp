<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\CssHistory;
use Divi5Mcp\Design\CssRuleException;
use Divi5Mcp\Design\CssRules;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\PageCss;
use Divi5Mcp\Wp\PageStore;

/** The page-level custom CSS of Divi (post meta _et_pb_custom_css): read, write under strict rules, restore. */
final class CssTools extends AbstractToolProvider
{
    const APPLIES = 'This CSS applies to this page only.';
    const LAYOUT_TYPES = ['et_header_layout', 'et_body_layout', 'et_footer_layout'];
    const APPLIES_LAYOUT = 'This post is a Theme Builder layout: its CSS is output on every page that uses this layout (every page its template is assigned to), not on one page.';

    /** @return array{0: string, 1: string} applies_to, note */
    public static function scope(string $postType): array
    {
        return in_array($postType, self::LAYOUT_TYPES, true)
            ? ['every page that uses this Theme Builder layout', self::APPLIES_LAYOUT]
            : ['this page only', self::APPLIES];
    }

    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        $postId = ['type' => 'integer', 'description' => 'ID of the page.'];

        $registry->register(new Tool(
            'get_page_css',
            'Reads the page-level custom CSS of a page (Divi\'s "Custom CSS" of the page settings): the CSS, its length and hash, the page content_hash and the history of earlier values. The CSS applies to this page only. Page CSS is for what attributes cannot express; prefer native Divi attributes.',
            ['post_id' => $postId],
            ['post_id'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getPageCss']
        ));

        $registry->register(new Tool(
            'set_page_css',
            'Replaces the page-level custom CSS of a page (applies to this page only). Needs the edit right for the page AND the unfiltered_html capability. Rules: ' . CssRules::summary() . '. In short: url() takes only site-relative paths (/wp-content/uploads/...), URLs on this site\'s own host, small base64 PNG/JPEG/GIF/WebP/AVIF data URIs and #id references; "<" is not allowed, so write range queries with min-width / max-width; fonts come from the design system, never from @import. Comments are removed when the CSS is saved (each becomes one space), so get_page_css returns the CSS without them; keep notes elsewhere. Emoji and other 4-byte characters are refused (use a CSS escape such as \\1F600 ). A refused CSS is not stored and the error names the rule. The previous value is kept in a history of the last ' . CssHistory::MAX . ' values (restore_page_css, index 0 = most recent). Use it for what native attributes cannot do (fluid type with clamp(), textures, custom underline or link styles, aspect ratios, clip-paths, marquee-style accents), never for layout that attributes can do, and never JavaScript. An empty string clears the CSS. Verify the result with get_preview_link.',
            [
                'post_id' => $postId,
                'css' => ['type' => 'string', 'description' => 'The complete CSS for this page (replaces the existing CSS; read it with get_page_css first and keep what you still need).'],
                'expected_content_hash' => ['type' => 'string', 'description' => 'Optional: the content_hash from get_page or get_page_css. When given and the page changed since, nothing is written.'],
            ],
            ['post_id', 'css'],
            'pages',
            Tool::RISK_WRITE,
            'unfiltered_html',
            [self::class, 'setPageCss']
        ));

        $registry->register(new Tool(
            'restore_page_css',
            'Puts an earlier page CSS value back (index from get_page_css history, 0 = the most recent earlier value). The current CSS is put in the history first, so a restore can be undone too. Needs edit rights for the page and the unfiltered_html capability. Applies to this page only.',
            ['post_id' => $postId, 'index' => ['type' => 'integer', 'description' => 'History index, 0 = most recent earlier value.']],
            ['post_id', 'index'],
            'pages',
            Tool::RISK_WRITE,
            'unfiltered_html',
            [self::class, 'restorePageCss']
        ));
    }

    public static function getPageCss(array $args): array
    {
        $loaded = ContentTools::guard(function () use ($args) {
            return PageStore::load(ContentTools::intArg($args, 'post_id', 0), false);
        });
        $post = $loaded['post'];
        $css = PageCss::read((int) $post->ID);
        $history = PageCss::history((int) $post->ID);
        return [
            'post_id' => (int) $post->ID,
            'css' => $css,
            'length' => strlen($css),
            'css_hash' => md5($css),
            'content_hash' => $loaded['layout']->contentHash(),
            'max_length' => CssRules::MAX_LENGTH,
            'rules' => CssRules::summary(),
            'history' => CssHistory::summary($history),
            'applies_to' => self::scope((string) $post->post_type)[0],
            'note' => self::scope((string) $post->post_type)[1],
        ];
    }

    public static function setPageCss(array $args): array
    {
        $loaded = ContentTools::guard(function () use ($args) {
            return PageStore::load(ContentTools::intArg($args, 'post_id', 0), false);
        });
        self::assertUnfiltered();
        if (!array_key_exists('css', $args) || !is_string($args['css'])) {
            throw new ToolException('"css" is required: the complete CSS text for this page (an empty string clears it).');
        }
        $expected = ContentTools::strArg($args, 'expected_content_hash');
        if ($expected !== null && $expected !== '') {
            ContentTools::assertHash($expected, $loaded['layout']->contentHash());
        }
        try {
            $css = CssRules::clean($args['css'], PageCss::allowedHosts());
        } catch (CssRuleException $e) {
            throw new ToolException($e->getMessage() . ' Nothing was stored.');
        }
        return self::store((int) $loaded['post']->ID, $css, $loaded['layout']->contentHash());
    }

    public static function restorePageCss(array $args): array
    {
        $loaded = ContentTools::guard(function () use ($args) {
            return PageStore::load(ContentTools::intArg($args, 'post_id', 0), false);
        });
        self::assertUnfiltered();
        if (!isset($args['index']) || !is_numeric($args['index'])) {
            throw new ToolException('"index" is required: the history index from get_page_css (0 = the most recent earlier value).');
        }
        $id = (int) $loaded['post']->ID;
        try {
            $entry = CssHistory::entry(PageCss::history($id), (int) $args['index']);
            $css = CssRules::clean($entry['css'], PageCss::allowedHosts());
        } catch (CssRuleException $e) {
            throw new ToolException('That history entry no longer passes the CSS rules and was not restored. ' . $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $out = self::store($id, $css, $loaded['layout']->contentHash());
        $out['restored_index'] = (int) $args['index'];
        return $out;
    }

    private static function assertUnfiltered(): void
    {
        if (!current_user_can('unfiltered_html')) {
            throw new ToolException('Page CSS can only be written by a user with the "unfiltered_html" capability (administrators, unless the site disallows unfiltered HTML). The connected user does not have it.');
        }
    }

    /** @return array<string, mixed> */
    private static function store(int $postId, string $css, string $contentHash): array
    {
        $result = PageCss::write($postId, $css);
        $post = get_post($postId);
        $scope = self::scope($post ? (string) $post->post_type : '');
        $notes = [$scope[1]];
        $warnings = [];
        $live = $post && (string) $post->post_status === 'publish';
        if ($live && $result['changed']) {
            $warnings[] = \Divi5Mcp\Wp\PageStore::LIVE_WARNING;
        }
        if (!$result['stored']) {
            $warnings[] = 'WordPress did not store the CSS as sent (a filter changed or refused it). Read it back with get_page_css.';
        }
        if (!empty($result['stored_differs'])) {
            $warnings[] = 'The database stored the CSS slightly differently from what was sent (for example by dropping characters). The stored version passes the same CSS rules and was kept. Read it back with get_page_css and check the result.';
        }
        if (!$result['changed']) {
            $notes[] = 'The CSS was identical to what was stored; nothing changed.';
        }
        if ($result['cache_cleared'] === true) {
            $notes[] = 'Divi was asked to clear its cached CSS for this page.';
        } elseif ($result['changed']) {
            $warnings[] = $result['cache_cleared'] === false
                ? 'Clearing Divi\'s cached CSS for this page failed; if the preview shows old styles, clear the Divi static CSS cache in Divi > Theme Options > Builder > Advanced.'
                : 'Divi offers no function to clear its cached CSS for one page here; if the preview shows old styles, clear the Divi static CSS cache (Divi > Theme Options > Builder > Advanced) or any page cache.';
        }
        return [
            'post_id' => $postId,
            'saved' => $result['stored'],
            'stored_differs' => !empty($result['stored_differs']),
            'changed' => $result['changed'],
            'length' => strlen($css),
            'css_hash' => md5($css),
            'content_hash' => $contentHash,
            'previous_css_restorable' => $result['snapshot'],
            'history_count' => $result['history_count'],
            'applies_to' => $scope[0],
            'live' => $live,
            'cache_cleared' => $result['cache_cleared'],
            'notes' => $notes,
            'warnings' => $warnings,
            'next_step' => ContentTools::NEXT_STEP,
        ];
    }
}
