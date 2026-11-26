<?php
namespace Divi5Mcp\Guard;

/** In-memory store for tests (expiry is enforced by Confirmation through the record's "expires"). */
final class MemoryConfirmationStore implements ConfirmationStore
{
    /** @var array<string, array> */
    public $records = [];
    /** @var bool simulate losing a race: delete() reports that someone else removed the record */
    public $loseRace = false;

    public function save(string $key, array $record, int $ttlSeconds): void
    {
        $this->records[$key] = $record;
    }

    public function fetch(string $key): ?array
    {
        return $this->records[$key] ?? null;
    }

    public function delete(string $key): bool
    {
        $existed = isset($this->records[$key]);
        unset($this->records[$key]);
        return $existed && !$this->loseRace;
    }

    public function all(): array
    {
        return $this->records;
    }
}
