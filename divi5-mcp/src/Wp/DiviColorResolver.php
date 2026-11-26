<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Layout\ColorResolver;
use Divi5Mcp\Layout\MapColorResolver;

/** Resolves colour references with Divi's global colours, read once on first use. Never throws. */
final class DiviColorResolver implements ColorResolver
{
    /** @var MapColorResolver|null */
    private $map = null;

    public function resolve(string $value): ?string
    {
        if ($this->map === null) {
            $colors = [];
            try {
                if (DiviGlobals::available()) {
                    foreach (DiviGlobals::state()['colors'] as $id => $item) {
                        if (isset($item['color']) && is_string($item['color'])) {
                            $colors[(string) $id] = $item['color'];
                        }
                    }
                }
            } catch (\Throwable $e) {
                $colors = [];
            }
            $this->map = new MapColorResolver($colors);
        }
        return $this->map->resolve($value);
    }
}
