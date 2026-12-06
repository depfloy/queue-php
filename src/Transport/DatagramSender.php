<?php

declare(strict_types=1);

namespace Depfloy\Queue\Transport;

use Depfloy\Queue\Protocol;
use Throwable;

/**
 * Best-effort, non-blocking sender for unix datagrams.
 *
 * Uses the `udg://` stream transport so ext-sockets is not required. Every failure (socket
 * missing, refused, receive buffer full, path too long) drops the datagram without a warning,
 * an exception or a log line. One handle per process; it is replaced when a send fails so a
 * receiver that recreated its socket is picked up on the next send.
 */
final class DatagramSender
{
    /** @var resource|null */
    private $handle = null;

    private float $nextConnectAt = 0.0;

    public function __construct(private readonly string $path)
    {
    }

    public function send(string $datagram): void
    {
        if ($this->path === '' || strlen($datagram) > Protocol::MAX_DATAGRAM_BYTES) {
            return;
        }

        // Laravel turns warnings and notices into exceptions; a send failure must not.
        set_error_handler(static fn (): bool => true);

        try {
            if ($this->handle !== null && $this->write($datagram)) {
                return;
            }

            // No handle yet, or the cached one failed (receiver gone, recreated, or full).
            $this->close();

            if (microtime(true) < $this->nextConnectAt) {
                return;
            }

            $handle = stream_socket_client('udg://' . $this->path, $errorCode, $errorMessage, 0);

            if ($handle === false) {
                $this->nextConnectAt = microtime(true) + Protocol::RECONNECT_BACKOFF_SECONDS;

                return;
            }

            stream_set_blocking($handle, false);
            $this->handle = $handle;
            $this->write($datagram);
        } catch (Throwable) {
            $this->close();
        } finally {
            restore_error_handler();
        }
    }

    private function write(string $datagram): bool
    {
        $written = fwrite($this->handle, $datagram);

        return $written === strlen($datagram);
    }

    private function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        set_error_handler(static fn (): bool => true);

        try {
            $this->close();
        } catch (Throwable) {
        } finally {
            restore_error_handler();
        }
    }
}
