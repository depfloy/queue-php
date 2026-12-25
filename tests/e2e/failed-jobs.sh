# Sourced by run.sh: the `depfloy:queue-failed` phases (FAILURE-MODES.md section F).
# Uses run.sh's app, helpers and Redis container. shellcheck shell=bash

ALL_OUT="$WORK/failed-all.jsonl"      # every stdout line of the command
LIST_OUT="$WORK/failed-list.jsonl"    # every line printed by `list`
FENV=()                               # extra environment for the app (which store, which database)
: > "$ALL_OUT"; : > "$LIST_OUT"

# Same retry id is needed by `queue:retry`, so the store is chosen by environment only.
fart() { app_env ${FENV[@]+"${FENV[@]}"} "$PHP_BIN" -d memory_limit=128M "$APP/artisan" "$@"; }

# fq <args...>  runs the command; output in $OUT, exit code in $RC
OUT="$WORK/failed.out"; ERR="$WORK/failed.err"; RC=0
fq() {
  fart depfloy:queue-failed "$@" > "$OUT" 2> "$ERR"; RC=$?
  cat "$OUT" >> "$ALL_OUT"
  if [ "${1:-}" = "list" ]; then cat "$OUT" >> "$LIST_OUT"; fi
}
jqt() { jq -e "$@" "$OUT" >/dev/null || { echo "      got: rc=$RC $(cut -c1-400 "$OUT") $(head -c 300 "$ERR")"; return 1; }; }
rc_is() { [ "$RC" -eq "$1" ] || { echo "      rc=$RC"; return 1; }; }

fpush() { fart e2e:push "$@" --secret="$SECRET" >/dev/null; }
# fwork <connection> <queue>
fwork() {
  fart queue:work "$1" --queue="$2" --stop-when-empty --sleep=0 --memory=512 > "$WORK/worker-failed.out" 2>&1
}
# row <job>: id of the newest listed failure of this job
row() { fart depfloy:queue-failed list --job="App\\Jobs\\$1" | jq -r '.jobs[0].id // empty'; }
ran() { grep -cx "$1" "$APP/storage/app/e2e-ran.log" 2>/dev/null; }
fix() { touch "$APP/storage/app/e2e-fixed"; }
unfix() { rm -f "$APP/storage/app/e2e-fixed" "$APP/storage/app/e2e-ran.log" "$APP/storage/app/e2e-retry.log"; }

prepare_app() {
  mkdir -p "$APP/storage/app"
  sed -i.bak "s#'timezone' => .*#'timezone' => 'Asia/Tokyo',#" "$APP/config/app.php"
  cat >> "$APP/routes/console.php" <<'PHP'

// Test-only: one line per JobRetryRequested.
Illuminate\Support\Facades\Event::listen(Illuminate\Queue\Events\JobRetryRequested::class, function ($event) {
    file_put_contents(storage_path('app/e2e-retry.log'), json_decode($event->job->payload)->displayName . "\n", FILE_APPEND);
});
PHP
  check "app timezone is Asia/Tokyo (F6)" test "$(art tinker --execute="echo date_default_timezone_get();" 2>/dev/null)" = "Asia/Tokyo"
}

# failed_core <label> <queue connection>: list, filters, paging, show, retry, forget on one store
failed_core() {
  local label="$1" conn="$2" t0 t1 id id2 total cursor ids page
  section "failed jobs: $label (F1-F4 F6-F9 F12-F16)"
  unfix
  fart queue:flush >/dev/null
  fq list
  check "[$label] empty store: supported, no jobs, next null" jqt '.supported==true and .jobs==[] and .next==null'

  t0=$(date +%s)
  fpush FixableJob --connection="$conn" --queue=reports --count=3
  fpush FixableJobTwo --connection="$conn" --queue=reports
  fpush ChainedFailJob --connection="$conn"
  fpush HostileTextJob --connection="$conn"
  fpush BigFailJob --connection="$conn"
  fwork "$conn" reports; fwork "$conn" default
  t1=$(date +%s)

  fq list
  check "[$label] list exits 0 with one line" test "$RC" -eq 0 -a "$(grep -c . "$OUT")" -eq 1
  check "[$label] seven failures, newest first" jqt '[.jobs[].job|sub(".*\\\\";"")] ==
    ["BigFailJob","HostileTextJob","ChainedFailJob","FixableJobTwo","FixableJob","FixableJob","FixableJob"] and .next==null'
  check "[$label] failed_at inside the test's clock window ($t0..$t1)" jqt --argjson a "$t0" --argjson b "$t1" \
    'all(.jobs[]; .failed_at>=$a and .failed_at<=$b)'
  check "[$label] exception is the outer class; unrecognisable text is null (F2)" jqt '[.jobs[0:4][].exception] ==
    ["DomainException",null,"RuntimeException","DomainException"]'
  check "[$label] connection and queue" jqt --arg c "$conn" '.jobs[0].connection==$c and .jobs[0].queue=="default" and .jobs[6].queue=="reports"'

  fq list --job='App\Jobs\FixableJob'
  check "[$label] --job is exact, not a prefix" jqt '(.jobs|length)==3 and all(.jobs[]; .job=="App\\Jobs\\FixableJob")'
  fq list --job='App\Jobs\Fixable'
  check "[$label] --job with only the start of a name finds nothing" jqt '.jobs==[] and .next==null'
  fq list --job="$SECRET"
  check "[$label] --job does not match text inside the arguments" jqt '.jobs==[]'
  fq list --queue=reports
  check "[$label] --queue" jqt '(.jobs|length)==4 and all(.jobs[]; .queue=="reports")'
  fq list --connection="$conn"
  check "[$label] --connection matches" jqt '(.jobs|length)==7'
  fq list --connection=elsewhere
  check "[$label] --connection without a match" jqt '.jobs==[]'
  fq list --since=$((t1 + 1))
  check "[$label] --since after the last failure" jqt '.jobs==[]'
  fq list --until=$((t0 - 1))
  check "[$label] --until before the first failure" jqt '.jobs==[]'
  fq list
  local newest; newest="$(jq '.jobs[0].failed_at' "$OUT")"
  fq list --since="$newest" --until="$newest" --job='App\Jobs\BigFailJob'
  check "[$label] --since and --until include their own second" jqt '(.jobs|length)==1'
  fq list --job='App\Jobs\FixableJob' --queue=reports --connection="$conn" --since="$t0" --until="$t1" --limit=2
  check "[$label] all filters together, with paging" jqt '(.jobs|length)==2 and .next!=null'
  fq list --job='App\Jobs\FixableJob' --queue=reports --limit=2 --before="$(jq -r .next "$OUT")"
  check "[$label] filtered second page holds the last job" jqt '(.jobs|length)==1 and .next==null'

  # Walk all pages; between page 1 and 2 a new job fails and the cursor's own job is deleted.
  ids="$WORK/failed-ids"; : > "$ids"
  fq list --limit=3; cursor="$(jq -r .next "$OUT")"; jq -r '.jobs[].id' "$OUT" >> "$ids"
  check "[$label] first page is full and has a cursor" jqt '(.jobs|length)==3 and (.next|type)=="string"'
  id="$(jq -r '.jobs[2].id' "$OUT")"
  fq forget "$id"
  check "[$label] forget one id" jqt '.type=="result" and .action=="forget" and .done==1 and .missing==[] and .failed==[]'
  fpush FixableJobTwo --connection="$conn" --queue=late; fwork "$conn" late
  page=1
  while [ "$cursor" != "null" ] && [ $page -lt 10 ]; do
    fq list --limit=3 --before="$cursor"; cursor="$(jq -r .next "$OUT")"; jq -r '.jobs[].id' "$OUT" >> "$ids"; page=$((page + 1))
  done
  check "[$label] pages: all 7 once, none repeated or skipped (F3)" test "$(wc -l < "$ids" | tr -d ' ')/$(sort -u "$ids" | wc -l | tr -d ' ')/$page" = "7/7/3"

  id="$(row BigFailJob)"
  fq show "$id"
  check "[$label] show without --payload has no payload key" jqt --arg i "$id" '.type=="failed_job" and .job.id==$i and (.job|has("payload")|not) and .job.exception=="DomainException"'
  check "[$label] message cut to 4096 bytes, on a character" jqt '(.job.message|utf8bytelength) as $n | $n<=4096 and $n>=4093 and (.job.message|contains("\ufffd")|not)'
  check "[$label] trace starts with file and line" jqt '(.job.trace|test("BigFailJob.php:[0-9]+\nStack trace:\n#0 ")) and (.job.trace|utf8bytelength)<=65536'
  fq show "$id" --payload
  check "[$label] show --payload: cut to 65536 bytes" jqt '(.job.payload|utf8bytelength) as $n | $n<=65536 and $n>=65533 and (.job.payload|startswith("{\"uuid\""))'
  id="$(row ChainedFailJob)"
  if [ -n "$id" ]; then fail "[$label] the forgotten ChainedFailJob is still listed"; else pass "[$label] the forgotten job is gone"; fi
  id="$(row FixableJobTwo)"
  fq show "$id" --payload
  check "[$label] show of a small job: full message and payload" jqt --arg s "$SECRET" '.job.message==("not fixed yet "+$s) and (.job.payload|fromjson|.displayName)=="App\\Jobs\\FixableJobTwo"'
  fq show no-such-id
  check "[$label] show of an unknown id: not found, exit 1" jqt '.=={"v":1,"type":"error","error":"not found"}'
  check "[$label]   ... exit code" rc_is 1

  # retry
  fix; rm -f "$APP/storage/app/e2e-retry.log"
  id="$(row FixableJobTwo)"
  fq retry "$id" no-such-id "$id" "${id}abc"
  check "[$label] retry: one queued, unknown ids in missing, repeated id once" jqt --arg x "${id}abc" '.action=="retry" and .done==1 and .missing==["no-such-id",$x] and .failed==[] and (has("more")|not)'
  check "[$label]   ... exit code 0" rc_is 0
  check "[$label] JobRetryRequested fired once" test "$(grep -c . "$APP/storage/app/e2e-retry.log")" -eq 1
  fart depfloy:queue-stats --once --queues="$conn:late" > "$WORK/failed-stats.out" 2>/dev/null
  check "[$label] the job is back on its own queue, once (F13 F15)" sh -c "jq -e --arg c '$conn' '.queues[]|select(.connection==\$c and .queue==\"late\")|.pending==1' '$WORK/failed-stats.out' >/dev/null"
  fq show "$id"
  check "[$label] its record is gone" jqt '.error=="not found"'
  fwork "$conn" late
  check "[$label] and it succeeds" test "$(ran FixableJobTwo)" = "1"
  check "[$label] and does not fail again" test -z "$(row FixableJobTwo | grep -x "$id")"

  # bulk
  fq retry --job='App\Jobs\FixableJob'
  check "[$label] retry --job queues exactly its three jobs" jqt '.done==3 and .missing==[] and .failed==[] and (has("more")|not)'
  fwork "$conn" reports
  check "[$label] all three succeed" test "$(ran FixableJob)" = "3"
  fq retry --job='App\Jobs\FixableJob'
  check "[$label] nothing left to retry" jqt '.done==0 and .missing==[] and .failed==[]'
  fq forget --job='App\Jobs\BigFailJob'
  check "[$label] forget --job" jqt '.action=="forget" and .done==1'
  fq forget no-such-id
  check "[$label] forget of an unknown id is missing" jqt '.done==0 and .missing==["no-such-id"]'

  # queue:retry must accept what list prints (F7)
  id="$(row HostileTextJob)"
  fart queue:retry "$id" > "$WORK/failed-qr.out" 2>&1
  check "[$label] queue:retry accepts the listed id" test -z "$(row HostileTextJob)"
  fwork "$conn" default
  fart queue:flush >/dev/null
}

# ---------------------------------------------------------------------------------------------
section "failed jobs: app preparation"
command -v jq >/dev/null || { echo "jq is needed"; exit 2; }
prepare_app

FENV=(QUEUE_FAILED_DRIVER=database-uuids)
failed_core "database-uuids on sqlite, redis queue" redis
FENV=(QUEUE_FAILED_DRIVER=database-uuids QUEUE_CONNECTION=redis)
failed_core "database-uuids on sqlite, database queue" database
FENV=(QUEUE_FAILED_DRIVER=file)
failed_core "file" redis

# ---------------------------------------------------------------------------------------------
section "failed jobs: integer ids (database driver) (F7 F14)"
FENV=(QUEUE_FAILED_DRIVER=database-uuids); unfix
fpush FixableJob --connection=redis --count=2; fwork redis default
FENV=(QUEUE_FAILED_DRIVER=database)
fq list
check "ids are the integer column, as strings" jqt '(.jobs|length)==2 and all(.jobs[]; .id|test("^[0-9]+$"))'
id="$(jq -r '.jobs[0].id' "$OUT")"; id2="$(jq -r '.jobs[1].id' "$OUT")"
fq show "$id"; check "show by integer id" jqt --arg i "$id" '.job.id==$i'
fq forget "${id}abc" "0$id"; check "'<id>abc' and '0<id>' are not <id>" jqt '.done==0 and (.missing|length)==2'
fart queue:retry "$id2" >/dev/null 2>&1
fix; fq retry "$id"
check "retry by integer id" jqt '.done==1 and .missing==[]'
fwork redis default
check "both jobs then succeed" test "$(ran FixableJob)" = "2"

# ---------------------------------------------------------------------------------------------
section "failed jobs: retryUntil and used attempts (F12)"
FENV=(QUEUE_FAILED_DRIVER=database-uuids); unfix
fpush DeadlineJob --connection=redis; fpush AlwaysFailJob --connection=redis
fwork redis default
fq list; check "both failed" jqt '(.jobs|length)==2'
id="$(row AlwaysFailJob)"
fq show "$id" --payload; check "the stored payload carries used attempts" jqt '(.job.payload|fromjson|.attempts)>=1'
fix; fq retry --job='App\Jobs\DeadlineJob'
check "deadline job queued" jqt '.done==1'
fwork redis default
check "deadline renewed: the job ran instead of failing at once" test "$(ran DeadlineJob)" = "1"
fq retry "$id"
redis_cli LINDEX queues:default 0 > "$WORK/failed-raw.json"
check "attempts reset to 0 on the queue" jq -e '.attempts==0' "$WORK/failed-raw.json"
fart queue:flush >/dev/null; redis_cli FLUSHALL >/dev/null

# ---------------------------------------------------------------------------------------------
section "failed jobs: retries that cannot be queued keep the record (F10 F11)"
unfix; fpush FixableJob --connection=redis --count=5; fwork redis default
fq list; ids=($(jq -r '.jobs[].id' "$OUT"))
sqlite3 "$DB_FILE" "update failed_jobs set connection='sync' where uuid='${ids[0]}';
  update failed_jobs set connection='gone' where uuid='${ids[1]}';
  update failed_jobs set payload='not json' where uuid='${ids[2]}';
  update failed_jobs set connection='beanstalkd' where uuid='${ids[3]}';"
fq retry "${ids[@]}"
check "each reason is reported and the good one is queued" jqt --arg a "${ids[0]}" --arg b "${ids[1]}" --arg c "${ids[2]}" --arg d "${ids[3]}" \
  '.done==1 and .missing==[] and (.failed|length)==4 and .failed[0:3]==[{id:$a,error:"connection keeps no jobs"},{id:$b,error:"connection is not configured"},{id:$c,error:"payload cannot be read"}]
   and .failed[3].id==$d and (.failed[3].error|startswith("not queued: "))'
check "partial success exits 0" rc_is 0
fq list; check "the four records are still there; unreadable payload lists job null" jqt --arg c "${ids[2]}" '(.jobs|length)==4 and (.jobs[]|select(.id==$c)|.job==null)'
fart queue:flush >/dev/null
fpush FixableJob --connection=redis; redis_cli LLEN queues:default >/dev/null; fwork redis default
id="$(row FixableJob)"
FENV+=(REDIS_PORT=1); fq retry "$id"
check "Redis down: reported by class name only, record kept" jqt --arg i "$id" '.done==0 and .failed[0].id==$i and (.failed[0].error|test("^not queued: [A-Za-z\\\\]+$"))'
FENV=(QUEUE_FAILED_DRIVER=database-uuids); fq show "$id"
check "record still there" jqt --arg i "$id" '.job.id==$i'

# ---------------------------------------------------------------------------------------------
section "failed jobs: arguments (F17 F18)"
fq list; before="$(jq '.jobs|length' "$OUT")"
bad() { fq "$@"; check "invalid arguments: ${*:-(none)}" sh -c "[ $RC -eq 1 ] && [ \"\$(cat '$OUT')\" = '{\"v\":1,\"type\":\"error\",\"error\":\"invalid arguments\"}' ]"; }
bad; bad purge; bad list extra; bad list --limit=0; bad list --limit=201; bad list --limit=x; bad list --since=x; bad list --until=-5
bad list --before=garbage; bad list --before=bnVsbA; bad list --payload; bad list --nope; bad list --limit
bad show; bad show a b; bad show a --job=x; bad retry; bad forget; bad retry --job=; bad forget --job=
bad forget "$id" --job='App\Jobs\FixableJob'; bad retry "$id" --queue=default; bad forget ''
fq retry all; check "'all' is an unknown id, not everything" jqt '.done==0 and .missing==["all"]'
fq forget all; check "forget all: same" jqt '.done==0 and .missing==["all"]'
fq list; check "nothing was removed by any of these" jqt --argjson n "$before" '(.jobs|length)==$n and $n>0'
fq list --limit=200 --job= --queue= --connection= --before=
check "empty filters mean no filter" jqt '.jobs|length>0'

# ---------------------------------------------------------------------------------------------
section "failed jobs: stores that keep nothing or are down (F19 F20)"
FENV=(QUEUE_FAILED_DRIVER=null)
fq list; check "null store: not kept, exit 0" jqt '.=={"v":1,"type":"failed_jobs","supported":false,"reason":"not kept","jobs":[],"next":null}'
check "  ... exit code 0" rc_is 0
fq show x; check "null store: show not found" jqt '.error=="not found"'
fq forget x; check "null store: forget reports missing" jqt '.done==0 and .missing==["x"]'
fq retry --job=x; check "null store: bulk does nothing" jqt '.done==0 and .missing==[] and .failed==[]'
FENV=(QUEUE_FAILED_DRIVER=database-uuids DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=1 DB_DATABASE=x DB_USERNAME="$SECRET" DB_PASSWORD="$SECRET")
fq list; check "database down: store unavailable, exit 0" jqt '.supported==false and .reason=="store unavailable" and .jobs==[] and .next==null'
check "  ... exit code 0" rc_is 0
cat "$ERR" > "$WORK/failed-down.err"
for a in 'show x' 'retry x' 'forget x' 'retry --job=x'; do
  # shellcheck disable=SC2086
  fq $a; cat "$ERR" >> "$WORK/failed-down.err"
  check "database down: $a -> store unavailable, exit 1" sh -c "[ $RC -eq 1 ] && grep -q '\"error\":\"store unavailable\"' '$OUT'"
done
checker "no credentials or host details on stderr" absent "$SECRET" "$WORK/failed-down.err"
checker "no address on stderr" absent "127.0.0.1" "$WORK/failed-down.err"
touch "$WORK/empty.sqlite"
FENV=(QUEUE_FAILED_DRIVER=database-uuids DB_DATABASE="$WORK/empty.sqlite")
fq list; check "missing table: store unavailable" jqt '.reason=="store unavailable"'

# ---------------------------------------------------------------------------------------------
section "failed jobs: bulk limit (F16)"
FENV=(QUEUE_FAILED_DRIVER=database-uuids); redis_cli FLUSHALL >/dev/null; fart queue:flush >/dev/null; unfix
fpush FixableJob --connection=redis; fwork redis default
multiply() { # <db> <copies> <extra payload bytes>
  sqlite3 "$1" "with recursive n(i) as (select 1 union all select i+1 from n where i<$2)
    insert into failed_jobs(uuid,connection,queue,payload,exception,failed_at)
    select 'copy-'||i, connection, queue,
      substr(payload,1,length(payload)-1)||',\"pad\":\"'||hex(zeroblob($3/2))||'\"}', exception, failed_at
    from n, (select * from failed_jobs order by id limit 1);"
}
multiply "$DB_FILE" 1000 0
fq retry --job='App\Jobs\FixableJob'; check "first call takes 1000 and says more" jqt '.done==1000 and .more==true and .failed==[]'
check "1000 jobs queued" test "$(redis_cli LLEN queues:default | tr -d '\r')" = "1000"
fq list; check "the newest one is left (oldest first)" jqt '(.jobs|length)==1 and .jobs[0].id=="copy-1000"'
fq retry --job='App\Jobs\FixableJob'; check "second call takes the rest, without more" jqt '.done==1 and (has("more")|not)'
redis_cli FLUSHALL >/dev/null

section "failed jobs: 20,000 rows with 20 KB payloads under memory_limit=128M (F5)"
fpush FixableJob --connection=redis; fwork redis default
cp "$DB_FILE" "$WORK/big.sqlite"; multiply "$WORK/big.sqlite" 20000 20000
echo "      database size: $(du -m "$WORK/big.sqlite" | cut -f1) MB"
FENV=(QUEUE_FAILED_DRIVER=database-uuids DB_DATABASE="$WORK/big.sqlite")
timed() { local a b; a=$(now_ms); fq "$@"; b=$(now_ms); echo "      $1 ${2:-} ${3:-}: $((b - a)) ms incl. boot"; }
timed list --limit=200; check "first page" jqt '(.jobs|length)==200 and .next!=null'
timed list --limit=200 --job='App\Jobs\Nothing'; check "a filter without matches scans the table and answers" jqt '.jobs==[]'
timed forget --job='App\Jobs\FixableJob'; check "bulk forget takes 1000" jqt '.done==1000 and .more==true'
rm -f "$WORK/big.sqlite"
FENV=(QUEUE_FAILED_DRIVER=database-uuids); fart queue:flush >/dev/null

# ---------------------------------------------------------------------------------------------
# F21: the same core on PostgreSQL and MySQL, in containers of our own.
free_port() { local c; while :; do c=$((20000 + RANDOM % 20000)); nc -z 127.0.0.1 $c 2>/dev/null || { echo $c; return; }; done; }
for engine in ${DATABASES-pgsql mysql}; do
  port="$(free_port)"; name="dq-failed-$engine-$RUN_ID"
  DB_CONTAINERS+=("$name")
  case "$engine" in
    pgsql) docker run -d --name "$name" -p "127.0.0.1:$port:5432" -e POSTGRES_PASSWORD=e2e -e POSTGRES_DB=e2e "${POSTGRES_IMAGE:-postgres:16}" >/dev/null; user=postgres ;;
    mysql) docker run -d --name "$name" -p "127.0.0.1:$port:3306" -e MYSQL_ROOT_PASSWORD=e2e -e MYSQL_DATABASE=e2e "${MYSQL_IMAGE:-mysql:8.4}" >/dev/null; user=root ;;
  esac
  FENV=(QUEUE_FAILED_DRIVER=database-uuids DB_CONNECTION="$engine" DB_HOST=127.0.0.1 DB_PORT="$port" DB_DATABASE=e2e DB_USERNAME="$user" DB_PASSWORD=e2e)
  up=1
  for _ in $(seq 1 90); do fart migrate --force >/dev/null 2>&1 && { up=0; break; }; sleep 1; done
  check "$engine container $name is up and migrated" test $up -eq 0
  [ $up -eq 0 ] || continue
  failed_core "database-uuids on $engine" redis
  # Integer ids on the same table, where MySQL would read 12abc as 12.
  unfix; fpush FixableJob --connection=redis; fwork redis default
  FENV[0]=QUEUE_FAILED_DRIVER=database
  id="$(row FixableJob)"
  fq forget "${id}abc" 99999999999999999999
  check "[$engine] '<id>abc' and an out-of-range id are missing (F14)" jqt '.done==0 and (.missing|length)==2'
  fq forget "$id"; check "[$engine] the real integer id works" jqt '.done==1'
  docker rm -f "$name" >/dev/null
done
FENV=()

# ---------------------------------------------------------------------------------------------
section "failed jobs: every line printed above"
echo "      lines: $(grep -c . "$ALL_OUT"), of list: $(grep -c . "$LIST_OUT")"
E2E_SCHEMA_ID=https://depfloy.com/schemas/queues/failed-v1.schema.json \
  checker "all output valid against failed-v1.schema.json" schema "$ALL_OUT"
checker "no exception message or payload in any list line (F1)" absent "$SECRET" "$LIST_OUT"
checker "no payload fragment in any list line" absent "CallQueuedHandler" "$LIST_OUT"
redis_cli FLUSHALL >/dev/null; unfix
