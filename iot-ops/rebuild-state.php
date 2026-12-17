<?php
/**
 * Rebuild iot_state for one machine from the permanent iot_event stream.
 * CLI only, lives outside public_html.
 *
 *   php rebuild-state.php <machine_id>          report only
 *   php rebuild-state.php <machine_id> apply    replace that machine's intervals
 *
 * iot_state is derived: every interval in it can be reconstructed from the
 * EXECUTION readings in iot_event, with mode and programme taken from the
 * CONTROLLER_MODE and PROGRAM readings in force when the interval began.
 *
 * It was needed on 17 Dec 2026. VMC-01 had two machine rows - one from before
 * the collector's uuid fix, one from after - whose state intervals overlapped
 * in time, so a merge keyed on "everything after the handover" deleted 47 of
 * the 49 intervals instead of moving them. The events were untouched, so this
 * put the history back. Operator-assigned reasons are matched by interval
 * start time and carried across.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit("not found\n"); }

require_once '/home/u537620103/domains/shubhampack.in/public_html/pms/iot/_common.php';
$cn  = gv_db();
$mid = isset($argv[1]) ? (int)$argv[1] : 0;
$apply = (isset($argv[2]) && $argv[2] === 'apply');
if (!$mid) { exit("need machine id\n"); }

function ev($cn, $mid, $type) {
    $rows = array();
    $q = $cn->query("SELECT ts, value_text FROM iot_event
                     WHERE machine_id=$mid AND type='$type' AND value_text IS NOT NULL
                     ORDER BY ts ASC, seq ASC");
    while ($r = $q->fetch_assoc()) $rows[] = $r;
    return $rows;
}

$exec = ev($cn, $mid, 'EXECUTION');
$mode = ev($cn, $mid, 'CONTROLLER_MODE');
$prog = ev($cn, $mid, 'PROGRAM');
echo "source events: EXECUTION=" . count($exec) . " CONTROLLER_MODE=" . count($mode)
   . " PROGRAM=" . count($prog) . "\n";
if (!$exec) exit("no EXECUTION events - nothing to rebuild\n");

// value in force at or before $ts
function at($rows, $ts) {
    $v = null;
    foreach ($rows as $r) { if ($r['ts'] <= $ts) $v = $r['value_text']; else break; }
    return ($v === null || strcasecmp($v, 'UNAVAILABLE') === 0) ? null : $v;
}

// collapse runs of the same execution value
$ivals = array();
foreach ($exec as $e) {
    $v = strtoupper(trim($e['value_text']));
    if ($v === '') continue;
    $n = count($ivals);
    if ($n && $ivals[$n-1]['state'] === $v) continue;   // no change, same interval continues
    $ivals[] = array('state' => $v, 'started_at' => $e['ts']);
}
// close each interval at the next one's start
for ($i = 0; $i < count($ivals); $i++) {
    $ivals[$i]['ended_at'] = isset($ivals[$i+1]) ? $ivals[$i+1]['started_at'] : null;
    $ivals[$i]['seconds']  = $ivals[$i]['ended_at']
        ? (int)round(ts_utc($ivals[$i]['ended_at']) - ts_utc($ivals[$i]['started_at']))
        : null;
    $ivals[$i]['mode']    = at($mode, $ivals[$i]['started_at']);
    $ivals[$i]['program'] = at($prog, $ivals[$i]['started_at']);
}

echo "rebuilt intervals: " . count($ivals) . "\n";
$byday = array();
foreach ($ivals as $v) {
    $d = substr($v['started_at'], 0, 10);
    if (!isset($byday[$d])) $byday[$d] = array('n' => 0, 'secs' => 0);
    $byday[$d]['n']++;
    $byday[$d]['secs'] += (int)$v['seconds'];
}
foreach ($byday as $d => $x) printf("   %s  %d intervals  %.1f h accounted\n", $d, $x['n'], $x['secs']/3600);
echo "\nfirst 6 and last 3:\n";
foreach ($ivals as $i => $v) {
    if ($i >= 6 && $i < count($ivals) - 3) continue;
    printf("   %-16s %s -> %-25s %7ss  mode=%-10s prog=%s\n",
        $v['state'], $v['started_at'], ($v['ended_at'] ?: 'OPEN'),
        ($v['seconds'] === null ? '-' : $v['seconds']),
        ($v['mode'] ?: '-'), ($v['program'] ?: '-'));
}

// preserve any operator-assigned reasons before we replace rows
$keep = array();
$q = $cn->query("SELECT started_at, reason_code, reason_note, reason_by, reason_at
                 FROM iot_state WHERE machine_id=$mid AND reason_code IS NOT NULL AND reason_code<>''");
while ($r = $q->fetch_assoc()) $keep[$r['started_at']] = $r;
echo "\noperator-assigned reasons to preserve: " . count($keep) . "\n";

if (!$apply) { echo "\nDRY RUN - nothing written. re-run with 'apply' to write.\n"; exit; }

$cn->query('START TRANSACTION');
$cn->query("DELETE FROM iot_state WHERE machine_id=$mid");
$st = $cn->prepare("INSERT INTO iot_state
    (machine_id, state, mode, program, started_at, ended_at, seconds, reason_code, reason_note, reason_by, reason_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?)");
$n = 0;
foreach ($ivals as $v) {
    $k  = isset($keep[$v['started_at']]) ? $keep[$v['started_at']] : null;
    $rc = $k ? $k['reason_code'] : null;
    $rn = $k ? $k['reason_note'] : null;
    $rb = $k ? $k['reason_by']   : null;
    $ra = $k ? $k['reason_at']   : null;
    $st->bind_param('isssssissss', $mid, $v['state'], $v['mode'], $v['program'],
        $v['started_at'], $v['ended_at'], $v['seconds'], $rc, $rn, $rb, $ra);
    $st->execute();
    $n++;
}
$cn->query('COMMIT');
echo "written: $n intervals\n";
$r = $cn->query("SELECT COUNT(*) n, SUM(ended_at IS NULL) open FROM iot_state WHERE machine_id=$mid")->fetch_assoc();
echo "iot_state now: {$r['n']} rows, {$r['open']} open\n";
