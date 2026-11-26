<?php
namespace Divi5Mcp\Design;

/**
 * The rules page-level custom CSS must pass before it is stored. Pure (no WordPress calls): the allowed host names are
 * passed in. Every refusal is a CssRuleException that names the rule and says what is valid.
 *
 * Design: there is ONE reading of the CSS, CssTokenizer (CSS Syntax Level 3, section 4). Every decision about what is a
 * URL, a function or an at-rule is taken on its tokens and their decoded values; no pattern ever looks at the CSS text
 * to find a URL. The only checks on the raw text concern the HTML context (the CSS is printed inside a <style>
 * element): no "<", no "-->", no "]]>", no control characters, valid UTF-8, the length limit.
 *
 * The stored CSS is the input with its line endings normalised (CRLF, CR and FF become LF, as in CSS input
 * preprocessing), every comment replaced by one space (found by the tokenizer, never by pattern) and surrounding
 * whitespace trimmed: exactly the text that was validated last. Because storage and post-processing can change text
 * AFTER the check, that text must also stay safe in three derived forms: with comments deleted without replacement (a
 * minifier), with whitespace runs collapsed, and with every non-printable-ASCII character deleted (a lossy database
 * column). 4-byte UTF-8 characters are refused outright.
 */
final class CssRules
{
    const MAX_LENGTH = 20000;
    /** Maximum number of base64 characters in a data:image URI. */
    const MAX_DATA_URI = 2000;

    /** Rule names, as they appear in error messages and on CssRuleException::$rule. */
    const RULES = ['length', 'control', 'encoding', 'html', 'escape', 'comment', 'string', 'braces', 'import', 'at_rule', 'function', 'legacy', 'url_malformed', 'url_unsafe', 'url_external', 'url_data', 'script_url', 'internal'];

    const AT_RULES = ['media', 'supports', 'container', 'layer', 'keyframes', '-webkit-keyframes', '-moz-keyframes', '-o-keyframes', 'font-face', 'property', 'page'];

    /** Functions refused by name (also with any vendor prefix): they load or build URLs that cannot be checked, or run script. */
    const FUNCTIONS = ['image', 'image-rect', 'image-set', 'cross-fade', 'src', 'attr', 'element', 'paint', 'expression'];

    /** The characters a lossy store is assumed to keep: printable ASCII, LF and TAB. */
    const ASCII = " !\"#\$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~\t\n";

    const PATH = '[A-Za-z0-9_\-.\/%\~+,=:]';
    const QUERY = '[A-Za-z0-9_\-.\/%\~+,=:&]';

    /** One-line summary for tool descriptions and the guide. */
    public static function summary(): string
    {
        return 'at most ' . self::MAX_LENGTH . ' characters. url() may only be: a site-relative path such as url(/wp-content/uploads/2026/11/a.webp)'
            . ' (one leading "/", then letters, digits and _ - . / % ~ + , = : and an optional ?query), an absolute http(s) URL on this site\'s own host'
            . ' (no port, or :80 for http and :443 for https; "www." may be added or removed only for a host such as example.com; same path characters), a base64 data:image/png, jpeg, gif, webp or avif URI of at most '
            . self::MAX_DATA_URI . ' base64 characters, or a #id reference such as url(#blur); no spaces, quotes, parentheses, "@", "#" or backslashes (CSS escapes) inside url().'
            . ' No "<" anywhere, so write range media queries as (min-width: 600px) / (max-width: 599px), and no "-->" or "]]>".'
            . ' At-rules: only @media, @supports, @container, @layer, @keyframes, @font-face, @property and @page; no @import (fonts come from the design system, Divi loads Google Fonts by family name).'
            . ' Not allowed: image(), image-rect(), image-set(), cross-fade(), src(), attr(), element(), paint(), expression(), progid: filters, the -moz-binding and behavior properties.'
            . ' No 4-byte characters such as emoji (write them as a CSS escape like \\1F600 ), and non-ASCII characters must not sit next to CSS syntax (inside strings and names they are fine).'
            . ' Comments are removed when the CSS is saved (each becomes one space), so do not rely on them being stored; a comment may not split a keyword or follow an escape.'
            . ' Strings and url( must be closed, braces balanced, no control characters; line endings become "\n"';
    }

    /**
     * @param array $allowedHosts host names that url() may point to (this site's own); anything that is not a plain host name is ignored
     * @return string the CSS to store: line endings normalised to LF, surrounding whitespace trimmed
     * @throws CssRuleException
     */
    public static function clean(string $css, array $allowedHosts): string
    {
        // CSS input preprocessing (3.3). Done first, so the checks and the stored text agree.
        $css = str_replace(["\r\n", "\r", "\f"], "\n", $css);
        if (strlen($css) > 4 * self::MAX_LENGTH) {
            throw self::tooLong(strlen($css));
        }
        $control = strcspn($css, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0B\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F");
        if ($control < strlen($css)) {
            throw new CssRuleException('control', sprintf('Rule "control": the CSS contains the control character \\x%02x at byte %d. Only tabs and line breaks are allowed; remove it.', ord($css[$control]), $control));
        }
        if (!self::isUtf8($css)) {
            throw new CssRuleException('encoding', 'Rule "encoding": the CSS is not valid UTF-8. Send it as UTF-8 text.');
        }
        // A 4-byte character (lead byte F0-F4) is deleted by a utf8/utf8mb3 database column AFTER this check, which can
        // join the text on both sides of it ("u<emoji>rl(" becomes "url(").
        $four = strcspn($css, "\xF0\xF1\xF2\xF3\xF4");
        if ($four < strlen($css)) {
            throw new CssRuleException('encoding', sprintf('Rule "encoding": the CSS contains a 4-byte UTF-8 character (such as an emoji) at byte %d. Some databases silently delete those characters when storing, which could change what the CSS means. Write it as a CSS hex escape instead, for example \\1F600 (with the trailing space) inside a content string.', $four));
        }
        $css = trim($css, " \t\n");

        $length = function_exists('mb_strlen') ? (int) mb_strlen($css, 'UTF-8') : strlen($css) - (int) preg_match_all('/[\x80-\xBF]/', $css);
        if ($length > self::MAX_LENGTH) {
            throw self::tooLong($length);
        }

        $patterns = self::urlPatterns($allowedHosts);
        $tokens = self::policy($css, $patterns, $allowedHosts);

        // Comments out. The stored text is exactly the text that is validated from here on, so a minifier or optimiser
        // that strips comments later finds none to strip.
        $hasComment = false;
        $kept = [];
        $deleted = [];
        $previous = null;
        foreach ($tokens as $t) {
            $text = substr($css, $t['start'], $t['end'] - $t['start']);
            if ($t['type'] === CssTokenizer::COMMENT) {
                $hasComment = true;
                if ($previous !== null && self::endsWithEscape($previous, $css)) {
                    throw new CssRuleException('comment', 'Rule "comment": a comment directly follows a CSS escape (a backslash sequence). Removing the comment would change which characters belong to the escape or the name before it. Put a space after the escape, or remove the comment.');
                }
                $kept[] = ' ';
                continue;
            }
            $kept[] = $text;
            $deleted[] = $text;
            $previous = $t;
        }
        if ($hasComment) {
            // What a naive minifier produces (comments deleted, nothing in their place) must pass the policy as well.
            try {
                self::policy(implode('', $deleted), $patterns, $allowedHosts);
            } catch (CssRuleException $e) {
                throw new CssRuleException('comment', 'Rule "comment": a comment sits inside CSS syntax in a way that changes its meaning once the comment is removed (comments are removed when the CSS is saved, and some minifiers delete them without a space): ' . self::withoutRulePrefix($e->getMessage()) . ' Move the comment to its own place between rules or remove it.');
            }
            $before = self::significant($tokens);
            $css = trim(implode('', $kept), " \t\n");
            $tokens = self::policy($css, $patterns, $allowedHosts);
            if (self::significant($tokens) !== $before) {
                throw new CssRuleException('comment', 'Rule "comment": removing a comment would change how the CSS is split into tokens. Remove the comment or put a space around what it separates.');
            }
        }

        // The same CSS with every run of whitespace collapsed to one space (by token, so strings are untouched).
        $collapsed = [];
        foreach ($tokens as $t) {
            $collapsed[] = $t['type'] === CssTokenizer::WHITESPACE ? ' ' : substr($css, $t['start'], $t['end'] - $t['start']);
        }
        $collapsed = implode('', $collapsed);
        if ($collapsed !== $css) {
            $collapsedTokens = self::policy($collapsed, $patterns, $allowedHosts);
            if (self::significant($collapsedTokens) !== self::significant($tokens)) {
                throw self::internal();
            }
        }

        // A lossy store: the CSS with every character outside printable ASCII, LF and TAB removed must be safe too.
        $ascii = self::asciiOnly($css);
        if ($ascii !== $css) {
            try {
                self::policy($ascii, $patterns, $allowedHosts);
            } catch (CssRuleException $e) {
                throw new CssRuleException('encoding', 'Rule "encoding": non-ASCII characters next to CSS syntax could change meaning if the database drops them (without them: ' . self::withoutRulePrefix($e->getMessage()) . ') Move such text into strings, or write the characters as CSS escapes such as \\e9 .');
            }
        }
        return $css;
    }

    /** All policy checks on one text: the HTML context checks, then the tokens. @return array the tokens */
    private static function policy(string $css, array $patterns, array $allowedHosts): array
    {
        if (strpos($css, '<') !== false) {
            throw new CssRuleException('html', 'Rule "html": the CSS contains "<". It is printed inside a <style> element, so "<" is never allowed, not in strings or comments either. Write range media queries as (min-width: 600px) or (max-width: 599px) instead of (width < 600px), and write @property syntax as "*".');
        }
        foreach (['-->', ']]>'] as $sequence) {
            if (strpos($css, $sequence) !== false) {
                throw new CssRuleException('html', sprintf('Rule "html": the CSS contains "%s", which ends an HTML comment or CDATA section around a <style> element. Remove it.', $sequence));
            }
        }
        $tokens = CssTokenizer::tokenize($css);
        self::checkTokens($css, $tokens, $patterns, $allowedHosts);
        return $tokens;
    }

    /** The tokens that carry meaning (everything but whitespace and comments) as "type NUL value" strings. */
    private static function significant(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $t) {
            if ($t['type'] !== CssTokenizer::WHITESPACE && $t['type'] !== CssTokenizer::COMMENT) {
                $out[] = $t['type'] . "\0" . $t['value'];
            }
        }
        return $out;
    }

    /** True when the token's source text ends in a backslash escape that is not closed by its own whitespace. */
    private static function endsWithEscape(array $token, string $css): bool
    {
        if (!in_array($token['type'], [CssTokenizer::IDENT, CssTokenizer::DIMENSION, CssTokenizer::HASH, CssTokenizer::AT_KEYWORD], true)) {
            return false;
        }
        $text = substr($css, $token['start'], $token['end'] - $token['start']);
        $p = strrpos($text, '\\');
        if ($p === false) {
            return false;
        }
        $tail = substr($text, $p + 1);
        return $tail === '' || (strlen($tail) <= 6 && strspn($tail, '0123456789abcdefABCDEF') === strlen($tail)) || self::isSingleChar($tail);
    }

    private static function isSingleChar(string $s): bool
    {
        $c = ord($s[0]);
        $n = $c < 0x80 ? 1 : ($c < 0xE0 ? 2 : ($c < 0xF0 ? 3 : 4));
        return strlen($s) === $n;
    }

    /** The text without every byte outside printable ASCII, LF and TAB (what a lossy database column may keep). */
    private static function asciiOnly(string $css): string
    {
        $out = '';
        $len = strlen($css);
        $from = 0;
        while ($from < $len) {
            $run = strspn($css, self::ASCII, $from);
            $out .= substr($css, $from, $run);
            $from += $run;
            if ($from < $len) {
                $from += strcspn($css, self::ASCII, $from);
            }
        }
        return $out;
    }

    /** An exception message without its leading 'Rule "x": ' for embedding in another message. */
    private static function withoutRulePrefix(string $message): string
    {
        $p = strpos($message, '": ');
        return $p !== false && strpos($message, 'Rule "') === 0 ? substr($message, $p + 3) : $message;
    }

    private static function tooLong(int $length): CssRuleException
    {
        return new CssRuleException('length', sprintf('Rule "length": the CSS is %d characters long; the maximum is %d. Shorten it or split the effect into fewer rules.', $length, self::MAX_LENGTH));
    }

    private static function internal(): CssRuleException
    {
        return new CssRuleException('internal', 'Rule "internal": the CSS could not be checked completely (a pattern check failed on this input), so it was refused. Shorten or simplify the CSS and try again.');
    }

    private static function isUtf8(string $s): bool
    {
        if (function_exists('mb_check_encoding')) {
            return mb_check_encoding($s, 'UTF-8');
        }
        $result = preg_match('//u', $s);
        if ($result === false && preg_last_error() !== PREG_BAD_UTF8_ERROR) {
            throw self::internal();
        }
        return $result === 1;
    }

    /** preg_match() that fails closed: a failing pattern is a refusal, never "no match" or "match". */
    private static function matches(string $pattern, string $subject): bool
    {
        $result = preg_match($pattern, $subject);
        if ($result === false || $result === null) {
            throw self::internal();
        }
        return $result === 1;
    }

    /**
     * The allowed URL shapes as anchored patterns (\z, so a trailing newline never slips through).
     *
     * @return string[]
     */
    private static function urlPatterns(array $allowedHosts): array
    {
        $patterns = [
            '~^/(?![/\\\\])' . self::PATH . '*(?:\?' . self::QUERY . '*)?\z~',
            '~^data:image/(?:png|jpe?g|gif|webp|avif);base64,[A-Za-z0-9+/=]{1,' . self::MAX_DATA_URI . '}\z~',
            '~^#[A-Za-z][A-Za-z0-9_\-]*\z~',
        ];
        $hosts = [];
        foreach (self::hosts($allowedHosts) as $host) {
            $hosts[] = preg_quote($host, '~');
        }
        if ($hosts !== []) {
            // No port, or the default port of the scheme: nothing else.
            $host = '(?:' . implode('|', $hosts) . ')';
            $tail = '(?:/' . self::PATH . '*)?(?:\?' . self::QUERY . '*)?\z';
            $patterns[] = '~^(?:http://' . $host . '(?::80)?|https://' . $host . '(?::443)?)' . $tail . '~i';
        }
        return $patterns;
    }

    /**
     * The allowed hosts, lower case, each also with "www." added or removed. Only plain host names (letters, digits,
     * dots and hyphens) are used; anything else is ignored rather than turned into a pattern.
     *
     * @return string[]
     */
    private static function hosts(array $allowedHosts): array
    {
        $out = [];
        foreach ($allowedHosts as $host) {
            if (!is_string($host)) {
                continue;
            }
            $host = CssTokenizer::lower($host);
            if ($host === '' || strspn($host, 'abcdefghijklmnopqrstuvwxyz0123456789.-') !== strlen($host) || $host[0] === '.' || $host[0] === '-') {
                continue;
            }
            $out[$host] = true;
            // The www toggle only for "example.com" (two labels) and for hosts that already start with "www.": the
            // sub-domain of a bigger site ("blog.example.com") does not vouch for "www.blog.example.com".
            if (strpos($host, 'www.') === 0) {
                $other = substr($host, 4);
            } elseif (substr_count($host, '.') === 1) {
                $other = 'www.' . $host;
            } else {
                $other = '';
            }
            if ($other !== '' && $other[0] !== '.') {
                $out[$other] = true;
            }
        }
        return array_keys($out);
    }

    /** The next token index after $i that is not whitespace or a comment, or count($tokens). */
    private static function skip(array $tokens, int $i): int
    {
        $n = count($tokens);
        while ($i < $n && ($tokens[$i]['type'] === CssTokenizer::WHITESPACE || $tokens[$i]['type'] === CssTokenizer::COMMENT)) {
            $i++;
        }
        return $i;
    }

    /** Lower-case name without a vendor prefix ("-webkit-image-set" gives "image-set"). */
    private static function unprefixed(string $name): string
    {
        if (strlen($name) > 2 && $name[0] === '-' && $name[1] !== '-') {
            $dash = strpos($name, '-', 1);
            if ($dash !== false) {
                return substr($name, $dash + 1);
            }
        }
        return $name;
    }

    private static function isForbiddenFunction(string $name): bool
    {
        return in_array($name, self::FUNCTIONS, true) || in_array(self::unprefixed($name), self::FUNCTIONS, true)
            || ($name !== 'url' && strpos($name, 'url') !== false);
    }

    /**
     * All policy checks, on the token list only, in token order.
     *
     * @param array<int, array{type: string, value: string, start: int, end: int, eof: bool}> $tokens
     * @param string[] $patterns
     * @throws CssRuleException
     */
    private static function checkTokens(string $css, array $tokens, array $patterns, array $allowedHosts): void
    {
        $depth = 0;
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            $type = $t['type'];
            if ($t['eof']) {
                self::refuseEof($type);
            }
            $name = CssTokenizer::lower($t['value']);
            switch ($type) {
                case CssTokenizer::BAD_STRING:
                    throw new CssRuleException('string', 'Rule "string": a quoted string contains a line break before it is closed (a browser ends it there). Close it with the same quote character on the same line, or end the line with a backslash to continue it.');
                case CssTokenizer::BAD_URL:
                    throw new CssRuleException('url_unsafe', sprintf('Rule "url_unsafe": an unquoted url(%s...) is not valid CSS (it contains a quote, "(", a space followed by more text or a stray backslash), so a browser reads it and the rest of the line differently. Write url(/wp-content/uploads/a.webp) or url("/wp-content/uploads/a.webp").', self::shown($t['value'])));
                case CssTokenizer::DELIM:
                    if ($t['value'] === '@') {
                        throw new CssRuleException('at_rule', 'Rule "at_rule": an "@" must be followed directly by the at-rule name (for example @media). Allowed: @' . implode(', @', self::AT_RULES) . '.');
                    }
                    if ($t['value'] === '\\') {
                        throw new CssRuleException('escape', 'Rule "escape": a backslash before a line break outside a string is not valid CSS. Remove it.');
                    }
                    break;
                case CssTokenizer::AT_KEYWORD:
                    if ($name === 'import') {
                        throw new CssRuleException('import', 'Rule "import": @import is not allowed because it loads another file. Fonts come from the design system (Divi loads Google Fonts by family name); put the rules you need in this CSS.');
                    }
                    if (!in_array($name, self::AT_RULES, true)) {
                        throw new CssRuleException('at_rule', sprintf('Rule "at_rule": @%s is not allowed. Allowed at-rules: @%s.', self::shown($t['value']), implode(', @', self::AT_RULES)));
                    }
                    break;
                case CssTokenizer::FUNC:
                    if ($name === 'url') {
                        $i = self::checkUrlFunction($css, $tokens, $i, $patterns, $allowedHosts);
                        break;
                    }
                    if (self::isForbiddenFunction($name)) {
                        throw self::forbiddenFunction($t['value']);
                    }
                    break;
                case CssTokenizer::URL:
                    self::checkUrlValue($t['value'], $patterns, $allowedHosts);
                    self::checkNoBackslash($css, $t['start'], $t['end'], $t['value']);
                    break;
                case CssTokenizer::IDENT:
                    $afterIdent = self::skip($tokens, $i + 1);
                    $isLabel = $afterIdent < $n && $tokens[$afterIdent]['type'] === ':';
                    if ($isLabel && ($name === 'progid' || ($depth > 0 && ($name === '-moz-binding' || $name === 'behavior')))) {
                        throw new CssRuleException('legacy', 'Rule "legacy": progid: (Internet Explorer filters), the -moz-binding property and the behavior property are not allowed (they load or run code). Use standard CSS such as filter: blur() or mask.');
                    }
                    // no break: an ident followed by "(" after a space or comment is checked below
                case CssTokenizer::DIMENSION:
                case CssTokenizer::HASH:
                    $next = self::skip($tokens, $i + 1);
                    if ($next < $n && $tokens[$next]['type'] === '(') {
                        if (strpos($name, 'url') !== false) {
                            throw new CssRuleException('url_malformed', sprintf('Rule "url_malformed": "%s" followed by "(" is not a url() in every browser (a space, comment, number or "#" in front of it). Write url( directly, for example url(/wp-content/uploads/a.webp).', self::shown($t['value'])));
                        }
                        if ($type === CssTokenizer::IDENT && self::isForbiddenFunction($name)) {
                            throw self::forbiddenFunction($t['value']);
                        }
                    }
                    break;
                case '{':
                    $depth++;
                    break;
                case '}':
                    $depth--;
                    if ($depth < 0) {
                        throw new CssRuleException('braces', 'Rule "braces": a "}" has no matching "{". Every "{" needs a matching "}" and the other way around.');
                    }
                    break;
            }
        }
        if ($depth !== 0) {
            throw new CssRuleException('braces', sprintf('Rule "braces": the braces are not balanced (%d unclosed "{"). Every "{" needs a matching "}" and the other way around.', $depth));
        }
    }

    private static function refuseEof(string $type): void
    {
        if ($type === CssTokenizer::COMMENT) {
            throw new CssRuleException('comment', 'Rule "comment": a comment starts with "/*" and is never closed with "*/".');
        }
        if ($type === CssTokenizer::STRING) {
            throw new CssRuleException('string', 'Rule "string": a quoted string is not closed before the end of the CSS. Close it with the same quote character.');
        }
        if ($type === CssTokenizer::URL || $type === CssTokenizer::BAD_URL) {
            throw new CssRuleException('url_malformed', 'Rule "url_malformed": a url( is never closed with ")". Write url(/wp-content/uploads/a.webp) or url("https://this-site/...").');
        }
        throw new CssRuleException('escape', 'Rule "escape": the CSS ends with a lone backslash. Remove it or write the character it was meant to escape.');
    }

    private static function forbiddenFunction(string $name): CssRuleException
    {
        return new CssRuleException('function', sprintf('Rule "function": %s( is not allowed. image(), image-set(), cross-fade(), src(), attr(), element(), paint() and expression() (with or without a vendor prefix) and any other function with "url" in its name load or build addresses that cannot be checked. Use url() with an image from this site\'s media library.', self::shown($name)));
    }

    /**
     * A url( function token: its only argument must be one string, then ")".
     *
     * @return int the index of the closing ")"
     */
    private static function checkUrlFunction(string $css, array $tokens, int $i, array $patterns, array $allowedHosts): int
    {
        $malformed = new CssRuleException('url_malformed', 'Rule "url_malformed": url( with a quoted address must contain exactly that one quoted string and then ")", for example url("/wp-content/uploads/a.webp").');
        $s = self::skip($tokens, $i + 1);
        if (!isset($tokens[$s]) || $tokens[$s]['type'] !== CssTokenizer::STRING || $tokens[$s]['eof']) {
            throw $malformed;
        }
        self::checkUrlValue($tokens[$s]['value'], $patterns, $allowedHosts);
        $close = self::skip($tokens, $s + 1);
        if (!isset($tokens[$close]) || $tokens[$close]['type'] !== ')') {
            throw $malformed;
        }
        self::checkNoBackslash($css, $tokens[$i]['start'], $tokens[$close]['end'], $tokens[$s]['value']);
        return $close;
    }

    /** Defence in depth: none of the allowed URL shapes needs a CSS escape, so a backslash anywhere in a url( is refused. */
    private static function checkNoBackslash(string $css, int $start, int $end, string $value): void
    {
        if (strpos(substr($css, $start, $end - $start), '\\') !== false) {
            throw new CssRuleException('url_unsafe', sprintf('Rule "url_unsafe": url(%s) is written with a backslash (a CSS escape). Write the address without escapes, for example url(/wp-content/uploads/a.webp).', self::shown($value)));
        }
    }

    /**
     * The URL policy, on the decoded value. The patterns decide; the classification afterwards only picks the message.
     *
     * @param string[] $patterns
     */
    private static function checkUrlValue(string $value, array $patterns, array $allowedHosts): void
    {
        foreach ($patterns as $pattern) {
            if (self::matches($pattern, $value)) {
                return;
            }
        }
        $lower = CssTokenizer::lower($value);
        $shown = self::shown($value);
        if (strpos($lower, 'data:') === 0) {
            throw new CssRuleException('url_data', sprintf('Rule "url_data": url(%s) is not allowed. A data: URI must be data:image/png, jpeg, gif, webp or avif with ;base64, and at most %d base64 characters (no SVG, no percent-encoded data). Put larger images in the media library (import_media) and use its url.', $shown, self::MAX_DATA_URI));
        }
        if (strpos($lower, 'javascript:') === 0 || strpos($lower, 'vbscript:') === 0) {
            throw new CssRuleException('script_url', 'Rule "script_url": javascript: and vbscript: are not allowed. The CSS may never contain script.');
        }
        $colon = strpos($value, ':');
        $hasScheme = $colon !== false && $colon > 0 && strcspn($value, '/?#') > $colon;
        if ($hasScheme || strpos($value, '//') === 0) {
            $hosts = self::hosts($allowedHosts);
            throw new CssRuleException('url_external', sprintf(
                'Rule "url_external": url(%s) does not point to this site. An absolute url() must be http(s)://%s followed by a path of letters, digits and _ - . / %% ~ + , = : and an optional ?query (no "@", "#" or anything after the host but a port). Or use a site-relative path starting with a single "/". Import outside images with import_media and use the returned url.',
                $shown,
                $hosts !== [] ? implode(' or ', $hosts) : '(this site\'s host is unknown, so only relative paths are allowed)'
            ));
        }
        throw new CssRuleException('url_unsafe', sprintf('Rule "url_unsafe": url(%s) is not an allowed address. Use a site-relative path that starts with a single "/" and contains only letters, digits and _ - . / %% ~ + , = : and an optional ?query (no spaces, quotes, parentheses, backslashes or control characters), for example url(/wp-content/uploads/a.webp), or url(#id) for an SVG reference.', $shown));
    }

    /** A value for an error message: at most 80 bytes, then "...", with control and non-ASCII bytes shown as \xNN. */
    private static function shown(string $value): string
    {
        $cut = strlen($value) > 80;
        $value = substr($value, 0, 80);
        $out = '';
        $len = strlen($value);
        for ($k = 0; $k < $len; $k++) {
            $o = ord($value[$k]);
            $out .= ($o < 0x20 || $o >= 0x7F) ? sprintf('\\x%02x', $o) : $value[$k];
        }
        return $cut ? $out . '...' : $out;
    }
}
