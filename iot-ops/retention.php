<?php
/**
 * Retention for the machine-data tables. CLI only, lives outside public_html.
 *
 *   php retention.php            report only, deletes nothing
 *   php retention.php apply      delete what the report lists
 *
 * Why this exists: iot_event grows by about 5,000 rows a day (1.8 M a year)
 * and this hosting account has been flagged for database load before. Left
 * alone the raw table is the thing that will eventually cause trouble.
 *
 * What is kept FOREVER, and must never be trimmed:
 *   iot_state       the downtime/utilisation history every report is built on
 *   iot_production  operator entries - the only source of quality data
 *   iot_machine     machine identity
 *   iot_current     one row per data item, fixed size
 *
 * What is trimmed:
 *   iot_event       raw readings, kept RAW_DAYS days
 *   iot_batch_log   collector delivery receipts, kept LOG_DAYS days
 *
 * The trade-off is deliberate and worth stating: iot_event is what iot_state
 * was rebuilt from on 17 Dec 2026 after a bad merge. Past RAW_DAYS that
 * rebuild is no longer possible, so RAW_DAYS is set generously and the job
 * refuses to run if iot_state looks emptier than the events it is about to
 * delete - which is the signature of exactly that kind of accident.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit("not found\n"); }

require_once __DIR__ . '/../iot/_common.php';

const RAW_DAYS = 120;   /* iot_event */
const LOG_DAYS = 30;    /* iot_batch_log */

$apply = (isset($argv[1]) && $argv[1] === 'apply');
$cn = gv_db();
if (!$cn) { fwrite(STDERR, "database unavailable\n"); exit(1); }

$rawCut = sql_utc(strtotime('-' . RAW_DAYS . ' days'));     /* iot_event.ts is UTC */
$logCut = sql_local(strtotime('-' . LOG_DAYS . ' days'));   /* received_at is IST */

echo "retention " . ($apply ? "APPLY" : "report only") . "  " . date('Y-m-d H:i:s T') . "\n";
echo "  iot_event      keep " . RAW_DAYS . " days, cut before $rawCut (UTC)\n";
echo "  iot_batch_log  keep " . LOG_DAYS . " days, cut before $logCut (IST)\n\n";

/* ---- safety gate: never trim raw events when the derived history is thin */
$ev = (int) $cn->query("SELECT COUNT(*) n FROM iot_event")->fetch_assoc()['n'];
$old = (int) $cn->query("SELECT COUNT(*) n FROM iot_event WHERE ts < '$rawCut'")->fetch_assoc()['n'];
$stx = (int) $cn->query("SELECT COUNT(*) n FROM iot_state")->fetch_assoc()['n'];
$exx = (int) $cn->query("SELECT COUNT(*) n FROM iot_event WHERE type='EXECUTION'")->fetch_assoc()['n'];

printf("  iot_event      %7d rows, %7d older than the cut\n", $ev, $old);
printf("  iot_state      %7d intervals from %d EXECUTION readings\n", $stx, $exx);

if ($exx > 0 && $stx < $exx * 0.5) {
    fwrite(STDERR, "\nREFUSING: iot_state holds $stx intervals but iot_event holds $exx "
        . "EXECUTION readings.\nThe derived history looks incomplete, so the raw readings it "
        . "would be rebuilt from\nare staying put. Rebuild iot_state first, then re-run.\n");
    exit(2);
}

$bl  = (int) $cn->query("SELECT COUNT(*) n FROM iot_batch_log")->fetch_assoc()['n'];
$blo = (int) $cn->query("SELECT COUNT(*) n FROM iot_batch_log WHERE received_at < '$logCut'")->fetch_assoc()['n'];
printf("  iot_batch_log  %7d rows, %7d older than the cut\n", $bl, $blo);

if (!$apply) {
    echo "\nnothing deleted. re-run with 'apply' to delete the rows listed above.\n";
    exit(0);
}

/* Delete in small batches: a single large DELETE on shared hosting is what
   gets an account flagged in the first place. */
function trim_table($cn, $table, $col, $cut) {
    $gone = 0;
    while (true) {
        $cn->query("DELETE FROM $table WHERE $col < '$cut' LIMIT 1000");
        $n = $cn->affected_rows;
        $gone += $n;
        if ($n < 1000) { break; }
        usleep(200000);   /* 0.2s between batches */
    }
    echo "  $table: deleted $gone rows\n";
    return $gone;
}

echo "\n";
trim_table($cn, 'iot_event', 'ts', $rawCut);
trim_table($cn, 'iot_batch_log', 'received_at', $logCut);
echo "\ndone.\n";
