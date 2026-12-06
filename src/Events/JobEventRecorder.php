<?php

declare(strict_types=1);

namespace Depfloy\Queue\Events;

use Depfloy\Queue\Protocol;
use Depfloy\Queue\Transport\DatagramSender;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\Jobs\SyncJob;
use Throwable;
use WeakMap;

/**
 * Turns the framework's job events into exactly one datagram per finished attempt.
 *
 * Start: JobProcessing. End: the first of JobProcessed, JobExceptionOccurred or JobTimedOut.
 * JobFailed only records the exception class, because it is always followed by one of the
 * end events (JobProcessed after `$this->fail()`, JobExceptionOccurred after a throw,
 * JobTimedOut after a timeout).
 *
 * Attempt state lives in a WeakMap keyed by the job object, so a job that runs another job
 * synchronously keeps both apart, and nothing outlives the job object.
 *
 * Every public method swallows all errors: monitoring must never fail or delay a job.
 */
final class JobEventRecorder
{
    /** @var WeakMap<object, array{started_ns: int, started_at: float, exception: ?string}> */
    private WeakMap $attempts;

    public function __construct(private readonly DatagramSender $sender)
    {
        $this->attempts = new WeakMap();
    }

    public function processing(JobProcessing $event): void
    {
        try {
            if ($event->job instanceof SyncJob) {
                return;
            }

            if (function_exists('memory_reset_peak_usage')) {
                memory_reset_peak_usage();
            }

            $this->attempts[$event->job] = [
                'started_ns' => hrtime(true),
                'started_at' => microtime(true),
                'exception' => null,
            ];
        } catch (Throwable) {
        }
    }

    public function failed(JobFailed $event): void
    {
        try {
            if (isset($this->attempts[$event->job])) {
                $state = $this->attempts[$event->job];
                $state['exception'] = $event->exception::class;
                $this->attempts[$event->job] = $state;
            }
        } catch (Throwable) {
        }
    }

    public function processed(JobProcessed $event): void
    {
        try {
            $job = $event->job;
            $outcome = match (true) {
                $job->hasFailed() => Protocol::OUTCOME_FAILED,
                $job->isReleased() => Protocol::OUTCOME_RELEASED,
                default => Protocol::OUTCOME_SUCCEEDED,
            };
            $this->finish($event->connectionName, $job, $outcome, null);
        } catch (Throwable) {
        }
    }

    public function exceptionOccurred(JobExceptionOccurred $event): void
    {
        try {
            $job = $event->job;
            // The worker releases the job after this event unless it failed or was deleted.
            $outcome = match (true) {
                $job->hasFailed() => Protocol::OUTCOME_FAILED,
                $job->isDeleted() && ! $job->isReleased() => Protocol::OUTCOME_DISCARDED,
                default => Protocol::OUTCOME_RELEASED,
            };
            $this->finish($event->connectionName, $job, $outcome, $event->exception::class);
        } catch (Throwable) {
        }
    }

    public function timedOut(JobTimedOut $event): void
    {
        try {
            // The worker exits right after this event. A job that did not fail here stays
            // reserved and runs again after `retry_after`.
            $job = $event->job;
            $outcome = $job->hasFailed() ? Protocol::OUTCOME_FAILED : Protocol::OUTCOME_RELEASED;
            $this->finish($event->connectionName, $job, $outcome, null);
        } catch (Throwable) {
        }
    }

    private function finish(string $connection, Job $job, string $outcome, ?string $exception): void
    {
        if (! isset($this->attempts[$job])) {
            return;
        }

        $state = $this->attempts[$job];
        unset($this->attempts[$job]);

        $durationMs = intdiv(max(0, hrtime(true) - $state['started_ns']), 1_000_000);
        $exception ??= $state['exception'];

        if ($outcome === Protocol::OUTCOME_SUCCEEDED) {
            $exception = null;
        }

        $event = [
            'v' => Protocol::VERSION,
            'type' => 'job',
            'ts' => time(),
            'runtime' => Protocol::RUNTIME,
            'connection' => self::cut($connection !== '' ? $connection : 'default', Protocol::MAX_CONNECTION_CHARS),
            'queue' => self::cut($this->queueName($connection, $job)),
            'job' => self::cut($this->jobName($job)),
            'outcome' => $outcome,
            'duration_ms' => $durationMs,
            'attempt' => max(1, (int) $job->attempts()),
            'wait_ms' => $this->waitMs($job, $state['started_at']),
            'memory_peak_bytes' => memory_get_peak_usage(),
            'exception' => $exception !== null ? self::cut($exception) : null,
            'pid' => getmypid() ?: 1,
        ];

        $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($json !== false) {
            $this->sender->send($json);
        }
    }

    private function jobName(Job $job): string
    {
        try {
            $name = method_exists($job, 'resolveName') ? $job->resolveName() : $job->getName();
        } catch (Throwable) {
            $name = null;
        }

        return is_string($name) && $name !== '' ? $name : 'unknown';
    }

    private function queueName(string $connection, Job $job): string
    {
        $queue = (string) $job->getQueue();

        if ($job instanceof SqsJob && str_contains($queue, '/')) {
            // SQS jobs carry the queue URL; the snapshot row uses the configured name.
            $queue = substr($queue, strrpos($queue, '/') + 1);
            $suffix = (string) (config('queue.connections.' . $connection . '.suffix') ?? '');
            $fifo = str_ends_with($queue, '.fifo');
            $base = $fifo ? substr($queue, 0, -5) : $queue;

            if ($suffix !== '' && str_ends_with($base, $suffix)) {
                $queue = substr($base, 0, -strlen($suffix)) . ($fifo ? '.fifo' : '');
            }
        }

        return $queue !== '' ? $queue : 'default';
    }

    /**
     * Time from "became available" to "started", only where the framework says when that was:
     * the database record's available_at, or createdAt + delay on a first attempt.
     * Both are whole seconds, so the value is accurate to about one second.
     */
    private function waitMs(Job $job, float $startedAt): ?int
    {
        try {
            $availableAt = $this->availableAt($job);
        } catch (Throwable) {
            return null;
        }

        if (! is_numeric($availableAt)) {
            return null;
        }

        return max(0, (int) round(($startedAt - (float) $availableAt) * 1000));
    }

    private function availableAt(Job $job): int|float|string|null
    {
        $availableAt = null;

        if ($job instanceof DatabaseJob) {
            $availableAt = $job->getJobRecord()->available_at ?? null;
        } elseif ((int) $job->attempts() === 1) {
            $payload = $job->payload();

            if (is_int($payload['createdAt'] ?? null) && array_key_exists('delay', $payload)) {
                $availableAt = $payload['createdAt'] + (int) ($payload['delay'] ?? 0);
            }
        }

        return $availableAt;
    }

    private static function cut(string $value, int $max = Protocol::MAX_NAME_CHARS): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }
}
