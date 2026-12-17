<?php
/**
 * Live data for the machine monitoring dashboard.
 *
 * Read-only. Lives in the dashboard folder and touches nothing in the PMS
 * application - it only borrows the PMS database credentials at runtime.
 *
 * ?view=overview|andon|detail|production|downtime|alarms|utilisation|tooling|reports
 * ?items=1   every current data item, for commissioning
 *
 * Every figure comes from what the Mazak controls actually report. Quality,
 * downtime REASONS, part targets and energy are deliberately absent: a CNC
 * cannot supply them, and a plausible guess beside real numbers on a shop
 * floor is worse than an honest blank.
 */

date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

const JUNK_IS = 'M8013EW237N';
$LABELS = array(
    'M8013EW237N' => array('VMC-01', 'Machine 01'),
    'M8017C8246N' => array('VMC-02', 'Machine 02'),
);

/* States that mean "the machine was not cutting". UNAVAILABLE is excluded
   everywhere it would be mistaken for downtime: it means the agent was not
   reporting, which is absence of data, not a stopped machine. */
const NO_DATA_STATE = 'UNAVAILABLE';

function fail($msg, $code = 500) {
    http_response_code($code);
    echo json_encode(array('ok' => false, 'error' => $msg));
    exit;
}

function out($payload) {
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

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
 * A uuid is only an identity if something is left after decoding character
 * references and dropping control characters. One agent reports "&#13;",
 * which still contains the digits 1 and 3 - so it must be decoded, not just
 * pattern-matched, before it can be judged.
 */
function usable_uuid($uuid) {
    $d = clean_text($uuid);
    $d = preg_replace('/\s+/u', '', $d);
    return preg_match('/[A-Za-z0-9]/', $d) ? $d : '';
}

/**
 * These Mazak agents publish two sets of most items - a primary and a second
 * path ("program"/"program2", "PartCountAct"/"PartCountAct2"). The secondary
 * set is almost always UNAVAILABLE, so taking whichever row was written last
 * picks the wrong one at random: VMC-01 reported a part count of 0 while the
 * control showed 21. Rank the candidates instead of racing them.
 */
function rank_item($r) {
    $name = strtolower((string) $r['item_name']);
    $has  = clean_text($r['value_text']) !== '' || $r['value_num'] !== null;
    $score = $has ? 100 : 0;
    if (strpos($name, 'sub') === 0) { $score -= 40; }
    if (preg_match('/2(_|$)/', $name)) { $score -= 20; }
    return $score;
}

function latest($cn, $ids, $types) {
    $in = implode(',', $ids);
    $t  = "'" . implode("','", array_map('addslashes', $types)) . "'";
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

/**
 * Part name. These controls publish no part-name item. The nearest thing is
 * PROGRAM_COMMENT - the NC header comment, the "Comment:" box on the Mazak
 * dashboard - and it is empty on both machines, so use parts.json until a
 * programmer writes the name into the header.
 */
function master() {
    static $m = null;
    if ($m !== null) { return $m; }
    $m = array('programs' => array(), 'machines' => array(), 'shifts' => array(),
               'downtimeReasons' => array(), 'plant' => array());
    $f = __DIR__ . '/master.json';
    if (is_file($f)) {
        $j = json_decode(file_get_contents($f), true);
        if (is_array($j)) { $m = array_merge($m, $j); }
    }
    return $m;
}

/** programme -> part name. master.json is the source; parts.json is the older
 *  file and still honoured so an existing edit is not silently ignored. */
function part_map() {
    $out = array();
    foreach (master()['programs'] as $prog => $def) {
        if (is_array($def) && isset($def['part'])) { $out[$prog] = $def['part']; }
        elseif (is_string($def)) { $out[$prog] = $def; }
    }
    $f = __DIR__ . '/parts.json';
    if (is_file($f)) {
        $j = json_decode(file_get_contents($f), true);
        if (is_array($j) && isset($j['programs']) && is_array($j['programs'])) {
            foreach ($j['programs'] as $prog => $part) {
                if (!isset($out[$prog]) || trim((string) $out[$prog]) === '') { $out[$prog] = $part; }
            }
        }
    }
    return $out;
}

function prog_def($prog) {
    $p = master()['programs'];
    return isset($p[$prog]) && is_array($p[$prog]) ? $p[$prog] : array();
}

function part_for($programme, $comment, $map) {
    if ($comment !== '') { return array($comment, 'program comment'); }
    if ($programme !== '' && isset($map[$programme])) {
        $m = trim((string) $map[$programme]);
        if ($m !== '') { return array($m, 'programme mapping'); }
    }
    return array(null, null);
}

/* ------------------------------------------------------------ connect */

define('BASEPATH', TRUE);
defined('ENVIRONMENT') OR define('ENVIRONMENT', 'production');
$db = array(); $active_group = 'default'; $query_builder = TRUE;
require dirname(__DIR__) . '/application/config/database.php';
$cfg = $db[$active_group];
$cn = @new mysqli('localhost', $cfg['username'], $cfg['password'], $cfg['database']);
if ($cn->connect_errno) { fail('database unavailable'); }
$cn->set_charset('utf8mb4');
unset($db, $cfg);

$now      = new DateTime('now');
$nowS     = $now->format('Y-m-d H:i:s');
$dayS     = (new DateTime('today'))->format('Y-m-d H:i:s');
$days     = max(1, min(31, (int) (isset($_GET['days']) ? $_GET['days'] : 7)));
$sinceS   = (new DateTime("today -" . ($days - 1) . " days"))->format('Y-m-d H:i:s');
$view     = isset($_GET['view']) ? preg_replace('/[^a-z]/', '', strtolower($_GET['view'])) : 'overview';

/* -------------------------------------------- commissioning item dump */

if (isset($_GET['items'])) {
    $o = array();
    $q = $cn->query("SELECT m.device_uuid, c.machine_id, c.type, c.sub_type, c.item_name,
                            c.value_text, c.value_num, c.ts
                     FROM iot_current c JOIN iot_machine m ON m.id = c.machine_id
                     ORDER BY c.machine_id, c.type");
    while ($r = $q->fetch_assoc()) { $o[] = $r; }
    out(array('ok' => true, 'count' => count($o), 'items' => $o));
}

/* ---------------------------------------------------------- machines */

$rows = array();
$res = $cn->query("SELECT id, device_uuid, device_name, display_name, serial_number, last_seen_at
                   FROM iot_machine ORDER BY id");
while ($r = $res->fetch_assoc()) { $rows[] = $r; }

$groups = array();
foreach ($rows as $r) {
    $clean = usable_uuid($r['device_uuid']);
    $key   = $clean !== '' ? $clean : JUNK_IS;
    if ($r['serial_number'] !== null && $r['serial_number'] !== '') { $key = $r['serial_number']; }
    if (!isset($groups[$key])) {
        $groups[$key] = array('ids' => array(), 'last_seen' => null, 'name' => $r['device_name']);
    }
    $groups[$key]['ids'][] = (int) $r['id'];
    if ($r['last_seen_at'] !== null && $r['last_seen_at'] > $groups[$key]['last_seen']) {
        $groups[$key]['last_seen'] = $r['last_seen_at'];
    }
    if ($r['display_name']) { $groups[$key]['label'] = $r['display_name']; }
}
ksort($groups);

$ALLIDS = array();
foreach ($groups as $g) { $ALLIDS = array_merge($ALLIDS, $g['ids']); }
$ALLIN = $ALLIDS ? implode(',', $ALLIDS) : '0';

function label_of($key, $g, $LABELS) {
    if (isset($g['label'])) { return $g['label']; }
    if (isset($LABELS[$key])) { return $LABELS[$key][0]; }
    return $g['name'] ? $g['name'] : $key;
}
function sub_of($key, $LABELS) {
    return isset($LABELS[$key]) ? $LABELS[$key][1] : 'Machine';
}
/** machine_id -> label, so history rows can name their machine */
$ID2LABEL = array();
foreach ($groups as $k => $g) {
    foreach ($g['ids'] as $id) { $ID2LABEL[$id] = label_of($k, $g, $LABELS); }
}

/* ------------------------------------------------- today's state totals */

function state_totals($cn, $ids, $fromS, $toS) {
    $in = implode(',', $ids);
    $tl = array(); $tot = array();
    $q = $cn->query("SELECT state, started_at, ended_at FROM iot_state
                     WHERE machine_id IN ($in) AND (ended_at IS NULL OR ended_at >= '$fromS')
                     ORDER BY started_at ASC");
    while ($s = $q->fetch_assoc()) {
        $st = max(strtotime($s['started_at']), strtotime($fromS));
        $en = $s['ended_at'] === null ? strtotime($toS) : strtotime($s['ended_at']);
        if ($en <= $st) { continue; }
        $secs = $en - $st;
        $tot[$s['state']] = (isset($tot[$s['state']]) ? $tot[$s['state']] : 0) + $secs;
        $tl[] = array('state' => $s['state'], 'start' => date('c', $st),
                      'seconds' => $secs, 'open' => $s['ended_at'] === null);
    }
    return array($tot, $tl);
}

/* ================================================================ VIEWS */

/* ---- shared: the live machine objects the overview and andon both need */

function build_machines($cn, $groups, $LABELS, $dayS, $nowS, $deep) {
    $map = part_map();
    $machines = array(); $running = 0; $pRun = 0; $pKnown = 0;

    foreach ($groups as $key => $g) {
        $in = implode(',', $g['ids']);
        $cur = latest($cn, $g['ids'], array(
            'EXECUTION', 'CONTROLLER_MODE', 'PROGRAM', 'PART_COUNT', 'TOOL_NUMBER',
            'ROTARY_VELOCITY', 'PATH_FEEDRATE', 'PATH_FEEDRATE_OVERRIDE',
            'ROTARY_VELOCITY_OVERRIDE', 'DOOR_STATE', 'EMERGENCY_STOP',
            'AVAILABILITY', 'POWER_STATE', 'LINE', 'PROGRAM_COMMENT',
            'FUNCTIONAL_MODE', 'PALLET_ID', 'PROGRAM_EDIT_NAME',
        ));
        $val = function ($t, $f = 'value_text') use ($cur) {
            return isset($cur[$t]) ? $cur[$t][$f] : null;
        };

        $lq = $cn->query("SELECT value_num FROM iot_current WHERE machine_id IN ($in)
                          AND type='LOAD' AND value_num IS NOT NULL ORDER BY value_num DESC LIMIT 1");
        $load = ($lr = $lq->fetch_assoc()) ? (float) $lr['value_num'] : null;

        list($tot, $tl) = state_totals($cn, $g['ids'], $dayS, $nowS);
        $noData = isset($tot[NO_DATA_STATE]) ? $tot[NO_DATA_STATE] : 0;
        $known  = array_sum($tot) - $noData;
        $run    = isset($tot['ACTIVE']) ? $tot['ACTIVE'] : 0;
        $avail  = $known > 0 ? round($run * 100 / $known, 1) : null;
        $pRun += $run; $pKnown += $known;

        /* how long the machine has been in the state it is in now */
        $oq = $cn->query("SELECT state, started_at FROM iot_state WHERE machine_id IN ($in)
                          AND ended_at IS NULL ORDER BY started_at DESC LIMIT 1");
        $open = $oq->fetch_assoc();
        $inStateFor = $open ? max(0, strtotime($nowS) - strtotime($open['started_at'])) : null;

        $alarms = array();
        $aq = $cn->query("SELECT type, value_text, ts, item_name FROM iot_current
                          WHERE machine_id IN ($in) AND category='CONDITION'
                          AND value_text IS NOT NULL AND TRIM(value_text) <> ''
                          AND UPPER(TRIM(value_text)) NOT IN ('NORMAL','UNAVAILABLE')
                          ORDER BY ts DESC LIMIT 20");
        while ($a = $aq->fetch_assoc()) {
            $alarms[] = array('type' => $a['type'], 'state' => $a['value_text'],
                              'component' => $a['item_name'], 'ts' => date('c', strtotime($a['ts'])));
        }

        $programme = clean_text($val('PROGRAM'));
        $comment   = clean_text($val('PROGRAM_COMMENT'));
        list($partName, $partFrom) = part_for($programme, $comment, $map);

        $seen   = $g['last_seen'] ? strtotime($g['last_seen']) : 0;
        $online = $seen > 0 && (time() - $seen) < 180;
        $exec   = $val('EXECUTION');
        if ($online && $exec === 'ACTIVE') { $running++; }

        $machines[] = array(
            'key' => $key, 'label' => label_of($key, $g, $LABELS),
            'sublabel' => sub_of($key, $LABELS), 'serial' => $key,
            'online' => $online, 'lastSeen' => $seen ? date('c', $seen) : null,
            'execution' => $online ? $exec : null,
            'inStateFor' => $inStateFor,
            'mode' => $val('CONTROLLER_MODE'),
            'program' => $programme !== '' ? $programme : null,
            'programNote' => $comment !== '' ? $comment : null,
            'partName' => $partName, 'partNameFrom' => $partFrom,
            'palletId' => clean_text($val('PALLET_ID')) ?: null,
            'line' => $val('LINE'),
            'partCount' => $val('PART_COUNT', 'value_num'),
            'tool' => $val('TOOL_NUMBER'),
            'spindleRpm' => $val('ROTARY_VELOCITY', 'value_num'),
            'spindleOvr' => $val('ROTARY_VELOCITY_OVERRIDE', 'value_num'),
            'feedrate' => $val('PATH_FEEDRATE', 'value_num'),
            'feedOvr' => $val('PATH_FEEDRATE_OVERRIDE', 'value_num'),
            'spindleLoad' => $load,
            'door' => $val('DOOR_STATE'), 'estop' => $val('EMERGENCY_STOP'),
            'availability' => $avail,
            'secondsToday' => array('run' => $run, 'known' => $known,
                                    'other' => $known - $run, 'noData' => $noData),
            'states' => $tot, 'timeline' => $tl, 'alarms' => $alarms,
        );
    }
    return array($machines, $running, $pRun, $pKnown);
}

function collector_health($cn) {
    $c = $cn->query("SELECT COUNT(*) batches, COALESCE(SUM(accepted),0) accepted,
                            COALESCE(SUM(duplicates),0) duplicates, MAX(received_at) last_batch
                     FROM iot_batch_log WHERE received_at >= NOW() - INTERVAL 24 HOUR")->fetch_assoc();
    $lb = $c['last_batch'] ? strtotime($c['last_batch']) : 0;
    return array('online' => $lb > 0 && (time() - $lb) < 180,
                 'lastBatch' => $lb ? date('c', $lb) : null,
                 'batches24h' => (int) $c['batches'], 'records24h' => (int) $c['accepted'],
                 'dupes24h' => (int) $c['duplicates']);
}

$NOT_AVAILABLE = array(
    'quality'        => 'needs operator reject entry',
    'downtimeReason' => 'needs operator reason-code entry',
    'partTarget'     => 'needs a production plan',
    'standardCycle'  => 'needs a routing / standard time',
    'energy'         => 'no power or current data item exists on these controls',
    'toolLife'       => 'no tool-life data item exists on these controls',
);

/* -------------------------------------------------- overview / andon */

if ($view === 'overview' || $view === 'andon') {
    list($machines, $running, $pRun, $pKnown) = build_machines($cn, $groups, $LABELS, $dayS, $nowS, false);
    out(array(
        'ok' => true, 'view' => $view, 'now' => date('c'), 'day' => date('Y-m-d'),
        'plant' => array('machines' => count($machines), 'running' => $running,
                         'availability' => $pKnown > 0 ? round($pRun * 100 / $pKnown, 1) : null,
                         'runSeconds' => (int) $pRun),
        'collector' => collector_health($cn),
        'notAvailable' => $NOT_AVAILABLE,
        'machines' => $machines,
    ));
}

/* ----------------------------------------------------- machine detail */

if ($view === 'detail') {
    $o = array();
    foreach ($groups as $key => $g) {
        $in = implode(',', $g['ids']);
        $items = array();
        $q = $cn->query("SELECT category, type, sub_type, item_name, value_text, value_num, ts
                         FROM iot_current WHERE machine_id IN ($in)
                         ORDER BY category, type, item_name");
        while ($r = $q->fetch_assoc()) {
            $txt = clean_text($r['value_text']);
            $items[] = array(
                'category' => $r['category'], 'type' => $r['type'],
                'subType' => $r['sub_type'], 'name' => $r['item_name'],
                'text' => $txt !== '' ? $txt : null,
                'num' => $r['value_num'] === null ? null : (float) $r['value_num'],
                'ts' => date('c', strtotime($r['ts'])),
                'stale' => (time() - strtotime($r['ts'])) > 600,
            );
        }
        $o[] = array('key' => $key, 'label' => label_of($key, $g, $LABELS),
                     'sublabel' => sub_of($key, $LABELS), 'itemCount' => count($items),
                     'items' => $items);
    }
    out(array('ok' => true, 'view' => 'detail', 'now' => date('c'), 'machines' => $o));
}

/* -------------------------------------------------------- utilisation */

if ($view === 'utilisation') {
    $o = array();
    foreach ($groups as $key => $g) {
        $in = implode(',', $g['ids']);
        $byDay = array();
        $q = $cn->query("SELECT DATE(started_at) d, state,
                                SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                         FROM iot_state WHERE machine_id IN ($in) AND started_at >= '$sinceS'
                         GROUP BY d, state ORDER BY d");
        while ($r = $q->fetch_assoc()) {
            $d = $r['d'];
            if (!isset($byDay[$d])) { $byDay[$d] = array(); }
            $byDay[$d][$r['state']] = (int) $r['secs'];
        }
        $series = array();
        foreach ($byDay as $d => $st) {
            $nd = isset($st[NO_DATA_STATE]) ? $st[NO_DATA_STATE] : 0;
            $kn = array_sum($st) - $nd;
            $rn = isset($st['ACTIVE']) ? $st['ACTIVE'] : 0;
            $series[] = array('day' => $d, 'run' => $rn, 'known' => $kn, 'noData' => $nd,
                              'pct' => $kn > 0 ? round($rn * 100 / $kn, 1) : null,
                              'states' => $st);
        }
        $o[] = array('key' => $key, 'label' => label_of($key, $g, $LABELS), 'series' => $series);
    }
    out(array('ok' => true, 'view' => 'utilisation', 'days' => $days,
              'now' => date('c'), 'machines' => $o,
              'note' => 'An interval is counted on the day it began.'));
}

/* ----------------------------------------------------------- downtime */

if ($view === 'downtime') {
    $byState = array(); $list = array();
    $q = $cn->query("SELECT machine_id, state, mode, program, started_at, ended_at,
                            COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW())) secs,
                            reason_code, reason_note
                     FROM iot_state
                     WHERE machine_id IN ($ALLIN) AND started_at >= '$sinceS'
                       AND state <> 'ACTIVE' AND state <> '" . NO_DATA_STATE . "'
                     ORDER BY secs DESC LIMIT 200");
    while ($r = $q->fetch_assoc()) {
        $s = (int) $r['secs'];
        $byState[$r['state']] = (isset($byState[$r['state']]) ? $byState[$r['state']] : 0) + $s;
        $list[] = array(
            'machine' => isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?',
            'state' => $r['state'], 'mode' => $r['mode'],
            'program' => clean_text($r['program']) ?: null,
            'start' => date('c', strtotime($r['started_at'])),
            'end' => $r['ended_at'] ? date('c', strtotime($r['ended_at'])) : null,
            'seconds' => $s,
            'reason' => $r['reason_code'] ? $r['reason_code'] : null,
            'reasonNote' => $r['reason_note'] ? $r['reason_note'] : null,
        );
    }
    $unassigned = 0;
    foreach ($list as $l) { if ($l['reason'] === null) { $unassigned += $l['seconds']; } }
    out(array('ok' => true, 'view' => 'downtime', 'days' => $days, 'now' => date('c'),
              'byState' => $byState, 'unassignedSeconds' => $unassigned,
              'reasonsAvailable' => false,
              'note' => 'Durations are measured automatically. The REASON for each stop cannot come from the control - it needs the operator reason-code screen.',
              'intervals' => $list));
}

/* ------------------------------------------------------------- alarms */

if ($view === 'alarms') {
    /* Condition rows are state changes per item. Walk them in order and pair
       a non-Normal state with the next Normal/Unavailable that clears it. */
    $raw = array();
    $q = $cn->query("SELECT machine_id, item_id, item_name, type, ts, value_text, native_code
                     FROM iot_event
                     WHERE machine_id IN ($ALLIN) AND ts >= '$sinceS' AND category='CONDITION'
                     ORDER BY machine_id, item_id, ts ASC LIMIT 20000");
    while ($r = $q->fetch_assoc()) { $raw[] = $r; }

    $openK = array(); $alarms = array();
    foreach ($raw as $r) {
        $k = $r['machine_id'] . '|' . $r['item_id'];
        $state = trim((string) $r['value_text']);
        /* The agents emit "UNAVAILABLE" in caps on these items while the spec's
           condition element is "Unavailable" - compare without case or 84 no-data
           conditions masquerade as live alarms. */
        $bad = ($state !== '' && strcasecmp($state, 'Normal') !== 0
                              && strcasecmp($state, 'Unavailable') !== 0);
        if ($bad) {
            if (!isset($openK[$k])) {
                $openK[$k] = array(
                    'machine' => isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?',
                    'type' => $r['type'], 'component' => $r['item_name'],
                    'state' => $state, 'code' => $r['native_code'],
                    'start' => $r['ts'], 'end' => null,
                );
            }
        } elseif (isset($openK[$k])) {
            $a = $openK[$k];
            $a['end'] = $r['ts'];
            $a['seconds'] = max(0, strtotime($r['ts']) - strtotime($a['start']));
            $alarms[] = $a;
            unset($openK[$k]);
        }
    }
    foreach ($openK as $a) {
        $a['seconds'] = max(0, time() - strtotime($a['start']));
        $alarms[] = $a;
    }
    usort($alarms, function ($x, $y) { return strcmp($y['start'], $x['start']); });
    $alarms = array_slice($alarms, 0, 300);

    $byType = array(); $active = 0; $totalSecs = 0;
    foreach ($alarms as $a) {
        $byType[$a['type']] = (isset($byType[$a['type']]) ? $byType[$a['type']] : 0) + 1;
        if ($a['end'] === null) { $active++; }
        $totalSecs += $a['seconds'];
    }
    arsort($byType);
    $fmt = array();
    foreach ($alarms as $a) {
        $a['start'] = date('c', strtotime($a['start']));
        $a['end'] = $a['end'] ? date('c', strtotime($a['end'])) : null;
        $fmt[] = $a;
    }
    out(array('ok' => true, 'view' => 'alarms', 'days' => $days, 'now' => date('c'),
              'count' => count($fmt), 'active' => $active, 'totalSeconds' => $totalSecs,
              'byType' => $byType, 'alarms' => $fmt,
              'note' => 'Taken from MTConnect CONDITION items. These carry a subsystem and severity, not the Mazak alarm number shown on the control screen.'));
}

/* --------------------------------------------------------- production */

if ($view === 'production') {
    $o = array();
    foreach ($groups as $key => $g) {
        $in = implode(',', $g['ids']);
        /* primary part counter only - "PartCountAct2" is the second path */
        $q = $cn->query("SELECT ts, value_num, item_name FROM iot_event
                         WHERE machine_id IN ($in) AND type='PART_COUNT' AND ts >= '$sinceS'
                           AND value_num IS NOT NULL AND (item_name IS NULL OR item_name NOT LIKE '%2')
                         ORDER BY ts ASC LIMIT 20000");
        $byDay = array(); $prev = null; $resets = 0;
        while ($r = $q->fetch_assoc()) {
            $d = substr($r['ts'], 0, 10);
            $v = (float) $r['value_num'];
            if (!isset($byDay[$d])) { $byDay[$d] = 0; }
            if ($prev !== null) {
                if ($v >= $prev) { $byDay[$d] += ($v - $prev); }
                else { $resets++; $byDay[$d] += $v; }   /* counter reset */
            }
            $prev = $v;
        }
        $series = array();
        foreach ($byDay as $d => $n) { $series[] = array('day' => $d, 'parts' => (int) $n); }

        /* what has run, by programme */
        $progs = array();
        $pq = $cn->query("SELECT program, COUNT(*) n,
                                 SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                          FROM iot_state WHERE machine_id IN ($in) AND started_at >= '$sinceS'
                            AND state='ACTIVE' AND program IS NOT NULL AND program <> ''
                          GROUP BY program ORDER BY secs DESC LIMIT 25");
        $map = part_map();
        while ($r = $pq->fetch_assoc()) {
            $p = clean_text($r['program']);
            if ($p === '') { continue; }
            list($pn,) = part_for($p, '', $map);
            $progs[] = array('program' => $p, 'part' => $pn,
                             'runs' => (int) $r['n'], 'seconds' => (int) $r['secs']);
        }
        $cur = latest($cn, $g['ids'], array('PART_COUNT'));
        $o[] = array('key' => $key, 'label' => label_of($key, $g, $LABELS),
                     'counterNow' => isset($cur['PART_COUNT']) ? $cur['PART_COUNT']['value_num'] : null,
                     'resets' => $resets, 'series' => $series, 'programmes' => $progs);
    }
    out(array('ok' => true, 'view' => 'production', 'days' => $days, 'now' => date('c'),
              'machines' => $o,
              'note' => 'Parts are counted from the control\'s own counter. A drop in the counter is treated as a reset. Targets and reject counts are not available from a CNC.'));
}

/* ------------------------------------------------------------ tooling */

if ($view === 'tooling') {
    $o = array();
    foreach ($groups as $key => $g) {
        $in = implode(',', $g['ids']);
        $changes = array(); $byTool = array(); $total = 0;
        $q = $cn->query("SELECT ts, value_text FROM iot_event
                         WHERE machine_id IN ($in) AND type='TOOL_NUMBER' AND ts >= '$sinceS'
                           AND (item_name IS NULL OR item_name NOT LIKE '%2')
                         ORDER BY ts ASC LIMIT 20000");
        $prev = null;
        while ($r = $q->fetch_assoc()) {
            $t = clean_text($r['value_text']);
            if ($t === '' || $t === $prev) { continue; }
            $total++;
            $byTool[$t] = (isset($byTool[$t]) ? $byTool[$t] : 0) + 1;
            $changes[] = array('ts' => date('c', strtotime($r['ts'])), 'tool' => $t, 'from' => $prev);
            $prev = $t;
        }
        arsort($byTool);
        $changes = array_slice(array_reverse($changes), 0, 60);

        /* every CONDITION item and the state it is in now */
        $conds = array();
        $cq = $cn->query("SELECT type, item_name, value_text, ts FROM iot_current
                          WHERE machine_id IN ($in) AND category='CONDITION'
                          ORDER BY FIELD(UPPER(TRIM(value_text)),'FAULT','WARNING','UNAVAILABLE','NORMAL'), type");
        while ($r = $cq->fetch_assoc()) {
            $conds[] = array('type' => $r['type'], 'name' => $r['item_name'],
                             'state' => $r['value_text'],
                             'ts' => date('c', strtotime($r['ts'])));
        }
        $o[] = array('key' => $key, 'label' => label_of($key, $g, $LABELS),
                     'currentTool' => clean_text(($c = latest($cn, $g['ids'], array('TOOL_NUMBER'))) && isset($c['TOOL_NUMBER']) ? $c['TOOL_NUMBER']['value_text'] : '') ?: null,
                     'changes' => $total, 'byTool' => $byTool,
                     'recent' => $changes, 'conditions' => $conds);
    }
    out(array('ok' => true, 'view' => 'tooling', 'days' => $days, 'now' => date('c'),
              'machines' => $o, 'toolLifeAvailable' => false,
              'note' => 'Tool changes are counted from TOOL_NUMBER. Tool life and wear are not published by these controls, so they cannot be shown.'));
}

/* ------------------------------------------------------------ reports */

if ($view === 'reports') {
    $span = $cn->query("SELECT MIN(ts) first_ts, MAX(ts) last_ts, COUNT(*) n
                        FROM iot_event WHERE machine_id IN ($ALLIN)")->fetch_assoc();
    $perM = array();
    $q = $cn->query("SELECT machine_id, COUNT(*) n FROM iot_event
                     WHERE machine_id IN ($ALLIN) AND ts >= '$sinceS' GROUP BY machine_id");
    while ($r = $q->fetch_assoc()) {
        $l = isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?';
        $perM[$l] = (isset($perM[$l]) ? $perM[$l] : 0) + (int) $r['n'];
    }
    $batch = $cn->query("SELECT COUNT(*) n, COALESCE(SUM(accepted),0) acc,
                                COALESCE(SUM(duplicates),0) dup, MIN(received_at) first_b
                         FROM iot_batch_log WHERE received_at >= '$sinceS'")->fetch_assoc();
    out(array('ok' => true, 'view' => 'reports', 'days' => $days, 'now' => date('c'),
        'dataFrom' => $span['first_ts'] ? date('c', strtotime($span['first_ts'])) : null,
        'dataTo'   => $span['last_ts'] ? date('c', strtotime($span['last_ts'])) : null,
        'totalReadings' => (int) $span['n'],
        'readingsPerMachine' => $perM,
        'batches' => array('count' => (int) $batch['n'], 'accepted' => (int) $batch['acc'],
                           'duplicates' => (int) $batch['dup']),
        'available' => array(
            'Machine state and utilisation' => true,
            'Downtime durations'            => true,
            'Alarm and condition history'   => true,
            'Programme and part counter'    => true,
            'Tool change history'           => true,
            'Spindle, feed, load, position' => true,
            'Downtime reasons'              => false,
            'Reject / quality counts'       => false,
            'Energy consumption'            => false,
            'Tool life and wear'            => false,
        ),
        'notAvailable' => $NOT_AVAILABLE,
    ));
}

/* ------------------------------------------------- energy / operator */

if ($view === 'energy') {
    out(array('ok' => true, 'view' => 'energy', 'now' => date('c'), 'available' => false,
        'reason' => 'These Mazak controls publish no electrical data item - no WATTAGE, AMPERAGE or VOLTAGE anywhere in the probe. Nothing can be derived from what arrives.',
        'toGetIt' => array(
            'Fit an energy meter or CT clamp per machine on the incoming supply.',
            'Feed it to the MTConnect agent as a custom data item, or to the collector directly over Modbus TCP.',
            'Machine-side wiring and metering is Shubham Pack scope.',
        )));
}

if ($view === 'operator') {
    out(array('ok' => true, 'view' => 'operator', 'now' => date('c'), 'available' => false,
        'reason' => 'This is an input screen, not a report. It is the missing half of the system: the control can say a machine stopped, but only a person can say why, and only a person can count rejects.',
        'unlocks' => array(
            'Downtime reasons, so the Downtime page can rank causes instead of only durations.',
            'Reject counts, which gives Quality - and with it a real OEE rather than availability alone.',
            'Part targets per shift, which gives Performance.',
        )));
}

if ($view === 'master') {
    $m = master();
    $gaps = array();

    foreach ($m['machines'] as $serial => $def) {
        if (empty($def['plannedHoursPerDay'])) {
            $gaps[] = array('what' => 'Planned hours per day', 'where' => $serial,
                            'unlocks' => 'Availability against planned time, not just recorded time');
        }
    }
    $noPart = 0; $noCycle = 0; $noTarget = 0;
    foreach ($m['programs'] as $prog => $def) {
        if (!is_array($def)) { continue; }
        if (trim((string) (isset($def['part']) ? $def['part'] : '')) === '') { $noPart++; }
        if (empty($def['stdCycleSeconds'])) { $noCycle++; }
        if (empty($def['targetPerShift'])) { $noTarget++; }
    }
    $total = count($m['programs']);
    if ($noPart)   { $gaps[] = array('what' => 'Part name', 'where' => "$noPart of $total programmes", 'unlocks' => 'Part shown on every screen instead of only a programme number'); }
    if ($noCycle)  { $gaps[] = array('what' => 'Standard cycle time', 'where' => "$noCycle of $total programmes", 'unlocks' => 'PERFORMANCE - and with quality, a real OEE'); }
    if ($noTarget) { $gaps[] = array('what' => 'Target per shift', 'where' => "$noTarget of $total programmes", 'unlocks' => 'Parts vs target on the overview and andon board'); }

    /* programmes the machines have run that the master does not know about */
    $seen = array();
    $q = $cn->query("SELECT DISTINCT program FROM iot_state
                     WHERE machine_id IN ($ALLIN) AND program IS NOT NULL AND program <> ''
                       AND started_at >= '$sinceS'");
    while ($r = $q->fetch_assoc()) {
        $p = clean_text($r['program']);
        if ($p !== '' && !isset($m['programs'][$p])) { $seen[] = $p; }
    }
    sort($seen);

    out(array('ok' => true, 'view' => 'master', 'now' => date('c'),
        'plant' => $m['plant'], 'shifts' => $m['shifts'],
        'machines' => $m['machines'], 'programs' => $m['programs'],
        'downtimeReasons' => $m['downtimeReasons'],
        'missingProgrammes' => $seen,
        'gaps' => $gaps,
        'file' => 'pms/iot/master.json'));
}

fail('unknown view', 400);
