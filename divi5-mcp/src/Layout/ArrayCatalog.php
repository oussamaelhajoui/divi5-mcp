<?php
namespace Divi5Mcp\Layout;

final class ArrayCatalog implements Catalog
{
    /** @var array<string, string[]> */
    private array $modules;
    /** @var array<string, bool> */
    private array $pairs = [];
    /** @var array<string, string[]> container => item modules */
    private array $containers = [];
    /** @var array<string, string[]> item module => containers */
    private array $itemOf = [];

    /**
     * @param array<string, string[]> $modules module name => top-level attribute keys
     * @param array<int, array{0:?string,1:string}> $pairs observed [parent (null = root), child]
     * @param array<string, string[]> $containers container module => the item modules it holds (every item listed is item-only)
     */
    public function __construct(array $modules, array $pairs = [], array $containers = [])
    {
        $this->modules = $modules;
        foreach ($containers as $container => $items) {
            $this->containers[(string) $container] = array_values(array_map('strval', $items));
            foreach ($items as $item) {
                $this->itemOf[(string) $item][] = (string) $container;
            }
        }
        foreach ($pairs as $pair) {
            $this->pairs[self::pairKey($pair[0], $pair[1])] = true;
        }
    }

    public function isEmpty(): bool
    {
        return count($this->modules) === 0;
    }

    public function knows(string $module): bool
    {
        return array_key_exists($module, $this->modules);
    }

    public function names(): array
    {
        $names = array_map('strval', array_keys($this->modules));
        sort($names);
        return $names;
    }

    public function attrKeys(string $module): array
    {
        return $this->knows($module) ? array_values($this->modules[$module]) : [];
    }

    public function pairObserved(?string $parent, string $child): bool
    {
        return isset($this->pairs[self::pairKey($parent, $child)]);
    }

    public function itemsOf(string $container): array
    {
        return isset($this->containers[$container]) ? $this->containers[$container] : [];
    }

    public function containersOf(string $item): array
    {
        return isset($this->itemOf[$item]) ? $this->itemOf[$item] : [];
    }

    private static function pairKey(?string $parent, string $child): string
    {
        return ($parent === null ? '' : $parent) . ' > ' . $child;
    }
}
