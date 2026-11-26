<?php
namespace Divi5Mcp\Guard;

interface Access
{
    public function groupEnabled(string $group): bool;

    public function userCan(string $capability): bool;
}
