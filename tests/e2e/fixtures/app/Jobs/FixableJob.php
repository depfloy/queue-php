<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Fails until storage/app/e2e-fixed exists, then records that it ran. */
class FixableJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $secret = '', public int $sleepMs = 0)
    {
    }

    public function handle(): void
    {
        if (! is_file(storage_path('app/e2e-fixed'))) {
            throw new \DomainException('not fixed yet ' . $this->secret);
        }

        file_put_contents(storage_path('app/e2e-ran.log'), class_basename($this) . "\n", FILE_APPEND);
    }
}
