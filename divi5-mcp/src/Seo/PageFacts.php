<?php
namespace Divi5Mcp\Seo;

use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\Node;

/**
 * The facts an SEO audit needs, read from a layout. Pure PHP, never throws on
 * broken HTML or odd attribute shapes.
 *
 * Paths ("0.1.2") are the module paths of Layout, so a fix can name the module
 * to change. A path is null for free HTML outside any block.
 */
final class PageFacts
{
    private const HEADING_TAGS = ['h1' => 1, 'h2' => 2, 'h3' => 3, 'h4' => 4, 'h5' => 5, 'h6' => 6];
    private const CONTAINER_TAGS = ['ul', 'ol', 'div', 'section', 'article', 'blockquote', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'figure', 'header', 'footer', 'aside', 'nav', 'main', 'dl', 'dd', 'dt', 'details', 'summary'];
    /** Modules that show images but may keep them in attributes this reader cannot interpret. */
    private const IMAGE_MODULES = ['divi/gallery', 'divi/slider', 'divi/fullwidth-slider', 'divi/post-slider', 'divi/fullwidth-post-slider', 'divi/portfolio', 'divi/fullwidth-portfolio', 'divi/filterable-portfolio', 'divi/testimonial', 'divi/team-member', 'divi/blog', 'divi/shop', 'divi/slide'];
    private const SKIP_TAGS = ['script', 'style', 'noscript', 'template'];

    /** @var string visible text, one block per line */
    public $text = '';
    /** @var int */
    public $wordCount = 0;
    /** @var array<int, array{level: int, text: string, path: ?string, source: string}> in document order; source is "divi/heading" or "html" */
    public $headings = [];
    /** @var array<int, array{text: string, words: int, path: ?string}> */
    public $paragraphs = [];
    /** @var array{text: string, words: int, path: ?string}|null */
    public $firstParagraph = null;
    /** @var array<int, array{src: string, alt: string, path: ?string, source: string}> content images (alt is required) */
    public $images = [];
    /** @var int section/row backgrounds; they need no alt text */
    public $backgroundImages = 0;
    /** @var array<int, array{url: string, text: string, internal: bool, path: ?string}> internal and external links; anchors, mailto and tel are left out */
    public $links = [];
    /** @var string */
    public $siteHost = '';
    /** @var string */
    public $slug = '';
    /** @var string */
    public $postTitle = '';
    /** @var string WordPress post status (draft, publish, ...); empty when unknown */
    public $postStatus = '';
    /** @var string[] each text block (paragraph, heading, ...) on its own, so counts never span block boundaries */
    public $textBlocks = [];
    /** @var array<int, array{module: string, path: string}> modules that usually hold images whose attributes yielded none */
    public $unreadableImageModules = [];

    /** @var array<string, int> divi/* module name => how often it occurs on the page */
    public $moduleCounts = [];
    /** @var array<int, array{text: string, path: ?string}> question headings or bold lines (ending in "?") followed by a paragraph, inside text modules */
    public $questionAnswers = [];
    /** @var array<int, array{items: int, path: ?string}> ordered lists (or "Step 1" paragraphs) with at least three items inside text modules */
    public $stepLists = [];
    /** @var array<string, int> row path => number of divi/image modules directly in that row (its columns) */
    public $imagesPerRow = [];
    /** @var string[] titles of accordion and toggle items in document order (they break up a stretch of text like a subheading) */
    public $itemTitles = [];

    const ITEM_TITLE_MODULES = ['divi/accordion-item', 'divi/toggle'];

    /** @var string[] */
    private $parts = [];

    /**
     * @param array<string, mixed> $meta site_host (host of the site, for internal/external links), slug, post_title
     */
    public static function fromLayout(Layout $layout, array $meta = []): self
    {
        $facts = new self();
        $facts->siteHost = self::bareHost(isset($meta['site_host']) && is_string($meta['site_host']) ? $meta['site_host'] : '');
        $facts->slug = isset($meta['slug']) && is_string($meta['slug']) ? $meta['slug'] : '';
        $facts->postTitle = isset($meta['post_title']) && is_string($meta['post_title']) ? $meta['post_title'] : '';
        $facts->postStatus = isset($meta['post_status']) && is_string($meta['post_status']) ? $meta['post_status'] : '';

        try {
            if ($layout->isWrapped()) {
                $facts->walkNodes($layout->roots(), '');
            } else {
                $blockIndex = 0;
                foreach ($layout->topNodes() as $node) {
                    if ($node->isBlock()) {
                        $facts->walkNodes([$blockIndex => $node], '');
                        $blockIndex++;
                    } else {
                        $facts->addHtml($node->raw, null);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Facts gathered so far are still useful.
        }

        $facts->textBlocks = $facts->parts;
        $facts->text = implode("\n", $facts->parts);
        $facts->wordCount = self::countWords($facts->text);
        return $facts;
    }

    public static function countWords(string $text): int
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            $words = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        }
        return is_array($words) ? count($words) : 0;
    }

    /** @return int[] heading levels in document order */
    public function headingLevels(): array
    {
        return array_map(static function (array $h): int {
            return $h['level'];
        }, $this->headings);
    }

    /** @return array<int, array{url: string, text: string, internal: bool, path: ?string}> */
    public function internalLinks(): array
    {
        return array_values(array_filter($this->links, static function (array $l): bool {
            return $l['internal'];
        }));
    }

    /** @return array<int, array{url: string, text: string, internal: bool, path: ?string}> */
    public function externalLinks(): array
    {
        return array_values(array_filter($this->links, static function (array $l): bool {
            return !$l['internal'];
        }));
    }

    // ------------------------------------------------------------------ walking

    /** @param array<int|string, Node> $nodes */
    private function walkNodes(array $nodes, string $prefix, ?string $rowPath = null): void
    {
        foreach ($nodes as $i => $node) {
            if (!$node->isBlock()) {
                continue;
            }
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            if (ModuleNames::isModule($node->name)) {
                $this->visitDivi($node, $path, $rowPath);
            } else {
                foreach ($node->inner as $piece) {
                    if (is_string($piece)) {
                        $this->addHtml($piece, $path);
                    }
                }
            }
            $inRow = in_array((string) $node->name, ['divi/row', 'divi/row-inner'], true) ? $path : $rowPath;
            $this->walkNodes($node->children, $path, $inRow);
        }
    }

    private function visitDivi(Node $node, string $path, ?string $rowPath = null): void
    {
        $name = (string) $node->name;
        $this->moduleCounts[$name] = (isset($this->moduleCounts[$name]) ? $this->moduleCounts[$name] : 0) + 1;
        if ($name === 'divi/image' && $rowPath !== null) {
            $this->imagesPerRow[$rowPath] = (isset($this->imagesPerRow[$rowPath]) ? $this->imagesPerRow[$rowPath] : 0) + 1;
        }
        $attrs = $node->attrs;
        if ($attrs === null) {
            return;
        }
        $bg = self::dig($attrs, ['module', 'decoration', 'background', 'desktop', 'value', 'image', 'url']);
        if (is_string($bg) && trim($bg) !== '') {
            $this->backgroundImages++;
        }

        $before = count($this->images);
        if (!self::isMediaName((string) $node->name)) {
            $this->collectImages($attrs, [], $path);
        }
        if (count($this->images) === $before && in_array((string) $node->name, self::IMAGE_MODULES, true)) {
            $this->unreadableImageModules[] = ['module' => (string) $node->name, 'path' => $path];
        }

        if ($node->name === 'divi/button') {
            $button = self::dig($attrs, ['button', 'innerContent', 'desktop', 'value']);
            if ($button instanceof \stdClass || is_array($button)) {
                $this->addLink(self::str(self::dig($button, ['linkUrl'])), self::plain(self::str(self::dig($button, ['text']))), $path);
            }
            return;
        }

        $title = self::dig($attrs, ['title', 'innerContent', 'desktop', 'value']);
        if (is_string($title) && self::plain($title) !== '') {
            $text = self::plain($title);
            if (in_array($name, self::ITEM_TITLE_MODULES, true)) {
                $this->itemTitles[] = $text;
            }
            $level = self::dig($attrs, ['title', 'decoration', 'font', 'font', 'desktop', 'value', 'headingLevel']);
            if ($node->name === 'divi/heading') {
                // Divi's own default for the heading module is h1.
                $this->addHeading(self::levelOf($level, 1), $text, $path, 'divi/heading');
            } elseif (self::levelOf($level, 0) > 0) {
                $this->addHeading(self::levelOf($level, 0), $text, $path, (string) $node->name);
            } else {
                $this->parts[] = $text; // a title without a known heading level is text, not a heading
            }
        }
        if ($node->name === 'divi/heading') {
            return;
        }

        $content = self::dig($attrs, ['content', 'innerContent', 'desktop', 'value']);
        if (is_string($content)) {
            $this->addHtml($content, $path);
            if ($node->name === 'divi/text') {
                $this->analyseTextModule($content, $path);
            }
        }
    }

    /**
     * Content in a text module that has a purpose-built module: question headings with an answer (accordion) and
     * ordered lists that read like steps (icon list, timeline). Only counts; never throws.
     */
    private function analyseTextModule(string $html, string $path): void
    {
        try {
            $doc = new \DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                $ok = $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $root = $ok ? $doc->getElementsByTagName('div')->item(0) : null;
            if ($root === null) {
                return;
            }
            $elements = [];
            foreach ($root->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $elements[] = $child;
                }
            }
            $stepParagraphs = 0;
            foreach ($elements as $i => $element) {
                $tag = strtolower($element->tagName);
                $text = self::squash((string) $element->textContent);
                if ($tag === 'ol') {
                    $count = 0;
                    foreach ($element->childNodes as $li) {
                        if ($li instanceof \DOMElement && strtolower($li->tagName) === 'li') {
                            $count++;
                        }
                    }
                    if ($count >= 3) {
                        $this->stepLists[] = ['items' => $count, 'path' => $path];
                    }
                    continue;
                }
                if ($tag === 'p' && preg_match('/^(?:step|stap)\s*\d+/iu', $text) === 1) {
                    $stepParagraphs++;
                }
                if (!self::isQuestion($element, $tag, $text)) {
                    continue;
                }
                $next = isset($elements[$i + 1]) ? $elements[$i + 1] : null;
                if ($next !== null && strtolower($next->tagName) === 'p' && self::squash((string) $next->textContent) !== '') {
                    $this->questionAnswers[] = ['text' => $text, 'path' => $path];
                }
            }
            if ($stepParagraphs >= 3) {
                $this->stepLists[] = ['items' => $stepParagraphs, 'path' => $path];
            }
        } catch (\Throwable $e) {
            // a hint that cannot be computed is simply not given
        }
    }

    /** A heading, or a paragraph that is one bold line, whose text ends in a question mark. */
    private static function isQuestion(\DOMElement $element, string $tag, string $text): bool
    {
        if ($text === '' || substr(rtrim($text), -1) !== '?') {
            return false;
        }
        if (isset(self::HEADING_TAGS[$tag])) {
            return true;
        }
        if ($tag !== 'p' && $tag !== 'div') {
            return false;
        }
        $bold = self::squash(self::boldText($element));
        return $bold !== '' && $bold === $text;
    }

    /** The text of the bold children (strong, b) of an element. */
    private static function boldText(\DOMElement $element): string
    {
        $text = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && in_array(strtolower($child->tagName), ['strong', 'b'], true)) {
                $text .= ' ' . $child->textContent;
            }
        }
        return $text;
    }

    /**
     * Finds images in any attribute tree: an object at ...innerContent.desktop.value with a string "src"
     * (alt, else titleText, as alt text), and lists under an innerContent key whose items carry a src
     * (or a url together with alt), as galleries do.
     *
     * @param mixed $value
     * @param string[] $keys
     */
    private function collectImages($value, array $keys, string $path): void
    {
        if (count($keys) > 0 && self::isMediaName($keys[count($keys) - 1])) {
            return; // video and audio elements
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return;
        }
        $n = count($keys);
        $isList = $value !== [] && array_keys($value) === range(0, count($value) - 1);

        if (!$isList && $n >= 3 && $keys[$n - 1] === 'value' && $keys[$n - 2] === 'desktop' && $keys[$n - 3] === 'innerContent') {
            if (isset($value['src']) && is_string($value['src']) && trim($value['src']) !== '') {
                $this->addImage($value, $path);
            }
        } elseif ($isList && in_array('innerContent', $keys, true)) {
            foreach ($value as $item) {
                $item = $item instanceof \stdClass ? get_object_vars($item) : $item;
                if (is_array($item) && ((isset($item['src']) && is_string($item['src']) && trim($item['src']) !== '')
                    || (isset($item['url']) && is_string($item['url']) && trim($item['url']) !== '' && array_key_exists('alt', $item)))) {
                    $this->addImage($item, $path);
                }
            }
        }
        foreach ($value as $key => $child) {
            if ($child instanceof \stdClass || is_array($child)) {
                $this->collectImages($child, array_merge($keys, [(string) $key]), $path);
            }
        }
    }

    /** @param array<string, mixed> $item */
    private function addImage(array $item, string $path): void
    {
        $src = isset($item['src']) && is_string($item['src']) && trim($item['src']) !== '' ? trim($item['src']) : trim((string) $item['url']);
        $alt = self::plain(self::str(isset($item['alt']) ? $item['alt'] : null));
        if ($alt === '') {
            $alt = self::plain(self::str(isset($item['titleText']) ? $item['titleText'] : null));
        }
        if (self::isMediaFile($src)) {
            return;
        }
        $this->images[] = ['src' => $src, 'alt' => $alt, 'path' => $path, 'source' => 'module'];
        $this->addLink(self::str(isset($item['linkUrl']) ? $item['linkUrl'] : null), $alt, $path);
    }

    // --------------------------------------------------------------------- HTML

    private function addHtml(string $html, ?string $path): void
    {
        if (trim($html) === '') {
            return;
        }
        // <br> and block boundaries separate words; inline tags must not.
        $html = (string) preg_replace(['#<br\s*/?>#i', '#</?(?:p|div|li|ul|ol|h[1-6]|tr|td|th|table|blockquote)\b[^>]*>#i'], [' ', ' $0 '], $html);
        try {
            $doc = new \DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                $ok = $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $root = $ok ? $doc->getElementsByTagName('div')->item(0) : null;
            if ($root === null) {
                $this->addParagraph(self::plain($html), $path);
                return;
            }
            $this->walkHtml($root, $path);

            foreach ($doc->getElementsByTagName('img') as $img) {
                if (self::insideNoscript($img)) {
                    continue;
                }
                $src = trim((string) $img->getAttribute('src'));
                if ($src !== '') {
                    $this->images[] = ['src' => $src, 'alt' => self::plain((string) $img->getAttribute('alt')), 'path' => $path, 'source' => 'html'];
                }
            }
            foreach ($doc->getElementsByTagName('a') as $a) {
                $this->addLink((string) $a->getAttribute('href'), self::squash((string) $a->textContent), $path);
            }
        } catch (\Throwable $e) {
            $this->addParagraph(self::plain($html), $path);
        }
    }

    private function walkHtml(\DOMNode $container, ?string $path): void
    {
        $loose = '';
        foreach ($container->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $loose .= $child->nodeValue;
                continue;
            }
            if (!($child instanceof \DOMElement)) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::SKIP_TAGS, true)) {
                continue;
            }
            if (isset(self::HEADING_TAGS[$tag])) {
                $this->addParagraph($loose, $path);
                $loose = '';
                $text = self::squash((string) $child->textContent);
                if ($text !== '') {
                    $this->addHeading(self::HEADING_TAGS[$tag], $text, $path, 'html');
                }
            } elseif ($tag === 'p' || ($tag === 'li' && !self::hasBlockChild($child))) {
                $this->addParagraph($loose, $path);
                $loose = '';
                $this->addParagraph(self::squash((string) $child->textContent), $path);
            } elseif ($tag === 'li' || in_array($tag, self::CONTAINER_TAGS, true)) {
                $this->addParagraph($loose, $path);
                $loose = '';
                $this->walkHtml($child, $path);
            } elseif ($tag === 'br') {
                $loose .= ' ';
            } else {
                $loose .= (string) $child->textContent;
            }
        }
        $this->addParagraph($loose, $path);
    }

    /** Module or element names that are about video or audio, not pictures. */
    private static function isMediaName(string $name): bool
    {
        return preg_match('/video|audio/i', $name) === 1;
    }

    /** A src that points at a video or audio file (query string ignored). */
    private static function isMediaFile(string $src): bool
    {
        $path = parse_url($src, PHP_URL_PATH);
        return is_string($path) && preg_match('/\.(mp4|webm|mov|m4v|ogv|mkv|avi|3gp|mp3|wav|ogg|m4a|aac|flac)$/i', $path) === 1;
    }

    private static function insideNoscript(\DOMNode $node): bool
    {
        for ($p = $node->parentNode; $p !== null; $p = $p->parentNode) {
            if ($p instanceof \DOMElement && strtolower($p->tagName) === 'noscript') {
                return true;
            }
        }
        return false;
    }

    private static function hasBlockChild(\DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);
                if ($tag === 'p' || in_array($tag, self::CONTAINER_TAGS, true) || isset(self::HEADING_TAGS[$tag])) {
                    return true;
                }
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ helpers

    private function addParagraph(string $text, ?string $path): void
    {
        $text = self::squash($text);
        if ($text === '') {
            return;
        }
        $paragraph = ['text' => $text, 'words' => self::countWords($text), 'path' => $path];
        $this->paragraphs[] = $paragraph;
        $this->parts[] = $text;
        if ($this->firstParagraph === null) {
            $this->firstParagraph = $paragraph;
        }
    }

    private function addHeading(int $level, string $text, ?string $path, string $source): void
    {
        $this->headings[] = ['level' => $level, 'text' => $text, 'path' => $path, 'source' => $source];
        $this->parts[] = $text;
    }

    private function addLink(string $url, string $text, ?string $path): void
    {
        $url = trim($url);
        if ($url === '') {
            return;
        }
        $lower = strtolower($url);
        foreach (['#', 'mailto:', 'tel:', 'javascript:', 'sms:'] as $skip) {
            if (strpos($lower, $skip) === 0) {
                return;
            }
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url) === 1 && preg_match('#^https?:#i', $url) !== 1) {
            return; // other schemes
        }
        if (strpos($url, '//') === 0 || preg_match('#^https?:#i', $url) === 1) {
            $host = parse_url(strpos($url, '//') === 0 ? 'http:' . $url : $url, PHP_URL_HOST);
            $internal = is_string($host) && $this->siteHost !== '' && self::bareHost($host) === $this->siteHost;
        } else {
            $internal = true; // relative URL
        }
        $this->links[] = ['url' => $url, 'text' => $text, 'internal' => $internal, 'path' => $path];
    }

    private static function bareHost(string $host): string
    {
        $host = strtolower(trim($host));
        return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
    }

    /** @param mixed $level */
    private static function levelOf($level, int $default): int
    {
        if (is_string($level) && preg_match('/^h([1-6])$/i', trim($level), $m) === 1) {
            return (int) $m[1];
        }
        return $default;
    }

    /** @param mixed $value */
    private static function str($value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** Text of an HTML fragment (tags removed, entities decoded, whitespace squashed). */
    private static function plain(string $html): string
    {
        $html = (string) preg_replace('#</?(?:p|br|div|li|ul|ol|h[1-6])\b[^>]*>#i', ' ', $html);
        return self::squash(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function squash(string $text): string
    {
        $squashed = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        if ($squashed === null) {
            $squashed = preg_replace('/\s+/', ' ', $text);
        }
        return trim((string) $squashed);
    }

    /**
     * @param mixed $value stdClass or array
     * @param string[] $keys
     * @return mixed null when any step is missing
     */
    private static function dig($value, array $keys)
    {
        foreach ($keys as $key) {
            if ($value instanceof \stdClass) {
                if (!property_exists($value, $key)) {
                    return null;
                }
                $value = $value->{$key};
            } elseif (is_array($value)) {
                if (!array_key_exists($key, $value)) {
                    return null;
                }
                $value = $value[$key];
            } else {
                return null;
            }
        }
        return $value;
    }
}
