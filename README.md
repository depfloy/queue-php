# depfloy/queue

Laravel package that lets the Depfloy queue manager see your queues. It works with the queue
drivers Laravel ships (Redis, database, SQS, beanstalkd) because it reads sizes through
Laravel's own queue classes.

It does three things:

1. Adds the `php artisan depfloy:queue-stats` command, which prints queue sizes as one JSON
   line per snapshot.
2. Inside `queue:work` processes, sends one small message per finished job attempt
   over a local unix datagram socket, if `DEPFLOY_QUEUE_SOCKET` is set.
3. Adds the `php artisan depfloy:queue-failed` command, which lists, shows, retries and forgets
   failed jobs, and answers in JSON.

The format of the first two is the Depfloy Queues wire protocol v1 (revision 3). A JSON Schema for every
line and message is in [`protocol/v1.schema.json`](protocol/v1.schema.json). This file is the
canonical copy; the Go and Rust layers keep byte-identical copies of it.

Names are cut to the protocol's limits before they are sent: connection 64 characters, driver 32,
queue, job, exception class and reason 255, framework version 64.

## Install

```bash
composer require depfloy/queue
```

Nothing to publish or configure. Laravel discovers the package on its own.

Tested on Laravel 10, 11, 12 and 13 (see "Tested versions" for the exact PHP pairs).

## The stats command

```bash
php artisan depfloy:queue-stats --once
php artisan depfloy:queue-stats --interval=5
php artisan depfloy:queue-stats --once --queues=redis:emails,notifications
```

By default it reports the default queue of your default queue connection. Add more with
`--queues` or the `DEPFLOY_QUEUE_WATCH` environment variable, both as
`connection:queue,connection:queue`. A name without a connection uses the default connection.

Each row has `pending`, `delayed` and `reserved` counts and the age of the oldest pending job.
A queue the driver cannot count, or that errors (for example Redis is down), gets
`"supported": false` with a short reason; the other rows are still printed. Error details go to
stderr, never to stdout.

What each driver gives (redis and database are covered by the end-to-end test; beanstalkd and
sqs are read from the framework source and were not run against a real server):

| Driver | pending / delayed / reserved | oldest pending age |
|---|---|---|
| redis | exact | Laravel 12+ only (seconds precision); `null` on 10/11 |
| database | exact | yes, from `available_at` (seconds precision) |
| beanstalkd | yes (`current-jobs-ready` / `-delayed` / `-reserved`; buried jobs are not counted), Laravel 12+ only | no, always `null` |
| sqs | approximate (`ApproximateNumberOf...`, three `GetQueueAttributes` calls per queue per snapshot), marked `"approximate": true`, Laravel 12+ only | no, always `null` |
| sync, null, discard, cloud, deferred, background | not counted (`supported: false`, by driver name) | no |

Laravel 12 and later provide these counts through `pendingSize()`, `delayedSize()`,
`reservedSize()` and `creationTimeOfOldestPendingJob()`. Laravel 10 and 11 do not; there the
package reads the same Redis keys and `jobs` table columns the framework uses, for the redis and
database drivers only. sqs and beanstalkd on Laravel 10/11 report `supported: false`.

## The failed jobs command

```bash
php artisan depfloy:queue-failed list --limit=50 --job='App\Jobs\SendInvoice' --since=1764950400
php artisan depfloy:queue-failed show <id> [--payload]
php artisan depfloy:queue-failed retry <id> <id>
php artisan depfloy:queue-failed forget --job='App\Jobs\SendInvoice'
```

It runs only when someone calls it, and prints one JSON line. The schema is in
[`protocol/failed-v1.schema.json`](protocol/failed-v1.schema.json); the Go and Rust layers keep
byte-identical copies.

- `list` is newest first and takes `--limit` (1-200, default 50), `--before` (the `next` value of
  the previous page), `--job`, `--queue`, `--connection`, `--since` and `--until` (unix seconds,
  inclusive). It gives id, job, connection, queue, exception class and time; never the exception
  message or the payload.
- `show` adds the message (up to 4 KB) and trace (up to 64 KB). The payload (up to 64 KB) comes
  only with `--payload`.
- `retry` does what `queue:retry` does: it resets the attempts, renews `retryUntil`, fires
  `JobRetryRequested`, puts the job on its own connection and queue, then deletes the record. A
  job that cannot be queued keeps its record and is reported in `failed`. Connections that hold
  no jobs (`sync`, `deferred`, `background`, `null`) are refused.
- `--job` with `retry` or `forget` handles up to 1000 jobs per call, oldest first; `"more": true`
  means some are left.
- Ids that do not exist are returned in `missing`. Wrong arguments, an unknown id in `show` and an
  unreachable store print `{"type":"error"}` and exit with 1.

It reads the store set in `queue.failed`. `database` and `database-uuids` are filtered and paged
in SQL. `file` is read whole. `dynamodb` lists the first result page of the framework's own
listing (up to 1 MB of records). With the `null` driver, `list` answers `"supported": false`.

## What is sent per job

Only when `DEPFLOY_QUEUE_SOCKET` is set. Without it, the package registers no job listeners.

```json
{"v":1,"type":"job","ts":1764950400,"runtime":"php","connection":"redis","queue":"default",
 "job":"App\\Jobs\\SendInvoice","outcome":"succeeded","duration_ms":412,"attempt":1,
 "wait_ms":950,"memory_peak_bytes":48234496,"exception":null,"pid":41234}
```

- `outcome`: `succeeded`, `released` (it will run again), or `failed` (it went to failed jobs).
  A job that times out is reported once, as `failed` or `released`, just before the worker exits.
- `duration_ms`: time spent handling this attempt.
- `wait_ms`: time between the job becoming available and starting. Database jobs always have it;
  other drivers only on the first attempt and only on Laravel 12+. Seconds precision.
- `memory_peak_bytes`: peak PHP memory during this attempt. The package resets PHP's peak
  counter (`memory_reset_peak_usage()`) when each job starts.
- `exception`: the exception class name, nothing else.

Jobs run by the `sync` driver are not reported.

## What is never sent

This is about the snapshots and job messages. `depfloy:queue-failed show` prints the message and
trace of one failed job, and its payload with `--payload`, to whoever runs it.

- The job payload, its constructor arguments or any property of the job.
- Exception messages and stack traces. Only the class name.
- Error messages from queue connections, in snapshots. They go to stderr only.

## Failure behaviour

The send is non-blocking. If the socket does not exist, refuses, or its receive buffer is full,
the message is dropped. Nothing is logged, retried or thrown, and the job is not slowed down.
If the receiver recreates its socket, the next message reconnects.

If you run `php artisan config:cache`, a `DEPFLOY_QUEUE_SOCKET` set in `.env` is kept in the
cached config. A value in the real process environment wins over it.

## Tested versions

The end-to-end test (`tests/e2e/run.sh`) creates a new Laravel app, installs this package from
the local path, starts Redis in a throwaway Docker container and uses SQLite for the database
driver; the failed jobs checks also run on PostgreSQL and MySQL containers. Results are written to `tests/e2e/results/`.

Passed on macOS (arm64), 2026-12-24, with version 0.2.0:

| Laravel | PHP |
|---|---|
| 10.50.5 | 8.2.35 |
| 11.57.2 | 8.2.35 |
| 12.78.0 | 8.4.27 |
| 13.49.0 | 8.5.12 |

Laravel 10 and 11 are end-of-life and Composer refuses to install them by default because of
open security advisories; the test installs them with `ALLOW_INSECURE=1`. The package works on
them, but upgrade the app.

The socket sender alone was also run on Linux (`tests/e2e/linux-sender.sh`, php:8.3-cli).
PHP 8.3 was not run through the full Laravel test.

```bash
tests/e2e/run.sh
PHP_BIN=/path/to/php8.2 LARAVEL='^11.0' ALLOW_INSECURE=1 tests/e2e/run.sh
tests/e2e/linux-sender.sh
```

What it checks is listed in [`tests/e2e/FAILURE-MODES.md`](tests/e2e/FAILURE-MODES.md).

## License

MIT
