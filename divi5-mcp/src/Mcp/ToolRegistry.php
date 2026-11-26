<?php
namespace Divi5Mcp\Mcp;

final class ToolRegistry
{
    /** @var array<string, Tool> */
    private $tools = [];

    public function register(Tool $tool): void
    {
        if (isset($this->tools[$tool->name])) {
            throw new \InvalidArgumentException('Tool already registered: ' . $tool->name);
        }
        $this->tools[$tool->name] = $tool;
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /** @return Tool[] */
    public function all(): array
    {
        return array_values($this->tools);
    }
}
