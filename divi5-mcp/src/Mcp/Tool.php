<?php
namespace Divi5Mcp\Mcp;

final class Tool
{
    const RISK_READ = 'read';
    const RISK_WRITE = 'write';
    const RISK_DANGEROUS = 'dangerous';

    /** Appended to the description of every dangerous tool. */
    const CONFIRMATION_SENTENCE = 'DANGEROUS TOOL: the first call only returns a preview and a confirmation_code and changes nothing. Show the preview to the user and wait for their go-ahead in the chat before you send the code; then call again with exactly the same arguments plus "confirmation_code" (single use, valid 10 minutes). The code is a second step against accidental changes.';

    /** @var string */
    public $name;
    /** @var string */
    public $description;
    /** @var string */
    public $group;
    /** @var string */
    public $risk;
    /** @var string */
    public $capability;
    /** @var callable */
    public $handler;
    /**
     * Dangerous tools: builds the preview of what the call would do (same arguments as the handler). Returns an
     * array with a "summary" string plus any details; may throw ToolException to refuse before a code is issued.
     *
     * @var callable|null
     */
    public $preview;
    /** @var callable|null dangerous tools: extra value the confirmation code is bound to */
    private $binding = null;
    /** @var callable|null read tools: returns true when this call must be written to the audit log */
    public $auditWhen = null;
    /** @var array */
    private $properties;
    /** @var array */
    private $required;

    public function __construct(
        string $name,
        string $description,
        array $properties,
        array $required,
        string $group,
        string $risk,
        string $capability,
        callable $handler,
        ?callable $preview = null
    ) {
        $this->name = $name;
        $this->description = $risk === self::RISK_DANGEROUS ? rtrim($description) . ' ' . self::CONFIRMATION_SENTENCE : $description;
        $this->properties = $properties;
        $this->required = $required;
        $this->group = $group;
        $this->risk = $risk;
        $this->capability = $capability;
        $this->handler = $handler;
        $this->preview = $preview;
    }

    /**
     * Dangerous tools: returns a string the confirmation code is bound to in addition to the arguments (for example
     * the SHA-256 of an uploaded file, so the file cannot be swapped between preview and confirmation).
     */
    public function withConfirmationBinding(callable $binding): self
    {
        $this->binding = $binding;
        return $this;
    }

    /**
     * The arguments the confirmation code is bound to: the call's arguments plus the server's binding value, when there
     * is one. Argument names starting with "__" are reserved for the server and refused from callers.
     */
    public function confirmationArguments(array $arguments): array
    {
        foreach (array_keys($arguments) as $key) {
            if (is_string($key) && strpos($key, '__') === 0) {
                throw new ToolException(sprintf('Argument "%s" is reserved (names starting with "__" are used by the server); leave it out.', $key));
            }
        }
        if ($this->binding === null) {
            return $arguments;
        }
        $arguments['__binding'] = (string) call_user_func($this->binding, $arguments);
        return $arguments;
    }

    public function withAuditWhen(callable $rule): self
    {
        $this->auditWhen = $rule;
        return $this;
    }

    /** Whether a call is written to the audit log: every write and dangerous call, reads only when auditWhen says so. */
    public function audited(array $arguments): bool
    {
        if ($this->risk === self::RISK_WRITE || $this->risk === self::RISK_DANGEROUS) {
            return true;
        }
        if ($this->auditWhen === null) {
            return false;
        }
        try {
            return (bool) call_user_func($this->auditWhen, $arguments);
        } catch (\Throwable $e) {
            return true;
        }
    }

    public function inputSchema(): array
    {
        $properties = $this->properties;
        if ($this->risk === self::RISK_DANGEROUS) {
            $properties['confirmation_code'] = [
                'type' => 'string',
                'description' => 'Leave out on the first call (you get a preview and a code). On the second call, after the user agreed in the chat: the code from the preview.',
            ];
        }
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
        ];
        if ($this->required !== []) {
            $schema['required'] = $this->required;
        }
        return $schema;
    }
}
