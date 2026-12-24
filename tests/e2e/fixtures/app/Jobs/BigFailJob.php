<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Message, trace text and payload over the show limits, with multibyte characters. */
class BigFailJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $secret = '', public int $sleepMs = 0)
    {
    }

    public string $padding = '';

    public function handle(): void
    {
        throw new \DomainException(str_repeat('aé', 15_000) . $this->secret);
    }
}
