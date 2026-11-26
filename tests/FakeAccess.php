<?php
namespace Divi5Mcp\Tests;

use Divi5Mcp\Guard\Access;

final class FakeAccess implements Access
{
    /** @var string[] */
    private $groups;
    /** @var string[] */
    private $capabilities;

    public function __construct(array $enabledGroups, array $capabilities)
    {
        $this->groups = $enabledGroups;
        $this->capabilities = $capabilities;
    }

    public function groupEnabled(string $group): bool
    {
        return in_array($group, $this->groups, true);
    }

    public function userCan(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }
}
