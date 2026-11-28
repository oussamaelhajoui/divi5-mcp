<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\IconSearch;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\IconCatalog;

/** search_icons (group "pages"): finds a Divi icon by keyword and returns the value a module attribute stores. */
final class IconTools extends AbstractToolProvider
{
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
        $registry->register(new Tool(
            'search_icons',
            'Searches Divi\'s icons by keyword: the built-in Divi and Font Awesome sets and, on Divi 5.17 or later, the collections of the Icon Manager (uploaded icon fonts and SVG icons). Each hit has name, collections and "value": the {unicode, type, weight} object to store as the icon in a module attribute. Returns 20 hits per call (limit up to 100, offset for more); without a query it lists a collection.',
            [
                'query' => ['type' => 'string', 'description' => 'Keywords, for example "phone" or "arrow right". Every word must match the icon\'s name or keywords.'],
                'collection' => ['type' => 'string', 'description' => 'Only this collection: its id or name from "collections" in the answer, for example "divi" or "fa".'],
                'limit' => ['type' => 'integer', 'description' => 'Hits per call, default 20, maximum 100.'],
                'offset' => ['type' => 'integer', 'description' => 'Skip this many hits (next_offset of the previous answer).'],
                'include_disabled' => ['type' => 'boolean', 'description' => 'true: also search collections that are switched off in the Icon Manager. Default false.'],
            ],
            [],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'searchIcons']
        ));
    }

    public static function searchIcons(array $args): array
    {
        $loaded = IconCatalog::load();
        $query = trim((string) ContentTools::strArg($args, 'query'));
        $collection = trim((string) ContentTools::strArg($args, 'collection'));
        $result = IconSearch::search($loaded['catalog'], $query, [
            'collection' => $collection,
            'limit' => ContentTools::intArg($args, 'limit', IconSearch::DEFAULT_LIMIT),
            'offset' => ContentTools::intArg($args, 'offset', 0),
            'include_disabled' => ContentTools::boolArg($args, 'include_disabled', false),
        ]);

        $out = [
            'query' => $query,
            'source' => $loaded['source'],
            'total' => $result['total'],
            'offset' => $result['offset'],
            'limit' => $result['limit'],
            'next_offset' => $result['next_offset'],
            'icons' => $result['items'],
            'collections' => IconSearch::collections($loaded['catalog']),
            'how_to_use' => 'Store "value" as it is where the module keeps its icon. In divi/icon and divi/icon-list-item that is icon.innerContent.desktop.value, for example update_module attrs {"icon": {"innerContent": {"desktop": {"value": <value>}}}}. For other modules find the icon field with get_attribute_reference or get_module_schema (its field is the icon picker). Check the result with get_preview_link.',
        ];
        if (!$loaded['custom']) {
            $out['note'] = 'Only the built-in Divi and Font Awesome icons were searched: the Icon Manager with its own collections needs Divi 5.17 or later.';
        }
        if ($result['total'] === 0) {
            $out['hint'] = $collection !== '' && !self::knowsCollection($out['collections'], $collection)
                ? sprintf('There is no collection "%s". See "collections" for the ids and names.', $collection)
                : 'No icon matches every word. Try one shorter or more general keyword, for example "arrow" instead of "arrow pointing right".';
        }
        return $out;
    }

    /** @param array<int, array<string, mixed>> $collections */
    private static function knowsCollection(array $collections, string $wanted): bool
    {
        foreach ($collections as $collection) {
            if (strcasecmp((string) $collection['id'], $wanted) === 0 || strcasecmp((string) $collection['name'], $wanted) === 0) {
                return true;
            }
        }
        return false;
    }
}
