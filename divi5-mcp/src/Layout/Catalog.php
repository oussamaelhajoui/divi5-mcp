<?php
namespace Divi5Mcp\Layout;

/**
 * What the site knows about its modules; the Validator checks layouts against it.
 */
interface Catalog
{
    public function isEmpty(): bool;

    public function knows(string $module): bool;

    /** @return string[] sorted module names */
    public function names(): array;

    /** @return string[] top-level attribute keys; [] = unknown */
    public function attrKeys(string $module): array;

    /** Whether this parent/child combination occurs in real content; $parent null = root. */
    public function pairObserved(?string $parent, string $child): bool;

    /**
     * The item modules a container module holds, learned from the module metadata (childrenName), for example
     * divi/accordion => [divi/accordion-item]. [] = not a container (or unknown): no rule.
     *
     * @return string[]
     */
    public function itemsOf(string $container): array;

    /**
     * The container modules an item-only module must sit directly inside (divi/accordion-item => [divi/accordion]).
     * [] = a module that may stand on its own: no rule.
     *
     * @return string[]
     */
    public function containersOf(string $item): array;
}
