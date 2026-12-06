<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class FlakyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $secret = '', public int $sleepMs = 0)
    {
    }

    public function handle(): void
    {
        if ($this->attempts() === 1) {
            throw new \RuntimeException('flaky first attempt ' . $this->secret);
        }
    }
}
