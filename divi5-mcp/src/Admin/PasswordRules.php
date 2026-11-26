<?php
namespace Divi5Mcp\Admin;

use Divi5Mcp\Mcp\ToolException;

/**
 * Rules for passwords the user gives in the chat (set_user_password, create_user). Pure. Error messages never contain
 * the password.
 */
final class PasswordRules
{
    const MIN_LENGTH = 12;

    /** The 20 most common password patterns (compared without case, digits and symbols, or as digits only). */
    const COMMON = [
        'password', 'passw', 'qwerty', 'qwertyuiop', 'asdfgh', 'abc', 'iloveyou', 'admin', 'administrator', 'welcome',
        'letmein', 'monkey', 'dragon', 'football', 'sunshine', 'princess', 'login', 'wachtwoord', 'welkom',
        '1234567890',
    ];

    /** @param mixed $password */
    public static function check($password, string $login, string $email): string
    {
        if (!is_string($password) || $password === '') {
            throw new ToolException('"password" must be text. Leave it out and pass generate: true to let the server make a strong one.');
        }
        if (strlen($password) > 200 || preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            throw new ToolException('"password" is too long (max 200 characters) or contains control characters.');
        }
        if (self::length($password) < self::MIN_LENGTH) {
            throw new ToolException(sprintf('The password is too short: it needs at least %d characters. Ask the user for a longer one, or use generate: true.', self::MIN_LENGTH));
        }
        $lower = strtolower($password);
        foreach ([$login, $email, strstr($email, '@', true) ?: ''] as $personal) {
            if ($personal !== '' && $lower === strtolower($personal)) {
                throw new ToolException('The password may not be the same as the login name or e-mail address. Ask the user for another one, or use generate: true.');
            }
        }
        if (self::common($password)) {
            throw new ToolException('The password follows a very common pattern (such as "password123", "qwerty..." or a run of the same or sequential characters). Ask the user for another one, or use generate: true.');
        }
        return $password;
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? (int) mb_strlen($value, 'UTF-8') : strlen($value);
    }

    public static function common(string $password): bool
    {
        $lower = strtolower($password);
        $letters = (string) preg_replace('/[^a-z]/', '', $lower);
        $digits = (string) preg_replace('/[^0-9]/', '', $lower);
        foreach (self::COMMON as $pattern) {
            if ($letters === $pattern || ($letters === '' && strpos('12345678901234567890', $digits) !== false && $digits !== '')) {
                return true;
            }
            if (ctype_digit($pattern) && $digits === $lower && strpos($pattern . $pattern, $digits) !== false) {
                return true;
            }
        }
        if (count(array_unique(str_split($lower))) <= 3) {
            return true; // aaaaaaaaaaaa, abababababab
        }
        return false;
    }

    /** What a preview shows instead of the password. */
    public static function masked(): string
    {
        return '(hidden: given by the user, never shown or logged)';
    }
}
