<?php

declare(strict_types=1);

namespace Depfloy\Queue;

/**
 * Every name shared with the Depfloy queue manager lives here, once.
 */
final class Protocol
{
    /** Wire protocol version (`v`). */
    public const VERSION = 1;

    /** Value of the `runtime` field. */
    public const RUNTIME = 'php';

    /** Version of this package, sent as `layer_version`. */
    public const LAYER_VERSION = '0.2.0';

    /** Console command that prints queue snapshots. */
    public const COMMAND = 'depfloy:queue-stats';

    /** Console command that lists, shows, retries and forgets failed jobs. */
    public const FAILED_COMMAND = 'depfloy:queue-failed';

    /** Page size of the failed jobs list: default and largest. */
    public const FAILED_LIST_DEFAULT = 50;

    public const FAILED_LIST_MAX = 200;

    /** Most jobs one `retry --job` / `forget --job` handles. */
    public const FAILED_BULK_MAX = 1000;

    /** Byte limits of the `show` fields. */
    public const FAILED_MESSAGE_BYTES = 4096;

    public const FAILED_TRACE_BYTES = 65536;

    public const FAILED_PAYLOAD_BYTES = 65536;

    /** Env var holding the unix datagram socket path for job events. */
    public const SOCKET_ENV = 'DEPFLOY_QUEUE_SOCKET';

    /** Env var with extra queues to watch (`conn:queue,...`). */
    public const WATCH_ENV = 'DEPFLOY_QUEUE_WATCH';

    /** Config key the package merges (lets a cached config carry the env values). */
    public const CONFIG_KEY = 'depfloy-queue';

    /** Largest datagram the manager accepts. */
    public const MAX_DATAGRAM_BYTES = 4096;

    /** Longest `job`, `exception`, `queue` and snapshot `reason` value, in characters. */
    public const MAX_NAME_CHARS = 255;

    /** Longest `connection` value, in characters (the platform refuses longer). */
    public const MAX_CONNECTION_CHARS = 64;

    /** Longest snapshot `driver` value, in characters. */
    public const MAX_DRIVER_CHARS = 32;

    /** Longest `layer_version` / `framework_version`, in characters. */
    public const MAX_VERSION_CHARS = 64;

    /**
     * Drivers that keep no countable queue: always `supported:false`, whatever their size
     * methods say (a zero would read as "empty", not "not measurable").
     */
    public const UNCOUNTABLE_DRIVERS = ['sync', 'null', 'discard', 'cloud', 'deferred', 'background'];

    /** After a failed connect, wait this long before trying again (seconds). */
    public const RECONNECT_BACKOFF_SECONDS = 1.0;

    public const OUTCOME_SUCCEEDED = 'succeeded';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_RELEASED = 'released';

    public const OUTCOME_DISCARDED = 'discarded';

    private function __construct()
    {
    }
}
