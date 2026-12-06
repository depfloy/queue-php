<?php

declare(strict_types=1);

namespace Depfloy\Queue\Stats;

use Depfloy\Queue\Protocol;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SqsQueue;
use Illuminate\Queue\SyncQueue;
use Throwable;

/**
 * Reads queue depth through the framework's own queue API.
 *
 * `pendingSize`, `delayedSize`, `reservedSize` and `creationTimeOfOldestPendingJob` are not on
 * the Queue contract, so each is checked per driver. Where they are missing (Laravel 10/11),
 * redis and database are read by LegacySizes; other drivers get a `supported:false` row. Any
 * error yields a `supported:false` row for that queue only. `size()` is never used as `pending`.
 */
final class SnapshotCollector
{
    private const SIZE_METHODS = ['pendingSize', 'delayedSize', 'reservedSize'];

    /**
     * Diagnostics for the caller (stderr), keyed by "connection:queue". Holds one entry per
     * watched queue at most and is overwritten on every collect().
     *
     * @var array<string, string>
     */
    public array $errors = [];

    /**
     * Resolve the watch list: the default connection's default queue, then DEPFLOY_QUEUE_WATCH,
     * then --queues. `name` alone means the default connection; `conn:` alone means that
     * connection's default queue. Order kept, duplicates dropped.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function targets(Application $app, ?string $watch, ?string $option): array
    {
        $config = $app['config'];
        $default = (string) $config->get('queue.default', 'sync');
        $list = [[$default, $this->defaultQueue($app, $default)]];

        foreach ([$watch, $option] as $source) {
            foreach (explode(',', (string) $source) as $item) {
                $item = trim($item);

                if ($item === '') {
                    continue;
                }

                if (str_contains($item, ':')) {
                    [$connection, $queue] = array_map('trim', explode(':', $item, 2));
                    $connection = $connection !== '' ? $connection : $default;
                } else {
                    [$connection, $queue] = [$default, $item];
                }

                $list[] = [$connection, $queue !== '' ? $queue : $this->defaultQueue($app, $connection)];
            }
        }

        $unique = [];

        foreach ($list as [$connection, $queue]) {
            $unique[$connection . ':' . $queue] = [$connection, $queue];
        }

        return array_values($unique);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $targets
     * @return list<array<string, mixed>>
     */
    public function collect(Application $app, array $targets): array
    {
        $this->errors = [];
        $rows = [];

        foreach ($targets as [$connection, $queue]) {
            $rows[] = $this->row($app, $connection, $queue);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Application $app, string $connection, string $queue): array
    {
        $config = $app['config']->get('queue.connections.' . $connection);
        $driver = is_array($config) ? (string) ($config['driver'] ?? 'unknown') : 'unknown';
        // Cut to the protocol's limits here: the platform refuses a whole batch over them.
        $base = [
            'connection' => self::cut($connection, Protocol::MAX_CONNECTION_CHARS),
            'driver' => self::cut($driver !== '' ? $driver : 'unknown', Protocol::MAX_DRIVER_CHARS),
            'queue' => self::cut($queue, Protocol::MAX_NAME_CHARS),
        ];

        if (! is_array($config)) {
            return $base + ['supported' => false, 'reason' => 'connection not configured'];
        }

        if (in_array($driver, Protocol::UNCOUNTABLE_DRIVERS, true)) {
            return $base + ['supported' => false, 'reason' => 'driver has no depth query'];
        }

        try {
            $instance = $app['queue']->connection($connection);

            if ($instance instanceof SyncQueue || $instance instanceof NullQueue) {
                return $base + ['supported' => false, 'reason' => 'driver has no depth query'];
            }

            $sizes = self::sizes($instance, $queue, $config);

            if ($sizes === null) {
                return $base + ['supported' => false, 'reason' => 'this framework version cannot count this driver'];
            }

            $oldestAgeMs = null;

            if ($sizes['pending'] > 0 && is_numeric($sizes['oldest'])) {
                $oldestAgeMs = max(0, (int) round((microtime(true) - (float) $sizes['oldest']) * 1000));
            }

            $row = $base + [
                'pending' => max(0, $sizes['pending']),
                'delayed' => max(0, $sizes['delayed']),
                'reserved' => max(0, $sizes['reserved']),
                'oldest_pending_age_ms' => $oldestAgeMs,
                'supported' => true,
            ];

            if ($instance instanceof SqsQueue) {
                $row['approximate'] = true;
            }

            return $row;
        } catch (Throwable $e) {
            $this->errors[$connection . ':' . $queue] = $e::class . ': ' . $e->getMessage();
            $this->forgetBrokenConnection($app, $driver, $config);

            return $base + ['supported' => false, 'reason' => self::cut(self::reason($e), Protocol::MAX_NAME_CHARS)];
        }
    }

    private static function cut(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    /**
     * The framework's own split counts when it has them (Laravel 12+), otherwise the legacy
     * reader for redis and database, otherwise null.
     *
     * @param  array<string, mixed>  $config
     * @return array{pending: int, delayed: int, reserved: int, oldest: mixed}|null
     */
    private static function sizes(object $instance, string $queue, array $config): ?array
    {
        foreach (self::SIZE_METHODS as $method) {
            if (! method_exists($instance, $method)) {
                return LegacySizes::read($instance, $queue, $config);
            }
        }

        $pending = (int) $instance->pendingSize($queue);

        return [
            'pending' => $pending,
            'delayed' => (int) $instance->delayedSize($queue),
            'reserved' => (int) $instance->reservedSize($queue),
            'oldest' => $pending > 0 && method_exists($instance, 'creationTimeOfOldestPendingJob')
                ? $instance->creationTimeOfOldestPendingJob($queue)
                : null,
        ];
    }

    private function defaultQueue(Application $app, string $connection): string
    {
        $queue = $app['config']->get('queue.connections.' . $connection . '.queue');

        return is_string($queue) && $queue !== '' ? $queue : 'default';
    }

    /**
     * A Redis client that lost its server is not always replaced by the framework; drop it so
     * the next tick connects again.
     *
     * @param  array<string, mixed>  $config
     */
    private function forgetBrokenConnection(Application $app, string $driver, array $config): void
    {
        if ($driver !== 'redis' || ! $app->bound('redis')) {
            return;
        }

        try {
            $app['redis']->purge((string) ($config['connection'] ?? 'default'));
        } catch (Throwable) {
        }
    }

    /**
     * Short, message-free reason: messages can carry hosts or credentials.
     */
    private static function reason(Throwable $e): string
    {
        if ($e instanceof \Error && str_contains($e->getMessage(), 'not found')) {
            return 'driver library not installed';
        }

        return 'error: ' . $e::class;
    }
}
