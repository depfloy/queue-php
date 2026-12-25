#!/usr/bin/env bash
#
# End-to-end test for depfloy/queue. See FAILURE-MODES.md for what each phase covers.
#
#   tests/e2e/run.sh
#   PHP_BIN=/path/to/php82 LARAVEL='^11.0' tests/e2e/run.sh
#
# Env:
#   PHP_BIN         php binary used for composer and every artisan call (default: php on PATH)
#   LARAVEL         laravel/laravel constraint for create-project (default: ^12.0)
#   OVERHEAD_JOBS   jobs per overhead round (default 500), OVERHEAD_ROUNDS (default 5)
#   KEEP=1          keep the temp dir and container for inspection
#   ALLOW_INSECURE=1  let composer install framework versions with open security advisories
#                   (needed for Laravel 10 and 11, which are end-of-life). Throwaway app only.
#
#   DATABASES       engines for the failed jobs phase besides sqlite (default "pgsql mysql"; empty skips)
#   ONLY=failed     run only the setup and the failed jobs phase
#   CONTAINER_PREFIX  name prefix of the Redis container
#
# Creates only: one temp dir under /tmp, one Redis container, one PostgreSQL and one MySQL
# container (dq-failed-*), all on random ports of 127.0.0.1.
# Never reads or writes any other database, Redis or container. Every artisan call runs under
# `env -i` so the caller's environment cannot point the app at a real service.

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PKG_DIR="$(cd "$HERE/../.." && pwd)"
FIX="$HERE/fixtures"

PHP_BIN="${PHP_BIN:-$(command -v php)}"
COMPOSER_PHAR="${COMPOSER_PHAR:-$(command -v composer)}"
LARAVEL="${LARAVEL:-^12.0}"
OVERHEAD_JOBS="${OVERHEAD_JOBS:-500}"
OVERHEAD_ROUNDS="${OVERHEAD_ROUNDS:-5}"
REDIS_IMAGE="${REDIS_IMAGE:-redis:7-alpine}"
SECRET='SENTINEL_e2e_7f3a91'

PHP_VERSION="$("$PHP_BIN" -r 'echo PHP_VERSION;')"
RUN_ID="$(date +%Y%m%d-%H%M%S)-$$"
LARAVEL_TAG="$(echo "$LARAVEL" | tr -cd '0-9.')"
WORK="$(mktemp -d /tmp/dqphp-XXXXXX)"   # short: unix socket paths are limited to ~104 bytes
APP="$WORK/app"
SOCK="$WORK/s.sock"
DB_FILE="$APP/database/database.sqlite"
CONTAINER="${CONTAINER_PREFIX:-depfloy-queue-e2e}-$RUN_ID"
DB_CONTAINERS=()
RESULTS="$HERE/results"
LOG="$RESULTS/$RUN_ID-laravel$LARAVEL_TAG-php$PHP_VERSION.log"
mkdir -p "$RESULTS"

exec > >(tee -a "$LOG") 2>&1

PASSES=0
FAILS=0
BG_PIDS=()

pass() { PASSES=$((PASSES + 1)); echo "PASS  $*"; }
fail() { FAILS=$((FAILS + 1)); echo "FAIL  $*"; }
section() { echo; echo "== $* =="; }

# check "<description>" cmd args...   (counts the result)
check() {
  local desc="$1"; shift
  if "$@"; then pass "$desc"; else fail "$desc"; fi
}

# checker "<description>" check.php-args...   (shows check.php detail lines)
checker() {
  local desc="$1"; shift
  local out
  out="$(E2E_TOOLS="$WORK/tools" E2E_SCHEMA_ID="${E2E_SCHEMA_ID:-https://depfloy.com/schemas/queues/v1.schema.json}" E2E_SCHEMA_DIR="$PKG_DIR/protocol" "$PHP_BIN" "$FIX/check.php" "$@")"
  local rc=$?
  echo "$out" | sed 's/^/      /'
  if [ $rc -eq 0 ]; then pass "$desc"; else fail "$desc"; fi
}

cleanup() {
  local pid
  for pid in "${BG_PIDS[@]:-}"; do
    [ -n "$pid" ] && kill -9 "$pid" 2>/dev/null
  done
  if [ "${KEEP:-0}" = "1" ]; then
    echo "KEEP=1: left $WORK and container $CONTAINER"
  else
    docker rm -f "$CONTAINER" ${DB_CONTAINERS[@]+"${DB_CONTAINERS[@]}"} >/dev/null 2>&1
    rm -rf "$WORK"
  fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM

now_ms() { "$PHP_BIN" -r 'echo intdiv(hrtime(true), 1000000);'; }

# Clean environment for every app process. Extra VAR=value pairs may be passed first.
COMPOSER_EXTRA_ENV=()
if [ "${ALLOW_INSECURE:-0}" = "1" ]; then
  COMPOSER_EXTRA_ENV=(COMPOSER_NO_SECURITY_BLOCKING=1)
fi

app_env() {
  env -i HOME="$HOME" PATH="$PATH" TMPDIR=/tmp LANG=C "$@"
}

composer_env() {
  env -i HOME="$HOME" PATH="$PATH" TMPDIR=/tmp LANG=C ${COMPOSER_EXTRA_ENV[@]+"${COMPOSER_EXTRA_ENV[@]}"} "$@"
}

art() { app_env "$PHP_BIN" "$APP/artisan" "$@"; }

# art_bg <stdout> <stderr> [VAR=value...] -- artisan-args...
# Starts env directly in the background so $! is the PHP process itself (env execs php).
art_bg() {
  local out="$1" err="$2"; shift 2
  local vars=()
  while [ "$1" != "--" ]; do vars+=("$1"); shift; done
  shift
  env -i HOME="$HOME" PATH="$PATH" TMPDIR=/tmp LANG=C ${vars[@]+"${vars[@]}"} "$PHP_BIN" "$APP/artisan" "$@" > "$out" 2> "$err" &
  BG_LAST=$!
  BG_PIDS+=("$BG_LAST")
}

composer_app() { (cd "$APP" && composer_env COMPOSER_NO_INTERACTION=1 "$PHP_BIN" "$COMPOSER_PHAR" "$@"); }

# wait_pid <pid> <seconds>  -> returns the exit code, or 124 after killing it on timeout
wait_pid() {
  local pid="$1" deadline=$(( $(date +%s) + $2 ))
  while kill -0 "$pid" 2>/dev/null; do
    if [ "$(date +%s)" -ge "$deadline" ]; then
      kill -9 "$pid" 2>/dev/null
      wait "$pid" 2>/dev/null
      return 124
    fi
    sleep 0.1
  done
  wait "$pid"
}

# wait_lines <file> <n> <seconds>
wait_lines() {
  local deadline=$(( $(date +%s) + $3 ))
  local n
  while n="$(grep -c . "$1" 2>/dev/null)"; [ "${n:-0}" -lt "$2" ]; do
    [ "$(date +%s)" -ge "$deadline" ] && return 1
    sleep 0.1
  done
}

listener_start() { # <outfile> <mode>
  rm -f "$1.ready"
  "$PHP_BIN" "$FIX/listener.php" "$SOCK" "$1" "$2" &
  LISTENER_PID=$!
  BG_PIDS+=("$LISTENER_PID")
  local i
  for i in $(seq 1 50); do [ -f "$1.ready" ] && return 0; sleep 0.1; done
  echo "listener did not start"; return 1
}

# A socket file whose receiver died (kill -9 leaves the file): connect is refused.
make_stale_socket() { # <path>
  rm -f "$1" "$1.out.ready"
  "$PHP_BIN" "$FIX/listener.php" "$1" "$1.out" read &
  local p=$!
  local i
  for i in $(seq 1 50); do [ -f "$1.out.ready" ] && break; sleep 0.1; done
  kill -9 "$p" 2>/dev/null; wait "$p" 2>/dev/null
  test -S "$1"
}

listener_stop() { kill -TERM "$LISTENER_PID" 2>/dev/null; wait_pid "$LISTENER_PID" 10 >/dev/null; }

redis_cli() { docker exec "$CONTAINER" redis-cli "$@"; }

# ---------------------------------------------------------------------------------------------
section "setup  (laravel $LARAVEL, php $PHP_VERSION, run $RUN_ID)"
echo "php: $PHP_BIN"
echo "work dir: $WORK"
"$PHP_BIN" -m | grep -x redis >/dev/null || { echo "php binary lacks ext-redis"; exit 2; }
"$PHP_BIN" -m | grep -x pcntl >/dev/null || { echo "php binary lacks ext-pcntl"; exit 2; }
"$PHP_BIN" -m | grep -x sockets >/dev/null || { echo "php binary lacks ext-sockets (listener only)"; exit 2; }
docker info >/dev/null 2>&1 || { echo "docker not available"; exit 2; }

REDIS_PORT=""
for _ in $(seq 1 30); do
  candidate=$(( 20000 + RANDOM % 20000 ))
  if [ "$candidate" != "6379" ] && ! nc -z 127.0.0.1 "$candidate" 2>/dev/null; then
    REDIS_PORT="$candidate"; break
  fi
done
check "redis port $REDIS_PORT is free and not the default 6379" test -n "$REDIS_PORT"

mkdir -p "$WORK/tools"
cp "$HERE/tools/composer.json" "$WORK/tools/"
(cd "$WORK/tools" && app_env "$PHP_BIN" "$COMPOSER_PHAR" install -q --no-interaction) \
  || { echo "tools install failed"; exit 2; }

docker run -d --name "$CONTAINER" -p "127.0.0.1:$REDIS_PORT:6379" "$REDIS_IMAGE" >/dev/null \
  || { echo "docker run failed"; exit 2; }
for _ in $(seq 1 50); do redis_cli ping 2>/dev/null | grep PONG >/dev/null && break; sleep 0.2; done
check "disposable redis container $CONTAINER answers" sh -c "docker exec $CONTAINER redis-cli ping | grep -q PONG"

t0=$(date +%s)
[ "${ALLOW_INSECURE:-0}" = "1" ] && echo "ALLOW_INSECURE=1: composer advisory blocking is off for this throwaway app"
composer_env "$PHP_BIN" "$COMPOSER_PHAR" create-project "laravel/laravel:$LARAVEL" "$APP" \
  --prefer-dist --no-scripts --no-interaction -q || { echo "create-project failed"; exit 2; }

cat > "$APP/.env" <<EOF
APP_NAME=e2e
APP_ENV=local
APP_KEY=
APP_DEBUG=true
LOG_CHANNEL=single
DB_CONNECTION=sqlite
DB_DATABASE=$DB_FILE
QUEUE_CONNECTION=redis
CACHE_STORE=file
CACHE_DRIVER=file
SESSION_DRIVER=file
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=$REDIS_PORT
REDIS_PASSWORD=null
REDIS_PREFIX=
EOF
touch "$DB_FILE"

composer_app config repositories.depfloy \
  "{\"type\":\"path\",\"url\":\"$PKG_DIR\",\"options\":{\"symlink\":false,\"versions\":{\"depfloy/queue\":\"0.2.0\"}}}"
composer_app require depfloy/queue:0.2.0 -q --no-interaction || { echo "composer require failed"; exit 2; }
art key:generate --force >/dev/null

if ! ls "$APP/database/migrations" | grep create_jobs_table >/dev/null; then
  art queue:table >/dev/null      # Laravel 10 does not ship the jobs migration
fi
if ! grep -rqs "'failed_jobs'" "$APP/database/migrations"; then
  art queue:failed-table >/dev/null
fi

mkdir -p "$APP/app/Jobs" "$APP/app/Console/Commands"
cp "$FIX"/app/Jobs/*.php "$APP/app/Jobs/"
cp "$FIX"/app/Console/Commands/*.php "$APP/app/Console/Commands/"

FRAMEWORK_VERSION="$(art --version | tr -cd '0-9.')"
# Laravel < 12 puts no createdAt in the payload, so Redis cannot tell the oldest job's age.
if [ "${FRAMEWORK_VERSION%%.*}" -ge 12 ]; then REDIS_OLDEST=set; else REDIS_OLDEST=null; fi
echo "laravel/framework $FRAMEWORK_VERSION installed in $(( $(date +%s) - t0 ))s"

SQLITE_PATH="$(art tinker --execute="echo config('database.connections.sqlite.database');" 2>/dev/null)"
check "sqlite path ($SQLITE_PATH) is inside the temp dir" sh -c "case '$SQLITE_PATH' in '$WORK'/*) exit 0;; *) exit 1;; esac"
check "app redis port is the container port" test "$(art tinker --execute="echo config('database.redis.default.port');" 2>/dev/null)" = "$REDIS_PORT"
check "migrations run on the temp sqlite file" sh -c "cd '$APP' && env -i HOME='$HOME' PATH='$PATH' '$PHP_BIN' artisan migrate --force >/dev/null"
check "package auto-discovered (command listed, nothing published)" sh -c "env -i HOME='$HOME' PATH='$PATH' '$PHP_BIN' '$APP/artisan' list | grep -q 'depfloy:queue-stats'"
check "no package config published into the app" test ! -e "$APP/config/depfloy-queue.php"

if [ "${ONLY:-}" != "failed" ]; then
# ---------------------------------------------------------------------------------------------
section "snapshot counts (B1 B3 B4 B8 B9 B10 B11)"
art e2e:push OkJob --connection=redis --count=7 >/dev/null
art e2e:push OkJob --connection=redis --count=3 --delay=3600 >/dev/null
art e2e:push OkJob --connection=database --count=7 >/dev/null
art e2e:push OkJob --connection=database --count=3 --delay=3600 >/dev/null
art e2e:push OkJob --connection=redis --queue=emails --count=2 --secret="$SECRET" >/dev/null

art depfloy:queue-stats --once > "$WORK/s1.out" 2> "$WORK/s1.err"
check "--once exits 0" test $? -eq 0
check "--once prints exactly one line" test "$(grep -c . "$WORK/s1.out")" -eq 1
echo '{"row_count":1,"rows":{"redis:default":{"driver":"redis","supported":true,"pending":7,"delayed":3,"reserved":0,"oldest":"'$REDIS_OLDEST'"}}}' > "$WORK/s1.expect"
checker "default watch = only the default connection's default queue, counts 7/3/0" snapshot "$WORK/s1.out" "$WORK/s1.expect"

art_watch() { app_env DEPFLOY_QUEUE_WATCH='database:default, sync:default' "$PHP_BIN" "$APP/artisan" "$@"; }
art_watch depfloy:queue-stats --once \
  --queues='redis:emails, emails,beanstalkd:default,sqs:default,database:default,database:empty' \
  > "$WORK/s2.out" 2> "$WORK/s2.err"
check "--once with broken connections still exits 0" test $? -eq 0
cat > "$WORK/s2.expect" <<EOF
{"row_count":7,"rows":{
 "redis:default":{"supported":true,"pending":7,"delayed":3,"reserved":0,"oldest":"$REDIS_OLDEST"},
 "database:default":{"driver":"database","supported":true,"pending":7,"delayed":3,"reserved":0,"oldest":"set"},
 "redis:emails":{"supported":true,"pending":2,"delayed":0,"reserved":0,"oldest":"$REDIS_OLDEST"},
 "database:empty":{"supported":true,"pending":0,"delayed":0,"reserved":0,"oldest":"null"},
 "sync:default":{"driver":"sync","supported":false},
 "beanstalkd:default":{"supported":false},
 "sqs:default":{"supported":false}
}}
EOF
checker "watch list from env + --queues: counts, dedupe, unsupported rows" snapshot "$WORK/s2.out" "$WORK/s2.expect"
echo "      stderr of s2: $(tr '\n' ' ' < "$WORK/s2.err" | cut -c1-300)"
checker "snapshot lines valid against schema (B6)" schema "$WORK/s1.out"
checker "snapshot lines valid against schema (B6, broken rows)" schema "$WORK/s2.out"

redis_cli FLUSHALL >/dev/null
art queue:clear database --queue=default --force >/dev/null 2>&1 || art queue:clear database --queue=default >/dev/null

section "reserved counts while a job runs (B1)"
for conn in redis database; do
  art e2e:push OkJob --connection="$conn" --queue=busy --sleep=6000 >/dev/null
  art e2e:push OkJob --connection="$conn" --queue=busy --count=2 >/dev/null
done
art_bg "$WORK/worker-busy-redis.out" "$WORK/worker-busy-redis.err" -- queue:work redis --queue=busy --sleep=1
busy_redis=$BG_LAST
art_bg "$WORK/worker-busy-db.out" "$WORK/worker-busy-db.err" -- queue:work database --queue=busy --sleep=1
busy_db=$BG_LAST
for _ in $(seq 1 40); do
  art depfloy:queue-stats --once --queues=redis:busy,database:busy > "$WORK/s3.out" 2>/dev/null
  [ "$(grep -o '"reserved":1' "$WORK/s3.out" | wc -l | tr -d ' ')" -ge 2 ] && break
  sleep 0.25
done
cat > "$WORK/s3.expect" <<'JSON'
{"rows":{"redis:busy":{"supported":true,"pending":2,"delayed":0,"reserved":1},
 "database:busy":{"supported":true,"pending":2,"delayed":0,"reserved":1}}}
JSON
checker "a running job counts as reserved, not pending" snapshot "$WORK/s3.out" "$WORK/s3.expect"
kill -9 "$busy_redis" "$busy_db" 2>/dev/null; wait "$busy_redis" "$busy_db" 2>/dev/null
redis_cli FLUSHALL >/dev/null
art queue:clear database --queue=busy --force >/dev/null 2>&1 || art queue:clear database --queue=busy >/dev/null

# ---------------------------------------------------------------------------------------------
run_event_scenario() { # <connection>
  local conn="$1" out="$WORK/ev-$1.jsonl"
  section "job events on $conn (C1-C4 C6-C8)"
  : > "$out"
  listener_start "$out" read || { fail "listener start"; return; }
  art e2e:push OkJob --connection="$conn" --count=5 --sleep=20 --secret="$SECRET" >/dev/null
  art e2e:push FlakyJob --connection="$conn" --secret="$SECRET" >/dev/null
  art e2e:push AlwaysFailJob --connection="$conn" --secret="$SECRET" >/dev/null
  art e2e:push ManualReleaseJob --connection="$conn" --secret="$SECRET" >/dev/null
  art e2e:push ManualFailJob --connection="$conn" --secret="$SECRET" >/dev/null

  art_bg "$WORK/worker-$conn.out" "$WORK/worker-$conn.err" DEPFLOY_QUEUE_SOCKET="$SOCK" -- \
    queue:work "$conn" --queue=default --stop-when-empty --sleep=0 --backoff=0
  local wpid=$BG_LAST
  wait_pid "$wpid" 120
  check "worker on $conn finished (stop-when-empty)" test $? -eq 0
  sleep 0.5
  listener_stop

  cat > "$WORK/ev-$conn.expect" <<EOF
{"multiset":["OkJob|succeeded|1","OkJob|succeeded|1","OkJob|succeeded|1","OkJob|succeeded|1","OkJob|succeeded|1",
  "FlakyJob|released|1","FlakyJob|succeeded|2",
  "AlwaysFailJob|released|1","AlwaysFailJob|failed|2",
  "ManualReleaseJob|released|1","ManualReleaseJob|succeeded|2",
  "ManualFailJob|failed|1"],
 "connection":["$conn"],"queue":"default","pid":$wpid,
 "duration":{"OkJob":[15,3000],"FlakyJob":[0,3000],"AlwaysFailJob":[0,3000],"ManualReleaseJob":[0,3000],"ManualFailJob":[0,3000]},
 "exception":{"OkJob|succeeded":null,"FlakyJob|released":"RuntimeException","FlakyJob|succeeded":null,
  "AlwaysFailJob|released":"DomainException","AlwaysFailJob|failed":"DomainException",
  "ManualReleaseJob|released":null,"ManualReleaseJob|succeeded":null,"ManualFailJob|failed":"LogicException"}}
EOF
  checker "one datagram per attempt with the right outcome/attempt on $conn" events "$out" "$WORK/ev-$conn.expect"
  checker "datagrams on $conn valid against schema" schema "$out"
  checker "no payload/argument/exception message on $conn (sentinel)" absent "$SECRET" "$out"
  echo "      sample: $(head -1 "$out")"
}
run_event_scenario redis
run_event_scenario database

# ---------------------------------------------------------------------------------------------
section "timeout kills the worker (C5)"
: > "$WORK/ev-timeout.jsonl"
listener_start "$WORK/ev-timeout.jsonl" read
art e2e:push TimeoutJob --connection=redis --secret="$SECRET" >/dev/null
art_bg "$WORK/worker-timeout.out" "$WORK/worker-timeout.err" DEPFLOY_QUEUE_SOCKET="$SOCK" -- \
  queue:work redis --queue=default --stop-when-empty --sleep=0
wpid=$BG_LAST
wait_pid "$wpid" 30
echo "      worker exit code after timeout: $?"
sleep 0.5
listener_stop
cat > "$WORK/ev-timeout.expect" <<EOF
{"multiset":["TimeoutJob|failed|1"],"pid":$wpid,"duration":{"TimeoutJob":[800,3500]}}
EOF
checker "timed-out attempt yields exactly one 'failed' datagram" events "$WORK/ev-timeout.jsonl" "$WORK/ev-timeout.expect"
checker "timeout datagram valid against schema" schema "$WORK/ev-timeout.jsonl"
redis_cli FLUSHALL >/dev/null

# ---------------------------------------------------------------------------------------------
section "config:cache with the socket only in .env (A4)"
echo "DEPFLOY_QUEUE_SOCKET=$SOCK" >> "$APP/.env"
art config:cache >/dev/null
: > "$WORK/ev-cached.jsonl"
listener_start "$WORK/ev-cached.jsonl" read
art e2e:push OkJob --connection=redis --count=2 >/dev/null
art_bg "$WORK/worker-cached.out" "$WORK/worker-cached.err" -- \
  queue:work redis --queue=default --stop-when-empty --sleep=0
wpid=$BG_LAST
wait_pid "$wpid" 60
sleep 0.5
listener_stop
echo "{\"multiset\":[\"OkJob|succeeded|1\",\"OkJob|succeeded|1\"],\"pid\":$wpid}" > "$WORK/ev-cached.expect"
checker "events arrive with cached config and no process env" events "$WORK/ev-cached.jsonl" "$WORK/ev-cached.expect"
art config:clear >/dev/null
grep -v '^DEPFLOY_QUEUE_SOCKET=' "$APP/.env" > "$APP/.env.tmp" && mv "$APP/.env.tmp" "$APP/.env"

# ---------------------------------------------------------------------------------------------
section "manager restart: socket recreated under a running worker (D4)"
: > "$WORK/ev-r1.jsonl"; : > "$WORK/ev-r2.jsonl"
listener_start "$WORK/ev-r1.jsonl" read
art_bg "$WORK/worker-restart.out" "$WORK/worker-restart.err" DEPFLOY_QUEUE_SOCKET="$SOCK" -- \
  queue:work redis --queue=default --sleep=1
wpid=$BG_LAST
art e2e:push OkJob --connection=redis --count=2 >/dev/null
check "first receiver gets 2 events" wait_lines "$WORK/ev-r1.jsonl" 2 20
listener_stop
listener_start "$WORK/ev-r2.jsonl" read
art e2e:push OkJob --connection=redis --count=2 >/dev/null
check "rebound receiver gets the next 2 events, worker not restarted" wait_lines "$WORK/ev-r2.jsonl" 2 20
check "worker still running" kill -0 "$wpid"
kill -TERM "$wpid" 2>/dev/null; wait_pid "$wpid" 15 >/dev/null
listener_stop

# ---------------------------------------------------------------------------------------------
section "--interval survives a Redis outage and SIGTERM (B5 B7)"
art_bg "$WORK/b.out" "$WORK/b.err" -- depfloy:queue-stats --interval=1
spid=$BG_LAST
wait_lines "$WORK/b.out" 2 20
docker stop -t 1 "$CONTAINER" >/dev/null
n_stop=$(grep -c . "$WORK/b.out"; true)
wait_lines "$WORK/b.out" $((n_stop + 3)) 30
docker start "$CONTAINER" >/dev/null
for _ in $(seq 1 50); do redis_cli ping 2>/dev/null | grep PONG >/dev/null && break; sleep 0.2; done
n_start=$(grep -c . "$WORK/b.out"; true)
wait_lines "$WORK/b.out" $((n_start + 3)) 30
kill -TERM "$spid"
wait_pid "$spid" 10
check "--interval exits 0 on SIGTERM" test $? -eq 0
check "a row turned supported:false during the outage" \
  sh -c "sed -n '$((n_stop + 2)),\$p' '$WORK/b.out' | grep -q '\"supported\":false'"
check "the row is supported:true again after Redis returned" \
  sh -c "tail -1 '$WORK/b.out' | grep -q '\"supported\":true'"
checker "every --interval line valid against schema" schema "$WORK/b.out"
checker "no sentinel on stats stdout" absent "$SECRET" "$WORK/s1.out" "$WORK/s2.out" "$WORK/b.out"
echo "      lines: $(grep -c . "$WORK/b.out"), stderr sample: $(head -c 200 "$WORK/b.err" | tr '\n' ' ')"

# ---------------------------------------------------------------------------------------------
section "overhead and non-blocking send (D1 D2 D3 D5)"
mkdir -p "$APP/storage/logs"; : > "$APP/storage/logs/laravel.log"
failed_before="$(sqlite3 "$DB_FILE" 'select count(*) from failed_jobs')"
declare -a T_unset T_absent T_refused T_full T_reading
check "stale socket file for the refused case exists" make_stale_socket "$WORK/stale.sock"
FULL_RECEIVED=""
READING_RECEIVED=""

bench_round() { # <mode>
  local mode="$1" sockenv=() t1 t2 rc
  case "$mode" in
    unset) sockenv=() ;;
    absent) sockenv=(DEPFLOY_QUEUE_SOCKET="$WORK/absent.sock") ;;
    refused) sockenv=(DEPFLOY_QUEUE_SOCKET="$WORK/stale.sock") ;;
    full) sockenv=(DEPFLOY_QUEUE_SOCKET="$SOCK"); : > "$WORK/bench-full.jsonl"; listener_start "$WORK/bench-full.jsonl" hold ;;
    reading) sockenv=(DEPFLOY_QUEUE_SOCKET="$SOCK"); : > "$WORK/bench-read.jsonl"; listener_start "$WORK/bench-read.jsonl" read ;;
  esac
  art e2e:push OkJob --connection=redis --queue=bench --count="$OVERHEAD_JOBS" >/dev/null
  t1=$(now_ms)
  art_bg "$WORK/worker-bench-$mode.out" "$WORK/worker-bench-$mode.err" ${sockenv[@]+"${sockenv[@]}"} -- \
    queue:work redis --queue=bench --stop-when-empty --sleep=0
  local wpid=$BG_LAST
  wait_pid "$wpid" 300; rc=$?
  t2=$(now_ms)
  [ $rc -eq 0 ] || fail "bench worker ($mode) exit $rc (124 = hung)"
  case "$mode" in
    full)
      kill -USR1 "$LISTENER_PID"; wait_pid "$LISTENER_PID" 10 >/dev/null
      FULL_RECEIVED="$(grep -c . "$WORK/bench-full.jsonl")" ;;
    reading)
      sleep 0.5; listener_stop
      READING_RECEIVED="$(grep -c . "$WORK/bench-read.jsonl")" ;;
  esac
  echo "      $mode: $((t2 - t1)) ms for $OVERHEAD_JOBS jobs"
  eval "T_$mode+=($((t2 - t1)))"
}

for round in $(seq 1 "$OVERHEAD_ROUNDS"); do
  for mode in unset absent refused full reading; do bench_round "$mode"; done
done

# Fastest round per mode: other load on the machine only ever adds time, so the minimum is the
# best estimate of each mode's own cost. All rounds are printed above.
fastest() { printf '%s\n' "$@" | sort -n | head -1; }
M_unset=$(fastest "${T_unset[@]}"); M_absent=$(fastest "${T_absent[@]}")
M_full=$(fastest "${T_full[@]}"); M_reading=$(fastest "${T_reading[@]}"); M_refused=$(fastest "${T_refused[@]}")
per_job() { awk -v a="$1" -v b="$2" -v n="$OVERHEAD_JOBS" 'BEGIN {printf "%.3f", (a - b) / n}'; }
per_job_base=$(awk -v a="$M_unset" -v n="$OVERHEAD_JOBS" 'BEGIN {printf "%.3f", a / n}')
O_refused=$(per_job "$M_refused" "$M_unset")
O_absent=$(per_job "$M_absent" "$M_unset"); O_full=$(per_job "$M_full" "$M_unset"); O_reading=$(per_job "$M_reading" "$M_unset")
echo "      fastest of $OVERHEAD_ROUNDS rounds, wall ms for $OVERHEAD_JOBS jobs incl. worker boot, load avg $(uptime | sed 's/.*averages*: //'):"
echo "        unset=$M_unset absent=$M_absent refused=$M_refused full=$M_full reading=$M_reading"
echo "      per-job: baseline ${per_job_base} ms; overhead absent=${O_absent} refused=${O_refused} full=${O_full} reading=${O_reading} ms"
echo "      last 'full' round: receiver got $FULL_RECEIVED of $OVERHEAD_JOBS datagrams after draining"
echo "      last 'reading' round: receiver got $READING_RECEIVED of $OVERHEAD_JOBS datagrams"

# On an idle machine identical rounds differ by about 0.2 ms per job; 0.5 ms means "same speed".
within() { awk -v x="$1" 'BEGIN {exit !(x <= 0.5)}'; }
check "socket absent: same speed (overhead $O_absent ms/job <= 0.5)" within "$O_absent"
check "socket refused (stale file): same speed (overhead $O_refused ms/job <= 0.5)" within "$O_refused"
check "receiver not reading: same speed (overhead $O_full ms/job <= 0.5)" within "$O_full"
check "buffer really filled in the 'full' phase (received $FULL_RECEIVED < sent $OVERHEAD_JOBS)" \
  test "${FULL_RECEIVED:-0}" -lt "$OVERHEAD_JOBS"
check "reading receiver got every datagram ($READING_RECEIVED/$OVERHEAD_JOBS)" test "${READING_RECEIVED:-0}" -eq "$OVERHEAD_JOBS"
check "no job failed in any bench round" test "$(sqlite3 "$DB_FILE" 'select count(*) from failed_jobs')" -eq "$failed_before"
art depfloy:queue-stats --once --queues=redis:bench > "$WORK/bench-after.out" 2>/dev/null
echo '{"rows":{"redis:bench":{"supported":true,"pending":0,"delayed":0,"reserved":0}}}' > "$WORK/bench-after.expect"
checker "bench queue fully drained" snapshot "$WORK/bench-after.out" "$WORK/bench-after.expect"
check "no package log line or warning in worker output / laravel.log (D5)" \
  sh -c "! grep -iE 'absent\.sock|stale\.sock|s\.sock|depfloy|udg|warning' '$WORK'/worker-bench-*.out '$WORK'/worker-bench-*.err '$APP/storage/logs/'*.log 2>/dev/null"
checker "bench datagrams valid against schema" schema "$WORK/bench-read.jsonl"

# ---------------------------------------------------------------------------------------------
section "per-send cost, in-process (D3)"
US_ABSENT="$(art e2e:bench-sender "$WORK/absent.sock" | tail -1)"
US_REFUSED="$(art e2e:bench-sender "$WORK/stale.sock" | tail -1)"
listener_start "$WORK/micro-full.jsonl" hold
US_FULL="$(art e2e:bench-sender "$SOCK" | tail -1)"
listener_stop
: > "$WORK/micro-read.jsonl"
listener_start "$WORK/micro-read.jsonl" read
US_READ="$(art e2e:bench-sender "$SOCK" --count=2000 | tail -1)"
sleep 0.5; listener_stop
echo "      microseconds per send: absent=$US_ABSENT refused=$US_REFUSED full=$US_FULL reading=$US_READ"
lt100() { awk -v x="$1" 'BEGIN {exit !(x > 0 && x < 100)}'; }
check "send with socket absent costs < 100 us ($US_ABSENT)" lt100 "$US_ABSENT"
check "send with socket refused costs < 100 us ($US_REFUSED)" lt100 "$US_REFUSED"
check "send with buffer full costs < 100 us ($US_FULL)" lt100 "$US_FULL"
check "send with a reading receiver costs < 100 us ($US_READ)" lt100 "$US_READ"
fi

# ---------------------------------------------------------------------------------------------
. "$HERE/failed-jobs.sh"

# ---------------------------------------------------------------------------------------------
section "result"
echo "laravel/framework $FRAMEWORK_VERSION, php $PHP_VERSION, $(uname -sm)"
echo "RESULT: $PASSES passed, $FAILS failed"
echo "log: $LOG"
[ "$FAILS" -eq 0 ]
