<?php
namespace Divi5Mcp\Design;

/**
 * Keyword search over Divi's icon catalogue (the shape of IconManager::catalog() in Divi 5.17+: assets, icons and
 * collections). A hit carries the value an icon attribute stores: {unicode, type, weight}, where type is the asset
 * id ("divi", "fa" or "divi-custom-<attachment id>"). Pure.
 */
final class IconSearch
{
    const DEFAULT_LIMIT = 20;
    const MAX_LIMIT = 100;
    const MAX_QUERY = 80;

    /**
     * The built-in catalogue from Divi's iconList.json rows ({name, searchTerms, unicode, fontWeight, styles}), built
     * the way IconManager::builtin_catalog() builds it.
     *
     * @param array<int, mixed> $rows
     * @return array{assets: array, icons: array, collections: array}
     */
    public static function builtinCatalog(array $rows): array
    {
        $catalog = ['assets' => [], 'icons' => [], 'collections' => []];
        foreach (['divi' => ['Divi Icons', 'ETmodules'], 'fa' => ['Font Awesome', 'FontAwesome']] as $type => $info) {
            $catalog['assets'][] = ['id' => $type, 'kind' => 'font', 'family' => $info[1], 'url' => ''];
            $ids = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['unicode'], $row['fontWeight']) || !in_array($type, (array) ($row['styles'] ?? []), true)) {
                    continue;
                }
                $id = $type . ':' . $row['fontWeight'] . ':' . $row['unicode'];
                $ids[] = $id;
                $catalog['icons'][] = [
                    'id' => $id,
                    'assetId' => $type,
                    'weight' => (string) $row['fontWeight'],
                    'unicode' => (string) $row['unicode'],
                    'name' => (string) ($row['name'] ?? ''),
                    'searchTerms' => (string) ($row['searchTerms'] ?? ''),
                ];
            }
            $catalog['collections'][] = ['id' => $type, 'name' => $info[0], 'enabled' => true, 'builtin' => true, 'iconIds' => $ids];
        }
        return $catalog;
    }

    /**
     * The collections of a catalogue, for the answer.
     *
     * @return array<int, array{id: string, name: string, builtin: bool, enabled: bool, icons: int}>
     */
    public static function collections(array $catalog): array
    {
        $out = [];
        foreach ((array) ($catalog['collections'] ?? []) as $collection) {
            if (!is_array($collection) || !isset($collection['id'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $collection['id'],
                'name' => (string) ($collection['name'] ?? ''),
                'builtin' => !empty($collection['builtin']),
                'enabled' => !empty($collection['enabled']),
                'icons' => count((array) ($collection['iconIds'] ?? [])),
            ];
        }
        return $out;
    }

    /**
     * @param array{collection?: string, limit?: int, offset?: int, include_disabled?: bool} $options
     * @return array{total: int, offset: int, limit: int, next_offset: ?int, items: array<int, array<string, mixed>>}
     */
    public static function search(array $catalog, string $query, array $options = []): array
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($options['limit'] ?? self::DEFAULT_LIMIT)));
        $offset = max(0, (int) ($options['offset'] ?? 0));
        $wanted = strtolower(trim((string) ($options['collection'] ?? '')));
        $withDisabled = !empty($options['include_disabled']);

        // icon id => the collections that show it
        $membership = [];
        foreach ((array) ($catalog['collections'] ?? []) as $collection) {
            if (!is_array($collection) || !isset($collection['id']) || (empty($collection['enabled']) && !$withDisabled)) {
                continue;
            }
            $id = (string) $collection['id'];
            $name = (string) ($collection['name'] ?? '');
            if ($wanted !== '' && strtolower($id) !== $wanted && strtolower($name) !== $wanted) {
                continue;
            }
            foreach ((array) ($collection['iconIds'] ?? []) as $iconId) {
                $membership[(string) $iconId][] = $name !== '' ? $name : $id;
            }
        }
        $assets = [];
        foreach ((array) ($catalog['assets'] ?? []) as $asset) {
            if (is_array($asset) && isset($asset['id'])) {
                $assets[(string) $asset['id']] = $asset;
            }
        }

        $tokens = self::tokens($query);
        $hits = [];
        foreach ((array) ($catalog['icons'] ?? []) as $icon) {
            if (!is_array($icon) || !isset($icon['id'], $icon['assetId'], $icon['unicode'], $icon['weight']) || !isset($membership[(string) $icon['id']])) {
                continue;
            }
            $name = (string) ($icon['name'] ?? '');
            $terms = (string) ($icon['searchTerms'] ?? '');
            $score = self::score($tokens, $name, $terms);
            if ($score === null) {
                continue;
            }
            $asset = $assets[(string) $icon['assetId']] ?? [];
            $hits[] = [
                'score' => $score,
                'row' => [
                    'name' => $name,
                    'keywords' => $terms,
                    'collections' => array_values(array_unique($membership[(string) $icon['id']])),
                    'kind' => (string) ($asset['kind'] ?? 'font'),
                    'value' => ['unicode' => (string) $icon['unicode'], 'type' => (string) $icon['assetId'], 'weight' => (string) $icon['weight']],
                ],
            ];
        }
        usort($hits, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            $byName = strcasecmp($a['row']['name'], $b['row']['name']);
            return $byName !== 0 ? $byName : strcmp(json_encode($a['row']['value']), json_encode($b['row']['value']));
        });

        $total = count($hits);
        $items = array_column(array_slice($hits, $offset, $limit), 'row');
        return [
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'next_offset' => $offset + count($items) < $total ? $offset + count($items) : null,
            'items' => $items,
        ];
    }

    /** @return string[] lower-case words of the query */
    public static function tokens(string $query): array
    {
        $query = strtolower(substr(trim($query), 0, self::MAX_QUERY));
        $parts = preg_split('/[^a-z0-9]+/', $query);
        return array_values(array_filter(is_array($parts) ? $parts : [], static function (string $part): bool {
            return $part !== '';
        }));
    }

    /**
     * Every word of the query must occur in the name or the keywords; a match in the name counts more than one in the
     * keywords, a whole word more than a part of one. No query matches everything.
     *
     * @param string[] $tokens
     */
    private static function score(array $tokens, string $name, string $terms): ?int
    {
        if ($tokens === []) {
            return 0;
        }
        $name = strtolower($name);
        $terms = strtolower($terms);
        $nameWords = self::tokens($name);
        $termWords = self::tokens($terms);
        $score = 0;
        foreach ($tokens as $token) {
            if (in_array($token, $nameWords, true)) {
                $score += 40;
            } elseif (strpos($name, $token) !== false) {
                $score += 25;
            } elseif (in_array($token, $termWords, true)) {
                $score += 15;
            } elseif (strpos($terms, $token) !== false) {
                $score += 5;
            } else {
                return null;
            }
        }
        if (implode(' ', $nameWords) === implode(' ', $tokens)) {
            $score += 100;
        } elseif (isset($nameWords[0]) && $nameWords[0] === $tokens[0]) {
            $score += 10;
        }
        return $score;
    }
}
