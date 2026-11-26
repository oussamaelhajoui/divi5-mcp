<?php
namespace Divi5Mcp\Mcp;

use Divi5Mcp\Site\ErrorLog;

/**
 * Collects the PHP warnings, notices and deprecations raised while one tool handler runs, so the tool result can show
 * them (php_notices). It never swallows an error: the previous handler (if any) still runs and PHP's own logging is
 * kept (the handler returns false). Messages are redacted like get_error_log. Errors silenced with @ are skipped.
 */
final class PhpNoticeCollector
{
    const MAX = 20;

    /** @var array<string, array{level: string, message: string, file: string, line: int, count: int}> */
    private $seen = [];
    /** @var bool */
    private $active = false;
    /** @var string */
    private $root;
    /** @var bool */
    private $chain;

    public function __construct(?string $root = null, bool $chain = true)
    {
        $this->root = $root !== null ? $root : (defined('ABSPATH') ? (string) ABSPATH : '');
        $this->chain = $chain;
    }

    public function start(): void
    {
        $this->seen = [];
        $this->active = true;
        $previous = null;
        $self = $this;
        $previous = set_error_handler(static function ($errno, $errstr, $errfile = '', $errline = 0) use ($self, &$previous) {
            if (!(error_reporting() & $errno)) {
                return false; // silenced with @ or below the reporting level
            }
            $self->record((int) $errno, (string) $errstr, (string) $errfile, (int) $errline);
            if ($self->chains() && is_callable($previous)) {
                return call_user_func($previous, $errno, $errstr, $errfile, $errline);
            }
            return false; // let PHP log it as usual
        });
    }

    /** @return array<int, array{level: string, message: string, file: string, line: int, count: int}> */
    public function stop(): array
    {
        if ($this->active) {
            restore_error_handler();
            $this->active = false;
        }
        return array_values($this->seen);
    }

    public function chains(): bool
    {
        return $this->chain;
    }

    public function record(int $errno, string $message, string $file, int $line): void
    {
        $entry = [
            'level' => ErrorLog::levelOf($errno),
            'message' => ErrorLog::clip(ErrorLog::redact($message, $this->root), 300),
            'file' => $file !== '' ? ErrorLog::redact($file, $this->root) : '',
            'line' => $line,
        ];
        $key = implode('|', $entry);
        if (isset($this->seen[$key])) {
            $this->seen[$key]['count']++;
        } elseif (count($this->seen) < self::MAX) {
            $this->seen[$key] = $entry + ['count' => 1];
        }
    }

    /**
     * Adds the notices to a tool result: an array gets "php_notices", a text gets a trailing paragraph.
     *
     * @param mixed $output
     * @param array<int, array<string, mixed>> $notices
     * @return mixed
     */
    public static function attach($output, array $notices)
    {
        if ($notices === []) {
            return $output;
        }
        if (is_array($output)) {
            $output['php_notices'] = $notices;
            $output['php_notices_note'] = 'PHP raised these warnings or notices while this tool ran (from this plugin, WordPress, the theme or another plugin). Check whether your change caused them; get_error_log shows the full log.';
            return $output;
        }
        if (is_string($output)) {
            return $output . "\n\nphp_notices (raised while this tool ran): " . self::summary($notices);
        }
        return $output;
    }

    /** @param array<int, array<string, mixed>> $notices */
    public static function summary(array $notices): string
    {
        $parts = [];
        foreach ($notices as $n) {
            $parts[] = sprintf('%s: %s%s%s', $n['level'], $n['message'], $n['file'] !== '' ? ' in ' . $n['file'] . ':' . $n['line'] : '', $n['count'] > 1 ? ' (x' . $n['count'] . ')' : '');
        }
        return implode('; ', $parts);
    }
}
