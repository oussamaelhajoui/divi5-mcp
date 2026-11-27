<?php
namespace Divi5Mcp\Tracking;

/**
 * Finds the Google tags in the HTML of a rendered page (pure): GTM container loaders, their noscript iframes, gtag.js
 * loaders and gtag('config') calls, AdSense, the data layer names and a consent default. Text inside HTML comments is
 * never counted as a tag; comments are only read to tell which plugin printed the tag that follows.
 */
final class PageTagParser
{
    const SITE_KIT = 'site_kit';
    const GTM4WP = 'gtm4wp';
    const OTHER = 'other';

    /**
     * @return array{
     *   gtm: array<int, array{id: string, source: string, data_layer: ?string, host: ?string, consent_gated: bool}>,
     *   gtm_noscript: array<int, array{id: string, source: string, position: string}>,
     *   gtag: array<int, array{id: string, source: string, via: string, consent_gated: bool}>,
     *   adsense: string[], data_layers: string[], consent_default: bool, has_body: bool
     * }
     */
    public static function parse(string $html): array
    {
        $out = ['gtm' => [], 'gtm_noscript' => [], 'gtag' => [], 'adsense' => [], 'data_layers' => [], 'consent_default' => false, 'has_body' => false];
        $len = strlen($html);
        $pos = 0;
        $open = null;          // plugin named by the last marker comment
        $tagSinceOpen = false;
        $visible = false;      // visible text since <body>

        while ($pos < $len && ($lt = strpos($html, '<', $pos)) !== false) {
            if ($out['has_body'] && !$visible && trim(str_replace('&nbsp;', '', substr($html, $pos, $lt - $pos))) !== '') {
                $visible = true;
            }
            if (substr($html, $lt, 4) === '<!--') {
                $end = strpos($html, '-->', $lt + 4);
                $comment = $end === false ? substr($html, $lt + 4) : substr($html, $lt + 4, $end - $lt - 4);
                $pos = $end === false ? $len : $end + 3;
                $source = self::markerSource($comment);
                if (preg_match('~^\s*End\b~i', $comment) || ($source !== null && $source === $open && $tagSinceOpen)) {
                    $open = null;
                } elseif ($source !== null) {
                    $open = $source;
                    $tagSinceOpen = false;
                }
                continue;
            }
            if (preg_match('~\G<(script|noscript|style)\b([^>]*)>~i', $html, $m, 0, $lt)) {
                $name = strtolower($m[1]);
                $bodyStart = $lt + strlen($m[0]);
                $close = stripos($html, '</' . $name, $bodyStart);
                $body = $close === false ? substr($html, $bodyStart) : substr($html, $bodyStart, $close - $bodyStart);
                $after = $close === false ? false : strpos($html, '>', $close);
                $pos = $after === false ? $len : $after + 1;
                if ($name === 'script') {
                    if (self::script($m[2], $body, $open, $out)) {
                        $tagSinceOpen = true;
                    }
                } elseif ($name === 'noscript' && preg_match_all('~ns\.html\?id=(GTM-[A-Z0-9]+)~', $body, $ids)) {
                    foreach ($ids[1] as $id) {
                        $out['gtm_noscript'][] = [
                            'id' => $id,
                            'source' => $open ?? self::OTHER,
                            'position' => !$out['has_body'] ? 'head' : ($visible ? 'later' : 'body_start'),
                        ];
                    }
                    $tagSinceOpen = true;
                }
                continue;
            }
            if (!$out['has_body'] && preg_match('~\G<body\b[^>]*>~i', $html, $m, 0, $lt)) {
                $out['has_body'] = true;
                $pos = $lt + strlen($m[0]);
                continue;
            }
            // Any other tag: skip it whole, so its attributes are not taken for visible text.
            $gt = preg_match('~\G</?[a-zA-Z]~', $html, $m, 0, $lt) ? strpos($html, '>', $lt) : false;
            $pos = $gt === false ? $lt + 1 : $gt + 1;
        }
        $out['data_layers'] = array_values(array_unique($out['data_layers']));
        $out['adsense'] = array_values(array_unique($out['adsense']));
        return $out;
    }

    private static function markerSource(string $comment): ?string
    {
        if (stripos($comment, 'Site Kit') !== false) {
            // Site Kit prints no end comment after its gtag.js block; those scripts are known by their id instead.
            return stripos($comment, 'gtag.js') !== false ? null : self::SITE_KIT;
        }
        if (stripos($comment, 'gtm4wp') !== false || stripos($comment, 'GTM Container placement set to') !== false) {
            return self::GTM4WP;
        }
        return null;
    }

    /** Reads one script element; returns whether it carried a tag. */
    private static function script(string $attrs, string $body, ?string $open, array &$out): bool
    {
        $src = preg_match('~\bsrc\s*=\s*(["\'])(.*?)\1~is', $attrs, $m) ? html_entity_decode($m[2], ENT_QUOTES) : '';
        $id = preg_match('~\bid\s*=\s*(["\'])(.*?)\1~is', $attrs, $m) ? $m[2] : '';
        $type = preg_match('~\btype\s*=\s*(["\'])(.*?)\1~is', $attrs, $m) ? strtolower(trim($m[2])) : '';
        $gated = $type !== '' && $type !== 'module' && strpos($type, 'javascript') === false;
        $source = strpos($id, 'google_gtagjs') === 0 ? self::SITE_KIT : ($open ?? self::OTHER);
        $found = false;

        if ($src !== '') {
            if (preg_match('~//([^/]+)/[^?]*gtm\.js\?(?:[^#]*&)?id=(GTM-[A-Z0-9]+)~i', $src, $m)) {
                $layer = preg_match('~[?&]l=([A-Za-z_$][\w$]*)~', $src, $l) ? $l[1] : 'dataLayer';
                $out['gtm'][] = ['id' => $m[2], 'source' => $source, 'data_layer' => $layer, 'host' => strtolower($m[1]), 'consent_gated' => $gated];
                $out['data_layers'][] = $layer;
                $found = true;
            } elseif (preg_match('~//[^/]+/gtag/js\?(?:[^#]*&)?id=([A-Z]+-[A-Z0-9-]+)~i', $src, $m)) {
                $out['gtag'][] = ['id' => $m[1], 'source' => $source, 'via' => 'loader', 'consent_gated' => $gated];
                $out['data_layers'][] = preg_match('~[?&]l=([A-Za-z_$][\w$]*)~', $src, $l) ? $l[1] : 'dataLayer';
                $found = true;
            } elseif (preg_match('~adsbygoogle\.js\?(?:[^#]*&)?client=(ca-pub-[0-9]+)~i', $src, $m)) {
                $out['adsense'][] = $m[1];
                $found = true;
            }
        }
        if (trim($body) === '') {
            return $found;
        }
        if (strpos($body, 'gtm.start') !== false) {
            $host = preg_match('~[\'"](?:https?:)?//([a-z0-9.-]+)/[\w./-]*\?(?:id=)?[\'"]~i', $body, $h) ? strtolower($h[1]) : null;
            if (preg_match_all('~\(\s*window\s*,\s*document\s*,\s*([\'"])script\1\s*,\s*([\'"])([A-Za-z_$][\w$]*)\2\s*,\s*([\'"])(GTM-[A-Z0-9]+)\4\s*\)~', $body, $calls, PREG_SET_ORDER)) {
                foreach ($calls as $call) {
                    $out['gtm'][] = ['id' => $call[5], 'source' => $source, 'data_layer' => $call[3], 'host' => $host, 'consent_gated' => $gated];
                    $out['data_layers'][] = $call[3];
                }
                $found = true;
            } elseif (preg_match_all('~\bGTM-[A-Z0-9]{4,}\b~', $body, $ids)) {
                foreach (array_unique($ids[0]) as $one) {
                    $out['gtm'][] = ['id' => $one, 'source' => $source, 'data_layer' => null, 'host' => $host, 'consent_gated' => $gated];
                }
                $found = true;
            }
        }
        if (preg_match_all('~\bgtag\s*\(\s*([\'"])config\1\s*,\s*([\'"])([A-Z]+-[A-Z0-9-]+)\2~', $body, $configs)) {
            foreach ($configs[3] as $one) {
                $out['gtag'][] = ['id' => $one, 'source' => $source, 'via' => 'config', 'consent_gated' => $gated];
            }
            $found = true;
        }
        if (preg_match('~function\s+gtag\s*\(\s*\)\s*\{\s*(?:window\.)?([A-Za-z_$][\w$]*)\.push~', $body, $m)) {
            $out['data_layers'][] = $m[1];
        }
        if (preg_match('~\bgtag\s*\(\s*([\'"])consent\1\s*,\s*([\'"])default\2~', $body)) {
            $out['consent_default'] = true;
        }
        return $found;
    }

    /**
     * How often each ID is installed on the page. A gtag install is one loader plus one config call, so the count is
     * the larger of the two.
     *
     * @return array{gtm: array<string, int>, gtag: array<string, int>}
     */
    public static function installs(array $page): array
    {
        $gtm = [];
        foreach ($page['gtm'] as $tag) {
            $gtm[$tag['id']] = ($gtm[$tag['id']] ?? 0) + 1;
        }
        $loader = [];
        $config = [];
        foreach ($page['gtag'] as $tag) {
            if ($tag['via'] === 'loader') {
                $loader[$tag['id']] = ($loader[$tag['id']] ?? 0) + 1;
            } else {
                $config[$tag['id']] = ($config[$tag['id']] ?? 0) + 1;
            }
        }
        $gtag = [];
        foreach (array_unique(array_merge(array_keys($loader), array_keys($config))) as $id) {
            $gtag[$id] = max($loader[$id] ?? 0, $config[$id] ?? 0);
        }
        return ['gtm' => $gtm, 'gtag' => $gtag];
    }

    /** @return string[] the plugins or "other" that printed this ID, unique */
    public static function sources(array $tags, string $id): array
    {
        $out = [];
        foreach ($tags as $tag) {
            if ($tag['id'] === $id) {
                $out[] = $tag['source'];
            }
        }
        return array_values(array_unique($out));
    }
}
