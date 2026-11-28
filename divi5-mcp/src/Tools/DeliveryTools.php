<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Layout\DeliveryCheck;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\DeliveryService;
use Divi5Mcp\Wp\PageStore;
use Divi5Mcp\Wp\Settings;

/** check_page_ready: the last check before a page goes live. Read-only. */
final class DeliveryTools extends AbstractToolProvider
{
    const GROUP = 'pages';
    const MAX_FINDINGS = 100;

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled(self::GROUP)) {
            return [];
        }
        return [[
            'id' => 'delivery',
            'title' => 'Delivery check',
            'order' => 1490,
            'text' => "Run check_page_ready before a page is published or handed to the user.\n"
                . "- It reads the saved page and lists what must not go live: links and buttons to \"#\", empty or javascript: addresses or to unpublished pages of this site, buttons without a link, empty headings, texts, images and blurbs, placeholder texts (lorem ipsum, Divi's default texts, \"... goes here\", REPLACE:), placeholder images, images without alt text (warning) and a Divi contact form without a recipient.\n"
                . "- Each finding has level (error or warning), area, path, module, message and fix. ready is true only without errors. Fix every error with update_module at the given path (for header and footer findings on the given layout_id), then run it again.\n"
                . "- include_theme_builder: true also checks the Theme Builder header and footer that apply to the page.\n"
                . "- Order at the end of a build: validate_layout while building, audit_seo for the content, check_page_ready last, then look at get_preview_link. It does not replace looking at the page: it cannot see layout, contrast or broken images.\n\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'check_page_ready',
            'The delivery check to run before a page is published: lists links and buttons that lead nowhere ("#", empty, javascript:, unpublished pages of this site), buttons without a link, empty modules, placeholder texts and images, images without alt text and a Divi contact form without a recipient, also in the Theme Builder header and footer of the page when include_theme_builder is true. Returns ready (true when there is no error) and findings with level (error or warning), area, path, module, message and fix; it reads stored attributes, not the rendered page, and changes nothing.',
            [
                'post_id' => ['type' => 'integer', 'description' => 'ID of the page or post. Use list_content to find it.'],
                'include_theme_builder' => ['type' => 'boolean', 'description' => 'Also check the Theme Builder header and footer layouts that apply to this page (needs the edit_theme_options capability). Default false.'],
            ],
            ['post_id'],
            self::GROUP,
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'checkPageReady']
        ));
    }

    public static function checkPageReady(array $args): array
    {
        $id = ContentTools::intArg($args, 'post_id', 0);
        if ($id <= 0) {
            throw new ToolException('"post_id" is required: the ID of a page or post. Use list_content to find it.');
        }
        $loaded = ContentTools::guard(function () use ($id) {
            return PageStore::load($id, false);
        });
        $post = $loaded['post'];
        $layout = $loaded['layout'];

        $notes = [];
        $roots = $layout->roots();
        $findings = DeliveryCheck::check($roots, ['area' => 'page', 'link_status' => [DeliveryService::class, 'linkStatus']]);
        if (!$layout->isComplete()) {
            $notes[] = 'The page could not be parsed completely (' . (string) $layout->incompleteReason() . '), so parts of it were not checked.';
        }
        if (count($roots) === 0) {
            $findings[] = ['level' => DeliveryCheck::ERROR, 'rule' => 'page_empty', 'area' => 'page', 'path' => '', 'module' => '',
                'message' => 'The page has no Divi layout: there is nothing to show or to check.', 'fix' => 'Build the page with create_page or replace_page first.'];
        }

        $out = [
            'post_id' => (int) $post->ID,
            'title' => (string) $post->post_title,
            'status' => (string) $post->post_status,
        ];
        $checked = ['page'];
        if (ContentTools::boolArg($args, 'include_theme_builder', false)) {
            try {
                $chrome = DeliveryService::themeBuilder($post);
            } catch (\Throwable $e) {
                $chrome = ['report' => ['checked' => false, 'note' => 'The Theme Builder could not be read, so the header and footer were not checked.'], 'findings' => []];
            }
            $out['theme_builder'] = $chrome['report'];
            foreach (['header', 'footer'] as $area) {
                if (isset($chrome['report'][$area]['state']) && $chrome['report'][$area]['state'] === 'layout' && !isset($chrome['report'][$area]['note'])) {
                    $checked[] = $area;
                }
            }
            $findings = array_merge($findings, $chrome['findings']);
        }

        // Errors first; within a level the page order stays.
        $errors = array_values(array_filter($findings, static function (array $f): bool {
            return $f['level'] === DeliveryCheck::ERROR;
        }));
        $warnings = array_values(array_filter($findings, static function (array $f): bool {
            return $f['level'] !== DeliveryCheck::ERROR;
        }));
        $summary = DeliveryCheck::summary($findings);
        $all = array_merge($errors, $warnings);

        $out['ready'] = $summary['ready'];
        $out['errors'] = $summary['errors'];
        $out['warnings'] = $summary['warnings'];
        $out['checked'] = $checked;
        $out['findings'] = array_slice($all, 0, self::MAX_FINDINGS);
        if (count($all) > self::MAX_FINDINGS) {
            $notes[] = (count($all) - self::MAX_FINDINGS) . ' more findings are not listed; fix these and run the check again.';
        }
        if (count($notes) > 0) {
            $out['notes'] = $notes;
        }
        $out['next_step'] = $summary['ready']
            ? ($summary['warnings'] > 0 ? 'No errors. Look at the warnings, then at get_preview_link, before the page is published.' : 'Nothing found. Look at get_preview_link at desktop and phone width before the page is published.')
            : 'Not ready: fix every error with update_module at its path (get_page shows the module), then run check_page_ready again.';
        return $out;
    }
}
