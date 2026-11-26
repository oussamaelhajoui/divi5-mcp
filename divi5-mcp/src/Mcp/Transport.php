<?php
namespace Divi5Mcp\Mcp;

use Divi5Mcp\Guard\CallObserver;
use Divi5Mcp\Guard\Confirmation;
use Divi5Mcp\Guard\Guard;
use Divi5Mcp\Guard\RateLimiter;

final class Transport
{
    /** Newest first; the first entry is offered when the client asks for an unknown version. */
    const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /** @var ToolRegistry */
    private $registry;
    /** @var Guard */
    private $guard;
    /** @var array */
    private $serverInfo;
    /** @var Confirmation|null */
    private $confirmation;
    /** @var CallObserver|null */
    private $observer;
    /** @var RateLimiter|null */
    private $limiter;
    /** @var int */
    private $dangerousPerHour;

    const DANGEROUS_PER_HOUR = 20;

    /**
     * @param Confirmation|null $confirmation Without it dangerous tools are refused (fail closed).
     * @param CallObserver|null $observer Told about write and dangerous calls (audit log); its failures are ignored.
     * @param RateLimiter|null $limiter Counts dangerous calls; without it dangerous tools are refused (fail closed).
     */
    public function __construct(
        ToolRegistry $registry,
        Guard $guard,
        array $serverInfo,
        ?Confirmation $confirmation = null,
        ?CallObserver $observer = null,
        ?RateLimiter $limiter = null,
        int $dangerousPerHour = self::DANGEROUS_PER_HOUR
    ) {
        $this->registry = $registry;
        $this->guard = $guard;
        $this->serverInfo = $serverInfo;
        $this->confirmation = $confirmation;
        $this->observer = $observer;
        $this->limiter = $limiter;
        $this->dangerousPerHour = $dangerousPerHour;
    }

    public static function parseError(): array
    {
        return self::error(null, -32700, 'Parse error: request body is not valid JSON; the call was probably cut off; send a smaller layout, one section per call (create_page with the first section, then insert_module per section).');
    }

    /**
     * @param mixed $message Decoded JSON body (json_decode with assoc = true).
     * @param mixed $rawMessage The same body decoded WITHOUT assoc (objects stay \stdClass, so [] and {} can be told
     *                          apart); optional. Its params.arguments reaches tool handlers as the second argument.
     * @return array|null JSON-RPC response, or null when the message is a notification.
     */
    public function handle($message, $rawMessage = null): ?array
    {
        if (
            !is_array($message)
            || ($message['jsonrpc'] ?? null) !== '2.0'
            || !is_string($message['method'] ?? null)
        ) {
            return self::error(null, -32600, 'Invalid Request: expected a single JSON-RPC 2.0 message.');
        }

        if (!array_key_exists('id', $message)) {
            return null;
        }

        $id = $message['id'];
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

        switch ($message['method']) {
            case 'initialize':
                return self::result($id, $this->initialize($params));
            case 'ping':
                return self::result($id, new \stdClass());
            case 'tools/list':
                return self::result($id, ['tools' => $this->listTools()]);
            case 'tools/call':
                return $this->callTool($id, $params, self::rawArguments($rawMessage));
        }

        return self::error($id, -32601, 'Method not found: ' . $message['method']);
    }

    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $version = in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0];

        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => $this->serverInfo,
        ];
    }

    private function listTools(): array
    {
        $tools = [];
        foreach ($this->registry->all() as $tool) {
            if (!$this->guard->allows($tool)) {
                continue;
            }
            $tools[] = [
                'name' => $tool->name,
                'description' => $tool->description,
                'inputSchema' => $tool->inputSchema(),
            ];
        }
        return $tools;
    }

    private function callTool($id, array $params, ?\stdClass $rawArguments): array
    {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $tool = $this->registry->get($name);
        if ($tool === null) {
            return self::error($id, -32602, 'Unknown tool: ' . $name);
        }

        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];
        $started = microtime(true);
        $outcome = 'ok';
        $code = null;
        if ($tool->risk === Tool::RISK_DANGEROUS) {
            $code = $arguments[Confirmation::ARGUMENT] ?? null;
            unset($arguments[Confirmation::ARGUMENT]);
            if ($rawArguments !== null && property_exists($rawArguments, Confirmation::ARGUMENT)) {
                $rawArguments = clone $rawArguments;
                unset($rawArguments->{Confirmation::ARGUMENT});
            }
        }

        $rowId = null;
        $notices = [];
        try {
            try {
                $this->guard->check($tool);
                if ($tool->risk === Tool::RISK_DANGEROUS) {
                    if ($this->confirmation === null || $this->limiter === null) {
                        throw new ToolException(sprintf('Tool "%s" is dangerous and needs a confirmation step, which is not available in this request; nothing was done.', $tool->name));
                    }
                    if ($this->limiter->hit() > $this->dangerousPerHour) {
                        $outcome = 'rate_limited';
                        throw new ToolException(sprintf(
                            'Refused: more than %d calls of dangerous tools by this user in the current hour (previews and confirmations count). Nothing was done; try again next hour.',
                            $this->dangerousPerHour
                        ));
                    }
                    if ($code !== null && $code !== '') {
                        $this->confirmation->redeem($tool->name, $tool->confirmationArguments($arguments), $code);
                    }
                }
            } catch (ToolException $e) {
                if ($outcome === 'ok') {
                    $outcome = 'refused';
                }
                throw $e;
            }
            if ($tool->risk === Tool::RISK_DANGEROUS && ($code === null || $code === '')) {
                $outcome = 'preview';
                $output = $this->preview($tool, $arguments, $rawArguments);
            } else {
                if ($tool->audited($arguments)) {
                    $rowId = $this->observeStart($tool, $arguments, $started);
                }
                $collector = new PhpNoticeCollector();
                $collector->start();
                try {
                    $output = call_user_func($tool->handler, $arguments, $rawArguments);
                } finally {
                    $notices = $collector->stop();
                }
                $output = PhpNoticeCollector::attach($output, $notices);
            }
        } catch (ToolException $e) {
            $final = $outcome === 'ok' ? 'error' : ($outcome === 'preview' ? 'refused' : $outcome);
            $this->observe($tool, $arguments, $final, $e->getMessage(), $started, $rowId);
            return self::result($id, self::toolResult(PhpNoticeCollector::attach($e->getMessage(), $notices), true));
        } catch (\Throwable $e) {
            $message = PhpNoticeCollector::attach(sprintf('Internal error in tool "%s": %s', $tool->name, $e->getMessage()), $notices);
            $this->observe($tool, $arguments, 'error', $message, $started, $rowId);
            return self::result($id, self::toolResult($message, true));
        }
        $this->observe($tool, $arguments, $outcome, '', $started, $rowId);

        if (is_string($output)) {
            if (preg_match('//u', $output) !== 1) {
                // Invalid UTF-8 (e.g. a substr() cut through a multibyte character) would make the
                // encoding of the whole response fail, so replace the bad bytes with U+FFFD.
                $output = json_decode(json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE), true);
            }
            return self::result($id, self::toolResult($output, false));
        }

        $text = json_encode(
            $output,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($text === false) {
            return self::result($id, self::toolResult(sprintf(
                'Tool "%s" returned data that cannot be encoded as JSON: %s',
                $tool->name,
                json_last_error_msg()
            ), true));
        }

        return self::result($id, self::toolResult($text, false));
    }

    /** First call of a dangerous tool: the preview plus a fresh confirmation code; the handler does not run. */
    private function preview(Tool $tool, array $arguments, ?\stdClass $rawArguments): array
    {
        if ($tool->preview !== null) {
            $details = call_user_func($tool->preview, $arguments, $rawArguments);
            $details = is_array($details) ? $details : ['summary' => (string) $details];
        } else {
            $details = [
                'summary' => sprintf('Run the dangerous tool "%s" with the arguments below.', $tool->name),
                'arguments' => $arguments === [] ? new \stdClass() : $arguments,
            ];
        }
        $summary = isset($details['summary']) && is_string($details['summary']) && $details['summary'] !== ''
            ? $details['summary']
            : sprintf('Run the dangerous tool "%s".', $tool->name);
        unset($details['summary']);

        $issued = $this->confirmation->issue($tool->name, $tool->confirmationArguments($arguments));
        return [
            'requires_confirmation' => true,
            'preview' => array_merge(['summary' => Confirmation::PREFIX . $summary], $details),
            'confirmation_code' => $issued['confirmation_code'],
            'expires_at' => $issued['expires_at'],
            'next_step' => sprintf(
                'Nothing has been changed. Show this preview to the user and wait for their go-ahead in the chat; only then call "%s" again with exactly the same arguments plus "confirmation_code". The code is a second step against accidental changes (single use, 10 minutes).',
                $tool->name
            ),
        ];
    }

    private function event(Tool $tool, array $arguments, string $outcome, string $message, float $started): array
    {
        return [
            'tool' => $tool->name,
            'group' => $tool->group,
            'risk' => $tool->risk,
            'arguments' => $arguments,
            'outcome' => $outcome,
            'message' => $message,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    private function observeStart(Tool $tool, array $arguments, float $started): ?int
    {
        if ($this->observer === null) {
            return null;
        }
        try {
            return $this->observer->started($this->event($tool, $arguments, 'started', '', $started));
        } catch (\Throwable $e) {
            return null; // Logging must never break a tool call.
        }
    }

    private function observe(Tool $tool, array $arguments, string $outcome, string $message, float $started, ?int $rowId = null): void
    {
        if ($this->observer === null || ($rowId === null && !$tool->audited($arguments))) {
            return;
        }
        try {
            $this->observer->finished($rowId, $this->event($tool, $arguments, $outcome, $message, $started));
        } catch (\Throwable $e) {
            // Logging must never break a tool call.
        }
    }

    /** params.arguments of an object-decoded message, or null when it is not an object. */
    private static function rawArguments($rawMessage): ?\stdClass
    {
        if (!($rawMessage instanceof \stdClass) || !isset($rawMessage->params) || !($rawMessage->params instanceof \stdClass)) {
            return null;
        }
        $arguments = isset($rawMessage->params->arguments) ? $rawMessage->params->arguments : null;
        return $arguments instanceof \stdClass ? $arguments : null;
    }

    private static function toolResult(string $text, bool $isError): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => $isError,
        ];
    }

    private static function result($id, $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private static function error($id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
