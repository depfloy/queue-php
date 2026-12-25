<?php

declare(strict_types=1);

/*
 * Test-only assertions for run.sh. Every subcommand prints "ok: ..." or "FAIL: ..." lines and
 * exits 1 when anything failed.
 *
 *   check.php schema   <file>                    every line is a JSON object valid against E2E_SCHEMA_ID
 *   check.php snapshot <file> <expect.json>      rows of the LAST snapshot line match
 *   check.php events   <file> <expect.json>      exact multiset of job|outcome|attempt (+ details)
 *   check.php absent   <needle> <file>...        needle appears in none of the files
 *   check.php count    <file>                    print number of non-empty lines
 */

require getenv('E2E_TOOLS') . '/vendor/autoload.php';

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

$failed = 0;

function ok(string $m): void
{
    echo "ok: $m\n";
}

function bad(string $m): void
{
    global $failed;
    $failed++;
    echo "FAIL: $m\n";
}

function lines(string $file): array
{
    if (! is_file($file)) {
        return [];
    }

    return array_values(array_filter(array_map('trim', file($file)), fn ($l) => $l !== ''));
}

$cmd = $argv[1] ?? '';

switch ($cmd) {
    case 'count':
        echo count(lines($argv[2])), "\n";
        exit(0);

    case 'schema':
        $schemaId = getenv('E2E_SCHEMA_ID');
        $schemaFile = getenv('E2E_SCHEMA_DIR') . '/' . basename($schemaId);
        $validator = new Validator();
        $validator->resolver()->registerFile($schemaId, $schemaFile);
        $all = lines($argv[2]);
        $invalid = 0;

        foreach ($all as $i => $line) {
            $data = json_decode($line);

            if (! is_object($data)) {
                bad("line " . ($i + 1) . " of " . basename($argv[2]) . " is not a JSON object: " . substr($line, 0, 120));
                $invalid++;
                continue;
            }

            $result = $validator->validate($data, $schemaId);

            if (! $result->isValid()) {
                $err = json_encode((new ErrorFormatter())->format($result->error(), false));
                bad("line " . ($i + 1) . " of " . basename($argv[2]) . " fails schema: $err :: " . substr($line, 0, 200));
                $invalid++;
            }
        }

        if (count($all) === 0) {
            bad(basename($argv[2]) . ': no lines to validate');
        } elseif ($invalid === 0) {
            ok(count($all) . ' line(s) of ' . basename($argv[2]) . ' valid against protocol/' . basename($schemaId));
        }
        break;

    case 'snapshot':
        $all = lines($argv[2]);
        $expect = json_decode(file_get_contents($argv[3]), true);
        $last = json_decode(end($all) ?: 'null', true);

        if (! is_array($last) || ($last['type'] ?? null) !== 'snapshot') {
            bad('no snapshot line');
            break;
        }

        $rows = [];

        foreach ($last['queues'] as $row) {
            $key = $row['connection'] . ':' . $row['queue'];

            if (isset($rows[$key])) {
                bad("duplicate row $key");
            }

            $rows[$key] = $row;
        }

        if (isset($expect['row_count'])) {
            count($rows) === $expect['row_count']
                ? ok('row count ' . count($rows))
                : bad('row count ' . count($rows) . ', expected ' . $expect['row_count'] . ' (' . implode(',', array_keys($rows)) . ')');
        }

        foreach ($expect['rows'] as $key => $want) {
            $row = $rows[$key] ?? null;

            if ($row === null) {
                bad("row $key missing (have: " . implode(',', array_keys($rows)) . ')');
                continue;
            }

            $errors = [];

            foreach ($want as $field => $value) {
                if ($field === 'oldest') {
                    $age = $row['oldest_pending_age_ms'] ?? null;
                    if ($value === 'null' && $age !== null) {
                        $errors[] = "oldest_pending_age_ms=$age, expected null";
                    }
                    if ($value === 'set' && (! is_int($age) || $age < 0)) {
                        $errors[] = 'oldest_pending_age_ms=' . json_encode($age) . ', expected int >= 0';
                    }
                    continue;
                }

                if (($row[$field] ?? null) !== $value) {
                    $errors[] = "$field=" . json_encode($row[$field] ?? null) . ', expected ' . json_encode($value);
                }
            }

            $errors === []
                ? ok("row $key " . json_encode(array_diff_key($row, array_flip(['connection', 'queue']))))
                : bad("row $key: " . implode('; ', $errors));
        }
        break;

    case 'events':
        $events = array_map(fn ($l) => json_decode($l, true), lines($argv[2]));
        $expect = json_decode(file_get_contents($argv[3]), true);
        $got = [];

        foreach ($events as $e) {
            $short = substr((string) strrchr('\\' . $e['job'], '\\'), 1);
            $got[] = $short . '|' . $e['outcome'] . '|' . $e['attempt'];
        }

        $want = $expect['multiset'];
        sort($got);
        sort($want);

        $got === $want
            ? ok(count($got) . ' event(s), exactly the expected job|outcome|attempt multiset')
            : bad("event multiset mismatch\n  got:  " . implode(' ', $got) . "\n  want: " . implode(' ', $want));

        foreach ($events as $e) {
            $short = substr((string) strrchr('\\' . $e['job'], '\\'), 1);
            $tag = "$short/{$e['outcome']}/a{$e['attempt']}";

            foreach ($expect['connection'] ?? [] as $c) {
                if ($e['connection'] !== $c) {
                    bad("$tag connection {$e['connection']}, expected $c");
                }
            }

            if (isset($expect['queue']) && $e['queue'] !== $expect['queue']) {
                bad("$tag queue {$e['queue']}, expected {$expect['queue']}");
            }

            if (isset($expect['pid']) && $e['pid'] !== (int) $expect['pid']) {
                bad("$tag pid {$e['pid']}, expected {$expect['pid']}");
            }

            if (($e['runtime'] ?? null) !== 'php') {
                bad("$tag runtime " . json_encode($e['runtime'] ?? null));
            }

            if (isset($expect['duration'][$short])) {
                [$lo, $hi] = $expect['duration'][$short];
                if ($e['duration_ms'] < $lo || $e['duration_ms'] > $hi) {
                    bad("$tag duration_ms {$e['duration_ms']} outside [$lo, $hi]");
                }
            }

            $key = "$short|{$e['outcome']}";
            if (array_key_exists($key, $expect['exception'] ?? [])) {
                $wantEx = $expect['exception'][$key];
                if (($e['exception'] ?? null) !== $wantEx) {
                    bad("$tag exception " . json_encode($e['exception'] ?? null) . ', expected ' . json_encode($wantEx));
                }
            }

            if (! is_int($e['memory_peak_bytes'] ?? null) || $e['memory_peak_bytes'] <= 0) {
                bad("$tag memory_peak_bytes " . json_encode($e['memory_peak_bytes'] ?? null));
            }

            if (array_key_exists('wait_ms', $e) && $e['wait_ms'] !== null && $e['wait_ms'] > 120000) {
                bad("$tag wait_ms {$e['wait_ms']} implausible");
            }
        }

        $durations = array_map(fn ($e) => $e['duration_ms'], $events);
        $waits = array_filter(array_map(fn ($e) => $e['wait_ms'] ?? null, $events), fn ($w) => $w !== null);
        ok('detail checks done; duration_ms min/max ' . (min($durations ?: [0])) . '/' . (max($durations ?: [0]))
            . ', wait_ms present on ' . count($waits) . '/' . count($events));
        break;

    case 'absent':
        $needle = $argv[2];

        foreach (array_slice($argv, 3) as $file) {
            if (! is_file($file)) {
                continue;
            }

            str_contains(file_get_contents($file), $needle)
                ? bad("'$needle' found in " . basename($file))
                : ok("'$needle' not in " . basename($file));
        }
        break;

    default:
        fwrite(STDERR, "unknown subcommand\n");
        exit(2);
}

exit($failed > 0 ? 1 : 0);
