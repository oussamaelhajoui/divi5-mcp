<?php
namespace Divi5Mcp\Mcp;

/** The rules of one-time upload links: token format, hashing, validity of a stored record, and the example commands. Pure. */
final class UploadToken
{
    const HEADER = 'X-Divi5-Upload-Token';
    const KEY_PREFIX = 'divi5_mcp_up_';
    /** min, max, default */
    const MAX_FILES = [1, 200, 60];
    const TTL_MINUTES = [5, 120, 30];

    /** A new random token (64 hex characters). It is shown once; only its hash is stored. */
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function isWellFormed(string $token): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $token) === 1;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Name of the transient that holds the record: divi5_mcp_up_ + the first 16 hex characters of the hash. */
    public static function key(string $hash): string
    {
        return self::KEY_PREFIX . substr($hash, 0, 16);
    }

    /** @return array{hash: string, user_id: int, remaining: int, expires: int, purpose: string} */
    public static function record(string $hash, int $userId, int $remaining, int $expires, string $purpose = 'media'): array
    {
        return ['hash' => $hash, 'user_id' => $userId, 'remaining' => $remaining, 'expires' => $expires, 'purpose' => $purpose];
    }

    /**
     * Why a record does not allow an upload, or null when it does. The reason is for logs and tests only: clients
     * always get the same answer.
     *
     * @param mixed $record
     */
    public static function denial($record, string $token, int $now): ?string
    {
        if (!self::isWellFormed($token)) {
            return 'malformed';
        }
        if (!is_array($record) || !isset($record['hash'], $record['user_id'], $record['remaining'], $record['expires']) || !is_string($record['hash'])) {
            return 'unknown';
        }
        if (!hash_equals($record['hash'], self::hash($token))) {
            return 'unknown';
        }
        if ((int) $record['expires'] <= $now) {
            return 'expired';
        }
        if ((int) $record['remaining'] <= 0) {
            return 'exhausted';
        }
        return null;
    }

    /**
     * @param mixed $value
     * @param array{0: int, 1: int, 2: int} $range min, max, default
     * @throws \InvalidArgumentException
     */
    public static function clamp($value, array $range, string $name): int
    {
        if ($value === null || $value === '') {
            return $range[2];
        }
        if (!is_numeric($value) || (float) (int) $value !== (float) $value || (int) $value < $range[0] || (int) $value > $range[1]) {
            throw new \InvalidArgumentException(sprintf('"%s" must be a whole number from %d to %d (default %d).', $name, $range[0], $range[1], $range[2]));
        }
        return (int) $value;
    }

    /** Said next to the example commands. No sprintf placeholders: it is appended after formatting. */
    const COMMAND_LINE_WARNING = 'Values typed on a command line must not contain double quotes (") or backslashes, and Windows PowerShell 5.1 passes embedded quotes on wrongly, which can send the token and the file to another address. For such values, or for several files, use scripts/powershell/upload-media.ps1 or scripts/sh/upload-media.sh with a manifest instead: they read the values from a file and never put them on a command line.';

    public static function curlExample(string $url, string $token): string
    {
        return 'curl -sS -H "' . self::HEADER . ': ' . $token . '" -F "file=@C:/path/photo.webp" --form-string "filename=descriptive-name" --form-string "alt=Alt text of at least 8 characters" "' . $url . '"';
    }

    public static function powershellExample(string $url, string $token): string
    {
        return 'curl.exe -sS -H "' . self::HEADER . ': ' . $token . '" -F "file=@C:\\path\\photo.webp" --form-string "filename=descriptive-name" --form-string "alt=Alt text of at least 8 characters" "' . $url . '"';
    }
}
