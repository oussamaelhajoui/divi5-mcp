<?php
namespace Divi5Mcp\Design;

/** A page CSS rule was broken; $rule is the name of the rule (see CssRules::RULES). */
final class CssRuleException extends \InvalidArgumentException
{
    /** @var string */
    public $rule;

    public function __construct(string $rule, string $message)
    {
        parent::__construct($message);
        $this->rule = $rule;
    }
}
