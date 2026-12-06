<?php

declare(strict_types=1);

namespace Depfloy\Queue\Stats;

use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;

/**
 * Split counts for Laravel versions whose queue classes have no `pendingSize()` etc.
 * (Laravel 10 and 11). Reads the same keys and columns the framework itself uses, through the
 * queue's own connection. Covers redis and database only; anything else returns null.
 */
final class LegacySizes
{
    /**
     * @param  array<string, mixed>  $config  the queue connection's config
     * @return array{pending: int, delayed: int, reserved: int, oldest: int|null}|null
     */
    public static function read(object $instance, string $queue, array $config): ?array
    {
        if ($instance instanceof RedisQueue) {
            return self::redis($instance, $queue);
        }

        if ($instance instanceof DatabaseQueue) {
            return self::database($instance, $queue, $config);
        }

        return null;
    }

    /**
     * @return array{pending: int, delayed: int, reserved: int, oldest: int|null}
     */
    private static function redis(RedisQueue $instance, string $queue): array
    {
        $redis = $instance->getConnection();
        $key = $instance->getQueue($queue);
        $first = $redis->lindex($key, 0);
        $decoded = is_string($first) ? json_decode($first, true) : null;

        return [
            'pending' => (int) $redis->llen($key),
            'delayed' => (int) $redis->zcard($key . ':delayed'),
            'reserved' => (int) $redis->zcard($key . ':reserved'),
            'oldest' => is_array($decoded) && is_int($decoded['createdAt'] ?? null) ? $decoded['createdAt'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{pending: int, delayed: int, reserved: int, oldest: int|null}
     */
    private static function database(DatabaseQueue $instance, string $queue, array $config): array
    {
        $table = (string) ($config['table'] ?? 'jobs');
        $name = $instance->getQueue($queue);
        $now = time();
        $query = fn () => $instance->getDatabase()->table($table)->where('queue', $name);
        $oldest = $query()->whereNull('reserved_at')->where('available_at', '<=', $now)->min('available_at');

        return [
            'pending' => (int) $query()->whereNull('reserved_at')->where('available_at', '<=', $now)->count(),
            'delayed' => (int) $query()->whereNull('reserved_at')->where('available_at', '>', $now)->count(),
            'reserved' => (int) $query()->whereNotNull('reserved_at')->count(),
            'oldest' => is_numeric($oldest) ? (int) $oldest : null,
        ];
    }
}
