<?php
/**
 * Master data editor - the second part of this system that WRITES.
 *
 * It holds the figures a CNC cannot supply: what part a programme makes, how
 * long one cycle should take, how many pieces come off per cycle, how many a
 * shift is meant to produce, and how many hours a machine is planned for.
 *
 * SEPARATE PIN, deliberately. The operator PIN is known to everyone on the
 * floor. Standard cycle time is the denominator of Performance, so whoever
 * can edit it can move the number that their own shift is judged by. That is
 * not a reasonable thing to hand out with the door key, so this endpoint has
 * its own PIN under 'masterPinHash' and its own session flag.
 *
 * Every change is written to iot_master_log before it is applied. "Who set
 * this cycle time to 400 seconds, and when" is the first question anyone asks
 * once OEE is used in a review, and without the log there is no answer.
 */

require_once __DIR__ . '/_common.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

const AUTH_FILE = '/home/u537620103/iot-auth/operator-auth.json';

/* Bounds. A cycle time outside these is a typo, not a cycle time: the fastest
   real cycle here is about 7 minutes and a day is 86400 seconds. Rejecting
   nonsense at the door keeps it out of Performance later. */
const MAX_CYCLE_SECONDS = 86400;
const MAX_TARGET        = 100000;
const MAX_PARTS_CYCLE   = 500;
const MAX_PLANNED_HOURS = 24;

session_set_cookie_params(array('httponly' => true, 'samesite' => 'Lax',
                                'secure' => !empty($_SERVER['HTTPS'])));
session_name('GVMD');
session_start();

function reply($a, $code = 200) { http_response_code($code); echo json_encode($a); exit; }
function fail($m, $code = 400) { reply(array('ok' => false, 'error' => $m), $code); }

function body() {
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) { return $_POST; }
    $j = json_decode($raw, true);
    return is_array($j) ? $j : array();
}
function s($a, $k, $max = 255) {
    $v = isset($a[$k]) ? trim((string) $a[$k]) : '';
    $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v);
    return mb_substr($v, 0, $max);
}

/* A blank box means "not known yet" and must stay NULL - it is what every
   screen reads to decide whether to show a figure or say "not available".
   Zero is a different claim, and a wrong one. */
function nullable_int($a, $k, $max) {
    if (!isset($a[$k])) { return array(null, null); }
    $v = trim((string) $a[$k]);
    if ($v === '') { return array(null, null); }
    if (!preg_match('/^\d+$/', $v)) { return array(null, "$k must be a whole number"); }
    $n = (int) $v;
    if ($n < 1)    { return array(null, "$k must be more than zero, or left blank"); }
    if ($n > $max) { return array(null, "$k looks wrong - the most allowed is $max"); }
    return array($n, null);
}
function nullable_dec($a, $k, $max) {
    if (!isset($a[$k])) { return array(null, null); }
    $v = trim((string) $a[$k]);
    if ($v === '') { return array(null, null); }
    if (!preg_match('/^\d+(\.\d+)?$/', $v)) { return array(null, "$k must be a number"); }
    $n = (float) $v;
    if ($n <= 0)   { return array(null, "$k must be more than zero, or left blank"); }
    if ($n > $max) { return array(null, "$k cannot be more than $max"); }
    return array($n, null);
}

function authed() { return !empty($_SESSION['gv_md']); }
function need_auth() { if (!authed()) { fail('locked', 401); } }

function throttle($max = 60, $perSeconds = 60) {
    $now = time();
    $h = isset($_SESSION['gv_md_hits']) ? $_SESSION['gv_md_hits'] : array();
    $h = array_values(array_filter($h, function ($t) use ($now, $perSeconds) { return $t > $now - $perSeconds; }));
    if (count($h) >= $max) { fail('too many writes, slow down', 429); }
    $h[] = $now;
    $_SESSION['gv_md_hits'] = $h;
}

function who() { return isset($_SESSION['gv_md_name']) ? $_SESSION['gv_md_name'] : null; }

/* Record the change before applying it, and only for fields that really
   moved - an untouched row should not fill the log with noise. */
function log_change($cn, $scope, $ref, $field, $old, $new) {
    $o = ($old === null || $old === '') ? null : (string) $old;
    $n = ($new === null || $new === '') ? null : (string) $new;
    if ($o === $n) { return false; }
    $ts = gmdate('Y-m-d H:i:s'); $w = who();
    $st = $cn->prepare("INSERT INTO iot_master_log (ts, who, scope, ref, field, old_value, new_value)
                        VALUES (?,?,?,?,?,?,?)");
    $st->bind_param('sssssss', $ts, $w, $scope, $ref, $field, $o, $n);
    $st->execute(); $st->close();
    return true;
}

$action = isset($_GET['action']) ? preg_replace('/[^a-z-]/', '', strtolower($_GET['action'])) : '';

/* ----------------------------------------------------------------- auth */

if ($action === 'status') {
    reply(array('ok' => true, 'authed' => authed(), 'who' => who(),
                'configured' => is_file(AUTH_FILE)));
}

if ($action === 'login') {
    $b = body();
    $name = s($b, 'name', 60);
    $pin  = isset($b['pin']) ? trim((string) $b['pin']) : '';
    if ($name === '') { fail('your name is needed, so changes can be attributed'); }
    if ($pin === '')  { fail('PIN required'); }

    if (!empty($_SESSION['gv_md_fails']) && $_SESSION['gv_md_fails'] >= 8) {
        fail('too many attempts - close the browser and start again', 429);
    }
    if (!is_file(AUTH_FILE)) { fail('master data editing is not configured on this server', 500); }
    $cfg = json_decode(file_get_contents(AUTH_FILE), true);
    if (!is_array($cfg) || empty($cfg['masterPinHash'])) {
        fail('no master-data PIN is set - run setmasterpin.php on the server', 500);
    }
    /* Constant delay on failure, so a wrong PIN costs the same as a right one. */
    usleep(600000);
    if (!password_verify($pin, $cfg['masterPinHash'])) {
        $_SESSION['gv_md_fails'] = (isset($_SESSION['gv_md_fails']) ? $_SESSION['gv_md_fails'] : 0) + 1;
        fail('wrong PIN', 401);
    }
    session_regenerate_id(true);
    $_SESSION['gv_md'] = true;
    $_SESSION['gv_md_name'] = $name;
    $_SESSION['gv_md_fails'] = 0;
    reply(array('ok' => true, 'who' => $name));
}

if ($action === 'logout') {
    $_SESSION = array(); session_destroy();
    reply(array('ok' => true));
}

/* ----------------------------------------------------------------- writes */

$cn = gv_db();
if (!$cn) { fail('database unavailable', 503); }

if ($action === 'save-program') {
    need_auth(); throttle();
    $b = $_POST ? $_POST : body();
    $prog = s($b, 'program', 64);
    if ($prog === '') { fail('programme is required'); }

    $cur = null;
    $st = $cn->prepare("SELECT * FROM iot_master_program WHERE program = ?");
    $st->bind_param('s', $prog); $st->execute();
    $cur = $st->get_result()->fetch_assoc(); $st->close();
    if (!$cur) { fail('unknown programme - it must have run on a machine, or be in master.json'); }

    $part = s($b, 'part', 120);
    list($cyc, $e1) = nullable_int($b, 'stdCycleSeconds', MAX_CYCLE_SECONDS);
    if ($e1) { fail($e1); }
    list($ppc, $e2) = nullable_int($b, 'partsPerCycle', MAX_PARTS_CYCLE);
    if ($e2) { fail($e2); }
    list($tgt, $e3) = nullable_int($b, 'targetPerShift', MAX_TARGET);
    if ($e3) { fail($e3); }
    if ($ppc === null) { $ppc = 1; }

    /* A target that a cycle time says is impossible is almost always a typo.
       Warn rather than refuse: an 8h shift is an assumption, not a fact. */
    $warn = null;
    if ($cyc !== null && $tgt !== null) {
        $max = (int) floor((8 * 3600) / $cyc) * $ppc;
        if ($max > 0 && $tgt > $max) {
            $warn = "At $cyc s a cycle, an 8-hour shift fits about $max pieces. Saved as entered - check the target.";
        }
    }

    $n = 0;
    $n += log_change($cn, 'program', $prog, 'part',            $cur['part'],              $part === '' ? null : $part) ? 1 : 0;
    $n += log_change($cn, 'program', $prog, 'stdCycleSeconds', $cur['std_cycle_seconds'], $cyc) ? 1 : 0;
    $n += log_change($cn, 'program', $prog, 'partsPerCycle',   $cur['parts_per_cycle'],   $ppc) ? 1 : 0;
    $n += log_change($cn, 'program', $prog, 'targetPerShift',  $cur['target_per_shift'],  $tgt) ? 1 : 0;

    $now = gmdate('Y-m-d H:i:s'); $w = who();
    $pp = ($part === '') ? null : $part;
    $st = $cn->prepare("UPDATE iot_master_program
                        SET part=?, std_cycle_seconds=?, parts_per_cycle=?, target_per_shift=?,
                            updated_by=?, updated_at=?
                        WHERE program=?");
    $st->bind_param('siiisss', $pp, $cyc, $ppc, $tgt, $w, $now, $prog);
    $st->execute(); $st->close();

    reply(array('ok' => true, 'changed' => $n, 'warning' => $warn, 'program' => $prog));
}

if ($action === 'save-machine') {
    need_auth(); throttle();
    $b = $_POST ? $_POST : body();
    $serial = s($b, 'serial', 64);
    if ($serial === '') { fail('machine is required'); }

    $st = $cn->prepare("SELECT * FROM iot_master_machine WHERE serial = ?");
    $st->bind_param('s', $serial); $st->execute();
    $cur = $st->get_result()->fetch_assoc(); $st->close();
    if (!$cur) { fail('unknown machine'); }

    list($hrs, $e) = nullable_dec($b, 'plannedHoursPerDay', MAX_PLANNED_HOURS);
    if ($e) { fail($e); }

    $n = log_change($cn, 'machine', $serial, 'plannedHoursPerDay',
                    $cur['planned_hours_per_day'], $hrs) ? 1 : 0;
    $now = gmdate('Y-m-d H:i:s'); $w = who();
    $st = $cn->prepare("UPDATE iot_master_machine
                        SET planned_hours_per_day=?, updated_by=?, updated_at=? WHERE serial=?");
    $st->bind_param('dsss', $hrs, $w, $now, $serial);
    $st->execute(); $st->close();
    reply(array('ok' => true, 'changed' => $n, 'serial' => $serial));
}

if ($action === 'log') {
    $q = $cn->query("SELECT ts, who, scope, ref, field, old_value, new_value
                     FROM iot_master_log ORDER BY id DESC LIMIT 100");
    $rows = array();
    while ($r = $q->fetch_assoc()) {
        $rows[] = array('ts' => date('c', ts_utc($r['ts'])), 'who' => $r['who'],
                        'scope' => $r['scope'], 'ref' => $r['ref'], 'field' => $r['field'],
                        'from' => $r['old_value'], 'to' => $r['new_value']);
    }
    reply(array('ok' => true, 'entries' => $rows));
}

fail('unknown action', 404);
