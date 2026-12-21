<?php
/**
 * Data for the production-floor wall display. Read-only.
 *
 * One request returns the whole screen, because a TV on a wall should make
 * one call every 15 seconds, not fourteen.
 *
 * OEE = Availability x Performance x Quality, and all three are reported
 * honestly or not at all:
 *
 *   Availability  ACTIVE time / recorded time. Comes from the control.
 *   Performance   (parts made x standard cycle) / ACTIVE time. Needs
 *                 stdCycleSeconds in master.json - a CNC cannot supply it.
 *   Quality       good / (good + reject). Needs operator entries.
 *
 * Where a factor has no source the figure is null and `blocked` says which
 * one is missing. A wall display that invents 85% because it looks better
 * than a dash is worse than useless on a shop floor - people act on it.
 */

require_once __DIR__ . '/_common.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function wfail($m, $c = 500) { http_response_code($c); echo json_encode(array('ok' => false, 'error' => $m)); exit; }

$cn = gv_db();
if (!$cn) { wfail('database unavailable'); }

$nowE   = time();
$master = gv_master();
$LAB    = gv_labels();
$groups = gv_groups($cn);
$ID2    = gv_id_labels($cn);

/* ----------------------------------------------------------- window */
/* The wall shows the SHIFT in progress, because that is the span the people
   looking at it are working. Outside any configured shift it falls back to
   the calendar day. */
$sh = gv_shift_at($nowE);
if ($sh) { $fromE = $sh['from']; $toE = min($nowE, $sh['to']); }
else      { $fromE = strtotime('today'); $toE = $nowE; }

/* -------------------------------------------- per-machine aggregation */

function smoothed_totals($cn, $ids, $fromE, $toE) {
    $in   = implode(',', $ids);
    $back = sql_utc($fromE - 2 * 86400);
    $q = $cn->query("SELECT state, started_at, ended_at FROM iot_state
                     WHERE machine_id IN ($in) AND (ended_at IS NULL OR ended_at >= '$back')
                     ORDER BY started_at ASC");
    $raw = array();
    while ($r = $q->fetch_assoc()) {
        $st = ts_utc($r['started_at']);
        $en = $r['ended_at'] === null ? $toE : ts_utc($r['ended_at']);
        if ($en > $st) { $raw[] = array('state' => $r['state'], 'start' => $st, 'end' => $en); }
    }
    $tot = array();
    foreach (gv_smooth($raw) as $r) {
        $a = max($r['start'], $fromE); $b = min($r['end'], $toE);
        if ($b <= $a) { continue; }
        $tot[$r['state']] = (isset($tot[$r['state']]) ? $tot[$r['state']] : 0) + ($b - $a);
    }
    return $tot;
}

/** parts the control counted inside the window */
function parts_in($cn, $ids, $fromE, $toE) {
    $in = implode(',', $ids);
    $a = sql_utc($fromE); $b = sql_utc($toE);
    $q = $cn->query("SELECT value_num v FROM iot_event
                     WHERE machine_id IN ($in) AND type='PART_COUNT'
                       AND (item_name IS NULL OR item_name NOT LIKE '%2')
                       AND value_num IS NOT NULL AND ts >= '$a' AND ts <= '$b'
                     ORDER BY ts ASC");
    $n = 0; $prev = null;
    while ($r = $q->fetch_assoc()) {
        $v = (float) $r['v'];
        if ($prev !== null) { $n += ($v >= $prev) ? ($v - $prev) : $v; }
        $prev = $v;
    }
    return (int) $n;
}

/** operator entries inside the window - the only source of quality */
function operator_in($cn, $ids, $fromE, $toE) {
    $in = implode(',', $ids);
    $a = sql_utc($fromE); $b = sql_utc($toE);
    $r = $cn->query("SELECT COALESCE(SUM(good_qty),0) g, COALESCE(SUM(reject_qty),0) j, COUNT(*) n
                     FROM iot_production WHERE machine_id IN ($in)
                       AND entered_at >= '$a' AND entered_at <= '$b'")->fetch_assoc();
    return array('good' => (int) $r['g'], 'reject' => (int) $r['j'], 'entries' => (int) $r['n']);
}

$CYCLE = array();
foreach ($master['programs'] as $prog => $def) {
    if (is_array($def) && !empty($def['stdCycleSeconds'])) { $CYCLE[$prog] = (float) $def['stdCycleSeconds']; }
}

$machines = array();
$pRun = 0; $pKnown = 0; $pParts = 0; $pGood = 0; $pRej = 0; $pStd = 0; $running = 0;
$downBy = array();

foreach ($groups as $key => $g) {
    $in  = implode(',', $g['ids']);
    $tot = smoothed_totals($cn, $g['ids'], $fromE, $toE);

    $noData = isset($tot['UNAVAILABLE']) ? $tot['UNAVAILABLE'] : 0;
    $known  = array_sum($tot) - $noData;
    $run    = isset($tot['ACTIVE']) ? $tot['ACTIVE'] : 0;
    $avail  = $known > 0 ? ($run / $known) : null;

    /* live state */
    $cur = $cn->query("SELECT type, item_name, value_text, value_num, ts FROM iot_current
                       WHERE machine_id IN ($in)")->fetch_all(MYSQLI_ASSOC);
    $pick = function ($type) use ($cur) {
        $best = null; $bs = -999;
        foreach ($cur as $r) {
            if ($r['type'] !== $type) { continue; }
            $name = strtolower((string) $r['item_name']);
            $has  = clean_text($r['value_text']) !== '' || $r['value_num'] !== null;
            $sc   = $has ? 100 : 0;
            if (strpos($name, 'sub') === 0)      { $sc -= 40; }
            if (preg_match('/2(_|$)/', $name))   { $sc -= 20; }
            if ($sc > $bs) { $bs = $sc; $best = $r; }
        }
        return $best;
    };
    $exS  = $pick('EXECUTION');
    $exec = $exS ? clean_text($exS['value_text']) : '';
    $prS  = $pick('PROGRAM');
    $prog = $prS ? clean_text($prS['value_text']) : '';
    $cmS  = $pick('PROGRAM_COMMENT');
    $cmt  = $cmS ? clean_text($cmS['value_text']) : '';
    list($partName, ) = part_for($prog, $cmt, part_map());

    $seen   = $g['last_seen'] ? ts_local($g['last_seen']) : 0;
    $online = $seen > 0 && ($nowE - $seen) < 180;
    if ($online && $exec === 'ACTIVE') { $running++; }

    $parts = parts_in($cn, $g['ids'], $fromE, $toE);
    $op    = operator_in($cn, $g['ids'], $fromE, $toE);

    /* performance needs a standard cycle for what actually ran */
    $std = isset($CYCLE[$prog]) ? $CYCLE[$prog] : null;
    $perf = ($std !== null && $run > 0) ? min(1.5, ($parts * $std) / $run) : null;
    $madeQ = $op['good'] + $op['reject'];
    $qual  = $madeQ > 0 ? ($op['good'] / $madeQ) : null;

    $oee = ($avail !== null && $perf !== null && $qual !== null) ? ($avail * $perf * $qual) : null;

    $pRun += $run; $pKnown += $known; $pParts += $parts;
    $pGood += $op['good']; $pRej += $op['reject'];
    if ($std !== null) { $pStd += $parts * $std; }

    /* downtime in the window, by reason where the operator gave one */
    $a = sql_utc($fromE); $b = sql_utc($toE);
    $dq = $cn->query("SELECT COALESCE(NULLIF(reason_code,''),'UNASSIGNED') code,
                             SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                      FROM iot_state WHERE machine_id IN ($in)
                        AND state <> 'ACTIVE' AND state <> '" . 'UNAVAILABLE' . "'
                        AND started_at >= '$a' AND started_at <= '$b'
                      GROUP BY code");
    while ($r = $dq->fetch_assoc()) {
        $c = $r['code'];
        $downBy[$c] = (isset($downBy[$c]) ? $downBy[$c] : 0) + (int) $r['secs'];
    }

    $status = !$online ? 'OFFLINE'
            : ($exec === 'ACTIVE' ? 'RUNNING'
            : ($exec === '' || $exec === 'UNAVAILABLE' ? 'NO DATA'
            : ($exec === 'READY' ? 'IDLE' : 'DOWN')));

    $machines[] = array(
        'key' => $key, 'label' => $g['label'], 'sublabel' => isset($LAB[$key]) ? $LAB[$key][1] : '',
        'status' => $status, 'online' => $online,
        'program' => $prog !== '' ? $prog : null,
        'part' => $partName,
        'availability' => $avail === null ? null : round($avail * 100, 1),
        'performance'  => $perf  === null ? null : round($perf  * 100, 1),
        'quality'      => $qual  === null ? null : round($qual  * 100, 1),
        'oee'          => $oee   === null ? null : round($oee   * 100, 1),
        'parts' => $parts, 'good' => $op['good'], 'reject' => $op['reject'],
        'runSeconds' => (int) $run, 'knownSeconds' => (int) $known,
        'downSeconds' => (int) ($known - $run),
    );
}

/* ------------------------------------------------------- plant totals */

$pAvail = $pKnown > 0 ? ($pRun / $pKnown) : null;
$pPerf  = ($pStd > 0 && $pRun > 0) ? min(1.5, $pStd / $pRun) : null;
$pMade  = $pGood + $pRej;
$pQual  = $pMade > 0 ? ($pGood / $pMade) : null;
$pOee   = ($pAvail !== null && $pPerf !== null && $pQual !== null) ? ($pAvail * $pPerf * $pQual) : null;

$blocked = array();
if ($pAvail === null) { $blocked[] = 'No machine has reported a state in this window.'; }
if ($pPerf  === null) { $blocked[] = 'Performance needs a standard cycle time per programme in the master data.'; }
if ($pQual  === null) { $blocked[] = 'Quality needs good and reject counts from the operator terminal.'; }

/* planned parts for the shift, if the master says what they are */
$planned = 0; $hasPlan = false;
foreach ($master['programs'] as $def) {
    if (is_array($def) && !empty($def['targetPerShift'])) { $hasPlan = true; }
}

/* ---------------------------------------------- downtime presentation */

$reasonLabels = array();
foreach (gv_reason_codes() as $r) {
    if (!empty($r['code'])) { $reasonLabels[$r['code']] = isset($r['label']) ? $r['label'] : $r['code']; }
}
$reasonLabels['UNASSIGNED'] = 'Not yet classified';

arsort($downBy);
$downTotal = array_sum($downBy);
$downList = array();
foreach ($downBy as $code => $secs) {
    $downList[] = array(
        'code' => $code,
        'label' => isset($reasonLabels[$code]) ? $reasonLabels[$code] : $code,
        'seconds' => (int) $secs,
        'pct' => $downTotal > 0 ? round($secs * 100 / $downTotal, 1) : 0,
    );
}

/* ------------------------------------------------------------- trend */
/* Availability per day for the last 7 days - OEE where all three exist. */
$trend = array();
for ($i = 6; $i >= 0; $i--) {
    $d0 = strtotime("today -$i days");
    $d1 = min($nowE, $d0 + 86400);
    $run = 0; $known = 0;
    foreach ($groups as $g) {
        $t  = smoothed_totals($cn, $g['ids'], $d0, $d1);
        $nd = isset($t['UNAVAILABLE']) ? $t['UNAVAILABLE'] : 0;
        $run   += isset($t['ACTIVE']) ? $t['ACTIVE'] : 0;
        $known += array_sum($t) - $nd;
    }
    $trend[] = array('day' => date('d M', $d0),
                     'pct' => $known > 0 ? round($run * 100 / $known, 1) : null);
}

/* ---------------------------------------------------------- by shift */
/* Each configured shift, for the day the current shift belongs to. */
$byShift = array();
$refDay = $sh ? $sh['day'] : date('Y-m-d');
foreach (gv_shifts() as $s0) {
    $f = strtotime($refDay . ' ' . $s0['from']);
    $len = (($s0['from'] >= $s0['to']) ? 86400 : 0)
         + strtotime('1970-01-01 ' . $s0['to'] . ' UTC') - strtotime('1970-01-01 ' . $s0['from'] . ' UTC');
    $t1 = min($nowE, $f + $len);
    $run = 0; $known = 0; $parts = 0;
    if ($t1 > $f) {
        foreach ($groups as $g) {
            $t  = smoothed_totals($cn, $g['ids'], $f, $t1);
            $nd = isset($t['UNAVAILABLE']) ? $t['UNAVAILABLE'] : 0;
            $run   += isset($t['ACTIVE']) ? $t['ACTIVE'] : 0;
            $known += array_sum($t) - $nd;
            $parts += parts_in($cn, $g['ids'], $f, $t1);
        }
    }
    $byShift[] = array('code' => $s0['code'], 'from' => $s0['from'], 'to' => $s0['to'],
                       'pct' => $known > 0 ? round($run * 100 / $known, 1) : null,
                       'parts' => $parts,
                       'current' => $sh && $sh['code'] === $s0['code']);
}

/* ------------------------------------------------------------ alerts */

/* iot_current says WHICH items are in alarm now; the code and the control's
   own wording come from the event that put them there. */
$alerts = array();
$aq = $cn->query("SELECT machine_id, item_id, type, item_name, value_text, native_code, message, ts
                  FROM iot_current
                  WHERE category='CONDITION' AND value_text IS NOT NULL
                    AND UPPER(TRIM(value_text)) NOT IN ('NORMAL','UNAVAILABLE')
                  ORDER BY FIELD(UPPER(TRIM(value_text)),'FAULT','WARNING'), ts DESC
                  LIMIT 12");
$rows = array();
while ($r = $aq->fetch_assoc()) { $rows[] = $r; }
foreach ($rows as $r) {
    $code = $r['native_code'];
    $text = clean_text($r['message']);
    if ($code === null || $text === '') {
        $e = $cn->query("SELECT native_code, message FROM iot_event
                         WHERE machine_id=" . (int) $r['machine_id'] . "
                           AND item_id='" . $cn->real_escape_string($r['item_id']) . "'
                           AND category='CONDITION'
                         ORDER BY ts DESC LIMIT 1")->fetch_assoc();
        if ($e) {
            if ($code === null) { $code = $e['native_code']; }
            if ($text === '')   { $text = clean_text($e['message']); }
        }
    }
    $alerts[] = array(
        'machine'  => isset($ID2[$r['machine_id']]) ? $ID2[$r['machine_id']] : '?',
        'severity' => strtoupper(trim((string) $r['value_text'])),
        'subsystem'=> $r['type'],
        'channel'  => $r['item_name'],
        'code'     => $code,
        /* the control's own alarm wording - null until the collector forwards it */
        'text'     => $text !== '' ? $text : null,
        'at'       => date('c', ts_utc($r['ts'])),
    );
}

/* ------------------------------------------------------------- feed */
$c = $cn->query("SELECT MAX(received_at) last_batch FROM iot_batch_log")->fetch_assoc();
$lb = $c['last_batch'] ? ts_local($c['last_batch']) : 0;

echo json_encode(array(
    'ok' => true,
    'now' => date('c'),
    'day' => date('Y-m-d'),
    'window' => array('from' => date('c', $fromE), 'to' => date('c', $toE),
                      'shift' => $sh ? $sh['code'] : null,
                      'label' => $sh ? ('Shift ' . $sh['code']) : 'Today'),
    'oee' => array(
        'oee' => $pOee === null ? null : round($pOee * 100, 1),
        'availability' => $pAvail === null ? null : round($pAvail * 100, 1),
        'performance'  => $pPerf  === null ? null : round($pPerf  * 100, 1),
        'quality'      => $pQual  === null ? null : round($pQual  * 100, 1),
        'blocked' => $blocked,
    ),
    'production' => array(
        'planned' => $hasPlan ? $planned : null,
        'actual' => $pParts, 'good' => $pGood, 'reject' => $pRej,
        'operatorEntries' => ($pGood + $pRej) > 0,
    ),
    'machines' => $machines,
    'running' => $running,
    'downtime' => array('totalSeconds' => (int) $downTotal, 'reasons' => $downList),
    'trend' => $trend,
    'byShift' => $byShift,
    'alerts' => $alerts,
    'feed' => array('online' => $lb > 0 && ($nowE - $lb) < 180,
                    'lastBatch' => $lb ? date('c', $lb) : null),
), JSON_UNESCAPED_SLASHES);
