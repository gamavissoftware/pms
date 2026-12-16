<?php
/**
 * Live data for the machine monitoring dashboard.
 *
 * Read-only. Lives in the dashboard folder and touches nothing in the PMS
 * application - it only borrows the PMS database credentials at runtime.
 *
 * Every figure here is read from what the Mazak controls actually report.
 * Quality and downtime REASONS are deliberately absent: a CNC cannot supply
 * them, and showing a guess next to real numbers on a shop floor is worse
 * than showing nothing.
 */

date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

/* A machine's uuid is its identity, but one agent reports a junk uuid ("&#13;").
   We know which machine that is, so fold it onto the right serial. Once the
   collector fix is deployed on the plant PC this mapping simply stops matching. */
const JUNK_IS = 'M8013EW237N';

/**
 * Part name.
 *
 * These controls publish no part-name item. What they do publish is
 * PROGRAM_COMMENT ("program_cmt") - the comment in the NC program header,
 * which is the "Comment:" box on the Mazak dashboard. On both machines it is
 * currently empty, so the comment alone cannot name the part yet.
 *
 * So: use the comment when the programmer has written one, otherwise look the
 * programme up in parts.json, which is edited by hand and needs no machine
 * change. Put the part name in the NC header - O1234 (HOUSING-PLATE) - and it
 * starts arriving on its own, with no mapping to maintain.
 */
function part_map() {
    $f = __DIR__ . '/parts.json';
    if (!is_file($f)) { return array(); }
    $j = json_decode(file_get_contents($f), true);
    if (!is_array($j) || !isset($j['programs']) || !is_array($j['programs'])) { return array(); }
    return $j['programs'];
}
$LABELS = array(
    'M8013EW237N' => array('VMC-01', 'Machine 01'),
    'M8017C8246N' => array('VMC-02', 'Machine 02'),
);

function fail($msg, $code = 500) {
    http_response_code($code);
    echo json_encode(array('ok' => false, 'error' => $msg));
    exit;
}

define('BASEPATH', TRUE);
/* the PMS config reads both of these; its bootstrap normally sets them */
defined('ENVIRONMENT') OR define('ENVIRONMENT', 'production');
$db = array(); $active_group = 'default'; $query_builder = TRUE;
require dirname(__DIR__) . '/application/config/database.php';
$cfg = $db[$active_group];
$cn = @new mysqli('localhost', $cfg['username'], $cfg['password'], $cfg['database']);
if ($cn->connect_errno) { fail('database unavailable'); }
$cn->set_charset('utf8mb4');
unset($db, $cfg);

$now      = new DateTime('now');
$dayStart = new DateTime('today');
$nowS     = $now->format('Y-m-d H:i:s');
$dayS     = $dayStart->format('Y-m-d H:i:s');

/* ----------------------------------------------- commissioning helper */
/* ?items=1 lists every current data item per machine. Used when working out
   which item a figure like the part name actually arrives on. */
if (isset($_GET['items'])) {
    $out = array();
    $q = $cn->query("SELECT m.device_uuid, c.machine_id, c.type, c.sub_type, c.item_name,
                            c.value_text, c.value_num, c.ts
                     FROM iot_current c JOIN iot_machine m ON m.id = c.machine_id
                     ORDER BY c.machine_id, c.type");
    while ($r = $q->fetch_assoc()) { $out[] = $r; }
    echo json_encode(array('ok' => true, 'count' => count($out), 'items' => $out));
    $cn->close();
    exit;
}

/* ---------------------------------------------------------- machines */

$rows = array();
$res = $cn->query("SELECT id, device_uuid, device_name, display_name, serial_number, last_seen_at
                   FROM iot_machine ORDER BY id");
while ($r = $res->fetch_assoc()) { $rows[] = $r; }

/* group rows onto one canonical machine */
/**
 * A uuid is only an identity if something is left after decoding character
 * references and dropping control characters. One agent reports "&#13;",
 * which still contains the digits 1 and 3 - so it must be decoded, not just
 * pattern-matched, before it can be judged.
 */
function usable_uuid($uuid) {
    $d = preg_replace_callback('/&#(x[0-9a-f]+|[0-9]+);/i', function ($m) {
        $c = $m[1];
        $n = (strtolower($c[0]) === 'x') ? hexdec(substr($c, 1)) : (int) $c;
        return ($n >= 0 && $n <= 0x10FFFF) ? mb_chr($n, 'UTF-8') : '';
    }, $uuid);
    $d = preg_replace('/[\x00-\x1F\x7F-\x9F\s]+/u', '', $d);
    return preg_match('/[A-Za-z0-9]/', $d) ? $d : '';
}

$groups = array();
foreach ($rows as $r) {
    $uuid = (string) $r['device_uuid'];
    $clean = usable_uuid($uuid);
    $key  = $clean !== '' ? $clean : JUNK_IS;
    if ($r['serial_number'] !== null && $r['serial_number'] !== '') { $key = $r['serial_number']; }
    if (!isset($groups[$key])) {
        $groups[$key] = array('key' => $key, 'ids' => array(), 'last_seen' => null, 'name' => $r['device_name']);
    }
    $groups[$key]['ids'][] = (int) $r['id'];
    if ($r['last_seen_at'] !== null && $r['last_seen_at'] > $groups[$key]['last_seen']) {
        $groups[$key]['last_seen'] = $r['last_seen_at'];
    }
    if ($r['display_name']) { $groups[$key]['label'] = $r['display_name']; }
}
ksort($groups);

/* ------------------------------------------------- helpers per machine */

/** Decodes character references and drops control characters. Returns '' for
 *  anything the control uses to mean "nothing": UNAVAILABLE, blanks, a bare CR. */
function clean_text($v) {
    if ($v === null) { return ''; }
    $d = preg_replace_callback('/&#(x[0-9a-f]+|[0-9]+);/i', function ($m) {
        $c = $m[1];
        $n = (strtolower($c[0]) === 'x') ? hexdec(substr($c, 1)) : (int) $c;
        return ($n >= 0 && $n <= 0x10FFFF) ? mb_chr($n, 'UTF-8') : '';
    }, (string) $v);
    $d = trim(preg_replace('/[\x00-\x1F\x7F-\x9F]+/u', ' ', $d));
    if ($d === '' || strcasecmp($d, 'UNAVAILABLE') === 0) { return ''; }
    return $d;
}

/**
 * These Mazak agents publish two sets of most items - a primary and a second
 * path/spindle ("program" and "program2", "PartCountAct" and "PartCountAct2").
 * The secondary set is almost always UNAVAILABLE, so taking whichever row was
 * written last picks the wrong one at random: VMC-01 reported a part count of
 * 0 while the control showed 21. Rank the candidates instead of racing them.
 */
function rank_item($r) {
    $name = strtolower((string) $r['item_name']);
    $has  = clean_text($r['value_text']) !== '' || $r['value_num'] !== null;
    $score = $has ? 100 : 0;                        /* a real value always wins */
    if (strpos($name, 'sub') === 0) { $score -= 40; }   /* a subprogram is not the running programme */
    if (preg_match('/2(_|$)/', $name)) { $score -= 20; } /* the second path */
    return $score;
}

function latest($cn, $ids, $types) {
    $in  = implode(',', $ids);
    $t   = "'" . implode("','", array_map(function ($x) { return addslashes($x); }, $types)) . "'";
    $out = array();
    $q = $cn->query("SELECT type, sub_type, value_text, value_num, ts, item_name
                     FROM iot_current WHERE machine_id IN ($in) AND type IN ($t)");
    while ($r = $q->fetch_assoc()) {
        $k = $r['type'];
        if (!isset($out[$k])) { $out[$k] = $r; continue; }
        $a = rank_item($r); $b = rank_item($out[$k]);
        if ($a > $b || ($a === $b && $r['ts'] > $out[$k]['ts'])) { $out[$k] = $r; }
    }
    return $out;
}

$machines  = array();
$running   = 0;
$plantRun  = 0.0;
$plantKnown = 0.0;

foreach ($groups as $key => $g) {
    $in = implode(',', $g['ids']);
    $label = isset($g['label']) ? $g['label']
           : (isset($LABELS[$key]) ? $LABELS[$key][0] : ($g['name'] ?: $key));
    $sub   = isset($LABELS[$key]) ? $LABELS[$key][1] : 'Machine';

    $cur = latest($cn, $g['ids'], array(
        'EXECUTION', 'CONTROLLER_MODE', 'PROGRAM', 'PART_COUNT', 'TOOL_NUMBER',
        'ROTARY_VELOCITY', 'PATH_FEEDRATE', 'PATH_FEEDRATE_OVERRIDE',
        'ROTARY_VELOCITY_OVERRIDE', 'DOOR_STATE', 'EMERGENCY_STOP',
        'AVAILABILITY', 'POWER_STATE', 'LINE', 'PROGRAM_COMMENT', 'FUNCTIONAL_MODE',
        'PALLET_ID', 'PROGRAM_EDIT_NAME',
    ));
    $val = function ($t, $field = 'value_text') use ($cur) {
        return isset($cur[$t]) ? $cur[$t][$field] : null;
    };

    /* spindle load: biggest LOAD sample on a rotary component */
    $loadQ = $cn->query("SELECT value_num FROM iot_current WHERE machine_id IN ($in)
                         AND type='LOAD' AND value_num IS NOT NULL ORDER BY value_num DESC LIMIT 1");
    $load  = ($lr = $loadQ->fetch_assoc()) ? (float) $lr['value_num'] : null;

    /* ---- today's state intervals, open one closed off at now ---- */
    $timeline = array(); $totals = array();
    $sq = $cn->query("SELECT state, started_at, ended_at, seconds FROM iot_state
                      WHERE machine_id IN ($in) AND (ended_at IS NULL OR ended_at >= '$dayS')
                      ORDER BY started_at ASC");
    while ($s = $sq->fetch_assoc()) {
        $st = max(strtotime($s['started_at']), strtotime($dayS));
        $en = $s['ended_at'] === null ? strtotime($nowS) : strtotime($s['ended_at']);
        if ($en <= $st) { continue; }
        $secs = $en - $st;
        $state = $s['state'];
        $totals[$state] = (isset($totals[$state]) ? $totals[$state] : 0) + $secs;
        $timeline[] = array(
            'state'   => $state,
            'start'   => date('c', $st),
            'seconds' => $secs,
            'open'    => $s['ended_at'] === null,
        );
    }
    /* UNAVAILABLE is the agent not reporting - that is absence of data, not
       downtime, so it must not sit in the availability denominator. */
    $noData = isset($totals['UNAVAILABLE']) ? $totals['UNAVAILABLE'] : 0;
    $known  = array_sum($totals) - $noData;
    $run    = isset($totals['ACTIVE']) ? $totals['ACTIVE'] : 0;
    $avail  = $known > 0 ? round($run * 100 / $known, 1) : null;
    $plantRun += $run; $plantKnown += $known;

    /* ---- live alarm conditions ---- */
    $alarms = array();
    $aq = $cn->query("SELECT type, value_text, ts, item_name FROM iot_current
                      WHERE machine_id IN ($in) AND category='CONDITION'
                      AND value_text IS NOT NULL AND value_text NOT IN ('Normal','Unavailable')
                      ORDER BY ts DESC LIMIT 20");
    while ($a = $aq->fetch_assoc()) {
        $alarms[] = array(
            'type'      => $a['type'],
            'state'     => $a['value_text'],
            'component' => $a['item_name'],
            'ts'        => date('c', strtotime($a['ts'])),
        );
    }

    $programme = clean_text($val('PROGRAM'));
    $comment   = clean_text($val('PROGRAM_COMMENT'));
    $map       = part_map();
    $mapped    = ($programme !== '' && isset($map[$programme])) ? trim((string) $map[$programme]) : '';
    if ($comment !== '') {
        $partName = $comment; $partFrom = 'program comment';
    } elseif ($mapped !== '') {
        $partName = $mapped; $partFrom = 'programme mapping';
    } else {
        $partName = null; $partFrom = null;
    }

    $exec   = $val('EXECUTION');
    $seen   = $g['last_seen'] ? strtotime($g['last_seen']) : 0;
    $online = $seen > 0 && (time() - $seen) < 180;
    if ($online && $exec === 'ACTIVE') { $running++; }

    $machines[] = array(
        'key'          => $key,
        'label'        => $label,
        'sublabel'     => $sub,
        'serial'       => $key,
        'online'       => $online,
        'lastSeen'     => $seen ? date('c', $seen) : null,
        'execution'    => $online ? $exec : null,
        'mode'         => $val('CONTROLLER_MODE'),
        'program'      => $programme !== '' ? $programme : null,
        'programNote'  => $comment !== '' ? $comment : null,
        'partName'     => $partName,
        'partNameFrom' => $partFrom,
        'subProgram'   => clean_text($val('PROGRAM_EDIT_NAME')) ?: null,
        'palletId'     => clean_text($val('PALLET_ID')) ?: null,
        'line'         => $val('LINE'),
        'partCount'    => $val('PART_COUNT', 'value_num'),
        'tool'         => $val('TOOL_NUMBER'),
        'spindleRpm'   => $val('ROTARY_VELOCITY', 'value_num'),
        'spindleOvr'   => $val('ROTARY_VELOCITY_OVERRIDE', 'value_num'),
        'feedrate'     => $val('PATH_FEEDRATE', 'value_num'),
        'feedOvr'      => $val('PATH_FEEDRATE_OVERRIDE', 'value_num'),
        'spindleLoad'  => $load,
        'door'         => $val('DOOR_STATE'),
        'estop'        => $val('EMERGENCY_STOP'),
        'availability' => $avail,
        'secondsToday' => array(
            'run'    => $run,
            'known'  => $known,
            'other'  => $known - $run,
            'noData' => $noData,
        ),
        'states'   => $totals,
        'timeline' => $timeline,
        'alarms'   => $alarms,
    );
}

/* ------------------------------------------------------ collector health */

$cl = $cn->query("SELECT COUNT(*) batches, COALESCE(SUM(accepted),0) accepted,
                         COALESCE(SUM(duplicates),0) duplicates, MAX(received_at) last_batch
                  FROM iot_batch_log WHERE received_at >= NOW() - INTERVAL 24 HOUR")->fetch_assoc();

$lastBatch = $cl['last_batch'] ? strtotime($cl['last_batch']) : 0;

echo json_encode(array(
    'ok'   => true,
    'now'  => date('c'),
    'day'  => date('Y-m-d'),
    'plant' => array(
        'machines'     => count($machines),
        'running'      => $running,
        'availability' => $plantKnown > 0 ? round($plantRun * 100 / $plantKnown, 1) : null,
        'runSeconds'   => (int) $plantRun,
    ),
    'collector' => array(
        'online'     => $lastBatch > 0 && (time() - $lastBatch) < 180,
        'lastBatch'  => $lastBatch ? date('c', $lastBatch) : null,
        'batches24h' => (int) $cl['batches'],
        'records24h' => (int) $cl['accepted'],
        'dupes24h'   => (int) $cl['duplicates'],
    ),
    /* stated plainly so nobody reads a blank as a zero */
    'notAvailable' => array(
        'quality'        => 'needs operator reject entry',
        'downtimeReason' => 'needs operator reason-code entry',
        'partTarget'     => 'needs a production plan',
        'standardCycle'  => 'needs a routing / standard time',
    ),
    'machines' => $machines,
), JSON_UNESCAPED_SLASHES);

$cn->close();
