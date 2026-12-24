<?php

declare(strict_types=1);

namespace Depfloy\Queue\Failed;

use Carbon\CarbonImmutable;
use Depfloy\Queue\Protocol;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Failed\DatabaseFailedJobProvider;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\NullFailedJobProvider;
use Illuminate\Support\Enumerable;
use Throwable;

/**
 * Reads the application's failed job store (`queue.failer`).
 *
 * The two database stores can hold hundreds of thousands of rows, so those are filtered and
 * paged in SQL and only the start of each payload is read. Every other store is read through
 * `all()`, the only listing its interface has.
 */
final class FailedJobStore
{
    /** The payload starts with the uuid and the display name; this much covers both. */
    private const PAYLOAD_HEAD_CHARS = 1024;

    private const SCAN_ROWS = 500;

    /** Exceptions are read whole, a few rows at a time. */
    private const EXCEPTION_ROWS = 10;

    private readonly mixed $provider;

    public function __construct(Application $app)
    {
        $this->provider = $app['queue.failer'];
    }

    /** False for a store that keeps nothing (`queue.failed.driver` null). */
    public function keeps(): bool
    {
        return ! $this->provider instanceof NullFailedJobProvider;
    }

    /**
     * Newest first.
     *
     * @return array{jobs: list<array<string, mixed>>, next: string|null}
     *
     * @throws InvalidCursor
     * @throws StoreCannotBeListed
     */
    public function page(Filter $filter, int $limit, ?string $before): array
    {
        $cursor = $before === null ? null : self::decodeCursor($before);

        return $this->isDatabase()
            ? $this->databasePage($filter, $limit, $cursor)
            : $this->memoryPage($filter, $limit, $cursor);
    }

    /**
     * Ids matching the filter, oldest first.
     *
     * @return list<string>
     */
    public function ids(Filter $filter, int $limit): array
    {
        if ($this->isDatabase()) {
            return array_map(
                fn (object $row): string => (string) $row->public_id,
                $this->scan($filter, $limit, null, 'asc'),
            );
        }

        $jobs = array_reverse($this->filtered($filter));

        return array_map(static fn (object $job): string => (string) $job->id, array_slice($jobs, 0, $limit));
    }

    /**
     * The stored records behind one id: one, except for providers that answer with a collection.
     *
     * @return list<object>
     */
    public function find(string $id): array
    {
        try {
            $found = $this->provider->find($id);
        } catch (QueryException $e) {
            // PostgreSQL refuses a value its id column cannot hold: no such job.
            if (self::isBadValue($e)) {
                return [];
            }

            throw $e;
        }

        if ($found instanceof Enumerable) {
            return array_values($found->all());
        }

        // MySQL compares "12abc" to an integer column as 12.
        return is_object($found) && (string) ($found->id ?? '') === $id ? [$found] : [];
    }

    public function forget(string $id): bool
    {
        return (bool) $this->provider->forget($id);
    }

    /**
     * The fields every listed job has.
     *
     * @return array{id: string, job: string|null, connection: string, queue: string, exception: string|null, failed_at: int|null}
     */
    public static function describe(object $job, ?ExceptionText $exception = null): array
    {
        $exception ??= new ExceptionText((string) $job->exception);

        return [
            'id' => (string) $job->id,
            'job' => self::jobName((string) $job->payload),
            'connection' => self::clip((string) $job->connection, Protocol::MAX_CONNECTION_CHARS),
            'queue' => self::clip((string) $job->queue, Protocol::MAX_NAME_CHARS),
            'exception' => $exception->class === null ? null : self::clip($exception->class, Protocol::MAX_NAME_CHARS),
            'failed_at' => self::timestamp($job),
        ];
    }

    private function isDatabase(): bool
    {
        return $this->provider instanceof DatabaseFailedJobProvider
            || $this->provider instanceof DatabaseUuidFailedJobProvider;
    }

    // ----- database stores -------------------------------------------------------------------

    private function table(): Builder
    {
        // getTable() is protected before Laravel 13.
        return (fn (): Builder => $this->getTable())->call($this->provider);
    }

    /** The column `queue:retry` looks ids up in. */
    private function idColumn(): string
    {
        return $this->provider instanceof DatabaseUuidFailedJobProvider ? 'uuid' : 'id';
    }

    /**
     * @param  array{0: int|string, 1: int|null}|null  $cursor
     * @return array{jobs: list<array<string, mixed>>, next: string|null}
     */
    private function databasePage(Filter $filter, int $limit, ?array $cursor): array
    {
        try {
            $rows = $this->scan($filter, $limit + 1, $cursor[0] ?? null, 'desc');
        } catch (QueryException $e) {
            throw $cursor !== null && self::isBadValue($e) ? new InvalidCursor() : $e;
        }

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $exceptions = [];

        foreach (array_chunk($rows, self::EXCEPTION_ROWS) as $chunk) {
            $texts = $this->table()
                ->whereIn('id', array_map(static fn (object $row): mixed => $row->row_id, $chunk))
                ->get(['id', 'exception']);

            foreach ($texts as $text) {
                $class = (new ExceptionText((string) $text->exception))->class;
                $exceptions[(string) $text->id] = $class === null ? null : self::clip($class, Protocol::MAX_NAME_CHARS);
            }
        }

        return [
            'jobs' => array_map(static fn (object $row): array => [
                'id' => (string) $row->public_id,
                'job' => $row->job,
                'connection' => self::clip((string) $row->connection, Protocol::MAX_CONNECTION_CHARS),
                'queue' => self::clip((string) $row->queue, Protocol::MAX_NAME_CHARS),
                'exception' => $exceptions[(string) $row->row_id] ?? null,
                'failed_at' => self::timestamp($row),
            ], $rows),
            'next' => $more ? self::encodeCursor(end($rows)->row_id, null) : null,
        ];
    }

    /**
     * Matching rows without payload or exception, in id order.
     *
     * @return list<object>
     */
    private function scan(Filter $filter, int $limit, int|string|null $before, string $direction): array
    {
        $found = [];
        $from = $before;

        do {
            $batch = min(self::SCAN_ROWS, $filter->job === null ? $limit - count($found) : self::SCAN_ROWS);
            $query = $this->table();
            $payload = $query->getGrammar()->wrap('payload');
            [$head, $position] = $this->payloadSql($query, $payload);

            $query->select(['id as row_id', $this->idColumn() . ' as public_id', 'connection', 'queue', 'failed_at'])
                ->selectRaw($head . ' as payload_head')
                ->orderBy('id', $direction)
                ->limit($batch);

            if ($from !== null) {
                $query->where('id', $direction === 'desc' ? '<' : '>', $from);
            }

            if ($filter->queue !== null) {
                $query->where('queue', $filter->queue);
            }

            if ($filter->connection !== null) {
                $query->where('connection', $filter->connection);
            }

            if ($filter->since !== null) {
                $query->where('failed_at', '>=', self::moment($filter->since));
            }

            if ($filter->until !== null) {
                // Exclusive end one second later, so columns with fractions still match.
                $query->where('failed_at', '<', self::moment($filter->until + 1));
            }

            if ($filter->job !== null && $position !== null) {
                $query->where(static function (Builder $query) use ($filter, $position): void {
                    foreach (self::needles($filter->job) as $needle) {
                        $query->orWhereRaw($position, [$needle]);
                    }
                });
            }

            $rows = $query->get()->all();

            foreach ($rows as $row) {
                $from = $row->row_id;
                $row->job = $this->rowJobName($row);

                // The SQL match also finds the name inside arguments; the parsed name decides.
                if ($filter->job !== null && $row->job !== $filter->job) {
                    continue;
                }

                $found[] = $row;

                if (count($found) === $limit) {
                    return $found;
                }
            }
        } while (count($rows) === $batch);

        return $found;
    }

    /**
     * @return array{0: string, 1: string|null} the start of the payload, and a condition that is
     *                                           true when the payload contains the bound text
     */
    private function payloadSql(Builder $query, string $payload): array
    {
        $chars = self::PAYLOAD_HEAD_CHARS;

        return match ($query->getConnection()->getDriverName()) {
            'pgsql' => ["substr(cast($payload as text), 1, $chars)", "strpos(cast($payload as text), ?) > 0"],
            'sqlsrv' => ["substring($payload, 1, $chars)", "charindex(?, $payload) > 0"],
            'mysql', 'mariadb', 'sqlite' => ["substr($payload, 1, $chars)", "instr($payload, ?) > 0"],
            default => ["substr($payload, 1, $chars)", null],
        };
    }

    /**
     * The spellings a JSON encoder may have stored the name in, without the closing quote
     * because a listed name may be a cut one.
     *
     * @return list<string>
     */
    private static function needles(string $job): array
    {
        $needles = [];

        foreach ([0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES] as $flags) {
            $needles[] = substr((string) json_encode($job, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 0, -1);
        }

        return array_values(array_unique($needles));
    }

    private function rowJobName(object $row): ?string
    {
        $head = (string) $row->payload_head;
        unset($row->payload_head);

        // Laravel writes {"uuid":"…","displayName":"…", so the first such key is the real one.
        if (preg_match('/^\{(?:"uuid":(?:null|"[^"]*"),)?"displayName":("(?:[^"\\\\]|\\\\.)*")/', $head, $match) === 1) {
            $name = json_decode($match[1]);

            if (is_string($name) && $name !== '') {
                return self::clip($name, Protocol::MAX_NAME_CHARS);
            }
        }

        if (mb_strlen($head) < self::PAYLOAD_HEAD_CHARS) {
            return self::jobName($head);
        }

        // Another key order (a jsonb column, a custom payload): read this one row's payload.
        return self::jobName((string) $this->table()->where('id', $row->row_id)->value('payload'));
    }

    /** `failed_at` holds local time in the application's timezone, without an offset. */
    private static function moment(int $timestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($timestamp, date_default_timezone_get());
    }

    /** SQLSTATE class 22: the value does not fit the column. */
    private static function isBadValue(QueryException $e): bool
    {
        return str_starts_with((string) $e->getCode(), '22');
    }

    // ----- other stores ----------------------------------------------------------------------

    /**
     * @param  array{0: int|string, 1: int|null}|null  $cursor
     * @return array{jobs: list<array<string, mixed>>, next: string|null}
     */
    private function memoryPage(Filter $filter, int $limit, ?array $cursor): array
    {
        $jobs = $this->filtered(new Filter());

        if ($cursor !== null) {
            $jobs = array_slice($jobs, self::resumeAt($jobs, (string) $cursor[0], $cursor[1]));
        }

        $matching = array_values(array_filter($jobs, static fn (object $job): bool => self::matches($job, $filter)));
        $next = $matching[$limit] ?? null;

        return [
            'jobs' => array_map(static fn (object $job): array => self::describe($job), array_slice($matching, 0, $limit)),
            'next' => $next === null ? null : self::encodeCursor((string) $next->id, self::timestamp($next)),
        ];
    }

    /**
     * The cursor names the first job of the page it opens. When that job was retried or deleted
     * meanwhile, the page starts at its second, so a job is repeated rather than skipped.
     *
     * @param  list<object>  $jobs
     */
    private static function resumeAt(array $jobs, string $id, ?int $time): int
    {
        foreach ($jobs as $i => $job) {
            if ((string) $job->id === $id) {
                return $i;
            }
        }

        foreach ($jobs as $i => $job) {
            if ($time !== null && (self::timestamp($job) ?? 0) <= $time) {
                return $i;
            }
        }

        return count($jobs);
    }

    /**
     * @return list<object> newest first
     */
    private function filtered(Filter $filter): array
    {
        if (! $this->provider instanceof FailedJobProviderInterface) {
            throw new StoreCannotBeListed();
        }

        try {
            $jobs = $this->provider->all();
        } catch (\LogicException) {
            // BadMethodCallException and friends: a custom store that does not implement all().
            throw new StoreCannotBeListed();
        }

        if (! is_iterable($jobs)) {
            throw new StoreCannotBeListed();
        }

        $kept = [];

        foreach ($jobs as $job) {
            $job = (object) $job;

            if (isset($job->id, $job->connection, $job->queue, $job->payload) && self::matches($job, $filter)) {
                $job->exception ??= '';
                $kept[] = $job;
            }
        }

        // Stable, so jobs of the same second keep the store's own order.
        usort($kept, static fn (object $a, object $b): int => self::timestamp($b) <=> self::timestamp($a));

        return $kept;
    }

    private static function matches(object $job, Filter $filter): bool
    {
        $time = self::timestamp($job) ?? 0;

        return ($filter->queue === null || $filter->queue === (string) $job->queue)
            && ($filter->connection === null || $filter->connection === (string) $job->connection)
            && ($filter->since === null || $time >= $filter->since)
            && ($filter->until === null || $time <= $filter->until)
            && ($filter->job === null || $filter->job === self::jobName((string) $job->payload));
    }

    // ----- shared ----------------------------------------------------------------------------

    private static function jobName(string $payload): ?string
    {
        $decoded = json_decode($payload, true);

        foreach (['displayName', 'job'] as $key) {
            if (is_array($decoded) && is_string($decoded[$key] ?? null) && $decoded[$key] !== '') {
                return self::clip($decoded[$key], Protocol::MAX_NAME_CHARS);
            }
        }

        return null;
    }

    private static function timestamp(object $job): ?int
    {
        if (is_int($job->failed_at_timestamp ?? null)) {
            return $job->failed_at_timestamp;
        }

        try {
            return empty($job->failed_at)
                ? null
                : max(0, CarbonImmutable::parse($job->failed_at, date_default_timezone_get())->getTimestamp());
        } catch (Throwable) {
            return null;
        }
    }

    private static function clip(string $value, int $chars): string
    {
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, $chars, 'UTF-8');
    }

    private static function encodeCursor(int|string $id, ?int $time): string
    {
        return rtrim(strtr(base64_encode((string) json_encode([$id, $time])), '+/', '-_'), '=');
    }

    /**
     * @return array{0: int|string, 1: int|null}
     */
    private static function decodeCursor(string $cursor): array
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $value = $json === false ? null : json_decode($json, true);

        if (! is_array($value) || count($value) !== 2 || ! array_is_list($value)
            || ! (is_int($value[0]) || is_string($value[0])) || ! (is_int($value[1]) || $value[1] === null)) {
            throw new InvalidCursor();
        }

        return $value;
    }
}
