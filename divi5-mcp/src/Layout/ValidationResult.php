<?php
namespace Divi5Mcp\Layout;

final class ValidationResult
{
    /** @var string[] */
    public array $errors = [];
    /** @var string[] */
    public array $warnings = [];

    public function ok(): bool
    {
        return count($this->errors) === 0;
    }
}
