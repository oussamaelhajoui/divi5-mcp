<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\CssRuleException;
use Divi5Mcp\Design\CssRules;
use PHPUnit\Framework\TestCase;

/**
 * Random CSS-like strings, weighted toward the characters that decide what a URL is. Every string CssRules accepts is
 * tokenized again by ReferenceCssTokenizer below (a deliberately simple, code-point based transcription of CSS Syntax
 * Level 3, section 4, sharing no code with the plugin), and every URL the browser would request must satisfy the policy.
 * Seeded, so a failure reproduces; the failing string is printed with json_encode.
 */
final class CssRulesPropertyTest extends TestCase
{
    private const SEED = 20261121;
    private const HOSTS = ['site.test'];

    private const PIECES = [
        // weight => pieces
        6 => ['url(', '"', "'", '\\', ')', '(', '/', ' '],
        3 => ['URL(', 'u\\72l(', '\\75 rl(', '2', '9', 'f', '7', 'c', '5', '0', '@', "\t", "\n", '/*', '*/', '*', '#', '-', ':', ';', '{', '}', '.', 'a', 'x', 'site.test', '//', 'https://', '?', '&', '=', '%'],
        1 => ["\r", "\f", "\r\n", "\x00", "\x01", "\x7f", 'evil.test', 'data:image/png;base64,', 'AA', 'e', '+', ',', 'import', 'image-set(', 'attr(', 'src(', 'var(', 'é', '<', '>', '!', '22 ', '27 ', '29 ', '5c ', '2f ', 'www.', ':80', ':443', '@evil.test', "\xF0\x9F\x98\x80", "\xC3\xA9", "\xC2\xA0", 'u', 'rl(', 'ur', 'l(', '/**/', '\31 ', 'progid:', 'behavior:'],
    ];

    /** @var string[] */
    private $alphabet = [];

    protected function setUp(): void
    {
        foreach (self::PIECES as $weight => $pieces) {
            foreach ($pieces as $piece) {
                for ($w = 0; $w < $weight; $w++) {
                    $this->alphabet[] = $piece;
                }
            }
        }
    }

    private function randomPieces(int $min, int $max): string
    {
        $out = '';
        $n = mt_rand($min, $max);
        for ($k = 0; $k < $n; $k++) {
            $out .= $this->alphabet[mt_rand(0, count($this->alphabet) - 1)];
        }
        return $out;
    }

    public function testAcceptedStringsOnlyEverRequestAllowedUrls(): void
    {
        mt_srand(self::SEED);
        $accepted = 0;
        $acceptedUrls = 0;
        $prefixes = ['', 'a{b:', 'a{b:url(', 'a{b:url("', "a{b:url('", 'a{b:url(/', 'a{b:url(https://site.test', 'a{b:url("https://site.test'];
        $suffixes = ['', ')}', '")}', "')}", '}', ') }'];
        for ($iteration = 0; $iteration < 6000; $iteration++) {
            $css = $iteration < 2000
                ? $this->randomPieces(1, 30)
                : $prefixes[mt_rand(0, count($prefixes) - 1)] . $this->randomPieces(0, 8) . $suffixes[mt_rand(0, count($suffixes) - 1)];
            try {
                $stored = CssRules::clean($css, self::HOSTS);
            } catch (CssRuleException $e) {
                $this->assertNotSame('internal', $e->rule, 'no internal failure for ' . json_encode($css));
                continue;
            }
            $accepted++;
            $ref = new ReferenceCssTokenizer($stored);
            $ref->run();
            $label = 'accepted ' . json_encode($css) . ' (iteration ' . $iteration . ')';
            $this->assertSame([], $this->commentSpans($stored), $label . ': the stored css has no comment');
            $this->assertSame($stored, CssRules::clean($stored, self::HOSTS), $label . ': clean is idempotent');
            // The derived copies a minifier, a lossy database column or a whitespace-collapsing optimiser would make.
            $normalised = str_replace(["
", "", ""], "
", $css);
            $variants = [
                'non-ASCII deleted' => self::asciiOnly($stored),
                'comments deleted' => $this->withoutSpans($normalised, 'comment', false),
                'whitespace collapsed' => $this->withoutSpans($stored, 'ws', true),
            ];
            foreach ($variants as $name => $variant) {
                $vref = new ReferenceCssTokenizer($variant);
                $vref->run();
                foreach ($vref->urls as $url) {
                    $this->assertTrue(self::allowedByPolicy($url, self::HOSTS), $label . ' [' . $name . '] requests ' . json_encode($url));
                }
                foreach ($vref->functions as $fn) {
                    $this->assertFalse(self::forbiddenFunction($fn), $label . ' [' . $name . '] uses ' . $fn . '(');
                }
                foreach ($vref->atRules as $at) {
                    $this->assertContains($at, ['media', 'supports', 'container', 'layer', 'keyframes', '-webkit-keyframes', '-moz-keyframes', '-o-keyframes', 'font-face', 'property', 'page'], $label . ' [' . $name . ']');
                }
                $this->assertStringNotContainsString('<', $variant, $label . ' [' . $name . ']');
                $this->assertStringNotContainsString('-->', $variant, $label . ' [' . $name . ']');
            }
            $this->assertSame([], $ref->problems, $label);
            foreach ($ref->urls as $url) {
                $acceptedUrls++;
                $this->assertTrue(self::allowedByPolicy($url, self::HOSTS), $label . ' requests ' . json_encode($url));
            }
            foreach ($ref->functions as $name) {
                $this->assertFalse(self::forbiddenFunction($name), $label . ' uses ' . $name . '(');
            }
            foreach ($ref->atRules as $name) {
                $this->assertContains($name, ['media', 'supports', 'container', 'layer', 'keyframes', '-webkit-keyframes', '-moz-keyframes', '-o-keyframes', 'font-face', 'property', 'page'], $label);
            }
            $this->assertStringNotContainsString('<', $stored, $label);
        }
        // The generator must reach the interesting cases, or this test proves nothing.
        $this->assertGreaterThan(200, $accepted, 'accepted strings');
        $this->assertGreaterThan(50, $acceptedUrls, 'accepted url values');
    }

    private static function asciiOnly(string $s): string
    {
        return (string) preg_replace('/[^ -~
	]/', '', $s);
    }

    /** @return array<int, array{int, int}> code point spans of the comments the reference tokenizer sees */
    private function commentSpans(string $css): array
    {
        $ref = new ReferenceCssTokenizer($css);
        $ref->run();
        return $ref->spans['comment'];
    }

    /** The text with the code point spans of $kind deleted, or (when $space) each replaced by one space. */
    private function withoutSpans(string $css, string $kind, bool $space): string
    {
        $ref = new ReferenceCssTokenizer($css);
        $ref->run();
        $cp = preg_split('//u', $css, -1, PREG_SPLIT_NO_EMPTY);
        $out = '';
        $i = 0;
        foreach ($ref->spans[$kind] as [$from, $to]) {
            $out .= implode('', array_slice($cp, $i, $from - $i)) . ($space ? ' ' : '');
            $i = $to;
        }
        return $out . implode('', array_slice($cp, $i));
    }

    /** The URL policy of the brief, written out again here. */
    public static function allowedByPolicy(string $url, array $hosts): bool
    {
        $path = '[A-Za-z0-9_\-.\/%~+,=:]';
        $query = '[A-Za-z0-9_\-.\/%~+,=:&]';
        if (preg_match('/^\/(?![\/\\\\])' . $path . '*(\?' . $query . '*)?\z/', $url) === 1) {
            return true;
        }
        if (preg_match('/^data:image\/(png|jpe?g|gif|webp|avif);base64,[A-Za-z0-9+\/=]{1,2000}\z/', $url) === 1) {
            return true;
        }
        if (preg_match('/^#[A-Za-z][A-Za-z0-9_\-]*\z/', $url) === 1) {
            return true;
        }
        foreach ($hosts as $host) {
            $variants = [$host];
            if (strpos($host, 'www.') === 0) {
                $variants[] = substr($host, 4);
            } elseif (substr_count($host, '.') === 1) {
                $variants[] = 'www.' . $host;
            }
            foreach ($variants as $h) {
                $rest = '(\/' . $path . '*)?(\?' . $query . '*)?\z/i';
                if (preg_match('/^http:\/\/' . preg_quote($h, '/') . '(:80)?' . $rest, $url) === 1 || preg_match('/^https:\/\/' . preg_quote($h, '/') . '(:443)?' . $rest, $url) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function forbiddenFunction(string $name): bool
    {
        $base = preg_replace('/^-[a-z]+-/', '', $name);
        return in_array($base, ['image', 'image-set', 'cross-fade', 'src', 'attr', 'element', 'paint', 'expression'], true)
            || ($name !== 'url' && strpos($name, 'url') !== false);
    }

    public function testReferenceTokenizerAgreesOnKnownCases(): void
    {
        $ref = new ReferenceCssTokenizer('a{b:url("https://site.test\22 )@evil.test/x")} c{d:url( /x\29 y )} /* url(//c) */ e{f:"url(//s)"}');
        $ref->run();
        $this->assertSame(['https://site.test")@evil.test/x', '/x)y'], $ref->urls);
        $this->assertSame([], $ref->problems);
        $ref = new ReferenceCssTokenizer('a{b:url(x"y)}');
        $ref->run();
        $this->assertSame(['bad-url'], $ref->problems);
    }
}

/** CSS Syntax Level 3, section 4 (tokenization), on code points, as plainly as possible. Input already preprocessed. */
final class ReferenceCssTokenizer
{
    /** @var string[] */
    private $cp;
    private $i = 0;
    /** @var string[] */
    public $urls = [];
    /** @var string[] */
    public $problems = [];
    /** @var string[] */
    public $functions = [];
    /** @var string[] */
    public $atRules = [];
    /** @var array<string, array<int, array{int, int}>> code point spans [from, to) of comments and whitespace runs */
    public $spans = ['comment' => [], 'ws' => []];

    public function __construct(string $css)
    {
        $this->cp = preg_split('//u', $css, -1, PREG_SPLIT_NO_EMPTY);
    }

    private function peek(int $k = 0): ?string
    {
        return $this->cp[$this->i + $k] ?? null;
    }

    private function consume(): ?string
    {
        $c = $this->peek();
        $this->i++;
        return $c;
    }

    private static function isWs(?string $c): bool
    {
        return $c === "\n" || $c === "\t" || $c === ' ';
    }

    private static function isDigit(?string $c): bool
    {
        return $c !== null && strlen($c) === 1 && ctype_digit($c);
    }

    private static function isHex(?string $c): bool
    {
        return $c !== null && strlen($c) === 1 && ctype_xdigit($c);
    }

    private static function isIdentStart(?string $c): bool
    {
        return $c !== null && (strlen($c) > 1 || ctype_alpha($c) || $c === '_');
    }

    private static function isIdent(?string $c): bool
    {
        return self::isIdentStart($c) || self::isDigit($c) || $c === '-';
    }

    private static function validEscape(?string $a, ?string $b): bool
    {
        return $a === '\\' && $b !== "\n";
    }

    private function startsIdent(int $k): bool
    {
        $a = $this->peek($k);
        $b = $this->peek($k + 1);
        if ($a === '-') {
            return self::isIdentStart($b) || $b === '-' || self::validEscape($b, $this->peek($k + 2));
        }
        if (self::isIdentStart($a)) {
            return true;
        }
        return self::validEscape($a, $b);
    }

    private function startsNumber(int $k): bool
    {
        $a = $this->peek($k);
        $b = $this->peek($k + 1);
        if ($a === '+' || $a === '-') {
            return self::isDigit($b) || ($b === '.' && self::isDigit($this->peek($k + 2)));
        }
        if ($a === '.') {
            return self::isDigit($b);
        }
        return self::isDigit($a);
    }

    /** §4.3.7, after the backslash. */
    private function escape(): string
    {
        $c = $this->consume();
        if ($c === null) {
            $this->problems[] = 'eof-escape';
            return "\u{FFFD}";
        }
        if (self::isHex($c)) {
            $hex = $c;
            while (strlen($hex) < 6 && self::isHex($this->peek())) {
                $hex .= $this->consume();
            }
            if (self::isWs($this->peek())) {
                $this->consume();
            }
            $n = hexdec($hex);
            if ($n === 0 || ($n >= 0xD800 && $n <= 0xDFFF) || $n > 0x10FFFF) {
                return "\u{FFFD}";
            }
            return mb_chr((int) $n, 'UTF-8');
        }
        return $c;
    }

    private function name(): string
    {
        $out = '';
        while (true) {
            if (self::isIdent($this->peek())) {
                $out .= $this->consume();
            } elseif (self::validEscape($this->peek(), $this->peek(1))) {
                $this->consume();
                $out .= $this->escape();
            } else {
                return $out;
            }
        }
    }

    public function run(): void
    {
        $tokens = [];
        while (true) {
            // comments
            while ($this->peek() === '/' && $this->peek(1) === '*') {
                $spanFrom = $this->i;
                $this->i += 2;
                while (true) {
                    if ($this->peek() === null) {
                        $this->problems[] = 'eof-comment';
                        break;
                    }
                    if ($this->peek() === '*' && $this->peek(1) === '/') {
                        $this->i += 2;
                        break;
                    }
                    $this->i++;
                }
                $this->spans['comment'][] = [$spanFrom, min($this->i, count($this->cp))];
            }
            $c = $this->consume();
            if ($c === null) {
                break;
            }
            if (self::isWs($c)) {
                $wsFrom = $this->i - 1;
                while (self::isWs($this->peek())) {
                    $this->consume();
                }
                $this->spans['ws'][] = [$wsFrom, $this->i];
                $tokens[] = ['ws', ''];
            } elseif ($c === '"' || $c === "'") {
                $tokens[] = $this->string($c);
            } elseif ($c === '#') {
                if (self::isIdent($this->peek()) || self::validEscape($this->peek(), $this->peek(1))) {
                    $tokens[] = ['hash', $this->name()];
                } else {
                    $tokens[] = ['delim', $c];
                }
            } elseif (in_array($c, ['(', ')', ',', ':', ';', '[', ']', '{', '}'], true)) {
                $tokens[] = [$c, $c];
            } elseif ($c === '+' || $c === '.') {
                $this->i--;
                if ($this->startsNumber(0)) {
                    $tokens[] = $this->numeric();
                } else {
                    $this->i++;
                    $tokens[] = ['delim', $c];
                }
            } elseif ($c === '-') {
                $this->i--;
                if ($this->startsNumber(0)) {
                    $tokens[] = $this->numeric();
                } elseif ($this->peek(1) === '-' && $this->peek(2) === '>') {
                    $this->i += 3;
                    $tokens[] = ['CDC', ''];
                } elseif ($this->startsIdent(0)) {
                    $tokens[] = $this->identLike();
                } else {
                    $this->i++;
                    $tokens[] = ['delim', $c];
                }
            } elseif ($c === '<') {
                $tokens[] = ['delim', $c];
            } elseif ($c === '@') {
                if ($this->startsIdent(0)) {
                    $name = strtolower($this->name());
                    $this->atRules[] = $name;
                    $tokens[] = ['at', $name];
                } else {
                    $tokens[] = ['delim', $c];
                }
            } elseif ($c === '\\') {
                if (self::validEscape($c, $this->peek())) {
                    $this->i--;
                    $tokens[] = $this->identLike();
                } else {
                    $tokens[] = ['delim', $c];
                }
            } elseif (self::isDigit($c)) {
                $this->i--;
                $tokens[] = $this->numeric();
            } elseif (self::isIdentStart($c)) {
                $this->i--;
                $tokens[] = $this->identLike();
            } else {
                $tokens[] = ['delim', $c];
            }
        }
        // url("...") functions: the first argument is the address.
        foreach ($tokens as $k => $t) {
            if ($t[0] === 'url') {
                $this->urls[] = $t[1];
            }
            if ($t[0] === 'function') {
                $this->functions[] = $t[1];
                if ($t[1] === 'url') {
                    $j = $k + 1;
                    while (isset($tokens[$j]) && $tokens[$j][0] === 'ws') {
                        $j++;
                    }
                    if (isset($tokens[$j]) && $tokens[$j][0] === 'string') {
                        $this->urls[] = $tokens[$j][1];
                    } else {
                        $this->problems[] = 'url-function-without-string';
                    }
                }
            }
        }
    }

    private function string(string $quote): array
    {
        $v = '';
        while (true) {
            $c = $this->consume();
            if ($c === $quote) {
                return ['string', $v];
            }
            if ($c === null) {
                $this->problems[] = 'eof-string';
                return ['string', $v];
            }
            if ($c === "\n") {
                $this->i--;
                $this->problems[] = 'bad-string';
                return ['bad-string', ''];
            }
            if ($c === '\\') {
                if ($this->peek() === null) {
                    continue;
                }
                if ($this->peek() === "\n") {
                    $this->consume();
                    continue;
                }
                $v .= $this->escape();
                continue;
            }
            $v .= $c;
        }
    }

    private function numeric(): array
    {
        if ($this->peek() === '+' || $this->peek() === '-') {
            $this->consume();
        }
        while (self::isDigit($this->peek())) {
            $this->consume();
        }
        if ($this->peek() === '.' && self::isDigit($this->peek(1))) {
            $this->consume();
            while (self::isDigit($this->peek())) {
                $this->consume();
            }
        }
        if (($this->peek() === 'e' || $this->peek() === 'E') && (self::isDigit($this->peek(1)) || (($this->peek(1) === '+' || $this->peek(1) === '-') && self::isDigit($this->peek(2))))) {
            $this->consume();
            $this->consume();
            while (self::isDigit($this->peek())) {
                $this->consume();
            }
        }
        if ($this->startsIdent(0)) {
            $unit = strtolower($this->name());
            // A unit that is url before "(" is read as url( by tokenizers that still have unicode-range tokens.
            if ($this->peek() === '(' && strpos($unit, 'url') !== false) {
                $this->problems[] = 'url-like-dimension';
            }
            return ['dimension', $unit];
        }
        if ($this->peek() === '%') {
            $this->consume();
            return ['percentage', ''];
        }
        return ['number', ''];
    }

    private function identLike(): array
    {
        $name = strtolower($this->name());
        if ($name === 'url' && $this->peek() === '(') {
            $this->consume();
            while (self::isWs($this->peek()) && self::isWs($this->peek(1))) {
                $this->consume();
            }
            $a = $this->peek();
            $b = $this->peek(1);
            if ($a === '"' || $a === "'" || (self::isWs($a) && ($b === '"' || $b === "'"))) {
                return ['function', 'url'];
            }
            return $this->url();
        }
        if ($this->peek() === '(') {
            $this->consume();
            return ['function', $name];
        }
        return ['ident', $name];
    }

    private function url(): array
    {
        $v = '';
        while (self::isWs($this->peek())) {
            $this->consume();
        }
        while (true) {
            $c = $this->consume();
            if ($c === ')') {
                return ['url', $v];
            }
            if ($c === null) {
                $this->problems[] = 'eof-url';
                return ['url', $v];
            }
            if (self::isWs($c)) {
                while (self::isWs($this->peek())) {
                    $this->consume();
                }
                if ($this->peek() === ')' || $this->peek() === null) {
                    continue;
                }
                return $this->badUrl();
            }
            if ($c === '"' || $c === "'" || $c === '(' || preg_match('/^[\x00-\x08\x0B\x0E-\x1F\x7F]$/', $c) === 1) {
                return $this->badUrl();
            }
            if ($c === '\\') {
                if (self::validEscape($c, $this->peek())) {
                    $v .= $this->escape();
                    continue;
                }
                return $this->badUrl();
            }
            $v .= $c;
        }
    }

    private function badUrl(): array
    {
        $this->problems[] = 'bad-url';
        while (true) {
            $c = $this->consume();
            if ($c === ')' || $c === null) {
                return ['bad-url', ''];
            }
            if (self::validEscape($c, $this->peek())) {
                $this->escape();
            }
        }
    }
}
