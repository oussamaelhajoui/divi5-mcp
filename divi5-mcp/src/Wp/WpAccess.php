<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Guard\Access;

final class WpAccess implements Access
{
    public function groupEnabled(string $group): bool
    {
        return Settings::groupEnabled($group);
    }

    public function userCan(string $capability): bool
    {
        return current_user_can($capability);
    }
}
