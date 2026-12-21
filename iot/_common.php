<?php
/**
 * Shared by api.php, operator.php and report.php.
 *
 * Machine identity lives here and nowhere else. It was duplicated across
 * three files and immediately drifted: the operator terminal offered a
 * machine called "&#13;" and labelled both machines "Machine", because only
 * api.php knew how to fold a junk uuid onto its serial. One copy, one answer.
 */

date_default_timezone_set('Asia/Kolkata');

/* ------------------------------------------------------------- clocks
 *
 * Two writers, two clocks, and nothing in the schema says which is which:
 *
 *   UTC   iot_event.ts, iot_state.started_at/ended_at, iot_current.ts
 *         - the collector forwards the agent's own UTC timestamp and
 *           Iot_model::ts() stores it with gmdate().
 *   IST   iot_machine.last_seen_at, iot_batch_log.received_at
 *         - written by PHP date() in the PMS application, which runs on IST.
 *   UTC   iot_production.entered_at, iot_state.reason_at and every other
 *         column set from MySQL NOW() - the database server runs on UTC.
 *
 * Reading a UTC column with plain strtotime() under Asia/Kolkata put every
 * duration 5h30m out: VMC-01 showed as stopped for 5h30m while it was cutting.
 * Every datetime that crosses this boundary goes through one of these four,
 * never through bare strtotime()/date() on a column value.
 *
 * Day and shift boundaries stay on the plant's clock (IST) - the shop floor's
 * day is the one that matters - and are converted to UTC only for the query.
 */

/** A UTC column -> epoch. */
function ts_utc($s)    { return ($s === null || $s === '') ? null : strtotime($s . ' UTC'); }
/** An IST column -> epoch. */
function ts_local($s)  { return ($s === null || $s === '') ? null : strtotime($s); }
/** epoch -> bound for a UTC column. */
function sql_utc($e)   { return gmdate('Y-m-d H:i:s', $e); }
/** epoch -> bound for an IST column. */
function sql_local($e) { return date('Y-m-d H:i:s', $e); }
/** A UTC column -> plain plant-clock text, for a CSV cell a person reads. */
function plant_ts($s)  { $e = ts_utc($s); return $e === null ? '' : date('Y-m-d H:i:s', $e); }
/** MySQL expression: a UTC datetime column shifted onto the plant's clock. */
const PLANT_SHIFT_SQL = ' + INTERVAL 330 MINUTE';   /* IST = UTC+5:30, no DST */

/* The agent on machine 1 reports uuid="&#13;". We know which machine that is. */
const JUNK_IS = 'M8013EW237N';

function gv_labels() {
    return array(
        'M8013EW237N' => array('HSM01', 'Mazak VMC · Bay 2'),
        'M8017C8246N' => array('HSM02', 'Mazak VMC · Bay 2'),
    );
}

/** Decodes character references, drops control characters, and treats the
 *  control's "UNAVAILABLE" as empty. */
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

/** A uuid is an identity only if something survives decoding. "&#13;" still
 *  contains the digits 1 and 3, so it must be decoded, not pattern-matched. */
function usable_uuid($uuid) {
    $d = preg_replace('/\s+/u', '', clean_text($uuid));
    return preg_match('/[A-Za-z0-9]/', $d) ? $d : '';
}

function gv_db() {
    static $cn = null;
    if ($cn !== null) { return $cn; }
    define('BASEPATH', TRUE);
    defined('ENVIRONMENT') OR define('ENVIRONMENT', 'production');
    $db = array(); $active_group = 'default'; $query_builder = TRUE;
    require dirname(__DIR__) . '/application/config/database.php';
    $cfg = $db[$active_group];
    $cn = @new mysqli('localhost', $cfg['username'], $cfg['password'], $cfg['database']);
    if ($cn->connect_errno) { return null; }
    $cn->set_charset('utf8mb4');
    return $cn;
}

/** serial => array(ids, label, sublabel, last_seen). One machine, however
 *  many rows its agents have created. */
function gv_groups($cn) {
    static $g = null;
    if ($g !== null) { return $g; }
    $L = gv_labels();
    $g = array();
    $q = $cn->query("SELECT id, device_uuid, device_name, display_name, serial_number, last_seen_at
                     FROM iot_machine ORDER BY id");
    while ($r = $q->fetch_assoc()) {
        $clean = usable_uuid($r['device_uuid']);
        $key = $clean !== '' ? $clean : JUNK_IS;
        if ($r['serial_number'] !== null && $r['serial_number'] !== '') { $key = $r['serial_number']; }
        if (!isset($g[$key])) {
            $g[$key] = array('ids' => array(), 'last_seen' => null,
                             'label' => isset($L[$key]) ? $L[$key][0] : ($r['device_name'] ?: $key),
                             'sublabel' => isset($L[$key]) ? $L[$key][1] : 'Machine');
        }
        $g[$key]['ids'][] = (int) $r['id'];
        if ($r['last_seen_at'] !== null && $r['last_seen_at'] > $g[$key]['last_seen']) {
            $g[$key]['last_seen'] = $r['last_seen_at'];
        }
        if ($r['display_name']) { $g[$key]['label'] = $r['display_name']; }
    }
    ksort($g);
    return $g;
}

/** machine_id => label, so a history row can name its machine. */
function gv_id_labels($cn) {
    static $m = null;
    if ($m !== null) { return $m; }
    $m = array();
    foreach (gv_groups($cn) as $g) {
        foreach ($g['ids'] as $id) { $m[$id] = $g['label']; }
    }
    return $m;
}

/**
 * Master data = master.json for the things nobody edits from a browser
 * (plant, shifts, downtime reason codes) OVERLAID with the iot_master_*
 * tables for the things the Master data screen writes.
 *
 * The table wins wherever it has a row. master.json stays as the seed and as
 * the fallback if the database is unreachable, so a dropped connection makes
 * the screens show "not available" rather than fail.
 */
function gv_master() {
    static $m = null;
    if ($m !== null) { return $m; }
    $m = array('programs' => array(), 'machines' => array(), 'shifts' => array(),
               'downtimeReasons' => array(), 'plant' => array());
    $f = __DIR__ . '/master.json';
    if (is_file($f)) {
        $j = json_decode(file_get_contents($f), true);
        if (is_array($j)) { $m = array_merge($m, $j); }
    }

    $cn = gv_db();
    if (!$cn) { return $m; }

    $q = @$cn->query("SELECT program, part, std_cycle_seconds, parts_per_cycle,
                             target_per_shift, updated_by, updated_at
                      FROM iot_master_program ORDER BY program ASC");
    if ($q) {
        $progs = array();
        while ($r = $q->fetch_assoc()) {
            $progs[$r['program']] = array(
                'part'            => $r['part'] === null ? '' : $r['part'],
                'stdCycleSeconds' => $r['std_cycle_seconds'] === null ? null : (int) $r['std_cycle_seconds'],
                'partsPerCycle'   => (int) $r['parts_per_cycle'],
                'targetPerShift'  => $r['target_per_shift'] === null ? null : (int) $r['target_per_shift'],
                'updatedBy'       => $r['updated_by'],
                'updatedAt'       => $r['updated_at'] ? date('c', ts_utc($r['updated_at'])) : null,
            );
        }
        if ($progs) { $m['programs'] = $progs; }
    }

    $q = @$cn->query("SELECT serial, planned_hours_per_day, updated_by, updated_at
                      FROM iot_master_machine");
    if ($q) {
        while ($r = $q->fetch_assoc()) {
            $sn = $r['serial'];
            if (!isset($m['machines'][$sn])) { $m['machines'][$sn] = array(); }
            $m['machines'][$sn]['plannedHoursPerDay'] =
                $r['planned_hours_per_day'] === null ? null : (float) $r['planned_hours_per_day'];
            $m['machines'][$sn]['updatedBy'] = $r['updated_by'];
            $m['machines'][$sn]['updatedAt'] = $r['updated_at'] ? date('c', ts_utc($r['updated_at'])) : null;
        }
    }
    return $m;
}

function gv_reason_codes() {
    $out = array();
    foreach (gv_master()['downtimeReasons'] as $r) {
        if (isset($r['code'])) { $out[$r['code']] = isset($r['label']) ? $r['label'] : $r['code']; }
    }
    return $out;
}

function gv_shift_now() {
    $now = date('H:i');
    foreach (gv_master()['shifts'] as $sh) {
        $a = isset($sh['from']) ? $sh['from'] : null;
        $b = isset($sh['to']) ? $sh['to'] : null;
        if (!$a || !$b) { continue; }
        if ($a < $b) { if ($now >= $a && $now < $b) { return $sh['code']; } }
        else { if ($now >= $a || $now < $b) { return $sh['code']; } }   /* crosses midnight */
    }
    return null;
}

/** programme -> part name. master.json is the source; parts.json is the older
 *  file and still honoured so an existing edit is not silently ignored. */
function part_map() {
    $out = array();
    foreach (gv_master()['programs'] as $prog => $def) {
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

/* ------------------------------------------------- state chatter filter
 *
 * A control flicks between READY and ACTIVE many times a minute while an
 * operator jogs, single-blocks or feed-holds. HSM02 produced 132 separate
 * "cutting" intervals averaging 31 seconds in a day. Counting each of those
 * as a run makes utilisation meaningless and the timeline unreadable.
 *
 * Anything shorter than MIN_STATE_SECONDS is therefore not treated as a state
 * of its own. It is ABSORBED into the state next to it rather than dropped,
 * so the total still adds up to the elapsed time - only the flicker goes.
 * Preference is to fold a short run into the state that preceded it, which is
 * what an operator would say happened: the machine never really left it.
 */
const MIN_STATE_SECONDS = 30;

/**
 * $iv is a time-ordered list of array('state'=>s, 'start'=>epoch, 'end'=>epoch).
 * Returns the same shape with no run shorter than $min, and the same total span.
 */
function gv_smooth(array $iv, $min = MIN_STATE_SECONDS) {
    if (count($iv) < 2) { return $iv; }

    $merge = function ($list) {                 /* join neighbours of equal state */
        $out = array();
        foreach ($list as $r) {
            $n = count($out);
            if ($n && $out[$n-1]['state'] === $r['state'] && $out[$n-1]['end'] >= $r['start']) {
                $out[$n-1]['end'] = max($out[$n-1]['end'], $r['end']);
            } else { $out[] = $r; }
        }
        return $out;
    };

    $iv = $merge($iv);
    $guard = 0;
    while (count($iv) > 1 && $guard++ < 5000) {
        /* shortest run still under the threshold */
        $worst = -1; $worstLen = $min;
        foreach ($iv as $k => $r) {
            $len = $r['end'] - $r['start'];
            if ($len < $worstLen) { $worstLen = $len; $worst = $k; }
        }
        if ($worst < 0) { break; }              /* nothing left under the threshold */

        /* hand its time to the run before it, or to the one after if it is first */
        if ($worst > 0)                  { $iv[$worst-1]['end']   = $iv[$worst]['end']; }
        elseif (isset($iv[$worst+1]))    { $iv[$worst+1]['start'] = $iv[$worst]['start']; }
        else                             { break; }
        array_splice($iv, $worst, 1);
        $iv = $merge($iv);
    }
    return $iv;
}

/** The shifts from the master, as array(code, from, to) with from/to as "HH:MM". */
function gv_shifts() {
    $out = array();
    foreach (gv_master()['shifts'] as $sh) {
        if (!empty($sh['code']) && !empty($sh['from']) && !empty($sh['to'])) {
            $out[] = array('code' => $sh['code'], 'from' => $sh['from'], 'to' => $sh['to']);
        }
    }
    return $out;
}

/**
 * Which shift a moment falls in, and the clock window of that shift on the day
 * it belongs to. A shift that crosses midnight belongs to the day it STARTED -
 * C shift at 01:00 on the 5th is the 4th's night shift, and a report that puts
 * it on the 5th splits one night's work across two rows.
 */
function gv_shift_at($epoch) {
    $hm = date('H:i', $epoch);
    foreach (gv_shifts() as $sh) {
        $crosses = ($sh['from'] >= $sh['to']);
        $in = $crosses ? ($hm >= $sh['from'] || $hm < $sh['to'])
                       : ($hm >= $sh['from'] && $hm < $sh['to']);
        if (!$in) { continue; }
        $startDay = ($crosses && $hm < $sh['to']) ? date('Y-m-d', $epoch - 86400)
                                                  : date('Y-m-d', $epoch);
        $from = strtotime($startDay . ' ' . $sh['from']);
        $to   = $from + (($crosses ? (24 * 3600) : 0)
                 + strtotime('1970-01-01 ' . $sh['to'] . ' UTC')
                 - strtotime('1970-01-01 ' . $sh['from'] . ' UTC'));
        return array('code' => $sh['code'], 'day' => $startDay, 'from' => $from, 'to' => $to);
    }
    return null;
}

/**
 * The part a programme makes.
 *
 * The MASTER WINS. It used to be the other way round and that was wrong: a
 * programme comment is whatever the programmer happened to type, and VMC-02's
 * reads "TOOL OFFSET PRG." - a tool-setting routine, not a part - which the
 * overview then displayed under "Part". The master is the deliberate answer
 * the plant filled in, so it outranks the control. The comment stays as a
 * fallback for programmes the master does not cover yet, labelled as such.
 */
function part_for($programme, $comment, $map) {
    if ($programme !== '' && isset($map[$programme])) {
        $m = trim((string) $map[$programme]);
        if ($m !== '') { return array($m, 'master'); }
    }
    if ($comment !== '') { return array($comment, 'program comment'); }
    return array(null, null);
}

function hhmm($s) {
    $s = (int) $s;
    return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
}
