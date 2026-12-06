<?php

declare(strict_types=1);

/*
 * Test-only: exercises DatagramSender on Linux inside a php:cli container (see linux-sender.sh).
 * No Laravel, but Laravel-style error handling: every warning/notice becomes an exception, so a
 * leaked warning fails the run. Prints "ok:"/"FAIL:" lines, exits 1 on any failure.
 */

require '/pkg/src/Protocol.php';
require '/pkg/src/Transport/DatagramSender.php';

use Depfloy\Queue\Transport\DatagramSender;

set_error_handler(static function (int $no, string $msg): bool {
    throw new ErrorException($msg, 0, $no);
});

$failed = 0;
$count = 20000;
$dir = sys_get_temp_dir() . '/dq-' . getmypid();
mkdir($dir);
$datagram = str_repeat('x', 300);

function check(bool $ok, string $label, int &$failed): void
{
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'ok: ' : 'FAIL: ') . $label . "\n";
}

function run(string $label, string $path, int $count, string $datagram, int &$failed): void
{
    $sender = new DatagramSender($path);
    $start = hrtime(true);

    try {
        for ($i = 0; $i < $count; $i++) {
            $sender->send($datagram);
        }
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL: $label threw " . $e::class . "\n";

        return;
    }

    $us = (hrtime(true) - $start) / 1000 / $count;
    $ok = $us < 100;
    $failed += $ok ? 0 : 1;
    printf("%s: %s %.2f us per send over %d sends\n", $ok ? 'ok' : 'FAIL', $label, $us, $count);
}

// 1. missing
run('socket missing', "$dir/missing.sock", $count, $datagram, $failed);

// 2. refused: a socket file nobody is bound to
$stale = stream_socket_server("udg://$dir/stale.sock", $e1, $e2, STREAM_SERVER_BIND);
fclose($stale);
file_exists("$dir/stale.sock")
    ? run('socket refused (stale file)', "$dir/stale.sock", $count, $datagram, $failed)
    : print("note: stale socket file removed on close, refused case skipped\n");

// 3. full: bound, never read
$server = stream_socket_server("udg://$dir/full.sock", $e1, $e2, STREAM_SERVER_BIND);
run('receiver not reading (buffer full)', "$dir/full.sock", $count, $datagram, $failed);
stream_set_blocking($server, false);
$queued = 0;

while (($d = stream_socket_recvfrom($server, 65536)) !== false && $d !== '') {
    $queued++;
}

$qlen = @file_get_contents('/proc/sys/net/unix/max_dgram_qlen');
echo "info: receiver held $queued of $count datagrams; net.unix.max_dgram_qlen=" . trim((string) $qlen) . "\n";
check($queued < $count, "buffer was full (held $queued < $count)", $failed);

// 4. reading: a fresh receiver gets a burst that fits its queue
$server2 = stream_socket_server("udg://$dir/read.sock", $e1, $e2, STREAM_SERVER_BIND);
$sender = new DatagramSender("$dir/read.sock");

for ($i = 0; $i < 5; $i++) {
    $sender->send('{"n":' . $i . '}');
}

stream_set_blocking($server2, false);
$got = 0;

while (($d = stream_socket_recvfrom($server2, 65536)) !== false && $d !== '') {
    $got++;
}

check($got === 5, "reading receiver got $got of 5", $failed);

// 5. receiver recreated under a live sender
fclose($server2);
@unlink("$dir/read.sock");
$server3 = stream_socket_server("udg://$dir/read.sock", $e1, $e2, STREAM_SERVER_BIND);
$sender->send('{"after":"restart"}');
stream_set_blocking($server3, false);
$d = stream_socket_recvfrom($server3, 65536);
check($d === '{"after":"restart"}', 'sender reconnected to a recreated socket', $failed);

echo 'php ' . PHP_VERSION . ', ' . php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m') . "\n";
exit($failed > 0 ? 1 : 0);
