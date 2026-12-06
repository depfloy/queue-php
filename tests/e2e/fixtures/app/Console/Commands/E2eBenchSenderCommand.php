<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Depfloy\Queue\Transport\DatagramSender;
use Illuminate\Console\Command;

/**
 * Test-only: time DatagramSender::send() in-process. Prints "<microseconds per send>".
 * Copied into the throwaway app by run.sh.
 */
class E2eBenchSenderCommand extends Command
{
    protected $signature = 'e2e:bench-sender {path} {--count=20000}';

    protected $description = 'Measure the cost of one datagram send';

    public function handle(): int
    {
        $count = (int) $this->option('count');
        $sender = new DatagramSender((string) $this->argument('path'));
        $datagram = json_encode([
            'v' => 1, 'type' => 'job', 'ts' => time(), 'runtime' => 'php', 'connection' => 'redis',
            'queue' => 'default', 'job' => 'App\\Jobs\\SendInvoice', 'outcome' => 'succeeded',
            'duration_ms' => 412, 'attempt' => 1, 'wait_ms' => 950, 'memory_peak_bytes' => 48234496,
            'exception' => null, 'pid' => getmypid(),
        ]);

        $start = hrtime(true);

        for ($i = 0; $i < $count; $i++) {
            $sender->send($datagram);
        }

        $this->line(sprintf('%.2f', (hrtime(true) - $start) / 1000 / $count));

        return 0;
    }
}
