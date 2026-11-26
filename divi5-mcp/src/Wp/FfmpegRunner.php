<?php
namespace Divi5Mcp\Wp;

use Divi5Mcp\Media\FfmpegCommand;

/** Runs one ffmpeg argument list with a hard time limit (proc_open, no shell, watchdog loop). */
final class FfmpegRunner
{
    /** @var resource|null the ffmpeg process that is running right now */
    private static $proc = null;
    /** @var string[] temporary output files to remove when the request ends */
    private static $files = [];
    /** @var bool */
    private static $registered = false;

    /**
     * Registers (once) a shutdown function: when the request dies or is cut by the PHP time limit while ffmpeg runs, the
     * process is terminated, the temporary files are removed and the conversion lock is released.
     */
    public static function registerCleanup(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        register_shutdown_function([self::class, 'cleanup']);
    }

    /** Adds a temporary file that cleanup() removes. */
    public static function track(string $file): void
    {
        if ($file !== '') {
            self::$files[] = $file;
        }
    }

    /** @internal shutdown function */
    public static function cleanup(): void
    {
        try {
            if (is_resource(self::$proc)) {
                $status = @proc_get_status(self::$proc);
                if (is_array($status) && !empty($status['running'])) {
                    @proc_terminate(self::$proc);
                    usleep(300000);
                    $status = @proc_get_status(self::$proc);
                    if (is_array($status) && !empty($status['running'])) {
                        @proc_terminate(self::$proc, 9);
                    }
                }
                @proc_close(self::$proc);
            }
            self::$proc = null;
            foreach (self::$files as $file) {
                if (is_string($file) && $file !== '' && is_file($file)) {
                    @unlink($file);
                }
            }
            self::$files = [];
            FfmpegLock::release();
        } catch (\Throwable $e) {
            // nothing more can be done at shutdown
        }
    }

    /** True when conversion can be attempted: ffmpeg is present (MediaProbe) and proc_open may be used. */
    public static function available(): bool
    {
        try {
            $disabled = (string) ini_get('disable_functions');
            if (!function_exists('proc_open') || MediaProbe::isDisabled('proc_open', $disabled) || MediaProbe::isDisabled('proc_terminate', $disabled)) {
                return false;
            }
            return !empty(MediaProbe::ffmpeg()['available']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param string[] $argv
     * @return array{ok: bool, timed_out: bool, error: string}
     */
    public static function run(array $argv, int $timeoutSeconds = FfmpegCommand::TIMEOUT_SECONDS): array
    {
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $pipes = [];
        $proc = @proc_open($argv, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return ['ok' => false, 'timed_out' => false, 'error' => 'ffmpeg could not be started'];
        }
        self::$proc = $proc;
        stream_set_blocking($pipes[2], false);
        $stderr = '';
        $start = microtime(true);
        $exit = null;
        $timedOut = false;
        while (true) {
            $chunk = @fread($pipes[2], 4096);
            if (is_string($chunk) && $chunk !== '' && strlen($stderr) < 2000) {
                $stderr .= $chunk;
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exit = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) - $start > $timeoutSeconds) {
                $timedOut = true;
                proc_terminate($proc);
                usleep(500000);
                $status = proc_get_status($proc);
                if ($status['running']) {
                    proc_terminate($proc, 9);
                }
                break;
            }
            usleep(100000);
        }
        @fclose($pipes[2]);
        proc_close($proc);
        self::$proc = null;
        $ok = !$timedOut && $exit === 0;
        return [
            'ok' => $ok,
            'timed_out' => $timedOut,
            'error' => $ok ? '' : ($timedOut ? 'conversion took longer than ' . $timeoutSeconds . ' seconds' : trim(substr($stderr, 0, 200))),
        ];
    }
}
