<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Fails by running past its retryUntil; succeeds once fixed, if the deadline was renewed. */
class DeadlineJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $secret = '', public int $sleepMs = 0)
    {
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addSeconds(is_file(storage_path('app/e2e-fixed')) ? 60 : 1);
    }

    public function handle(): void
    {
        if (! is_file(storage_path('app/e2e-fixed'))) {
            sleep(2);

            throw new \DomainException('too late ' . $this->secret);
        }

        file_put_contents(storage_path('app/e2e-ran.log'), class_basename($this) . "\n", FILE_APPEND);
    }
}
