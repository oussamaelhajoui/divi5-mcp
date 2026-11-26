<?php
namespace Divi5Mcp\Seo;

/**
 * Builds llms.txt in the llmstxt.org format: "# Name", "> summary", a short facts paragraph, then "## Section" lists of
 * "- [Title](url): description". Pages are grouped by their top-level parent. Pure.
 */
final class LlmsTxt
{
    const MAX_DESCRIPTION = 200;
    const MAX_PAGES = 300;

    /**
     * @param array{name: string, summary: string, url: string, language?: string, languages?: string[], keyword?: string, location?: string} $site
     * @param array<string, string> $business name, street, postal_code, city, region, country, phone, email, area_served (string)
     * @param array<int, array{id: int, parent: int, title: string, url: string, description: string, front?: bool}> $pages
     */
    public static function build(array $site, array $business, array $pages): string
    {
        $name = self::line($site['name'] ?? '');
        $out = '# ' . ($name !== '' ? $name : 'Website') . "\n\n";
        $summary = self::line($site['summary'] ?? '');
        if ($summary !== '') {
            $out .= '> ' . $summary . "\n\n";
        }

        $facts = [];
        if (!empty($site['url'])) {
            $facts[] = 'Website: ' . self::line($site['url']);
        }
        if (!empty($site['language'])) {
            $langs = isset($site['languages']) && is_array($site['languages']) ? array_values(array_filter(array_map([self::class, 'line'], $site['languages']))) : [];
            $facts[] = 'Main language: ' . self::line($site['language']) . ($langs !== [] ? ' (also available in: ' . implode(', ', $langs) . ')' : '');
        }
        if (!empty($site['keyword'])) {
            $facts[] = 'Topic: ' . self::line($site['keyword']);
        }
        if (!empty($site['location'])) {
            $facts[] = 'Area: ' . self::line($site['location']);
        }
        $bizName = self::line($business['name'] ?? '');
        if ($bizName !== '') {
            $address = implode(', ', array_filter([
                self::line($business['street'] ?? ''),
                trim(self::line($business['postal_code'] ?? '') . ' ' . self::line($business['city'] ?? '')),
                self::line($business['region'] ?? ''),
                self::line($business['country'] ?? ''),
            ]));
            $facts[] = 'Business: ' . $bizName . ($address !== '' ? ', ' . $address : '');
            if (!empty($business['phone'])) {
                $facts[] = 'Phone: ' . self::line($business['phone']);
            }
            if (!empty($business['email'])) {
                $facts[] = 'E-mail: ' . self::line($business['email']);
            }
            if (!empty($business['area_served'])) {
                $facts[] = 'Serves: ' . self::line($business['area_served']);
            }
        }
        if ($facts !== []) {
            $out .= implode("\n", array_map(static function ($f) {
                return '- ' . $f;
            }, $facts)) . "\n\n";
        }

        $byId = [];
        foreach (array_slice($pages, 0, self::MAX_PAGES) as $p) {
            $byId[(int) $p['id']] = $p;
        }
        $top = function (int $id) use ($byId): int {
            $seen = [];
            while (isset($byId[$id]) && (int) $byId[$id]['parent'] > 0 && isset($byId[(int) $byId[$id]['parent']]) && !isset($seen[$id])) {
                $seen[$id] = true;
                $id = (int) $byId[$id]['parent'];
            }
            return $id;
        };
        $main = [];
        $groups = [];
        foreach ($byId as $id => $p) {
            $root = $top($id);
            if ($root === $id) {
                $main[] = $p;
            } else {
                $groups[$root][] = $p;
            }
        }
        if ($main !== []) {
            $out .= "## Pages\n\n";
            foreach ($main as $p) {
                $out .= self::item($p);
            }
            $out .= "\n";
        }
        foreach ($groups as $root => $children) {
            $out .= '## ' . self::line($byId[$root]['title']) . "\n\n";
            foreach ($children as $p) {
                $out .= self::item($p);
            }
            $out .= "\n";
        }
        return rtrim($out) . "\n";
    }

    /** @param array{title: string, url: string, description: string} $p */
    private static function item(array $p): string
    {
        $title = str_replace(['[', ']'], ['(', ')'], self::line($p['title']));
        $url = str_replace([' ', '(', ')'], ['%20', '%28', '%29'], self::line($p['url']));
        $desc = self::line($p['description']);
        if (function_exists('mb_strlen') && mb_strlen($desc, 'UTF-8') > self::MAX_DESCRIPTION) {
            $desc = rtrim(mb_substr($desc, 0, self::MAX_DESCRIPTION - 1, 'UTF-8')) . '…';
        }
        return '- [' . ($title !== '' ? $title : $url) . '](' . $url . ')' . ($desc !== '' ? ': ' . $desc : '') . "\n";
    }

    /** One line of plain text: tags, entities and line breaks removed, whitespace collapsed. */
    public static function line($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $s = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(['<', '>'], '', $s);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}
