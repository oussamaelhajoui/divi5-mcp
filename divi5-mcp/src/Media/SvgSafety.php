<?php
namespace Divi5Mcp\Media;

use Divi5Mcp\Design\CssTokenizer;

/**
 * Allow-list for SVG uploads (pure; libxml, DOM and CssTokenizer only). This check is the gate: an SVG is accepted only
 * when it is well-formed XML, has an svg root, is at most 512 KB, and EVERY element is a plain SVG graphics element
 * (namespace http://www.w3.org/2000/svg, local name on ALLOWED_ELEMENTS) and every attribute is a plain, xlink or
 * xml:space / xml:lang attribute. Everything else is refused by name: HTML in the SVG, foreignObject, script, scripting
 * hooks (on... attributes, animating on... or href), any URL that is not a "#id" reference (or an embedded png, jpeg, gif or
 * webp in an <image>), CSS that can fetch something (url() to anything but "#id", @import, image-set(), src(), ...), xml:base,
 * editor namespaces (inkscape:, sodipodi:, ...) and <metadata>. A sanitiser plugin on the site is an extra layer; it is not
 * relied upon.
 */
final class SvgSafety
{
    const MAX_BYTES = 524288;
    /** Cap for downloading an SVG (twice the file limit, so a cut-off download is recognised). */
    const DOWNLOAD_CAP = 1048576;
    const SVG_NS = 'http://www.w3.org/2000/svg';
    const XLINK_NS = 'http://www.w3.org/1999/xlink';
    const XML_NS = 'http://www.w3.org/XML/1998/namespace';
    const XMLNS_NS = 'http://www.w3.org/2000/xmlns/';
    const DATA_IMAGE = '#^data:image/(png|jpeg|gif|webp);base64,#';

    /** Local names (case-sensitive, as in SVG) of the elements an uploaded SVG may contain. <metadata> is refused on purpose. */
    const ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'a', 'switch', 'view',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textPath', 'title', 'desc',
        'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'marker', 'image', 'style',
        'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix', 'feDiffuseLighting',
        'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR',
        'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting',
        'feSpotLight', 'feTile', 'feTurbulence',
        'animate', 'animateTransform', 'animateMotion', 'set', 'mpath',
    ];

    /** CSS functions refused by name, with or without a vendor prefix: they load or build addresses that cannot be checked. */
    const CSS_FUNCTIONS = ['image', 'image-rect', 'image-set', 'cross-fade', 'src', 'attr', 'element', 'paint', 'expression'];

    const EDITOR_HINT = 'Export a plain or optimised SVG without editor data (Inkscape: Save as "Plain SVG"; Illustrator: SVG Profiles "SVG 1.1", no "Preserve Illustrator Editing Capabilities"; Figma, Sketch and SVGO output is fine).';

    /** @return array{safe: bool, problems: string[], notes: string[]} notes: facts the user should know about an accepted file */
    public static function check(string $svg): array
    {
        $problems = [];
        $notes = [];
        if (strlen($svg) > self::MAX_BYTES) {
            return ['safe' => false, 'problems' => ['The SVG is larger than 512 KB.'], 'notes' => []];
        }
        if (trim($svg) === '' || strpos($svg, "\0") !== false) {
            return ['safe' => false, 'problems' => ['The file is empty or not text.'], 'notes' => []];
        }
        $text = strtolower(html_entity_decode(html_entity_decode($svg, ENT_QUOTES | ENT_XML1, 'UTF-8'), ENT_QUOTES | ENT_XML1, 'UTF-8'));
        $compact = preg_replace('/[\x00-\x20\x7f]+/', '', $text);
        foreach (['<!doctype' => '<!DOCTYPE>', '<!entity' => '<!ENTITY>'] as $needle => $label) {
            if (strpos($text, $needle) !== false) {
                $problems[] = $label . ' is not allowed.';
            }
        }
        if (preg_match('/<\?(?!xml\s)/', $text) === 1) {
            $problems[] = 'Processing instructions are not allowed.';
        }
        foreach (['javascript:', 'vbscript:'] as $scheme) {
            if (strpos($compact, $scheme) !== false) {
                $problems[] = $scheme . ' URLs are not allowed.';
            }
        }
        if (preg_match('/<[a-z][^>]*[\s"\'\/]on[a-z0-9_:.-]+\s*=/', $text) === 1) {
            $problems[] = 'Event handler attributes (on...) are not allowed.';
        }
        if ($problems !== []) {
            return ['safe' => false, 'problems' => array_values(array_unique($problems)), 'notes' => []];
        }

        $prevErrors = libxml_use_internal_errors(true);
        $prevLoader = null;
        if (PHP_VERSION_ID < 80000 && function_exists('libxml_disable_entity_loader')) {
            $prevLoader = libxml_disable_entity_loader(true);
        }
        try {
            $doc = new \DOMDocument();
            $loaded = @$doc->loadXML($svg, LIBXML_NONET);
            if (!$loaded || $doc->documentElement === null) {
                return ['safe' => false, 'problems' => ['The file is not well-formed XML.'], 'notes' => []];
            }
            if ($doc->doctype !== null) {
                $problems[] = '<!DOCTYPE> is not allowed.';
            }
            if ((string) $doc->documentElement->localName !== 'svg') {
                $problems[] = 'The root element must be <svg>.';
            }
            foreach ($doc->childNodes as $child) {
                if ($child->nodeType === XML_PI_NODE) {
                    $problems[] = 'Processing instructions are not allowed.';
                }
            }
            foreach ($doc->getElementsByTagName('*') as $el) {
                self::checkElement($el, $problems, $notes);
            }
        } catch (\Throwable $e) {
            $problems[] = 'The file could not be checked.';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
            if ($prevLoader !== null) {
                libxml_disable_entity_loader($prevLoader);
            }
        }
        $problems = array_values(array_unique($problems));
        if (count($problems) > 12) {
            $problems = array_merge(array_slice($problems, 0, 12), ['(and ' . (count($problems) - 12) . ' more problems)']);
        }
        return ['safe' => $problems === [], 'problems' => $problems, 'notes' => $problems === [] ? array_values(array_unique($notes)) : []];
    }

    /**
     * True when a downloaded or uploaded file must be handled as an SVG: its sniffed MIME type is one an SVG can have AND
     * the document root is <svg>. A JPEG, PNG or WebP whose metadata contains "<svg" is never an SVG.
     *
     * @param string $head the first bytes of the file (64 KB is plenty)
     */
    public static function isCandidate(string $mime, string $head): bool
    {
        if (!in_array(strtolower($mime), ['image/svg+xml', 'text/xml', 'text/plain', 'application/xml'], true)) {
            return false;
        }
        $head = preg_replace('/^\xEF\xBB\xBF/', '', $head);
        $head = ltrim((string) $head);
        for ($guard = 0; $guard < 20; $guard++) {
            if (strncmp($head, '<?', 2) === 0) {
                $end = strpos($head, '?>');
            } elseif (strncmp($head, '<!--', 4) === 0) {
                $end = strpos($head, '-->');
                $end = $end === false ? false : $end + 1;
            } elseif (preg_match('/^<!DOCTYPE[^\[>]*(?:\[.*?\]\s*)?>/is', $head, $m) === 1) {
                $end = strlen($m[0]) - 2;
            } else {
                break;
            }
            if ($end === false) {
                return false;
            }
            $head = ltrim(substr($head, $end + 2));
        }
        return preg_match('/^<(?:[A-Za-z_][A-Za-z0-9_.-]*:)?svg[\s>\/]/', $head) === 1;
    }

    /** Download cap in bytes for a URL: SVG files (by extension) get 1 MB, anything else null (the caller's own rule applies). */
    public static function downloadCapForUrl(string $url): ?int
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg' ? self::DOWNLOAD_CAP : null;
    }

    /**
     * @param string[] $problems
     * @param string[] $notes
     */
    private static function checkElement(\DOMElement $el, array &$problems, array &$notes): void
    {
        $local = (string) $el->localName;
        $ns = (string) $el->namespaceURI;
        $name = $el->nodeName;
        foreach ($el->childNodes as $child) {
            if ($child->nodeType === XML_PI_NODE) {
                $problems[] = 'Processing instructions are not allowed.';
            }
        }
        if ($ns !== self::SVG_NS) {
            if (self::isEditorNamespace($ns)) {
                $problems[] = '<' . $name . '> is editor data. ' . self::EDITOR_HINT;
            } else {
                $problems[] = '<' . $name . '> is not in the SVG namespace (' . self::SVG_NS . '), so it is not allowed; the root <svg> needs xmlns="' . self::SVG_NS . '" and may only contain SVG elements.';
            }
            return;
        }
        if (!in_array($local, self::ALLOWED_ELEMENTS, true)) {
            if (strtolower($local) === 'metadata') {
                $problems[] = '<metadata> is not allowed (it carries text and data from the design tool). ' . self::EDITOR_HINT;
            } else {
                $problems[] = '<' . $local . '> is not allowed. Only plain SVG graphics elements are accepted (shapes, paths, text, gradients, clip paths, masks, filters, use, image, style, animate).';
            }
            return;
        }
        if ($local === 'title' || $local === 'desc') {
            $notes[] = 'The SVG contains <' . $local . '> text; it is public with the file, so check that it is meant to be seen.';
        }
        if ($local === 'style') {
            self::checkCss((string) $el->textContent, $problems, '<style>');
        }
        foreach ($el->attributes as $attr) {
            self::checkAttribute($el, $attr, $local, $problems);
        }
    }

    private static function isEditorNamespace(string $ns): bool
    {
        return $ns !== '' && preg_match('#inkscape|sodipodi|adobe|illustrator|serif|sketch|bohemiancoding|corel|figma|affinity|creativecommons|purl\.org|w3\.org/1999/02/22-rdf|ns\.adobe#i', $ns) === 1;
    }

    /** @param string[] $problems */
    private static function checkAttribute(\DOMElement $el, \DOMAttr $attr, string $name, array &$problems): void
    {
        $ans = (string) $attr->namespaceURI;
        $node = (string) $attr->nodeName;
        $local = strtolower((string) $attr->localName);
        if ($ans === self::XMLNS_NS) {
            return;
        }
        if ($ans === '' && strpos($node, ':') !== false) {
            $problems[] = 'The attribute "' . $node . '" uses a namespace prefix that is not declared.';
            return;
        }
        if ($ans !== '' && $ans !== self::XLINK_NS && !($ans === self::XML_NS && in_array($local, ['space', 'lang'], true))) {
            if (self::isEditorNamespace($ans) || $ans === self::XML_NS) {
                $problems[] = $ans === self::XML_NS
                    ? 'The attribute "' . $node . '" is not allowed (only xml:space and xml:lang; xml:base can point at another site).'
                    : 'The attribute "' . $node . '" is editor data. ' . self::EDITOR_HINT;
            } else {
                $problems[] = 'The attribute "' . $node . '" is in another namespace (' . $ans . ') and is not allowed.';
            }
            return;
        }
        $value = (string) $attr->value;
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $compact = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $decoded));
        if (strpos($local, 'on') === 0) {
            $problems[] = 'Event handler attribute "' . $local . '" is not allowed.';
        }
        if (strpos($compact, 'javascript:') !== false || strpos($compact, 'vbscript:') !== false) {
            $problems[] = 'javascript: URLs are not allowed.';
        }
        $offset = 0;
        while (($pos = strpos($compact, 'data:', $offset)) !== false) {
            if (preg_match(self::DATA_IMAGE, substr($compact, $pos)) !== 1) {
                $problems[] = 'data: URLs are only allowed for png, jpeg, gif and webp images.';
                break;
            }
            $offset = $pos + 5;
        }
        if ($local === 'href') {
            $v = trim($decoded);
            $dataOk = $name === 'image' && preg_match(self::DATA_IMAGE, strtolower(preg_replace('/\s+/', '', $v))) === 1;
            if ($v === '' || ($v[0] !== '#' && !$dataOk)) {
                if ($name === 'a') {
                    $problems[] = '<a> with an external link is not allowed.';
                } elseif ($name === 'use') {
                    $problems[] = '<use> must point at a fragment (#id) in the same file.';
                } elseif ($name === 'image') {
                    $problems[] = '<image> with an external href is not allowed.';
                } else {
                    $problems[] = 'href attributes must point inside the document (#id).';
                }
            }
        }
        if ($local === 'attributename') {
            $target = strtolower(trim($decoded));
            $bare = strpos($target, ':') !== false ? substr($target, strrpos($target, ':') + 1) : $target;
            if (strpos($target, 'on') === 0 || strpos($bare, 'on') === 0) {
                $problems[] = '<' . $name . '> may not animate or set an event handler attribute (on...).';
            }
            if ($bare === 'href') {
                $problems[] = '<' . $name . '> may not animate href.';
            }
        }
        if ($local === 'style' || strpos($value, '(') !== false || strpos($value, '\\') !== false) {
            self::checkCss($value, $problems, 'attribute "' . $node . '"');
        }
    }

    /**
     * CSS policy on the tokens of CssTokenizer (never on patterns): no @import, no escapes, url() only to "#id", no function
     * that fetches or builds addresses. The same policy applies to <style> text, style="" and every attribute value with "(".
     *
     * @param string[] $problems
     */
    private static function checkCss(string $css, array &$problems, string $where): void
    {
        if (strpos($css, '\\') !== false) {
            $problems[] = 'CSS escapes (backslashes) in ' . $where . ' are not allowed.';
            return;
        }
        $tokens = CssTokenizer::tokenize($css);
        $n = count($tokens);
        $urlMessage = 'url() in ' . $where . ' must point at #id in the same file.';
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            $type = $t['type'];
            $name = CssTokenizer::lower((string) $t['value']);
            if (!empty($t['eof'])) {
                $problems[] = 'CSS in ' . $where . ' is not closed (a string, comment or url( is cut off).';
                return;
            }
            switch ($type) {
                case CssTokenizer::BAD_STRING:
                case CssTokenizer::BAD_URL:
                    $problems[] = 'Malformed CSS string or url() in ' . $where . '.';
                    break;
                case CssTokenizer::AT_KEYWORD:
                    if ($name === 'import') {
                        $problems[] = '@import in ' . $where . ' is not allowed.';
                    }
                    break;
                case CssTokenizer::URL:
                    if (!self::isFragment((string) $t['value'])) {
                        $problems[] = $urlMessage;
                    }
                    break;
                case CssTokenizer::FUNC:
                    if ($name === 'url') {
                        $s = self::skip($tokens, $i + 1);
                        $ok = isset($tokens[$s]) && $tokens[$s]['type'] === CssTokenizer::STRING && self::isFragment((string) $tokens[$s]['value']);
                        $close = $ok ? self::skip($tokens, $s + 1) : $n;
                        if (!$ok || !isset($tokens[$close]) || $tokens[$close]['type'] !== ')') {
                            $problems[] = $urlMessage;
                        } else {
                            $i = $close;
                        }
                    } elseif (self::isForbiddenFunction($name)) {
                        $problems[] = 'The CSS function ' . $name . '() in ' . $where . ' is not allowed (it can load something from outside the file).';
                    }
                    break;
                case CssTokenizer::IDENT:
                    if ($name === '-moz-binding' || $name === 'behavior') {
                        $problems[] = 'Script-like CSS in ' . $where . ' is not allowed.';
                    }
                    // no break: an ident followed by "(" after a space or comment is checked below
                case CssTokenizer::DIMENSION:
                case CssTokenizer::HASH:
                    $next = self::skip($tokens, $i + 1);
                    if ($next < $n && $tokens[$next]['type'] === '(' && (strpos($name, 'url') !== false || ($type === CssTokenizer::IDENT && self::isForbiddenFunction($name)))) {
                        $problems[] = 'The CSS function ' . $name . '( in ' . $where . ' is not allowed.';
                    }
                    break;
            }
        }
    }

    private static function isFragment(string $value): bool
    {
        return preg_match('/^#[^\s#()\'"\\\\]+\z/', $value) === 1;
    }

    private static function skip(array $tokens, int $i): int
    {
        $n = count($tokens);
        while ($i < $n && ($tokens[$i]['type'] === CssTokenizer::WHITESPACE || $tokens[$i]['type'] === CssTokenizer::COMMENT)) {
            $i++;
        }
        return $i;
    }

    private static function isForbiddenFunction(string $name): bool
    {
        $bare = $name;
        if (strlen($name) > 2 && $name[0] === '-' && $name[1] !== '-' && ($dash = strpos($name, '-', 1)) !== false) {
            $bare = substr($name, $dash + 1);
        }
        return in_array($name, self::CSS_FUNCTIONS, true) || in_array($bare, self::CSS_FUNCTIONS, true) || ($name !== 'url' && strpos($name, 'url') !== false);
    }

    /** @return array{0: int, 1: int} width and height from the root element (0 when unknown) */
    public static function dimensions(string $svg): array
    {
        if (preg_match('/<svg\b[^>]*>/is', $svg, $tag) !== 1) {
            return [0, 0];
        }
        $attr = static function (string $name) use ($tag): ?string {
            return preg_match('/\s' . $name . '\s*=\s*["\']([^"\']*)["\']/i', $tag[0], $m) === 1 ? $m[1] : null;
        };
        $num = static function (?string $v): int {
            return $v !== null && preg_match('/^\s*([0-9]*\.?[0-9]+)\s*(px)?\s*$/i', $v, $m) === 1 ? (int) round((float) $m[1]) : 0;
        };
        $w = $num($attr('width'));
        $h = $num($attr('height'));
        if (($w <= 0 || $h <= 0) && preg_match('/^\s*[-0-9.]+[\s,]+[-0-9.]+[\s,]+([0-9.]+)[\s,]+([0-9.]+)\s*$/', (string) $attr('viewBox'), $m) === 1) {
            $w = $w > 0 ? $w : (int) round((float) $m[1]);
            $h = $h > 0 ? $h : (int) round((float) $m[2]);
        }
        return [$w, $h];
    }
}
