<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Test-only: pushes fixture jobs. Copied into the throwaway app by run.sh.
 */
class E2ePushCommand extends Command
{
    protected $signature = 'e2e:push {job} {--connection=} {--queue=default} {--count=1} {--delay=0} {--secret=} {--sleep=0}';

    protected $description = 'Push E2E fixture jobs';

    public function handle(): int
    {
        $class = 'App\\Jobs\\' . $this->argument('job');
        $count = (int) $this->option('count');
        $delay = (int) $this->option('delay');

        for ($i = 0; $i < $count; $i++) {
            $job = new $class((string) $this->option('secret'), (int) $this->option('sleep'));
            $job->onConnection($this->option('connection'))->onQueue($this->option('queue'));

            if (property_exists($job, 'padding')) {
                $job->padding = str_repeat('aé', 70_000);
            }

            if ($delay > 0) {
                $job->delay($delay);
            }

            dispatch($job);
        }

        return 0;
    }
}
