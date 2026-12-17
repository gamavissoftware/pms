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

/* The agent on machine 1 reports uuid="&#13;". We know which machine that is. */
const JUNK_IS = 'M8013EW237N';

function gv_labels() {
    return array(
        'M8013EW237N' => array('VMC-01', 'Machine 01'),
        'M8017C8246N' => array('VMC-02', 'Machine 02'),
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

function part_for($programme, $comment, $map) {
    if ($comment !== '') { return array($comment, 'program comment'); }
    if ($programme !== '' && isset($map[$programme])) {
        $m = trim((string) $map[$programme]);
        if ($m !== '') { return array($m, 'programme mapping'); }
    }
    return array(null, null);
}

function hhmm($s) {
    $s = (int) $s;
    return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
}
