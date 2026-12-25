<?php

declare(strict_types=1);

namespace Depfloy\Queue\Console;

use Depfloy\Queue\Failed\ExceptionText;
use Depfloy\Queue\Failed\FailedJobStore;
use Depfloy\Queue\Failed\Filter;
use Depfloy\Queue\Failed\InvalidCursor;
use Depfloy\Queue\Failed\JobRetrier;
use Depfloy\Queue\Failed\StoreCannotBeListed;
use Depfloy\Queue\Protocol;
use Illuminate\Console\Command;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Lists, shows, retries and forgets failed jobs. Prints one JSON line on stdout
 * (protocol/failed-v1.schema.json). stderr gets exception class names only: messages of
 * database exceptions carry hosts and SQL.
 */
final class QueueFailedCommand extends Command
{
    protected $signature = Protocol::FAILED_COMMAND
        . ' {action? : list, show, retry or forget}'
        . ' {ids?* : Failed job ids for show, retry and forget}'
        . ' {--limit= : list: jobs per page, 1-200 (default 50)}'
        . ' {--before= : list: the "next" value of the previous page}'
        . ' {--job= : list, retry, forget: only jobs with exactly this name}'
        . ' {--queue= : list: only this queue}'
        . ' {--connection= : list: only this connection}'
        . ' {--since= : list: failed at or after this unix time}'
        . ' {--until= : list: failed at or before this unix time}'
        . ' {--payload : show: include the job payload}';

    protected $description = 'List, show, retry or forget failed jobs as JSON for Depfloy';

    /** Which options each action takes. */
    private const OPTIONS = [
        'list' => ['limit', 'before', 'job', 'queue', 'connection', 'since', 'until'],
        'show' => ['payload'],
        'retry' => ['job'],
        'forget' => ['job'],
    ];

    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (ConsoleException) {
            // An option this command does not have, or one without its value.
            return $this->respondError('invalid arguments');
        }
    }

    public function handle(): int
    {
        $action = $this->argument('action');
        $ids = array_values(array_unique(array_map('strval', (array) $this->argument('ids'))));

        if (! is_string($action) || ! isset(self::OPTIONS[$action]) || in_array('', $ids, true)) {
            return $this->respondError('invalid arguments');
        }

        $given = [];

        foreach (array_unique(array_merge(...array_values(self::OPTIONS))) as $name) {
            $value = $this->option($name);

            if ($value === null || $value === false) {
                // Laravel's option values are optional, so `--job` without one arrives as null.
                if ($this->input->hasParameterOption('--' . $name, true)) {
                    return $this->respondError('invalid arguments');
                }

                continue;
            }

            if (! in_array($name, self::OPTIONS[$action], true)) {
                return $this->respondError('invalid arguments');
            }

            $given[$name] = $value;
        }

        try {
            return match ($action) {
                'list' => $ids === [] ? $this->list($given) : $this->respondError('invalid arguments'),
                'show' => count($ids) === 1 ? $this->show($ids[0], isset($given['payload'])) : $this->respondError('invalid arguments'),
                default => $this->each($action, $ids, $given['job'] ?? null),
            };
        } catch (Throwable $e) {
            $this->diagnose($e);

            return $this->respondError('store unavailable');
        }
    }

    /**
     * @param  array<string, string|bool>  $given
     */
    private function list(array $given): int
    {
        $numbers = [];

        foreach (['limit', 'since', 'until'] as $name) {
            $value = $given[$name] ?? null;

            if ($value !== null && preg_match('/^\d{1,12}$/', (string) $value) !== 1) {
                return $this->respondError('invalid arguments');
            }

            $numbers[$name] = $value === null ? null : (int) $value;
        }

        $limit = $numbers['limit'] ?? Protocol::FAILED_LIST_DEFAULT;

        if ($limit < 1 || $limit > Protocol::FAILED_LIST_MAX) {
            return $this->respondError('invalid arguments');
        }

        // An empty text option means "any", so a caller may pass all of them every time.
        $text = static fn (string $name): ?string => ($given[$name] ?? '') === '' ? null : (string) $given[$name];
        $filter = new Filter($text('job'), $text('queue'), $text('connection'), $numbers['since'], $numbers['until']);

        try {
            $store = new FailedJobStore($this->laravel);

            if (! $store->keeps()) {
                return $this->unsupported('not kept');
            }

            $page = $store->page($filter, $limit, $text('before'));
        } catch (InvalidCursor) {
            return $this->respondError('invalid arguments');
        } catch (StoreCannotBeListed) {
            return $this->unsupported('store cannot be listed');
        } catch (Throwable $e) {
            $this->diagnose($e);

            return $this->unsupported('store unavailable');
        }

        return $this->print([
            'type' => 'failed_jobs',
            'supported' => true,
            'jobs' => $page['jobs'],
            'next' => $page['next'],
        ]);
    }

    private function unsupported(string $reason): int
    {
        return $this->print([
            'type' => 'failed_jobs',
            'supported' => false,
            'reason' => $reason,
            'jobs' => [],
            'next' => null,
        ]);
    }

    private function show(string $id, bool $withPayload): int
    {
        $found = (new FailedJobStore($this->laravel))->find($id);

        if ($found === []) {
            return $this->respondError('not found');
        }

        $exception = new ExceptionText((string) $found[0]->exception);
        $job = FailedJobStore::describe($found[0], $exception) + [
            'message' => self::cut($exception->message, Protocol::FAILED_MESSAGE_BYTES),
            'trace' => self::cut($exception->trace, Protocol::FAILED_TRACE_BYTES),
        ];

        if ($withPayload) {
            $job['payload'] = self::cut((string) $found[0]->payload, Protocol::FAILED_PAYLOAD_BYTES);
        }

        return $this->print(['type' => 'failed_job', 'job' => $job]);
    }

    /**
     * @param  list<string>  $ids
     */
    private function each(string $action, array $ids, ?string $job): int
    {
        // Exactly one kind of target, and an empty --job is not "every job".
        if (($ids === []) === ($job === null) || $job === '') {
            return $this->respondError('invalid arguments');
        }

        $store = new FailedJobStore($this->laravel);
        $more = false;

        if ($job !== null) {
            // Read before the first retry: a job that fails again meanwhile is not picked up twice.
            $ids = $store->keeps() ? $store->ids(new Filter(job: $job), Protocol::FAILED_BULK_MAX + 1) : [];
            $more = count($ids) > Protocol::FAILED_BULK_MAX;
            $ids = array_slice($ids, 0, Protocol::FAILED_BULK_MAX);
        }

        $retrier = $action === 'retry' ? new JobRetrier($this->laravel) : null;
        $done = 0;
        $missing = [];
        $failed = [];

        foreach ($ids as $id) {
            $queued = false;

            try {
                $records = $store->find($id);

                if ($records === []) {
                    $missing[] = $id;

                    continue;
                }

                $error = null;

                foreach ($retrier === null ? [] : $records as $record) {
                    $error = $retrier->push($record);

                    if ($error !== null) {
                        break;
                    }

                    $queued = true;
                }

                if ($error === null) {
                    $store->forget($id);
                    $done++;
                } else {
                    $failed[] = ['id' => $id, 'error' => $error];
                }
            } catch (Throwable $e) {
                // The work already done has to be reported, so one bad id never ends the run.
                $this->diagnose($e);
                $failed[] = ['id' => $id, 'error' => $queued ? 'queued again, but the record could not be deleted' : 'store unavailable'];
            }
        }

        if ($done === 0 && $missing === [] && $failed !== []
            && array_unique(array_column($failed, 'error')) === ['store unavailable']) {
            return $this->respondError('store unavailable');
        }

        return $this->print([
            'type' => 'result',
            'action' => $action,
            'done' => $done,
            'missing' => $missing,
            'failed' => $failed,
        ] + ($more ? ['more' => true] : []));
    }

    private function respondError(string $error): int
    {
        $this->print(['type' => 'error', 'error' => $error]);

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function print(array $body): int
    {
        $line = json_encode(
            ['v' => Protocol::VERSION] + $body,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        fwrite(STDOUT, $line . "\n");
        fflush(STDOUT);

        return self::SUCCESS;
    }

    private function diagnose(Throwable $e): void
    {
        fwrite(STDERR, Protocol::FAILED_COMMAND . ': ' . get_debug_type($e) . PHP_EOL);
    }

    /** Cut to a byte limit without splitting a character. */
    private static function cut(?string $value, int $bytes): ?string
    {
        return $value === null ? null : mb_strcut(mb_scrub($value, 'UTF-8'), 0, $bytes, 'UTF-8');
    }
}
