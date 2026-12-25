<?php

declare(strict_types=1);

namespace Depfloy\Queue;

use Depfloy\Queue\Console\QueueFailedCommand;
use Depfloy\Queue\Console\QueueStatsCommand;
use Depfloy\Queue\Events\JobEventRecorder;
use Depfloy\Queue\Stats\SnapshotCollector;
use Depfloy\Queue\Transport\DatagramSender;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\ServiceProvider;

final class QueueServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/' . Protocol::CONFIG_KEY . '.php', Protocol::CONFIG_KEY);
        $this->app->bind(SnapshotCollector::class);
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([QueueStatsCommand::class, QueueFailedCommand::class]);

        $socket = $this->socketPath();

        // No socket configured: register nothing, so workers pay nothing.
        if ($socket === '') {
            return;
        }

        $recorder = new JobEventRecorder(new DatagramSender($socket));
        $events = $this->app['events'];

        $events->listen(JobProcessing::class, [$recorder, 'processing']);
        $events->listen(JobFailed::class, [$recorder, 'failed']);
        $events->listen(JobProcessed::class, [$recorder, 'processed']);
        $events->listen(JobExceptionOccurred::class, [$recorder, 'exceptionOccurred']);

        if (class_exists(JobTimedOut::class)) {
            $events->listen(JobTimedOut::class, [$recorder, 'timedOut']);
        }
    }

    /**
     * The real process environment wins (the manager exports it); the merged config covers a
     * value that only exists in `.env` after `config:cache`.
     */
    private function socketPath(): string
    {
        $env = getenv(Protocol::SOCKET_ENV);

        if (is_string($env) && $env !== '') {
            return $env;
        }

        $configured = $this->app['config']->get(Protocol::CONFIG_KEY . '.socket');

        return is_string($configured) ? $configured : '';
    }
}
