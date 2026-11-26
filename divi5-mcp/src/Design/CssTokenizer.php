<?php
namespace Divi5Mcp\Design;

/**
 * A CSS tokenizer that follows CSS Syntax Level 3, section 4 ("Tokenization"). Pure. It is the single reading of the CSS
 * that CssRules bases every decision on: what is a comment, a string, a url, a function or an at-rule, and the DECODED
 * value of each (escapes resolved as in 4.3.7).
 *
 * The input must already be preprocessed (3.3): CR, CRLF and FF replaced by LF; control characters other than tab and
 * LF are refused by the caller. It works on bytes of valid UTF-8: every byte of a non-ASCII character is >= 0x80, and
 * every non-ASCII code point is an ident code point, so a byte-wise reading gives the same token boundaries as a code
 * point reading.
 *
 * Each token: ['type' => one of the constants or the character for ( ) [ ] { } , : ;, 'value' => decoded name or value,
 * 'start' => byte offset, 'end' => offset after the token, 'eof' => true when the input ended before the token was
 * closed (an unterminated comment, string or url, or an escape cut off by the end of the input)].
 */
final class CssTokenizer
{
    const IDENT = 'ident';
    const FUNC = 'function';
    const AT_KEYWORD = 'at-keyword';
    const HASH = 'hash';
    const STRING = 'string';
    const BAD_STRING = 'bad-string';
    const URL = 'url';
    const BAD_URL = 'bad-url';
    const DELIM = 'delim';
    const NUMBER = 'number';
    const PERCENTAGE = 'percentage';
    const DIMENSION = 'dimension';
    const WHITESPACE = 'whitespace';
    const CDO = 'CDO';
    const CDC = 'CDC';
    const COMMENT = 'comment';

    /** @var string */
    private $s;
    /** @var int */
    private $len;
    /** @var int */
    private $pos = 0;
    /** @var bool */
    private $eof = false;

    private function __construct(string $css)
    {
        $this->s = $css;
        $this->len = strlen($css);
    }

    /** @return array<int, array{type: string, value: string, start: int, end: int, eof: bool}> */
    public static function tokenize(string $css): array
    {
        return (new self($css))->run();
    }

    /** Lower-cases ASCII letters only (strtolower() depends on the locale in PHP 7). */
    public static function lower(string $s): string
    {
        return strtr($s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /** Code point (byte) at $i, or -1 at the end of the input. */
    private function c(int $i): int
    {
        return $i < $this->len ? ord($this->s[$i]) : -1;
    }

    private static function isDigit(int $c): bool
    {
        return $c >= 0x30 && $c <= 0x39;
    }

    private static function isHex(int $c): bool
    {
        return ($c >= 0x30 && $c <= 0x39) || ($c >= 0x41 && $c <= 0x46) || ($c >= 0x61 && $c <= 0x66);
    }

    private static function isIdentStart(int $c): bool
    {
        return ($c >= 0x41 && $c <= 0x5A) || ($c >= 0x61 && $c <= 0x7A) || $c === 0x5F || $c >= 0x80;
    }

    private static function isIdentChar(int $c): bool
    {
        return self::isIdentStart($c) || self::isDigit($c) || $c === 0x2D;
    }

    private static function isWhitespace(int $c): bool
    {
        return $c === 0x0A || $c === 0x09 || $c === 0x20;
    }

    private static function isNonPrintable(int $c): bool
    {
        return ($c >= 0 && $c <= 0x08) || $c === 0x0B || ($c >= 0x0E && $c <= 0x1F) || $c === 0x7F;
    }

    /** 4.3.8: a backslash not followed by a newline (the end of the input counts as valid; it decodes to U+FFFD). */
    private static function isValidEscape(int $a, int $b): bool
    {
        return $a === 0x5C && $b !== 0x0A;
    }

    /** 4.3.9 for the three code points starting at $i. */
    private function startsIdent(int $i): bool
    {
        $a = $this->c($i);
        if ($a === 0x2D) {
            $b = $this->c($i + 1);
            return self::isIdentStart($b) || $b === 0x2D || self::isValidEscape($b, $this->c($i + 2));
        }
        if (self::isIdentStart($a)) {
            return true;
        }
        return self::isValidEscape($a, $this->c($i + 1));
    }

    /** 4.3.10 for the three code points starting at $i. */
    private function startsNumber(int $i): bool
    {
        $a = $this->c($i);
        if ($a === 0x2B || $a === 0x2D) {
            $b = $this->c($i + 1);
            return self::isDigit($b) || ($b === 0x2E && self::isDigit($this->c($i + 2)));
        }
        if ($a === 0x2E) {
            return self::isDigit($this->c($i + 1));
        }
        return self::isDigit($a);
    }

    /** @return array<int, array{type: string, value: string, start: int, end: int, eof: bool}> */
    private function run(): array
    {
        $tokens = [];
        while ($this->pos < $this->len) {
            $start = $this->pos;
            $this->eof = false;
            $c = $this->c($this->pos);
            $value = '';
            if ($c === 0x2F && $this->c($this->pos + 1) === 0x2A) {
                // 4.3.2: a comment ends at the first "*/"; no escapes, no nesting.
                $end = strpos($this->s, '*/', $this->pos + 2);
                if ($end === false) {
                    $this->pos = $this->len;
                    $this->eof = true;
                } else {
                    $this->pos = $end + 2;
                }
                $type = self::COMMENT;
            } elseif (self::isWhitespace($c)) {
                while (self::isWhitespace($this->c($this->pos))) {
                    $this->pos++;
                }
                $type = self::WHITESPACE;
            } elseif ($c === 0x22 || $c === 0x27) {
                $this->pos++;
                list($type, $value) = $this->string($c);
            } elseif ($c === 0x23) {
                if (self::isIdentChar($this->c($this->pos + 1)) || self::isValidEscape($this->c($this->pos + 1), $this->c($this->pos + 2))) {
                    $this->pos++;
                    $type = self::HASH;
                    $value = $this->identSequence();
                } else {
                    $this->pos++;
                    $type = self::DELIM;
                    $value = '#';
                }
            } elseif ($c === 0x28 || $c === 0x29 || $c === 0x2C || $c === 0x3A || $c === 0x3B || $c === 0x5B || $c === 0x5D || $c === 0x7B || $c === 0x7D) {
                $this->pos++;
                $type = chr($c);
                $value = $type;
            } elseif ($c === 0x2B || $c === 0x2E) {
                if ($this->startsNumber($this->pos)) {
                    list($type, $value) = $this->numeric();
                } else {
                    $this->pos++;
                    $type = self::DELIM;
                    $value = chr($c);
                }
            } elseif ($c === 0x2D) {
                if ($this->startsNumber($this->pos)) {
                    list($type, $value) = $this->numeric();
                } elseif ($this->c($this->pos + 1) === 0x2D && $this->c($this->pos + 2) === 0x3E) {
                    $this->pos += 3;
                    $type = self::CDC;
                } elseif ($this->startsIdent($this->pos)) {
                    list($type, $value) = $this->identLike();
                } else {
                    $this->pos++;
                    $type = self::DELIM;
                    $value = '-';
                }
            } elseif ($c === 0x3C) {
                if (substr($this->s, $this->pos + 1, 3) === '!--') {
                    $this->pos += 4;
                    $type = self::CDO;
                } else {
                    $this->pos++;
                    $type = self::DELIM;
                    $value = '<';
                }
            } elseif ($c === 0x40) {
                if ($this->startsIdent($this->pos + 1)) {
                    $this->pos++;
                    $type = self::AT_KEYWORD;
                    $value = $this->identSequence();
                } else {
                    $this->pos++;
                    $type = self::DELIM;
                    $value = '@';
                }
            } elseif ($c === 0x5C) {
                if (self::isValidEscape($c, $this->c($this->pos + 1))) {
                    list($type, $value) = $this->identLike();
                } else {
                    $this->pos++;
                    $type = self::DELIM;
                    $value = '\\';
                }
            } elseif (self::isDigit($c)) {
                list($type, $value) = $this->numeric();
            } elseif (self::isIdentStart($c)) {
                list($type, $value) = $this->identLike();
            } else {
                $this->pos++;
                $type = self::DELIM;
                $value = chr($c);
            }
            $tokens[] = ['type' => $type, 'value' => $value, 'start' => $start, 'end' => $this->pos, 'eof' => $this->eof];
        }
        return $tokens;
    }

    /** 4.3.7, with $this->pos just after the backslash. */
    private function escaped(): string
    {
        $c = $this->c($this->pos);
        if ($c === -1) {
            $this->eof = true;
            return "\xEF\xBF\xBD";
        }
        if (self::isHex($c)) {
            $from = $this->pos;
            while ($this->pos < $this->len && $this->pos - $from < 6 && self::isHex($this->c($this->pos))) {
                $this->pos++;
            }
            $code = (int) hexdec(substr($this->s, $from, $this->pos - $from));
            if (self::isWhitespace($this->c($this->pos))) {
                $this->pos++;
            }
            return self::utf8($code);
        }
        // Any other code point stands for itself: take the whole UTF-8 sequence.
        $n = $c < 0xC0 ? 1 : ($c < 0xE0 ? 2 : ($c < 0xF0 ? 3 : 4));
        $out = substr($this->s, $this->pos, $n);
        $this->pos = min($this->len, $this->pos + $n);
        return $out;
    }

    private static function utf8(int $code): string
    {
        if ($code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
            return "\xEF\xBF\xBD";
        }
        if ($code < 0x80) {
            return chr($code);
        }
        if ($code < 0x800) {
            return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
        }
        if ($code < 0x10000) {
            return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
        }
        return chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
    }

    /** 4.3.11 */
    private function identSequence(): string
    {
        $out = '';
        while (true) {
            $c = $this->c($this->pos);
            if (self::isIdentChar($c)) {
                $from = $this->pos;
                do {
                    $this->pos++;
                } while ($this->pos < $this->len && self::isIdentChar(ord($this->s[$this->pos])));
                $out .= substr($this->s, $from, $this->pos - $from);
            } elseif (self::isValidEscape($c, $this->c($this->pos + 1))) {
                $this->pos++;
                $out .= $this->escaped();
            } else {
                return $out;
            }
        }
    }

    /** 4.3.12 and 4.3.3 */
    private function numeric(): array
    {
        $c = $this->c($this->pos);
        if ($c === 0x2B || $c === 0x2D) {
            $this->pos++;
        }
        while (self::isDigit($this->c($this->pos))) {
            $this->pos++;
        }
        if ($this->c($this->pos) === 0x2E && self::isDigit($this->c($this->pos + 1))) {
            $this->pos += 2;
            while (self::isDigit($this->c($this->pos))) {
                $this->pos++;
            }
        }
        $e = $this->c($this->pos);
        if ($e === 0x45 || $e === 0x65) {
            $n = $this->c($this->pos + 1);
            if (self::isDigit($n)) {
                $this->pos += 2;
            } elseif (($n === 0x2B || $n === 0x2D) && self::isDigit($this->c($this->pos + 2))) {
                $this->pos += 3;
            } else {
                $n = -1;
            }
            if ($n !== -1) {
                while (self::isDigit($this->c($this->pos))) {
                    $this->pos++;
                }
            }
        }
        if ($this->startsIdent($this->pos)) {
            return [self::DIMENSION, $this->identSequence()];
        }
        if ($this->c($this->pos) === 0x25) {
            $this->pos++;
            return [self::PERCENTAGE, ''];
        }
        return [self::NUMBER, ''];
    }

    /** 4.3.4 */
    private function identLike(): array
    {
        $name = $this->identSequence();
        if ($this->c($this->pos) === 0x28) {
            $this->pos++;
            if (self::lower($name) === 'url') {
                while (self::isWhitespace($this->c($this->pos)) && self::isWhitespace($this->c($this->pos + 1))) {
                    $this->pos++;
                }
                $a = $this->c($this->pos);
                $b = $this->c($this->pos + 1);
                if ($a === 0x22 || $a === 0x27 || (self::isWhitespace($a) && ($b === 0x22 || $b === 0x27))) {
                    return [self::FUNC, $name];
                }
                return $this->url();
            }
            return [self::FUNC, $name];
        }
        return [self::IDENT, $name];
    }

    /** 4.3.5, with $this->pos just after the opening quote. */
    private function string(int $quote): array
    {
        $value = '';
        while (true) {
            $c = $this->c($this->pos);
            if ($c === $quote) {
                $this->pos++;
                return [self::STRING, $value];
            }
            if ($c === -1) {
                $this->eof = true;
                return [self::STRING, $value];
            }
            if ($c === 0x0A) {
                // Not consumed: the newline is the next token.
                return [self::BAD_STRING, $value];
            }
            if ($c === 0x5C) {
                $n = $this->c($this->pos + 1);
                if ($n === -1) {
                    $this->pos++;
                } elseif ($n === 0x0A) {
                    $this->pos += 2;
                } else {
                    $this->pos++;
                    $value .= $this->escaped();
                }
                continue;
            }
            $value .= $this->s[$this->pos];
            $this->pos++;
        }
    }

    /** 4.3.6, with $this->pos just after "url(" and at most one whitespace consumed. */
    private function url(): array
    {
        $value = '';
        while (self::isWhitespace($this->c($this->pos))) {
            $this->pos++;
        }
        while (true) {
            $c = $this->c($this->pos);
            if ($c === 0x29) {
                $this->pos++;
                return [self::URL, $value];
            }
            if ($c === -1) {
                $this->eof = true;
                return [self::URL, $value];
            }
            if (self::isWhitespace($c)) {
                while (self::isWhitespace($this->c($this->pos))) {
                    $this->pos++;
                }
                $c = $this->c($this->pos);
                if ($c === 0x29) {
                    $this->pos++;
                    return [self::URL, $value];
                }
                if ($c === -1) {
                    $this->eof = true;
                    return [self::URL, $value];
                }
                return $this->badUrl($value);
            }
            if ($c === 0x22 || $c === 0x27 || $c === 0x28 || self::isNonPrintable($c)) {
                $this->pos++;
                return $this->badUrl($value);
            }
            if ($c === 0x5C) {
                if (self::isValidEscape($c, $this->c($this->pos + 1))) {
                    $this->pos++;
                    $value .= $this->escaped();
                    continue;
                }
                $this->pos++;
                return $this->badUrl($value);
            }
            $value .= $this->s[$this->pos];
            $this->pos++;
        }
    }

    /** 4.3.14: skip to the ")" that ends the bad url, or the end of the input. */
    private function badUrl(string $value): array
    {
        while (true) {
            $c = $this->c($this->pos);
            if ($c === -1) {
                $this->eof = true;
                return [self::BAD_URL, $value];
            }
            if ($c === 0x29) {
                $this->pos++;
                return [self::BAD_URL, $value];
            }
            if (self::isValidEscape($c, $this->c($this->pos + 1))) {
                $this->pos++;
                $this->escaped();
                continue;
            }
            $this->pos++;
        }
    }
}
