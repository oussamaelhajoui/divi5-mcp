<?php
namespace Divi5Mcp\Guard;

use Divi5Mcp\Mcp\ToolException;

/**
 * The two-step confirmation of dangerous tools. Pure: storage, clock and randomness are injected.
 *
 * The first call returns a preview and a code; the second call with exactly the same arguments plus the code runs the
 * tool. The code is a second step against accidental changes (the agent shows the preview to the user and waits for
 * their go-ahead in the chat). Stored only as SHA-256, bound to user + tool + canonical argument hash, single use
 * (deleted on the first attempt, also when it fails; redeemed only when this caller's delete succeeded), 10 minutes.
 */
final class Confirmation
{
    const TTL = 600;
    const ARGUMENT = 'confirmation_code';
    const PREFIX = 'PREVIEW (nothing has changed yet): ';

    /** @var ConfirmationStore */
    private $store;
    /** @var int */
    private $userId;
    /** @var string */
    private $userLogin;
    /** @var callable */
    private $now;
    /** @var callable */
    private $random;
    /** @var string HMAC key for the argument hash (production: wp_salt('auth')) */
    private $key;

    /** $userLogin is accepted for compatibility with existing callers and not used. */
    public function __construct(ConfirmationStore $store, int $userId, ?callable $now = null, ?callable $random = null, string $userLogin = '', string $hmacKey = '')
    {
        $this->store = $store;
        $this->key = $hmacKey;
        $this->userId = $userId;
        $this->userLogin = $userLogin;
        $this->now = $now ?: function () {
            return time();
        };
        $this->random = $random ?: function () {
            return bin2hex(random_bytes(16));
        };
    }

    /**
     * HMAC-SHA256 (keyed with a server secret) of the canonical JSON of the arguments (keys sorted at every level, lists
     * kept in order, no confirmation_code). Keyed, so a stored hash of arguments that contain a password cannot be
     * checked against guesses without the key.
     */
    public static function argumentsHash(array $arguments, string $key = ''): string
    {
        unset($arguments[self::ARGUMENT]);
        return hash_hmac('sha256', (string) json_encode(self::canonical($arguments), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE), $key);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public static function canonical($value)
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
            if ($value === []) {
                return new \stdClass();
            }
            ksort($value, SORT_STRING);
            return array_map([self::class, 'canonical'], $value);
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value, SORT_STRING);
        }
        return array_map([self::class, 'canonical'], $value);
    }

    private function now(): int
    {
        return (int) call_user_func($this->now);
    }

    /** @return array{confirmation_code: string, expires_at: string, expires_in_seconds: int} */
    public function issue(string $tool, array $arguments): array
    {
        $code = (string) call_user_func($this->random);
        $expires = $this->now() + self::TTL;
        $this->store->save(hash('sha256', $code), [
            'tier' => 'agent',
            'user' => (string) $this->userId,
            'tool' => $tool,
            'args' => self::argumentsHash($arguments, $this->key),
            'expires' => $expires,
        ], self::TTL);
        return [
            'confirmation_code' => $code,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires),
            'expires_in_seconds' => self::TTL,
        ];
    }

    /**
     * Consumes an agent-tier code. Throws when it is unknown, expired, already used, or issued for another user, tool
     * or arguments; the code is gone afterwards in every case.
     *
     * @param mixed $code
     */
    public function redeem(string $tool, array $arguments, $code): void
    {
        $again = sprintf(' Call "%s" again WITHOUT confirmation_code to get a fresh preview and code.', $tool);
        if (!is_string($code) || preg_match('/^[0-9a-f]{32}$/', $code) !== 1) {
            throw new ToolException('The confirmation_code is not valid (expected the 32-character code from the preview).' . $again);
        }
        $key = hash('sha256', $code);
        $record = $this->store->fetch($key);
        if ($record === null || ($record['tier'] ?? 'agent') !== 'agent') { // old owner-tier records are never redeemed
            throw new ToolException('The confirmation_code is unknown, expired or already used (each code works once).' . $again);
        }
        if (!$this->store->delete($key)) {
            throw new ToolException('The confirmation_code was used by another request at the same time (each code works once).' . $again);
        }
        if ((int) ($record['expires'] ?? 0) < $this->now()) {
            throw new ToolException('The confirmation_code has expired (codes are valid for 10 minutes).' . $again);
        }
        if (!hash_equals((string) ($record['user'] ?? ''), (string) $this->userId) || !hash_equals((string) ($record['tool'] ?? ''), $tool)) {
            throw new ToolException('The confirmation_code was issued for another user or another tool.' . $again);
        }
        if (!hash_equals((string) ($record['args'] ?? ''), self::argumentsHash($arguments, $this->key))) {
            throw new ToolException('The arguments differ from the ones the confirmation_code was issued for (a code confirms exactly the previewed call); the code is now used up.' . $again);
        }
    }
}
