<?php
namespace Divi5Mcp\Media;

/**
 * Looks into an SVG file that is already in the media library and names what could run or load something: scripts,
 * event handler attributes, foreignObject, javascript: URLs, external references, embedded data URIs, DOCTYPE/ENTITY
 * and odd encodings. Pure text analysis, deliberately on the suspicious side: the file is never executed or fetched,
 * a gzip file (.svgz) is not unpacked, and nothing of the file's content is returned, only counts.
 *
 * It is an audit, not the upload gate: SvgSafety decides what import_media accepts.
 */
final class SvgScan
{
    const MAX_BYTES = 1048576;
    /** Decoding stops growing at this size, so entity tricks cannot blow up memory. */
    const MAX_DECODED = 4194304;

    const DANGEROUS = 'dangerous';
    const REVIEW = 'review';
    const INFO = 'info';

    const LABELS = [
        'script' => [self::DANGEROUS, '<script> element'],
        'event_handler' => [self::DANGEROUS, 'event handler attribute (on...=)'],
        'javascript_url' => [self::DANGEROUS, 'javascript: or vbscript: URL'],
        'foreign_object' => [self::DANGEROUS, '<foreignObject> (HTML inside the SVG)'],
        'html_embed' => [self::DANGEROUS, 'HTML embedding element (iframe, object, embed)'],
        'data_uri_other' => [self::DANGEROUS, 'embedded data: URI that is not a png, jpeg, gif or webp image'],
        'doctype_or_entity' => [self::DANGEROUS, '<!DOCTYPE> or <!ENTITY> declaration'],
        'unusual_encoding' => [self::DANGEROUS, 'unusual text encoding (can hide markup from scanners)'],
        'scan_incomplete' => [self::DANGEROUS, 'the file could not be scanned completely; treat it as unsafe'],
        'external_reference' => [self::REVIEW, 'reference to an address outside the file (http, https or //)'],
        'css_import' => [self::REVIEW, 'CSS @import'],
        'data_uri_image' => [self::INFO, 'embedded png, jpeg, gif or webp image (data: URI)'],
    ];

    /**
     * @return array{scanned: bool, reason?: string, well_formed?: bool, verdict?: string, findings?: array<int, array{code: string, severity: string, what: string, count: int}>}
     */
    public static function scan(string $bytes): array
    {
        if ($bytes === '') {
            return ['scanned' => false, 'reason' => 'The file is empty.'];
        }
        if (strncmp($bytes, "\x1f\x8b", 2) === 0) {
            return ['scanned' => false, 'reason' => 'The file is gzip-compressed (.svgz). It is not unpacked here, so its content is unknown; replace it with a plain .svg.'];
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            return ['scanned' => false, 'reason' => 'The file is larger than 1 MB and was not read.'];
        }
        $counts = [];
        $text = self::toUtf8($bytes, $counts);
        if ($text === null) {
            return ['scanned' => false, 'reason' => 'The file is not text (binary data or an encoding that cannot be read).'];
        }
        if (preg_match('/<\?xml[^>]*encoding\s*=\s*["\']?\s*([a-z0-9_.:-]+)/i', substr($text, 0, 400), $m) === 1
            && !in_array(strtolower($m[1]), ['utf-8', 'utf8', 'utf-16', 'us-ascii', 'ascii', 'iso-8859-1', 'iso-8859-15', 'windows-1252'], true)) {
            $counts['unusual_encoding'] = 1;
        }
        $wellFormed = self::wellFormed($text);
        $decoded = strtolower(self::decode($text, $counts));
        // Browsers ignore tabs, line breaks and other control characters inside a URL scheme.
        $compact = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $decoded);

        // Every pattern is bounded, so a crafted file cannot make a search give up half-way; if one still fails, the
        // file is reported as not scanned completely instead of clean.
        $ns = '(?:[a-z0-9_.-]{1,40}:)?';
        self::count($counts, 'script', preg_match_all('/<\s{0,20}' . $ns . 'script(?=[\s>\/])/', $decoded));
        self::count($counts, 'foreign_object', preg_match_all('/<\s{0,20}' . $ns . 'foreignobject(?=[\s>\/])/', $decoded));
        self::count($counts, 'html_embed', preg_match_all('/<\s{0,20}' . $ns . '(?:iframe|object|embed)(?=[\s>\/])/', $decoded));
        // Anywhere in the text, not only inside "<...>": a ">" in a quoted attribute value would end a tag too early.
        self::count($counts, 'event_handler', preg_match_all('/[\s"\'\/]on[a-z0-9_:.-]{0,40}\s{0,20}=/', $decoded));
        // An animation that sets an event handler attribute or a link target counts as a handler too.
        self::count($counts, 'event_handler', preg_match_all('/attributename\s{0,20}=\s{0,20}["\']?\s{0,20}' . $ns . '(?:on[a-z]|href)/', $decoded));
        self::count($counts, 'javascript_url', preg_match_all('/(?:java|vb|live)script:/', $compact));
        self::count($counts, 'css_import', preg_match_all('/@import/', $decoded));
        self::count($counts, 'external_reference', preg_match_all('/[\s"\'\/](?:xlink:href|href|src|action|formaction|poster|data|background|ping)\s{0,20}=\s{0,20}["\']?\s{0,20}(?:https?:|ftp:|\/\/)/', $decoded));
        self::count($counts, 'external_reference', preg_match_all('/url\(\s{0,20}["\']?\s{0,20}(?:https?:|ftp:|\/\/)/', $decoded));
        $images = preg_match_all('#(?<![a-z0-9_-])data:image/(?:png|jpeg|jpg|gif|webp)[;,]#', $compact);
        $all = preg_match_all('#(?<![a-z0-9_-])data:[a-z0-9.+*/-]{0,100}[;,]#', $compact);
        if ($images === false || $all === false) {
            $counts['scan_incomplete'] = 1;
        }
        self::count($counts, 'data_uri_image', (int) $images);
        self::count($counts, 'data_uri_other', max(0, (int) $all - (int) $images));

        $findings = [];
        $verdict = 'clean';
        foreach (self::LABELS as $code => $label) {
            if (empty($counts[$code])) {
                continue;
            }
            $findings[] = ['code' => $code, 'severity' => $label[0], 'what' => $label[1], 'count' => (int) $counts[$code]];
            if ($label[0] === self::DANGEROUS) {
                $verdict = self::DANGEROUS;
            } elseif ($label[0] === self::REVIEW && $verdict === 'clean') {
                $verdict = self::REVIEW;
            }
        }
        return ['scanned' => true, 'well_formed' => $wellFormed, 'verdict' => $verdict, 'findings' => $findings];
    }

    /** @param array<string, int> $counts @param int|false $found false = the search itself failed */
    private static function count(array &$counts, string $code, $found): void
    {
        if ($found === false) {
            $counts['scan_incomplete'] = 1;
        } elseif (is_int($found) && $found > 0) {
            $counts[$code] = ($counts[$code] ?? 0) + $found;
        }
    }

    /**
     * The file as UTF-8 text, or null when it is not text. UTF-16 (by its byte order mark) is converted; a file in
     * UTF-16 or with stray NUL bytes is noted as an unusual encoding.
     *
     * @param array<string, int> $counts
     */
    private static function toUtf8(string $bytes, array &$counts): ?string
    {
        $bom = substr($bytes, 0, 2);
        if ($bom === "\xFF\xFE" || $bom === "\xFE\xFF") {
            $counts['unusual_encoding'] = 1;
            $body = substr($bytes, 2);
            if (strlen($body) % 2 !== 0) {
                return null;
            }
            $out = '';
            foreach (str_split($body, 2) as $unit) {
                $code = $bom === "\xFF\xFE" ? ord($unit[0]) | (ord($unit[1]) << 8) : (ord($unit[0]) << 8) | ord($unit[1]);
                // Markup is ASCII; anything else only has to stay out of the way.
                $out .= $code < 0x80 ? chr($code) : '?';
            }
            return $out;
        }
        if (strncmp($bytes, "\xEF\xBB\xBF", 3) === 0) {
            $bytes = substr($bytes, 3);
        }
        if (strpos($bytes, "\0") !== false) {
            $counts['unusual_encoding'] = 1;
            $bytes = str_replace("\0", '', $bytes);
            if (trim($bytes) === '') {
                return null;
            }
        }
        return $bytes;
    }

    private static function wellFormed(string $text): bool
    {
        if (!class_exists('DOMDocument')) {
            return false;
        }
        $previous = libxml_use_internal_errors(true);
        $loader = null;
        if (PHP_VERSION_ID < 80000 && function_exists('libxml_disable_entity_loader')) {
            $loader = libxml_disable_entity_loader(true);
        }
        try {
            $doc = new \DOMDocument();
            return (bool) @$doc->loadXML($text, LIBXML_NONET) && $doc->documentElement !== null;
        } catch (\Throwable $e) {
            return false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if ($loader !== null) {
                libxml_disable_entity_loader($loader);
            }
        }
    }

    /**
     * The text with entities resolved the way a parser would: the file's own <!ENTITY> definitions first (bounded),
     * then character references, twice (a doubly encoded "&amp;#106;" still ends up as text in some renderers).
     *
     * @param array<string, int> $counts
     */
    private static function decode(string $text, array &$counts): string
    {
        if (preg_match('/<!\s*(?:doctype|entity)/i', $text) === 1) {
            $counts['doctype_or_entity'] = (int) preg_match_all('/<!\s*(?:doctype|entity)/i', $text);
            if (preg_match_all('/<!\s*entity\s+(?:%\s*)?([a-z_][a-z0-9_.-]*)\s+(?:"([^"]*)"|\'([^\']*)\')/i', $text, $m, PREG_SET_ORDER)) {
                $map = [];
                foreach (array_slice($m, 0, 50) as $entity) {
                    $map['&' . $entity[1] . ';'] = isset($entity[3]) && $entity[3] !== '' ? $entity[3] : $entity[2];
                }
                for ($round = 0; $round < 3 && strlen($text) < self::MAX_DECODED; $round++) {
                    $next = strtr($text, $map);
                    if ($next === $text) {
                        break;
                    }
                    $text = strlen($next) > self::MAX_DECODED ? substr($next, 0, self::MAX_DECODED) : $next;
                }
            }
        }
        for ($round = 0; $round < 2; $round++) {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $text;
    }
}
