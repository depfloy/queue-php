<?php

declare(strict_types=1);

namespace Depfloy\Queue\Failed;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Console\RetryCommand;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use Throwable;

/**
 * Queues one failed job again with the framework's own `queue:retry` code: the command class is
 * extended (never registered) so that resetting attempts, refreshing `retryUntil` and the queue
 * options stay whatever the installed Laravel version does.
 *
 * `queue:retry` itself is not called because it prints for people, reports an unknown id only
 * as text, and stops the whole run at the first push that throws.
 */
final class JobRetrier extends RetryCommand
{
    public function __construct(Application $app)
    {
        parent::__construct();
        $this->setLaravel($app);
    }

    /**
     * Push the job to its own connection and queue. The caller deletes the record afterwards.
     *
     * @return string|null why it was not queued, never with an exception message
     */
    public function push(object $job): ?string
    {
        // The framework would push the string "null" and then delete the record.
        if (! is_array(json_decode((string) $job->payload, true))) {
            return 'payload cannot be read';
        }

        if (! is_array($this->laravel['config']->get('queue.connections.' . $job->connection))) {
            return 'connection is not configured';
        }

        try {
            $queue = $this->laravel['queue']->connection($job->connection);

            // sync, deferred, background and null: pushRaw() does nothing, the job would vanish.
            if ($queue instanceof SyncQueue || $queue instanceof NullQueue) {
                return 'connection keeps no jobs';
            }

            $this->laravel['events']->dispatch(new JobRetryRequested($job));
            $this->retryJob($job);
        } catch (Throwable $e) {
            return mb_substr('not queued: ' . get_debug_type($e), 0, 255);
        }

        return null;
    }
}
