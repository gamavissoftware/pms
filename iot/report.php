<?php
/**
 * CSV exports for the Reports page. Read-only.
 *
 * ?type=utilisation|downtime|alarms|production|programmes|readings&days=N
 *
 * Everything here is derived from what the machines actually reported. There
 * is no export for OEE, energy or scrap rate, because those figures do not
 * exist yet - see the Master data and Operator terminal pages.
 */

require_once __DIR__ . '/_common.php';

$type = isset($_GET['type']) ? preg_replace('/[^a-z]/', '', strtolower($_GET['type'])) : '';
$days = max(1, min(92, (int) (isset($_GET['days']) ? $_GET['days'] : 7)));
/* The window starts at plant midnight; the columns are UTC. */
$since = sql_utc(strtotime('today -' . ($days - 1) . ' days'));

$cn = gv_db();
if (!$cn) { http_response_code(500); exit('database unavailable'); }


$labels = gv_id_labels($cn);
function ml($id) { global $labels; return isset($labels[(int) $id]) ? $labels[(int) $id] : '?'; }

$SETS = array(
    'utilisation' => 'machine-utilisation',
    'downtime'    => 'downtime-stops',
    'alarms'      => 'condition-log',
    'production'  => 'operator-production',
    'programmes'  => 'programmes-run',
    'readings'    => 'raw-readings',
);
if (!isset($SETS[$type])) {
    header('Content-Type: application/json');
    echo json_encode(array('ok' => false, 'error' => 'unknown report type',
                           'available' => array_keys($SETS)));
    exit;
}

$fname = 'gamavis-' . $SETS[$type] . '-' . date('Ymd-Hi') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$o = fopen('php://output', 'w');
fwrite($o, "\xEF\xBB\xBF");   /* BOM, so Excel opens UTF-8 correctly */

if ($type === 'utilisation') {
    fputcsv($o, array('Day', 'Machine', 'Utilisation %', 'Running', 'Not running', 'No data', 'Recorded'));
    $q = $cn->query("SELECT DATE(started_at" . PLANT_SHIFT_SQL . ") d, machine_id, state,
                            SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                     FROM iot_state WHERE started_at >= '$since'
                     GROUP BY d, machine_id, state ORDER BY d, machine_id");
    $acc = array();
    while ($r = $q->fetch_assoc()) {
        $k = $r['d'] . '|' . $r['machine_id'];
        $acc[$k][$r['state']] = (int) $r['secs'];
    }
    foreach ($acc as $k => $st) {
        list($d, $mid) = explode('|', $k);
        $nd = isset($st['UNAVAILABLE']) ? $st['UNAVAILABLE'] : 0;
        $known = array_sum($st) - $nd;
        $run = isset($st['ACTIVE']) ? $st['ACTIVE'] : 0;
        fputcsv($o, array($d, ml($mid), $known > 0 ? round($run * 100 / $known, 1) : '',
                          hhmm($run), hhmm($known - $run), hhmm($nd), hhmm($known)));
    }

} elseif ($type === 'downtime') {
    fputcsv($o, array('Machine', 'State', 'Programme', 'From', 'To', 'Duration', 'Seconds',
                      'Reason code', 'Reason note', 'Assigned by', 'Assigned at'));
    $q = $cn->query("SELECT machine_id, state, program, started_at, ended_at,
                            COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW())) secs,
                            reason_code, reason_note, reason_by, reason_at
                     FROM iot_state WHERE started_at >= '$since'
                       AND state <> 'ACTIVE' AND state <> 'UNAVAILABLE'
                     ORDER BY started_at DESC LIMIT 20000");
    while ($r = $q->fetch_assoc()) {
        fputcsv($o, array(ml($r['machine_id']), $r['state'], clean_text($r['program']),
                          plant_ts($r['started_at']), plant_ts($r['ended_at']),
                          hhmm($r['secs']), (int) $r['secs'],
                          $r['reason_code'], $r['reason_note'], $r['reason_by'],
                          plant_ts($r['reason_at'])));
    }

} elseif ($type === 'alarms') {
    fputcsv($o, array('Machine', 'Raised', 'Cleared', 'Duration', 'Seconds',
                      'Severity', 'Alarm text', 'Subsystem', 'Channel', 'Native code'));
    $raw = array();
    $q = $cn->query("SELECT machine_id, item_id, item_name, type, ts, value_text, native_code, message
                     FROM iot_event WHERE ts >= '$since' AND category='CONDITION'
                     ORDER BY machine_id, item_id, ts ASC LIMIT 50000");
    while ($r = $q->fetch_assoc()) { $raw[] = $r; }
    $open = array(); $rows = array();
    foreach ($raw as $r) {
        $k = $r['machine_id'] . '|' . $r['item_id'];
        $st = trim((string) $r['value_text']);
        $bad = ($st !== '' && strcasecmp($st, 'Normal') !== 0 && strcasecmp($st, 'Unavailable') !== 0);
        if ($bad) {
            if (!isset($open[$k])) { $open[$k] = array($r, $st); }
        } elseif (isset($open[$k])) {
            list($a, $sev) = $open[$k];
            $rows[] = array($a, $sev, $r['ts']);
            unset($open[$k]);
        }
    }
    foreach ($open as $k => $v) { $rows[] = array($v[0], $v[1], null); }
    usort($rows, function ($x, $y) { return strcmp($y[0]['ts'], $x[0]['ts']); });
    foreach ($rows as $row) {
        list($a, $sev, $end) = $row;
        $secs = ($end ? ts_utc($end) : time()) - ts_utc($a['ts']);
        fputcsv($o, array(ml($a['machine_id']), plant_ts($a['ts']),
                          $end === null ? 'still active' : plant_ts($end),
                          hhmm($secs), (int) $secs, strtoupper($sev),
                          clean_text($a['message']), $a['type'],
                          $a['item_name'], $a['native_code']));
    }

} elseif ($type === 'production') {
    fputcsv($o, array('Entered at', 'Shift', 'Machine', 'Programme', 'Part',
                      'Good', 'Reject', 'Total', 'Yield %', 'Reject reason', 'Note', 'Operator'));
    $q = $cn->query("SELECT * FROM iot_production WHERE entered_at >= '$since'
                     ORDER BY entered_at DESC LIMIT 20000");
    $n = 0;
    while ($r = $q->fetch_assoc()) {
        $n++;
        $tot = (int) $r['good_qty'] + (int) $r['reject_qty'];
        fputcsv($o, array(plant_ts($r['entered_at']), $r['shift'], ml($r['machine_id']),
                          $r['program'], $r['part'], (int) $r['good_qty'], (int) $r['reject_qty'],
                          $tot, $tot > 0 ? round($r['good_qty'] * 100 / $tot, 1) : '',
                          $r['reject_reason'], $r['note'], $r['operator']));
    }
    if ($n === 0) {
        fputcsv($o, array('No entries yet - the operator terminal has not been used in this period.'));
    }

} elseif ($type === 'programmes') {
    fputcsv($o, array('Machine', 'Programme', 'Runs', 'Running time', 'Seconds'));
    $q = $cn->query("SELECT machine_id, program, COUNT(*) n,
                            SUM(COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW()))) secs
                     FROM iot_state WHERE started_at >= '$since' AND state='ACTIVE'
                       AND program IS NOT NULL AND program <> ''
                     GROUP BY machine_id, program ORDER BY machine_id, secs DESC");
    while ($r = $q->fetch_assoc()) {
        $p = clean_text($r['program']);
        if ($p === '') { continue; }
        fputcsv($o, array(ml($r['machine_id']), $p, (int) $r['n'], hhmm($r['secs']), (int) $r['secs']));
    }

} elseif ($type === 'readings') {
    /* Bounded hard: iot_event is the big table and this host has been flagged
       for database load before. One day at a time, newest first. */
    $one = sql_utc(strtotime($days > 1 ? 'today -' . ($days - 1) . ' days' : 'today'));
    fputcsv($o, array('Machine', 'Timestamp', 'Category', 'Type', 'Sub type',
                      'Item', 'Component', 'Text value', 'Numeric value'));
    $q = $cn->query("SELECT machine_id, ts, category, type, sub_type, item_name,
                            component, value_text, value_num
                     FROM iot_event WHERE ts >= '$one'
                     ORDER BY ts DESC LIMIT 50000");
    while ($r = $q->fetch_assoc()) {
        fputcsv($o, array(ml($r['machine_id']), plant_ts($r['ts']), $r['category'], $r['type'],
                          $r['sub_type'], $r['item_name'], $r['component'],
                          clean_text($r['value_text']), $r['value_num']));
    }
}

fclose($o);
$cn->close();
