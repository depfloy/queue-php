<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** The stored text does not start with a class name. */
class HostileTextJob implements ShouldQueue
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
        throw new class($this->secret) extends \RuntimeException
        {
            public function __toString(): string
            {
                return $this->getMessage() . ': something';
            }
        };
    }
}
