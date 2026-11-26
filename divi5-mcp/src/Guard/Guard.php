<?php
namespace Divi5Mcp\Guard;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;

final class Guard
{
    /** @var Access */
    private $access;

    public function __construct(Access $access)
    {
        $this->access = $access;
    }

    public function allows(Tool $tool): bool
    {
        return $this->denial($tool) === null;
    }

    public function check(Tool $tool): void
    {
        $denial = $this->denial($tool);
        if ($denial !== null) {
            throw new ToolException($denial);
        }
    }

    private function denial(Tool $tool): ?string
    {
        if (!$this->access->groupEnabled($tool->group)) {
            return sprintf(
                'Tool "%s" is unavailable: tool group "%s" is switched off in the Divi 5 MCP settings.%s',
                $tool->name,
                $tool->group,
                $tool->group === 'plugins' ? ' That group also holds the theme updates (list_themes, update_theme).' : ''
            );
        }
        if (!$this->access->userCan($tool->capability)) {
            return sprintf(
                'Tool "%s" is unavailable: the connected WordPress user lacks the "%s" capability.',
                $tool->name,
                $tool->capability
            );
        }
        return null;
    }
}
