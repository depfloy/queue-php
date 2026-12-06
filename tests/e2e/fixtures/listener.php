<?php

declare(strict_types=1);

/*
 * Test-only datagram receiver.
 *
 *   php listener.php <socket> <outfile> read   -> append each datagram as one line, flush
 *   php listener.php <socket> <outfile> hold   -> bind, never read (buffer fills), until SIGTERM;
 *                                                 on SIGUSR1 drain everything into <outfile> and exit
 *
 * Uses ext-sockets for SO_RCVBUF; the package itself does not need it.
 */

[$self, $path, $out, $mode] = $argv + [null, null, null, 'read'];

if (file_exists($path)) {
    unlink($path);
}

$sock = socket_create(AF_UNIX, SOCK_DGRAM, 0);

if ($mode === 'read') {
    // Large buffer so bursts in the counting phases do not drop.
    @socket_set_option($sock, SOL_SOCKET, SO_RCVBUF, 4 * 1024 * 1024);
}

if (! socket_bind($sock, $path)) {
    fwrite(STDERR, "bind failed\n");
    exit(1);
}

chmod($path, 0660);
$fh = fopen($out, 'ab');
file_put_contents($out . '.ready', (string) getmypid());

pcntl_async_signals(true);
$stop = false;
$drain = false;
pcntl_signal(SIGTERM, function () use (&$stop) {
    $stop = true;
});
pcntl_signal(SIGUSR1, function () use (&$drain) {
    $drain = true;
});

if ($mode === 'hold') {
    while (! $stop && ! $drain) {
        usleep(50000);
    }

    if ($drain) {
        socket_set_nonblock($sock);

        while (($n = @socket_recv($sock, $buf, 65536, 0)) !== false && $n > 0) {
            fwrite($fh, $buf . "\n");
        }

        fflush($fh);
    }
} else {
    socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 200000]);

    while (! $stop) {
        $n = @socket_recv($sock, $buf, 65536, 0);

        if ($n !== false && $n > 0) {
            fwrite($fh, $buf . "\n");
            fflush($fh);
        }
    }
}

socket_close($sock);
@unlink($path);
exit(0);
