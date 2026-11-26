<?php
namespace Divi5Mcp\Layout;

use Divi5Mcp\Variables\Reference;

/** A ColorResolver over a fixed map gcid-id => colour, following references between colours (at most 8 hops). Pure. */
final class MapColorResolver implements ColorResolver
{
    /** @var array<string, string> */
    private $colors;

    /** @param array<string, string> $colors */
    public function __construct(array $colors)
    {
        $this->colors = $colors;
    }

    public function resolve(string $value): ?string
    {
        for ($hop = 0; $hop < 8; $hop++) {
            $id = Reference::colorId($value);
            if ($id === null) {
                return $hop === 0 ? null : $value;
            }
            if (!isset($this->colors[$id])) {
                return null;
            }
            $value = $this->colors[$id];
        }
        return null;
    }
}
