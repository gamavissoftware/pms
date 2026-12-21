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

require_once __DIR__ . '/_common.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$LABELS = gv_labels();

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





/* ------------------------------------------------------------ connect */

$cn = gv_db();
if (!$cn) { fail('database unavailable'); }

/* Windows are set on the PLANT's clock - the shop floor's day and shift are
   the ones that matter - and then expressed in whichever clock each column is
   on. $nowE/$dayE/$sinceE are epochs; $...U are bounds for the UTC columns and
   $...L for the IST ones. Nothing compares a column against bare date()/time()
   any more: that put every duration 5h30m out. See the clocks note in
   _common.php for which column is which. */
$nowE     = time();
$dayE     = strtotime('today');
$days     = max(1, min(31, (int) (isset($_GET['days']) ? $_GET['days'] : 7)));
$sinceE   = strtotime('today -' . ($days - 1) . ' days');
$sinceDay = date('Y-m-d', $sinceE);
$nowU     = sql_utc($nowE);
$dayU     = sql_utc($dayE);
$sinceU   = sql_utc($sinceE);
$sinceL   = sql_local($sinceE);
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

$groups = gv_groups($cn);

$ALLIDS = array();
foreach ($groups as $g) { $ALLIDS = array_merge($ALLIDS, $g['ids']); }
$ALLIN = $ALLIDS ? implode(',', $ALLIDS) : '0';

function label_of($key, $g, $LABELS) { return $g['label']; }
function sub_of($key, $LABELS) {
    $L = gv_labels();
    return isset($L[$key]) ? $L[$key][1] : 'Machine';
}
$ID2LABEL = gv_id_labels($cn);

/* ------------------------------------------------- today's state totals */

/**
 * Smoothed state intervals for one machine, clipped to [$fromE, $toE].
 *
 * The window is widened before smoothing and clipped after, so a run that
 * straddles the window edge is judged on its real length. Clipping first
 * would chop a two-hour run down to ten seconds at midnight and the chatter
 * filter would then throw the whole thing away.
 */
function state_intervals($cn, $ids, $fromE, $toE) {
    $in   = implode(',', $ids);
    $back = sql_utc($fromE - 2 * 86400);
    $q = $cn->query("SELECT state, started_at, ended_at FROM iot_state
                     WHERE machine_id IN ($in) AND (ended_at IS NULL OR ended_at >= '$back')
                     ORDER BY started_at ASC");
    $raw = array();
    while ($r = $q->fetch_assoc()) {
        $st = ts_utc($r['started_at']);
        $en = $r['ended_at'] === null ? $toE : ts_utc($r['ended_at']);
        if ($en <= $st) { continue; }
        $raw[] = array('state' => $r['state'], 'start' => $st, 'end' => $en);
    }
    $out = array();
    foreach (gv_smooth($raw) as $r) {
        $a = max($r['start'], $fromE);
        $b = min($r['end'], $toE);
        if ($b > $a) {
            $out[] = array('state' => $r['state'], 'start' => $a, 'end' => $b,
                           'seconds' => $b - $a, 'open' => $r['end'] >= $toE);
        }
    }
    return $out;
}

function state_totals($cn, $ids, $fromS, $toS) {
    $tl = array(); $tot = array();
    foreach (state_intervals($cn, $ids, ts_utc($fromS), ts_utc($toS)) as $r) {
        $tot[$r['state']] = (isset($tot[$r['state']]) ? $tot[$r['state']] : 0) + $r['seconds'];
        $tl[] = array('state' => $r['state'], 'start' => date('c', $r['start']),
                      'seconds' => $r['seconds'], 'open' => $r['open']);
    }
    return array($tot, $tl);
}

/* ================================================================ VIEWS */

/* ---- shared: the live machine objects the overview and andon both need */

/**
 * What the control's own part counter is doing.
 *
 * PartCountAct is the only counter these Mazaks publish - there is no target
 * or remaining count - and on a Smooth control it steps at M02/M30, when a
 * programme ENDS. Short setup cuts that are stopped before the end of the
 * programme never move it. Both machines have cut for over an hour in bursts
 * averaging a minute and the counter has not moved once, so the dashboard has
 * to say "unchanged since", not print a stale number as if it were output.
 */
function part_counter($cn, $ids, $dayU) {
    $in = implode(',', $ids);
    $q = $cn->query("SELECT ts, value_num FROM iot_event
                     WHERE machine_id IN ($in) AND type='PART_COUNT'
                       AND (item_name IS NULL OR item_name NOT LIKE '%2')
                       AND value_num IS NOT NULL
                     ORDER BY ts DESC LIMIT 500");
    $rows = array();
    while ($r = $q->fetch_assoc()) { $rows[] = $r; }
    if (!$rows) {
        return array('value' => null, 'changedAt' => null, 'everChanged' => false,
                     'today' => null, 'note' => 'The control has not reported a part count.');
    }
    $cur = (float) $rows[0]['value_num'];

    /* walk back while the value is unchanged - the last row that still holds
       the current value is when the counter arrived at it */
    $heldSince = $rows[0]['ts']; $changed = false;
    foreach ($rows as $r) {
        if ((float) $r['value_num'] == $cur) { $heldSince = $r['ts']; }
        else { $changed = true; break; }
    }

    /* parts finished today = how much the counter climbed since midnight */
    $today = 0; $prev = null;
    for ($i = count($rows) - 1; $i >= 0; $i--) {
        $v = (float) $rows[$i]['value_num'];
        if ($rows[$i]['ts'] >= $dayU && $prev !== null) {
            $today += ($v >= $prev) ? ($v - $prev) : $v;   /* a drop is a reset */
        }
        $prev = $v;
    }

    $note = null;
    if (!$changed) {
        $note = 'The counter has stood at ' . (int) $cur . ' for the whole record. '
              . 'It steps when a programme reaches its end (M30); cuts stopped part-way '
              . 'through do not move it.';
    }
    return array('value' => $cur, 'changedAt' => date('c', ts_utc($heldSince)),
                 'everChanged' => $changed, 'today' => (int) $today, 'note' => $note);
}

function build_machines($cn, $groups, $LABELS, $dayU, $nowU, $deep) {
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

        list($tot, $tl) = state_totals($cn, $g['ids'], $dayU, $nowU);
        $noData = isset($tot[NO_DATA_STATE]) ? $tot[NO_DATA_STATE] : 0;
        $known  = array_sum($tot) - $noData;
        $run    = isset($tot['ACTIVE']) ? $tot['ACTIVE'] : 0;
        $avail  = $known > 0 ? round($run * 100 / $known, 1) : null;
        $pRun += $run; $pKnown += $known;

        /* how long the machine has been in the state it is in now */
        $oq = $cn->query("SELECT state, started_at FROM iot_state WHERE machine_id IN ($in)
                          AND ended_at IS NULL ORDER BY started_at DESC LIMIT 1");
        $open = $oq->fetch_assoc();
        $inStateFor = $open ? max(0, ts_utc($nowU) - ts_utc($open['started_at'])) : null;

        $alarms = array();
        $aq = $cn->query("SELECT type, value_text, ts, item_name FROM iot_current
                          WHERE machine_id IN ($in) AND category='CONDITION'
                          AND value_text IS NOT NULL AND TRIM(value_text) <> ''
                          AND UPPER(TRIM(value_text)) NOT IN ('NORMAL','UNAVAILABLE')
                          ORDER BY ts DESC LIMIT 20");
        while ($a = $aq->fetch_assoc()) {
            $alarms[] = array('type' => $a['type'], 'state' => $a['value_text'],
                              'component' => $a['item_name'], 'ts' => date('c', ts_utc($a['ts'])));
        }

        $programme = clean_text($val('PROGRAM'));
        $comment   = clean_text($val('PROGRAM_COMMENT'));
        list($partName, $partFrom) = part_for($programme, $comment, $map);

        $pc     = part_counter($cn, $g['ids'], $dayU);
        $seen   = $g['last_seen'] ? ts_local($g['last_seen']) : 0;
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
            'partCounter' => $pc,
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
                     FROM iot_batch_log
                     WHERE received_at >= '" . sql_local(time() - 86400) . "'")->fetch_assoc();
    $lb = $c['last_batch'] ? ts_local($c['last_batch']) : 0;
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
    list($machines, $running, $pRun, $pKnown) = build_machines($cn, $groups, $LABELS, $dayU, $nowU, false);

    /* Parts across the plant. $moving says whether ANY control's counter has
       ever stepped - if none has, a plant total of 0 means "the counters are
       not counting", not "nothing was made", and the tile has to say so. */
    $pParts = 0; $moving = false;
    foreach ($machines as $m) {
        if (isset($m['partCounter']['today'])) { $pParts += (int) $m['partCounter']['today']; }
        if (!empty($m['partCounter']['everChanged'])) { $moving = true; }
    }

    out(array(
        'ok' => true, 'view' => $view, 'now' => date('c'), 'day' => date('Y-m-d'),
        'plant' => array('machines' => count($machines), 'running' => $running,
                         'availability' => $pKnown > 0 ? round($pRun * 100 / $pKnown, 1) : null,
                         'runSeconds' => (int) $pRun,
                         'partsToday' => $pParts, 'partCountersMoving' => $moving),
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
                'ts' => date('c', ts_utc($r['ts'])),
                'stale' => (time() - ts_utc($r['ts'])) > 600,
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
    $tEnd = $nowE;
    foreach ($groups as $key => $g) {
        $in = implode(',', $g['ids']);
        $byDay = array();
        /**
         * Intervals must be SPLIT at midnight, not charged to the day they
         * began. An overnight stop of 17 hours was being counted whole against
         * the previous day, which produced 26.7 hours of "no data" inside a
         * single 24-hour day and dragged VMC-01's figure for 16 Dec down to
         * 1.2% when the machine had actually cut for most of the time it was
         * reporting. Fetch the intervals and apportion them by day.
         */
        foreach (state_intervals($cn, $g['ids'], $sinceE, $tEnd) as $r) {
            $st = $r['start'];
            $en = $r['end'];
            $cursor = $st;
            while ($cursor < $en) {
                $dayKey   = date('Y-m-d', $cursor);
                $nextMid  = strtotime($dayKey . ' 00:00:00 +1 day');
                $sliceEnd = min($en, $nextMid);
                $secs     = $sliceEnd - $cursor;
                if ($secs > 0 && $dayKey >= $sinceDay) {
                    if (!isset($byDay[$dayKey])) { $byDay[$dayKey] = array(); }
                    $byDay[$dayKey][$r['state']] =
                        (isset($byDay[$dayKey][$r['state']]) ? $byDay[$dayKey][$r['state']] : 0) + $secs;
                }
                $cursor = $sliceEnd;
            }
        }
        ksort($byDay);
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
              'note' => 'Intervals that cross midnight are split, so each day holds only the time that actually fell within it.'));
}

/* ----------------------------------------------------------- downtime */

if ($view === 'downtime') {
    /* The list below is capped at the 200 longest stops, because nobody reads
       more than that. Totals must NOT be derived from it - with more stops
       than the cap, a sum over the visible rows silently under-reports the
       plant. So the aggregates are their own queries, over every row. */
    $WHERE_DOWN = "machine_id IN ($ALLIN) AND started_at >= '$sinceU'
                   AND state <> 'ACTIVE' AND state <> '" . NO_DATA_STATE . "'
                   AND COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW())) >= " . MIN_STATE_SECONDS;

    $byState = array();
    $q = $cn->query("SELECT state, SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                     FROM iot_state WHERE $WHERE_DOWN GROUP BY state");
    while ($r = $q->fetch_assoc()) { $byState[$r['state']] = (int) $r['secs']; }

    $perDay = array();
    $q = $cn->query("SELECT DATE(started_at" . PLANT_SHIFT_SQL . ") d, COUNT(*) n,
                            SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                     FROM iot_state WHERE $WHERE_DOWN
                     GROUP BY d ORDER BY d ASC");
    while ($r = $q->fetch_assoc()) {
        $perDay[] = array('day' => $r['d'], 'stops' => (int) $r['n'], 'seconds' => (int) $r['secs']);
    }

    $tot = $cn->query("SELECT COUNT(*) n,
                              SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                       FROM iot_state WHERE $WHERE_DOWN")->fetch_assoc();

    /* Per machine as well, because the dashboards let you filter to one and
       the plant-wide figure would be wrong the moment you did. */
    $byMachine = array();
    $mk = function (&$a, $lab) {
        if (!isset($a[$lab])) {
            $a[$lab] = array('byState' => array(), 'perDay' => array(),
                             'totalStops' => 0, 'totalSeconds' => 0, 'unassignedSeconds' => 0);
        }
    };
    $q = $cn->query("SELECT machine_id, state,
                            SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs,
                            COUNT(*) n,
                            SUM(CASE WHEN reason_code IS NULL
                                     THEN COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))
                                     ELSE 0 END) unsecs
                     FROM iot_state WHERE $WHERE_DOWN GROUP BY machine_id, state");
    while ($r = $q->fetch_assoc()) {
        $lab = isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?';
        $mk($byMachine, $lab);
        $byMachine[$lab]['byState'][$r['state']] = (int) $r['secs'];
        $byMachine[$lab]['totalStops']       += (int) $r['n'];
        $byMachine[$lab]['totalSeconds']     += (int) $r['secs'];
        $byMachine[$lab]['unassignedSeconds'] += (int) $r['unsecs'];
    }
    $q = $cn->query("SELECT machine_id, DATE(started_at" . PLANT_SHIFT_SQL . ") d, COUNT(*) n,
                            SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                     FROM iot_state WHERE $WHERE_DOWN
                     GROUP BY machine_id, d ORDER BY d ASC");
    while ($r = $q->fetch_assoc()) {
        $lab = isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?';
        $mk($byMachine, $lab);
        $byMachine[$lab]['perDay'][] = array('day' => $r['d'], 'stops' => (int) $r['n'],
                                             'seconds' => (int) $r['secs']);
    }

    $list = array();
    $q = $cn->query("SELECT machine_id, state, mode, program, started_at, ended_at,
                            COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW())) secs,
                            reason_code, reason_note
                     FROM iot_state
                     WHERE machine_id IN ($ALLIN) AND started_at >= '$sinceU'
                       AND state <> 'ACTIVE' AND state <> '" . NO_DATA_STATE . "'
                       /* Same 30-second rule the OEE figures use. Without it this
                          list fills with the flicker a jogging operator produces,
                          and the stop count stops meaning anything. */
                       AND COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW())) >= " . MIN_STATE_SECONDS . "
                     ORDER BY secs DESC LIMIT 200");
    while ($r = $q->fetch_assoc()) {
        $s = (int) $r['secs'];
        $list[] = array(
            'machine' => isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?',
            'state' => $r['state'], 'mode' => $r['mode'],
            'program' => clean_text($r['program']) ?: null,
            'start' => date('c', ts_utc($r['started_at'])),
            'end' => $r['ended_at'] ? date('c', ts_utc($r['ended_at'])) : null,
            'seconds' => $s,
            'reason' => $r['reason_code'] ? $r['reason_code'] : null,
            'reasonNote' => $r['reason_note'] ? $r['reason_note'] : null,
        );
    }
    $un = $cn->query("SELECT SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                      FROM iot_state WHERE $WHERE_DOWN AND reason_code IS NULL")->fetch_assoc();
    $unassigned = (int) $un['secs'];
    out(array('ok' => true, 'view' => 'downtime', 'days' => $days, 'now' => date('c'),
              'byState' => $byState, 'unassignedSeconds' => $unassigned,
              'perDay' => $perDay, 'byMachine' => $byMachine,
              'totalStops' => (int) $tot['n'], 'totalSeconds' => (int) $tot['secs'],
              'listCapped' => count($list) < (int) $tot['n'],
              'reasonsAvailable' => false,
              'note' => 'Durations are measured automatically. The REASON for each stop cannot come from the control - it needs the operator reason-code screen.',
              'intervals' => $list));
}

/* ------------------------------------------------------------- alarms */

if ($view === 'alarms') {
    /* Condition rows are state changes per item. Walk them in order and pair
       a non-Normal state with the next Normal/Unavailable that clears it. */
    $raw = array();
    $q = $cn->query("SELECT machine_id, item_id, item_name, type, ts, value_text, native_code, message
                     FROM iot_event
                     WHERE machine_id IN ($ALLIN) AND ts >= '$sinceU' AND category='CONDITION'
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
                    /* the control's own wording - only the raising event carries it,
                       the Normal that clears it has nothing to say */
                    'text' => clean_text($r['message']) ?: null,
                    'start' => $r['ts'], 'end' => null,
                );
            }
        } elseif (isset($openK[$k])) {
            $a = $openK[$k];
            $a['end'] = $r['ts'];
            $a['seconds'] = max(0, ts_utc($r['ts']) - ts_utc($a['start']));
            $alarms[] = $a;
            unset($openK[$k]);
        }
    }
    foreach ($openK as $a) {
        $a['seconds'] = max(0, time() - ts_utc($a['start']));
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
        $a['start'] = date('c', ts_utc($a['start']));
        $a['end'] = $a['end'] ? date('c', ts_utc($a['end'])) : null;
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
                         WHERE machine_id IN ($in) AND type='PART_COUNT' AND ts >= '$sinceU'
                           AND value_num IS NOT NULL AND (item_name IS NULL OR item_name NOT LIKE '%2')
                         ORDER BY ts ASC LIMIT 20000");
        $byDay = array(); $prev = null; $resets = 0;
        while ($r = $q->fetch_assoc()) {
            $d = date('Y-m-d', ts_utc($r['ts']));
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
                          FROM iot_state WHERE machine_id IN ($in) AND started_at >= '$sinceU'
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
                         WHERE machine_id IN ($in) AND type='TOOL_NUMBER' AND ts >= '$sinceU'
                           AND (item_name IS NULL OR item_name NOT LIKE '%2')
                         ORDER BY ts ASC LIMIT 20000");
        $prev = null;
        while ($r = $q->fetch_assoc()) {
            $t = clean_text($r['value_text']);
            if ($t === '' || $t === $prev) { continue; }
            $total++;
            $byTool[$t] = (isset($byTool[$t]) ? $byTool[$t] : 0) + 1;
            $changes[] = array('ts' => date('c', ts_utc($r['ts'])), 'tool' => $t, 'from' => $prev);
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
                             'ts' => date('c', ts_utc($r['ts'])));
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
                     WHERE machine_id IN ($ALLIN) AND ts >= '$sinceU' GROUP BY machine_id");
    while ($r = $q->fetch_assoc()) {
        $l = isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?';
        $perM[$l] = (isset($perM[$l]) ? $perM[$l] : 0) + (int) $r['n'];
    }
    /* operator entries - the only source of quality */
    $pr = $cn->query("SELECT COUNT(*) n, COALESCE(SUM(good_qty),0) good,
                             COALESCE(SUM(reject_qty),0) rej
                      FROM iot_production WHERE entered_at >= '$sinceU'")->fetch_assoc();
    $prTot = (int) $pr['good'] + (int) $pr['rej'];
    $recent = array();
    $rq = $cn->query("SELECT machine_id, entered_at, shift, program, part, good_qty, reject_qty,
                             reject_reason, operator
                      FROM iot_production WHERE entered_at >= '$sinceU'
                      ORDER BY entered_at DESC LIMIT 25");
    while ($r = $rq->fetch_assoc()) {
        $recent[] = array(
            'machine' => isset($ID2LABEL[$r['machine_id']]) ? $ID2LABEL[$r['machine_id']] : '?',
            'at' => date('c', ts_utc($r['entered_at'])), 'shift' => $r['shift'],
            'program' => $r['program'], 'part' => $r['part'],
            'good' => (int) $r['good_qty'], 'reject' => (int) $r['reject_qty'],
            'rejectReason' => $r['reject_reason'], 'operator' => $r['operator']);
    }

    $batch = $cn->query("SELECT COUNT(*) n, COALESCE(SUM(accepted),0) acc,
                                COALESCE(SUM(duplicates),0) dup, MIN(received_at) first_b
                         FROM iot_batch_log WHERE received_at >= '$sinceL'")->fetch_assoc();
    out(array('ok' => true, 'view' => 'reports', 'days' => $days, 'now' => date('c'),
        'dataFrom' => $span['first_ts'] ? date('c', ts_utc($span['first_ts'])) : null,
        'dataTo'   => $span['last_ts'] ? date('c', ts_utc($span['last_ts'])) : null,
        'totalReadings' => (int) $span['n'],
        'readingsPerMachine' => $perM,
        'batches' => array('count' => (int) $batch['n'], 'accepted' => (int) $batch['acc'],
                           'duplicates' => (int) $batch['dup']),
        'production' => array('entries' => (int) $pr['n'], 'good' => (int) $pr['good'],
                              'reject' => (int) $pr['rej'],
                              'yield' => $prTot > 0 ? round($pr['good'] * 100 / $prTot, 1) : null,
                              'recent' => $recent),
        'exports' => array('utilisation', 'downtime', 'alarms', 'production', 'programmes', 'readings'),
        'available' => array(
            'Machine state and utilisation' => true,
            'Downtime durations'            => true,
            'Alarm and condition history'   => true,
            'Programme and part counter'    => true,
            'Tool change history'           => true,
            'Spindle, feed, load, position' => true,
            'Downtime reasons'              => true,
            'Reject / quality counts'       => true,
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
    $m = gv_master();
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

    /* What the machines actually do, offered as a suggestion for the cycle
       time box. A completed cycle is an ACTIVE run in AUTOMATIC that ends by
       going to READY - that is the M30 boundary, measured on these two
       machines in December. Runs under a minute are setup and re-entry, not
       production, and they drag the median to nonsense if left in.
       We report the spread as well as the middle, because a programme that
       is interrupted constantly has no cycle time and should not be given
       one just because a median can always be calculated. */
    $obs = array();
    $q = $cn->query("SELECT machine_id, state, mode, program, seconds
                     FROM iot_state
                     WHERE machine_id IN ($ALLIN)
                       AND started_at >= '" . sql_utc(strtotime('today -29 days')) . "'
                     ORDER BY machine_id, started_at ASC");
    $prevRow = null; $prevMid = null; $runs = array();
    while ($r = $q->fetch_assoc()) {
        if ($prevRow !== null && $prevMid === $r['machine_id']
            && $prevRow['state'] === 'ACTIVE' && $r['state'] === 'READY'
            && $prevRow['mode'] === 'AUTOMATIC') {
            $pg = clean_text($prevRow['program']);
            $sec = (int) $prevRow['seconds'];
            if ($pg !== '' && $sec >= 60) { $runs[$pg][] = $sec; }
        }
        $prevRow = $r; $prevMid = $r['machine_id'];
    }
    foreach ($runs as $pg => $list) {
        if (count($list) < 3) { continue; }
        sort($list);
        $n = count($list);
        $p25 = $list[(int) floor($n * 0.25)];
        $p50 = $list[(int) floor($n * 0.50)];
        $p75 = $list[(int) floor($n * 0.75)];
        $obs[$pg] = array(
            'runs' => $n, 'median' => $p50, 'p25' => $p25, 'p75' => $p75,
            /* a real cycle repeats; if the middle half spans more than 1.5x
               it is not repeating and the number should not be trusted */
            'tight' => ($p25 > 0 && ($p75 / $p25) <= 1.5),
        );
    }

    /* programmes the machines have run that the master does not know about */
    $seen = array();
    $q = $cn->query("SELECT DISTINCT program FROM iot_state
                     WHERE machine_id IN ($ALLIN) AND program IS NOT NULL AND program <> ''
                       AND started_at >= '$sinceU'");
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
        'observed' => $obs,
        'gaps' => $gaps,
        'editable' => true,
        'file' => 'iot_master_program (database)'));
}

fail('unknown view', 400);
