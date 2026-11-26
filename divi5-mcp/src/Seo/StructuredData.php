<?php
namespace Divi5Mcp\Seo;

use Divi5Mcp\Layout\Node;

/**
 * Per-page structured data (JSON-LD): typed builders (FAQPage, Service, HowTo, Article), a validated custom object,
 * FAQ questions and answers taken from the page's accordion and toggle modules, the merge with an SEO plugin's graph and
 * the audit checks. Pure: no WordPress. BreadcrumbList is left to the SEO plugin.
 */
final class StructuredData
{
    const TYPES = ['faq', 'service', 'howto', 'article', 'custom'];
    const SCHEMA_TYPE = ['faq' => 'FAQPage', 'service' => 'Service', 'howto' => 'HowTo', 'article' => 'Article'];
    const MAX_BYTES = 20000;
    const FAQ_MODULES = ['divi/accordion-item', 'divi/toggle'];
    /** Types an SEO plugin usually prints itself; a custom object of these types is refused. */
    const SEO_PLUGIN_TYPES = ['BreadcrumbList', 'WebSite', 'WebPage', 'Organization', 'Person'];

    /** @throws \InvalidArgumentException */
    private static function text($v, string $name, int $max, bool $required): string
    {
        if ($v === null || $v === '') {
            if ($required) {
                throw new \InvalidArgumentException(sprintf('"%s" is required.', $name));
            }
            return '';
        }
        if (!is_string($v)) {
            throw new \InvalidArgumentException(sprintf('"%s" must be text.', $name));
        }
        $t = self::plain($v);
        if ($t === '' && $required) {
            throw new \InvalidArgumentException(sprintf('"%s" is required.', $name));
        }
        if (mb_strlen($t, 'UTF-8') > $max) {
            throw new \InvalidArgumentException(sprintf('"%s" is longer than %d characters.', $name, $max));
        }
        return $t;
    }

    /**
     * Plain text that is safe in a JSON-LD script whoever encodes it (this plugin or an SEO plugin's graph): entities
     * decoded first (double-encoded ones too), then tags stripped, then every remaining "<" and ">" removed; line and
     * paragraph separators (U+2028/U+2029) and other whitespace squashed to one space.
     */
    public static function plain(string $html): string
    {
        $t = $html;
        for ($i = 0; $i < 5; $i++) {
            $d = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($d === $t) {
                break;
            }
            $t = $d;
        }
        $t = str_replace(['<', '>'], '', strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ' ', $t)));
        return trim((string) preg_replace('/[\s\x{00A0}\x{2028}\x{2029}]+/u', ' ', $t));
    }

    /**
     * Every string (and string key) of a node made plain(): the last line of defence before a node is printed or
     * handed to an SEO plugin, also for nodes stored by older versions.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function safeTree($value)
    {
        if (is_string($value)) {
            return self::plain($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[is_string($k) ? self::plain($k) : $k] = self::safeTree($v);
        }
        return $out;
    }

    /** @throws \InvalidArgumentException */
    private static function url($v, string $name): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        if (!is_string($v) || preg_match('#^https?://[^\s<>"]+$#i', $v) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" must be a full http(s) URL.', $name));
        }
        return $v;
    }

    /**
     * Builds the node of a typed entry.
     *
     * @param array<string, mixed> $in the tool arguments of this type
     * @param array<string, string> $ctx page_url, page_title, provider_id (LocalBusiness/Organization @id), date_published, date_modified, author
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public static function build(string $type, array $in, array $ctx): array
    {
        $pageUrl = isset($ctx['page_url']) ? (string) $ctx['page_url'] : '';
        switch ($type) {
            case 'faq':
                $qs = isset($in['questions']) ? $in['questions'] : null;
                if (!is_array($qs) || count($qs) === 0) {
                    throw new \InvalidArgumentException('FAQPage needs "questions": [{question, answer}] (or from_page: true).');
                }
                if (count($qs) > 50) {
                    throw new \InvalidArgumentException('At most 50 FAQ questions.');
                }
                $main = [];
                foreach (array_values($qs) as $i => $q) {
                    $q = is_object($q) ? get_object_vars($q) : $q;
                    if (!is_array($q)) {
                        throw new \InvalidArgumentException('Every FAQ entry is {question, answer}.');
                    }
                    $main[] = ['@type' => 'Question', 'name' => self::text($q['question'] ?? null, 'questions[' . $i . '].question', 300, true), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => self::text($q['answer'] ?? null, 'questions[' . $i . '].answer', 3000, true)]];
                }
                return self::clean(['@type' => 'FAQPage', '@id' => $pageUrl !== '' ? $pageUrl . '#faq' : '', 'mainEntity' => $main]);
            case 'service':
                $area = isset($in['area_served']) ? $in['area_served'] : null;
                $areas = [];
                foreach (is_array($area) ? $area : ($area === null || $area === '' ? [] : [$area]) as $j => $a) {
                    $areas[] = self::text($a, 'area_served', 120, true);
                }
                $node = [
                    '@type' => 'Service',
                    '@id' => $pageUrl !== '' ? $pageUrl . '#service' : '',
                    'name' => self::text($in['name'] ?? ($ctx['page_title'] ?? null), 'name', 200, true),
                    'description' => self::text($in['description'] ?? null, 'description', 1000, false),
                    'serviceType' => self::text($in['service_type'] ?? null, 'service_type', 200, false),
                    'url' => self::url($in['url'] ?? $pageUrl, 'url'),
                    'areaServed' => count($areas) === 1 ? $areas[0] : $areas,
                ];
                if (!empty($ctx['provider_id'])) {
                    $node['provider'] = ['@id' => (string) $ctx['provider_id']];
                }
                return self::clean($node);
            case 'howto':
                $steps = isset($in['steps']) ? $in['steps'] : null;
                if (!is_array($steps) || count($steps) < 2 || count($steps) > 30) {
                    throw new \InvalidArgumentException('HowTo needs "steps": 2 to 30 entries of {name, text}.');
                }
                $list = [];
                foreach (array_values($steps) as $i => $s) {
                    $s = is_object($s) ? get_object_vars($s) : $s;
                    if (is_string($s)) {
                        $s = ['text' => $s];
                    }
                    if (!is_array($s)) {
                        throw new \InvalidArgumentException('Every step is {name, text}.');
                    }
                    $list[] = self::clean(['@type' => 'HowToStep', 'position' => $i + 1, 'name' => self::text($s['name'] ?? null, 'steps[' . $i . '].name', 200, false), 'text' => self::text($s['text'] ?? null, 'steps[' . $i . '].text', 2000, true)]);
                }
                $time = isset($in['total_time']) && is_string($in['total_time']) ? $in['total_time'] : '';
                if ($time !== '' && preg_match('/^P(?=\d|T\d)(\d+D)?(T(\d+H)?(\d+M)?)?$/', $time) !== 1) {
                    throw new \InvalidArgumentException('"total_time" must be an ISO 8601 duration such as PT2H or P1DT4H.');
                }
                return self::clean(['@type' => 'HowTo', '@id' => $pageUrl !== '' ? $pageUrl . '#howto' : '', 'name' => self::text($in['name'] ?? ($ctx['page_title'] ?? null), 'name', 200, true), 'description' => self::text($in['description'] ?? null, 'description', 1000, false), 'totalTime' => $time, 'step' => $list]);
            case 'article':
                $node = [
                    '@type' => isset($in['article_type']) && in_array($in['article_type'], ['Article', 'BlogPosting', 'NewsArticle'], true) ? $in['article_type'] : 'Article',
                    '@id' => $pageUrl !== '' ? $pageUrl . '#article' : '',
                    'headline' => self::text($in['headline'] ?? ($ctx['page_title'] ?? null), 'headline', 110, true),
                    'description' => self::text($in['description'] ?? null, 'description', 1000, false),
                    'image' => self::url($in['image_url'] ?? null, 'image_url'),
                    'datePublished' => (string) ($ctx['date_published'] ?? ''),
                    'dateModified' => (string) ($ctx['date_modified'] ?? ''),
                    'mainEntityOfPage' => $pageUrl,
                ];
                $author = self::text($in['author'] ?? ($ctx['author'] ?? null), 'author', 120, false);
                if ($author !== '') {
                    $node['author'] = ['@type' => 'Person', 'name' => $author];
                }
                if (!empty($ctx['provider_id'])) {
                    $node['publisher'] = ['@id' => (string) $ctx['provider_id']];
                }
                return self::clean($node);
            case 'custom':
                return self::custom(isset($in['custom']) ? $in['custom'] : null);
        }
        throw new \InvalidArgumentException('"type" must be one of: ' . implode(', ', self::TYPES) . '.');
    }

    /**
     * A custom JSON-LD object after validation: valid JSON, an object (or @graph of objects), every node with @type, no
     * "<" anywhere (no script breakouts), at most MAX_BYTES.
     *
     * @param mixed $value object/array or a JSON string
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public static function custom($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('"custom" is not valid JSON: ' . json_last_error_msg() . '.');
            }
            $value = $decoded;
        }
        if (is_object($value)) {
            $value = json_decode((string) json_encode($value), true);
        }
        if (!is_array($value) || count($value) === 0 || array_keys($value) === range(0, count($value) - 1)) {
            throw new \InvalidArgumentException('"custom" must be ONE JSON-LD object ({"@type": ...}) or an object with "@graph": [...], not a list.');
        }
        $json = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('"custom" is larger than %d bytes.', self::MAX_BYTES));
        }
        if (strpos($json, '<') !== false) {
            throw new \InvalidArgumentException('"custom" may not contain "<" anywhere (no HTML or script tags in structured data).');
        }
        if (isset($value['@context']) && (!is_string($value['@context']) || preg_match('#^https?://schema\.org/?$#', $value['@context']) !== 1)) {
            throw new \InvalidArgumentException('"@context" must be https://schema.org (or leave it out).');
        }
        unset($value['@context']);
        $nodes = isset($value['@graph']) ? $value['@graph'] : [$value];
        if (!is_array($nodes) || count($nodes) === 0 || array_keys($nodes) !== range(0, count($nodes) - 1)) {
            throw new \InvalidArgumentException('"@graph" must be a non-empty list of objects.');
        }
        foreach ($nodes as $i => $n) {
            if (!is_array($n) || !isset($n['@type']) || (!is_string($n['@type']) && !is_array($n['@type'])) || $n['@type'] === '' || $n['@type'] === []) {
                throw new \InvalidArgumentException(sprintf('Every node needs "@type" (node %d has none).', $i));
            }
            foreach ((array) $n['@type'] as $t) {
                if (in_array($t, self::SEO_PLUGIN_TYPES, true)) {
                    throw new \InvalidArgumentException(sprintf('"%s" is printed by the SEO plugin or the site profile already; do not add it per page.', $t));
                }
                $typed = array_search($t, self::SCHEMA_TYPE + ['blogposting' => 'BlogPosting', 'newsarticle' => 'NewsArticle'], true);
                if ($typed !== false) {
                    throw new \InvalidArgumentException(sprintf('"%s" has its own type: use set_structured_data {type: "%s"} (a custom %s next to it would print the type twice).', $t, in_array($typed, ['blogposting', 'newsarticle'], true) ? 'article' : $typed, $t));
                }
            }
        }
        return self::safeTree($value);
    }

    /**
     * Problems of a node (required properties per type); [] = valid.
     *
     * @param array<string, mixed> $node
     * @return string[]
     */
    public static function problems(array $node): array
    {
        $out = [];
        $nodes = isset($node['@graph']) && is_array($node['@graph']) ? $node['@graph'] : [$node];
        foreach ($nodes as $n) {
            $type = is_array($n) && isset($n['@type']) ? (is_array($n['@type']) ? (string) reset($n['@type']) : (string) $n['@type']) : '';
            if ($type === '') {
                $out[] = 'a node has no @type';
                continue;
            }
            if ($type === 'FAQPage') {
                if (empty($n['mainEntity']) || !is_array($n['mainEntity'])) {
                    $out[] = 'FAQPage has no questions (mainEntity)';
                } else {
                    foreach ($n['mainEntity'] as $q) {
                        if (!is_array($q) || empty($q['name']) || empty($q['acceptedAnswer']['text'])) {
                            $out[] = 'an FAQ question lacks its name or acceptedAnswer.text';
                        }
                    }
                }
            } elseif ($type === 'Service' && empty($n['name'])) {
                $out[] = 'Service has no name';
            } elseif ($type === 'HowTo' && (empty($n['name']) || empty($n['step']))) {
                $out[] = 'HowTo needs a name and steps';
            } elseif (in_array($type, ['Article', 'BlogPosting', 'NewsArticle'], true) && empty($n['headline'])) {
                $out[] = $type . ' has no headline';
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $node */
    public static function typeOf(array $node): string
    {
        if (isset($node['@graph']) && is_array($node['@graph'])) {
            $types = [];
            foreach ($node['@graph'] as $n) {
                if (is_array($n) && isset($n['@type'])) {
                    $types[] = is_array($n['@type']) ? implode('/', $n['@type']) : (string) $n['@type'];
                }
            }
            return implode('+', $types);
        }
        return isset($node['@type']) ? (is_array($node['@type']) ? implode('/', $node['@type']) : (string) $node['@type']) : '';
    }

    /**
     * Questions and answers of the accordion and toggle modules of a layout, in page order.
     *
     * @param Node[] $roots
     * @return array<int, array{question: string, answer: string, path: string}>
     */
    public static function faqFromLayout(array $roots): array
    {
        $out = [];
        self::walkFaq($roots, '', $out);
        return $out;
    }

    /**
     * @param Node[] $nodes
     * @param array<int, array{question: string, answer: string, path: string}> $out
     */
    private static function walkFaq(array $nodes, string $prefix, array &$out): void
    {
        $i = 0;
        foreach ($nodes as $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $i++;
            if (in_array((string) $node->name, self::FAQ_MODULES, true) && $node->attrs !== null) {
                $attrs = json_decode((string) json_encode($node->attrs), true);
                $q = self::plain(self::desktop($attrs, 'title'));
                $a = self::plain(self::desktop($attrs, 'content'));
                if ($q !== '' && $a !== '') {
                    $out[] = ['question' => $q, 'answer' => $a, 'path' => $path];
                }
            }
            self::walkFaq($node->children, $path, $out);
        }
    }

    /** @param mixed $attrs */
    private static function desktop($attrs, string $element): string
    {
        if (!is_array($attrs) || !isset($attrs[$element]['innerContent'])) {
            return '';
        }
        $ic = $attrs[$element]['innerContent'];
        if (isset($ic['desktop']['value'])) {
            $v = $ic['desktop']['value'];
            if (is_string($v)) {
                return $v;
            }
            if (is_array($v) && isset($v['text']) && is_string($v['text'])) {
                return $v['text'];
            }
        }
        return '';
    }

    /** Whether a text appears on the page (both compared as plain, lowercased, whitespace-squashed text). */
    public static function onPage(string $text, string $pageText): bool
    {
        $lower = static function (string $s): string {
            return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        };
        $t = $lower(self::plain($text));
        return $t !== '' && strpos($lower(self::plain($pageText)), $t) !== false;
    }

    /**
     * The nodes to output next to an SEO plugin graph: entries whose @type the graph already has are left out; the
     * provider/publisher points at the graph's organization or local business when there is one.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, mixed> $graph
     * @return array{nodes: array<int, array<string, mixed>>, skipped: string[]}
     */
    public static function mergeWithGraph(array $nodes, array $graph): array
    {
        $present = [];
        $orgId = '';
        foreach ($graph as $g) {
            if (!is_array($g) || !isset($g['@type'])) {
                continue;
            }
            foreach ((array) $g['@type'] as $t) {
                $present[(string) $t] = true;
            }
            if ($orgId === '' && isset($g['@id']) && is_string($g['@id']) && preg_match('/#(organization|localbusiness)$/i', $g['@id'])) {
                $orgId = $g['@id'];
            }
        }
        $out = [];
        $skipped = [];
        foreach ($nodes as $n) {
            $type = isset($n['@type']) ? (string) (is_array($n['@type']) ? reset($n['@type']) : $n['@type']) : '';
            if ($type !== '' && isset($present[$type])) {
                $skipped[] = $type;
                continue;
            }
            if ($orgId !== '') {
                $link = $type === 'Service' ? 'provider' : (in_array($type, ['Article', 'BlogPosting', 'NewsArticle'], true) ? 'publisher' : '');
                if ($link !== '') {
                    $n[$link] = ['@id' => $orgId];
                }
            }
            $out[] = $n;
        }
        return ['nodes' => $out, 'skipped' => $skipped];
    }

    /**
     * Audit checks for structured data of a page.
     *
     * @param array<int, array<string, mixed>> $entries stored entries [{type, node|from_page}]
     * @param int $faqItems accordion/toggle items on the page
     * @return array<int, array{id: string, status: string, message: string, fix: string}>
     */
    public static function audit(array $entries, int $faqItems, string $pageType, bool $hasBusiness): array
    {
        $types = [];
        $invalid = [];
        foreach ($entries as $e) {
            $types[] = (string) ($e['type'] ?? '');
            $p = isset($e['node']) && is_array($e['node']) ? self::problems($e['node']) : [];
            if (count($p) > 0) {
                $invalid[] = (string) $e['type'] . ': ' . implode('; ', $p);
            }
        }
        $checks = [];
        if ($faqItems >= 2) {
            $checks[] = in_array('faq', $types, true)
                ? ['id' => 'faq_schema', 'status' => 'pass', 'message' => 'The FAQ section has FAQPage structured data.', 'fix' => '']
                : ['id' => 'faq_schema', 'status' => 'warn', 'message' => sprintf('The page has an FAQ section (%d accordion/toggle items) but no FAQPage structured data.', $faqItems), 'fix' => 'set_structured_data {post_id, type: "faq", from_page: true}'];
        } elseif (in_array('faq', $types, true)) {
            $checks[] = ['id' => 'faq_schema', 'status' => 'fail', 'message' => 'FAQPage structured data is set, but the page has no accordion or toggle with questions: Google requires the questions to be visible.', 'fix' => 'remove_structured_data {post_id, type: "faq"} or add the questions to the page (accordion module).'];
        }
        if ($pageType === 'service') {
            $checks[] = in_array('service', $types, true)
                ? ['id' => 'service_schema', 'status' => 'pass', 'message' => 'The service page has Service structured data.', 'fix' => '']
                : ['id' => 'service_schema', 'status' => 'warn', 'message' => 'A service page without Service structured data.', 'fix' => 'set_structured_data {post_id, type: "service", name, description, area_served, service_type}' . ($hasBusiness ? '' : ' (set_business_profile first, so the service links to the business)')];
        }
        if ($pageType === 'blog' && !in_array('article', $types, true)) {
            $checks[] = ['id' => 'article_schema', 'status' => 'warn', 'message' => 'A blog post without Article structured data (skip this when the SEO plugin already prints it).', 'fix' => 'set_structured_data {post_id, type: "article"}'];
        }
        if (count($invalid) > 0) {
            $checks[] = ['id' => 'structured_data_valid', 'status' => 'fail', 'message' => 'Invalid structured data: ' . implode(' | ', $invalid), 'fix' => 'set_structured_data again with the missing properties, or remove_structured_data.'];
        } elseif (count($entries) > 0) {
            $checks[] = ['id' => 'structured_data_valid', 'status' => 'pass', 'message' => 'The structured data of this page is valid (' . implode(', ', $types) . ').', 'fix' => ''];
        }
        return $checks;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function clean(array $node): array
    {
        foreach ($node as $k => $v) {
            if ($v === '' || $v === [] || $v === null) {
                unset($node[$k]);
            }
        }
        return $node;
    }

    /**
     * JSON for a script tag: no "</script>" or "<!--" can come out of it.
     *
     * @param array<string, mixed> $value
     */
    public static function encode(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
