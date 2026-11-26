<?php
namespace Divi5Mcp\Guard;

/** Where pending confirmation records live. Plain agent codes are never stored (only their SHA-256). */
interface ConfirmationStore
{
    public function save(string $key, array $record, int $ttlSeconds): void;

    public function fetch(string $key): ?array;

    /** True only for the caller that actually removed the record (so a code can be redeemed once, also under races). */
    public function delete(string $key): bool;

    /** @return array<string, array> every stored record by key (expired ones may be included) */
    public function all(): array;
}
