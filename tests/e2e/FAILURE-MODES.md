# Failure modes

Written before the code. Every item names how `tests/e2e/run.sh` checks it, or says why it is
not checked. Contract: Depfloy Queues wire protocol v1 (sections 1 and 2).

Legend: **[E2E]** asserted by run.sh, **[manual]** checked by reading framework source,
**[not covered]** known gap.

## A. Installation and boot

| # | Failure | Check |
|---|---------|-------|
| A1 | Package not auto-discovered; command or listeners missing without a publish step | [E2E] fresh app, `composer require` via path repo, nothing published; `depfloy:queue-stats` and job events must work |
| A2 | Package breaks on an older/newer Laravel or PHP (missing class, signature change) | [E2E] matrix run per Laravel major on a real PHP binary; result log records versions |
| A3 | Listeners registered when `DEPFLOY_QUEUE_SOCKET` is unset → per-job cost or log lines for nothing | [E2E] overhead phase "unset" is the baseline; no datagrams, no log lines |
| A4 | `config:cache` hides a socket path that is only in `.env` (`getenv` sees nothing) | [E2E] config-cache pass: socket only in `.env`, config cached, events still arrive |
| A5 | Real environment of the test machine leaks into the temp app (Herd Redis on 6379, real DB) | [E2E] every artisan call runs under `env -i`; preflight asserts Redis port != 6379 and sqlite path is inside the temp dir |

## B. Snapshot command (`depfloy:queue-stats`)

| # | Failure | Check |
|---|---------|-------|
| B1 | Wrong counts: delayed counted as pending, reserved missing | [E2E] push 7 immediate + 3 delayed (1 h) on redis and database; assert 7/3/0. Then a worker holds a 6 s job: assert pending 2 / reserved 1 on both |
| B2 | Laravel 10/11 have no `pendingSize()` etc.; `size()` reported as `pending`, or the row is useless | [E2E] the L10/L11 runs assert the same 7/3/0 counts; redis and database are read with the framework's own keys/columns (`LegacySizes`), other drivers → `supported:false`. `size()` is never used |
| B3 | `sync` / `null` / `discard` / `cloud` / `deferred` / `background` (revision 3 item 7) reported as supported with zeros (they have `pendingSize()` returning 0) | [E2E] watch `sync:default`, row must be `supported:false` |
| B4 | One broken connection (class not found, refused) kills the command or the line | [E2E] watch `beanstalkd:default` and `sqs:default` (classes absent in a fresh app) → `supported:false` rows, exit 0, other rows intact |
| B5 | Redis goes away during `--interval` and the row never recovers (stale connection object) | [E2E] stop the Redis container mid-run, row turns `supported:false`, start it, row returns to `supported:true` |
| B6 | Non-protocol text on stdout (warnings, deprecations, log lines) | [E2E] every stdout line must parse and validate against `protocol/v1.schema.json`; reader-side skip rule is in the contract too |
| B7 | SIGTERM/SIGINT ends `--interval` with non-zero exit or mid-line | [E2E] SIGTERM after a few lines → exit 0, last line complete |
| B8 | `--once` prints more than one line or exits non-zero | [E2E] exactly one line, exit 0 |
| B9 | Watch list parsing: `conn:queue`, bare `queue` (= default connection), duplicates, whitespace | [E2E] `--queues=redis:emails, emails` + `DEPFLOY_QUEUE_WATCH`; assert rows and no duplicates |
| B10 | Default watch set wrong (must be ONLY the default connection's default queue) | [E2E] `--once` without options → exactly one row, the default connection |
| B11 | `oldest_pending_age_ms` negative, in seconds, or non-null on an empty queue | [E2E] non-negative integer when pending > 0, `null` when empty |
| B12 | Memory growth or connection leak in a long `--interval` run | [not covered] beyond the B5 run (a few ticks); the loop holds no per-tick state |
| B13 | SQS counts presented as exact | [manual] SQS rows carry `approximate:true`; `oldest_pending_age_ms` is `null` (framework returns null). No live SQS in the E2E |
| B14 | Missing pcntl → `--interval` cannot trap signals | [manual] guarded by `extension_loaded('pcntl')`; default signal action then ends the process |

## C. Job events (datagrams)

| # | Failure | Check |
|---|---------|-------|
| C1 | No event, or two events, for one attempt. Double-fire paths in the worker: throw with tries exhausted fires `JobFailed` then `JobExceptionOccurred`; `$this->fail()` in `handle()` fires `JobFailed` then `JobProcessed` | [E2E] exact multiset of `(job, outcome, attempt)` for every scenario |
| C2 | Wrong outcome: `$this->release()` without a throw only fires `JobProcessed` → must be `released`, not `succeeded` | [E2E] ManualReleaseJob → `released` a1, `succeeded` a2 |
| C3 | Throw then retry reported as `failed` (the release happens after `JobExceptionOccurred`) | [E2E] FlakyJob → `released` a1 with exception class, `succeeded` a2 |
| C4 | Permanent failure reported as `released` | [E2E] AlwaysFailJob (tries 2) → `released` a1, `failed` a2; ManualFailJob → `failed` a1 |
| C5 | Timeout (SIGALRM) fires no `JobProcessed`/`JobExceptionOccurred`, then the worker exits → no event | [E2E] TimeoutJob (timeout 1 s, tries 1) → one `failed` event, duration ~1 s |
| C6 | Wrong attempt number (0-based, or the counter after release) | [E2E] attempts asserted per scenario on redis and database |
| C7 | Duration wrong unit / measured from pop instead of handler | [E2E] OkJob sleeps 20 ms → 15..2000 ms; hrtime used |
| C8 | Payload, arguments or exception message leaves the process | [E2E] sentinel string in job arguments and exception messages; must appear in no datagram and no stdout line; schema forbids extra fields |
| C9 | Datagram larger than 4096 bytes, invalid JSON after truncating a multibyte name, or a name over the revision 3 limits (connection 64, driver 32, versions 64) that makes the platform refuse the whole batch | [manual] fields cut with `mb_substr` (connection 64, others 255; snapshot driver 32, framework version 64), `JSON_INVALID_UTF8_SUBSTITUTE`, size checked before send; [E2E] schema enforces the limits on every line. A 70-character connection is exercised by the platform's integration E2E (`depfloy-app docker/testbed/queues-e2e`) |
| C10 | `resolveName()` or any getter throws inside the listener → job fails | [manual] the whole listener body is wrapped in `try/catch \Throwable` |
| C11 | Sync-driver "jobs" (inline calls in a web request) counted as queue throughput | [manual] `SyncJob` is skipped |
| C12 | SQS job reports the queue URL, so it never joins the snapshot row | [manual] last URL segment, configured suffix removed. Not run against SQS |
| C13 | Nested job dispatch (a job running another synchronously) mixes up start times | [manual] start state lives in a `WeakMap` keyed by the job object |
| C14 | Per-job state leaks in a long-lived worker | [manual] `WeakMap` entries vanish with the job object; the sender holds one socket handle |

## D. Transport (must never hurt the job)

| # | Failure | Check |
|---|---------|-------|
| D1 | Socket path missing, or a stale socket file whose receiver died (connect refused) → warning becomes `ErrorException` (Laravel converts notices) → job fails | [E2E] overhead phases "absent" and "refused": all jobs succeed, none in failed_jobs, same speed |
| D2 | Receiver not reading (buffer full) → blocking send hangs the worker | [E2E] overhead phase "full": worker finishes within timeout, all jobs succeed; drain afterwards proves the buffer was full (received < sent) |
| D3 | Per-job overhead noticeable | [E2E] worker wall time for unset / absent / refused / full / reading (fastest of 5 rounds); fails above 0.5 ms per job (noise is about 0.2 ms). In-process cost of one send measured separately, must stay < 100 us |
| D4 | Manager restarts and recreates the socket → old connected handle points at a dead inode forever | [E2E] long-running worker, listener killed and rebound on the same path, events resume without restarting the worker |
| D5 | Log line per dropped datagram | [E2E] worker stdout/stderr and `storage/logs` checked for package mentions after the absent phase |
| D6 | Linux behaves differently from macOS (EAGAIN vs ENOBUFS, `max_dgram_qlen`) | [not covered by run.sh] the E2E runs on the host OS. `tests/e2e/linux-sender.sh` runs the sender alone in a `php:cli` container |
| D7 | Path longer than `sun_path` (104/108 bytes) | [manual] connect fails, treated like a missing socket. The E2E uses a short `/tmp` path |

## F. Failed jobs command (`depfloy:queue-failed`)

| # | Failure | Check |
|---|---------|-------|
| F1 | An exception message or payload leaks into `list` | [E2E] sentinel is in every failed payload and message; absent from every `list` line. The schema forbids extra keys |
| F2 | `exception` holds more than the class: the message, or the innermost class of a chain (PHP prints the previous exception first) | [E2E] plain, chained and hostile-`__toString()` jobs; the outer class is reported, unrecognisable text gives `null` |
| F3 | Paging skips or repeats a job (rows added or removed between pages), or orders by `failed_at` and splits ties | [E2E] walk all pages with a new failure and a delete in between; ids are unique, order is newest first, last page has `next:null` |
| F4 | A filter is ignored, applied after paging (short or empty pages with a cursor), or `--job` matches a name that only starts the same or appears in the job's arguments | [E2E] each filter alone and combined; `--job` for a prefix of a real name and for a name present only inside a payload |
| F5 | `list` loads every payload: hundreds of thousands of rows exhaust memory | [E2E] 20,000 rows with 20 KB payloads (about 400 MB) under `memory_limit=128M`: list, `--job` list and bulk selection all answer |
| F6 | `failed_at`, `since`, `until` shifted by the app timezone | [E2E] app timezone set to Asia/Tokyo: `failed_at` is within the test's own clock window and the boundaries are inclusive |
| F7 | `id` is the row number while `queue:retry` expects the uuid (or the reverse) | [E2E] ids from `list` are given to `queue:retry` itself on `database-uuids`, `database` and `file` |
| F8 | `show` returns the payload without `--payload`, or an empty key | [E2E] key absent without the flag, present with it; `message` and `trace` filled |
| F9 | Oversized `message` / `trace` / `payload`, or a cut inside a multibyte character breaks the JSON | [E2E] job with a 40 KB multibyte message and a 200 KB argument; byte limits asserted |
| F10 | Retry deletes the record before the push, so a failed push loses the job | [E2E] retry to a Redis port nobody listens on: job in `failed`, record still there |
| F11 | Retry pushes to a connection that keeps nothing (`sync`, `null`, `deferred`, `background`: `pushRaw()` does nothing) and then deletes the record | [E2E] record with connection `sync`: refused, record still there |
| F12 | Retry keeps the used-up attempts or an expired `retryUntil`, or skips `JobRetryRequested` | [E2E] Redis job (attempts live in the payload) and a `retryUntil` job succeed after retry; a listener logs the event once per job |
| F13 | Retry uses the default connection or queue | [E2E] job failed on `database:reports` while the default is redis; it lands back on `database:reports` |
| F14 | Unknown id reported as done (DynamoDB and null `forget()` always return true), or MySQL reads `12abc` as 12 | [E2E] unknown ids in `missing` for retry and forget; `<real id>abc` on the integer store. The MySQL coercion itself is [manual]: the returned id is compared with the given one |
| F15 | The same id twice is queued twice | [E2E] `retry <id> <id>` gives `done:1` and one queued job |
| F16 | Bulk is unbounded, or a job that fails again during the bulk is retried again | [E2E] 1,001 rows: first call `done:1000, more:true`, second `done:1`. Ids are read before the first retry, oldest first |
| F17 | A retry with no target empties the store (`forget`, `forget --job=`, `retry all`) | [E2E] all `invalid arguments` or `missing`; count unchanged |
| F18 | Bad arguments print Symfony's text instead of JSON | [E2E] unknown action, unknown option, `--limit=0`, `--limit=201`, `--since=x`, broken cursor, id plus `--job`: one JSON line, exit 1 |
| F19 | Store that keeps nothing reported as empty | [E2E] `QUEUE_FAILED_DRIVER=null`: `supported:false`, `not kept` |
| F20 | Store down: a stack trace, credentials in the text, or an empty list | [E2E] MySQL DSN with a sentinel password on a closed port, and a missing table: `store unavailable`; sentinel on neither stdout nor stderr |
| F21 | The per-database SQL (`substr`, `instr`, `strpos`, `charindex`) is wrong on one engine | [E2E] sqlite in `run.sh`; PostgreSQL and MySQL in `failed-databases.sh`. SQL Server is [not covered] |
| F22 | DynamoDB: only the first 1 MB query page is listed | [not covered] that is what the framework's `all()` returns; stated in the README |
| F23 | Two retries of one id at the same moment queue it twice | [manual] same as `queue:retry`: the record is deleted after the push, so nothing is lost |

## E. Test harness hygiene

| # | Failure | Check |
|---|---------|-------|
| E1 | Containers or temp dirs left behind | `trap` cleanup on EXIT; container name carries the run id |
| E2 | A failed check does not fail the run | every check goes through `check`; exit code = number of failures > 0 |
| E3 | Listener drops datagrams under burst (small default `SO_RCVBUF`) and flakes the counting phases | listener sets a large `SO_RCVBUF` and the counting phases are small |
