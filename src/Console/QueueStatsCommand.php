<?php

declare(strict_types=1);

namespace Depfloy\Queue\Console;

use Depfloy\Queue\Protocol;
use Depfloy\Queue\Stats\SnapshotCollector;
use Illuminate\Console\Command;
use Throwable;

/**
 * Prints queue snapshots as JSON lines on stdout (wire protocol section 1).
 * stdout carries protocol lines only; diagnostics go to stderr.
 */
final class QueueStatsCommand extends Command
{
    protected $signature = Protocol::COMMAND
        . ' {--once : Print one snapshot and exit}'
        . ' {--interval= : Print a snapshot every N seconds until SIGTERM/SIGINT}'
        . ' {--queues= : Extra queues to watch, conn:queue,conn:queue}';

    protected $description = 'Print queue sizes as JSON lines for the Depfloy queue manager';

    private bool $stopping = false;

    public function handle(SnapshotCollector $collector): int
    {
        $interval = $this->option('interval');
        $once = (bool) $this->option('once') || $interval === null;

        if (! $once && (! is_numeric($interval) || (int) $interval < 1)) {
            fwrite(STDERR, '--interval must be a whole number of seconds >= 1' . PHP_EOL);

            return self::FAILURE;
        }

        $watch = $this->laravel['config']->get(Protocol::CONFIG_KEY . '.watch');
        $env = getenv(Protocol::WATCH_ENV);
        $targets = $collector->targets(
            $this->laravel,
            is_string($env) && $env !== '' ? $env : (is_string($watch) ? $watch : null),
            $this->option('queues'),
        );

        if ($once) {
            $this->tick($collector, $targets, []);

            return self::SUCCESS;
        }

        $this->trapSignals();
        $seconds = (int) $interval;
        $reported = [];
        $next = microtime(true);

        while (! $this->stopping) {
            $reported = $this->tick($collector, $targets, $reported);
            $next += $seconds;

            // Skip ticks we already missed instead of printing a burst.
            while ($next <= microtime(true)) {
                $next += $seconds;
            }

            while (! $this->stopping && microtime(true) < $next) {
                usleep((int) min(100_000, max(1_000, ($next - microtime(true)) * 1_000_000)));
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $targets
     * @param  array<string, string>  $reported  errors already written to stderr
     * @return array<string, string>
     */
    private function tick(SnapshotCollector $collector, array $targets, array $reported): array
    {
        try {
            $rows = $collector->collect($this->laravel, $targets);
        } catch (Throwable $e) {
            fwrite(STDERR, 'snapshot failed: ' . $e::class . ': ' . $e->getMessage() . PHP_EOL);
            $rows = [];
        }

        // Each distinct error once, so a broken queue does not flood stderr every tick.
        foreach ($collector->errors as $key => $message) {
            if (($reported[$key] ?? null) !== $message) {
                fwrite(STDERR, $key . ': ' . $message . PHP_EOL);
            }
        }

        $line = json_encode([
            'v' => Protocol::VERSION,
            'type' => 'snapshot',
            'ts' => time(),
            'runtime' => Protocol::RUNTIME,
            'layer_version' => Protocol::LAYER_VERSION,
            'framework_version' => mb_substr((string) $this->laravel->version(), 0, Protocol::MAX_VERSION_CHARS),
            'queues' => $rows,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($line !== false) {
            fwrite(STDOUT, $line . "\n");
            fflush(STDOUT);
        }

        return $collector->errors;
    }

    private function trapSignals(): void
    {
        if (! extension_loaded('pcntl')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }
    }
}
