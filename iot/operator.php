<?php
/**
 * Operator terminal - the only part of this system that WRITES.
 *
 * It exists because a CNC cannot say why it stopped or how many pieces were
 * scrapped. Those two answers are the whole of Quality and the whole of
 * downtime analysis, and only a person can give them.
 *
 * Protected by a site PIN whose hash lives OUTSIDE public_html, so it cannot
 * be fetched over the web. This is a shop-floor door lock, not an identity
 * system: it stops a passer-by on the internet, and the operator's name is
 * recorded for attribution, not proven. Moving this behind the PMS login is
 * the right long-term home.
 */

require_once __DIR__ . '/_common.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

/* Hash file deliberately outside the document root. */
const AUTH_FILE = '/home/u537620103/iot-auth/operator-auth.json';

session_set_cookie_params(array('httponly' => true, 'samesite' => 'Lax',
                                'secure' => !empty($_SERVER['HTTPS'])));
session_name('GVOP');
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
function i($a, $k) { return isset($a[$k]) ? (int) $a[$k] : 0; }

function authed() { return !empty($_SESSION['gv_op']); }
function need_auth() { if (!authed()) { fail('locked', 401); } }

/**
 * Crude but effective write throttle. A shop-floor tablet makes a handful of
 * entries an hour; anything faster is a mistake or abuse, and this endpoint
 * is reachable from the open internet.
 */
function throttle($max = 30, $perSeconds = 60) {
    $now = time();
    $h = isset($_SESSION['gv_hits']) ? $_SESSION['gv_hits'] : array();
    $h = array_values(array_filter($h, function ($t) use ($now, $perSeconds) { return $t > $now - $perSeconds; }));
    if (count($h) >= $max) { fail('too many writes, slow down', 429); }
    $h[] = $now;
    $_SESSION['gv_hits'] = $h;
}

$action = isset($_GET['action']) ? preg_replace('/[^a-z-]/', '', strtolower($_GET['action'])) : '';

/* ------------------------------------------------------------- login */

if ($action === 'status') {
    reply(array('ok' => true, 'authed' => authed(),
                'operator' => isset($_SESSION['gv_name']) ? $_SESSION['gv_name'] : null));
}

if ($action === 'logout') {
    $_SESSION = array(); session_destroy();
    reply(array('ok' => true, 'authed' => false));
}

if ($action === 'login') {
    $b = body();
    $pin = s($b, 'pin', 32);
    $name = s($b, 'operator', 64);
    if ($pin === '') { fail('PIN required'); }

    /* a wrong PIN costs a second, so guessing six digits is not worth anyone's time */
    $tries = isset($_SESSION['gv_try']) ? (int) $_SESSION['gv_try'] : 0;
    if ($tries >= 8) { fail('too many attempts - reload the page in a minute', 429); }

    if (!is_file(AUTH_FILE)) { fail('terminal not configured on this server', 500); }
    $cfg = json_decode(file_get_contents(AUTH_FILE), true);
    if (!is_array($cfg) || empty($cfg['pinHash'])) { fail('terminal not configured', 500); }

    usleep(600000);
    if (!password_verify($pin, $cfg['pinHash'])) {
        $_SESSION['gv_try'] = $tries + 1;
        fail('wrong PIN', 401);
    }
    session_regenerate_id(true);
    $_SESSION['gv_try'] = 0;
    $_SESSION['gv_op'] = true;
    $_SESSION['gv_name'] = $name !== '' ? $name : 'operator';
    reply(array('ok' => true, 'authed' => true, 'operator' => $_SESSION['gv_name']));
}

/* --------------------------------------------------------- database */

$cn = gv_db();
if (!$cn) { fail('database unavailable', 500); }

/** machine key (serial) -> the machine_id rows behind it */

/* --------------------------------------------------- what needs a reason */

if ($action === 'open-stops') {
    need_auth();
    $days = max(1, min(14, (int) (isset($_GET['days']) ? $_GET['days'] : 3)));
    $since = date('Y-m-d H:i:s', strtotime("-$days days"));
    $minSecs = max(0, (int) (isset($_GET['min']) ? $_GET['min'] : 120));

    $lab = gv_id_labels($cn);

    $rows = array();
    $q = $cn->query("SELECT id, machine_id, state, program, started_at, ended_at,
                            COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW())) secs
                     FROM iot_state
                     WHERE started_at >= '$since' AND state <> 'ACTIVE' AND state <> 'UNAVAILABLE'
                       AND (reason_code IS NULL OR reason_code = '')
                       AND COALESCE(seconds, TIMESTAMPDIFF(SECOND, started_at, NOW())) >= $minSecs
                     ORDER BY started_at DESC LIMIT 100");
    while ($r = $q->fetch_assoc()) {
        $rows[] = array(
            'id' => (int) $r['id'],
            'machine' => isset($lab[(int) $r['machine_id']]) ? $lab[(int) $r['machine_id']] : '?',
            'state' => $r['state'], 'program' => $r['program'],
            'start' => date('c', strtotime($r['started_at'])),
            'end' => $r['ended_at'] ? date('c', strtotime($r['ended_at'])) : null,
            'seconds' => (int) $r['secs'],
        );
    }
    reply(array('ok' => true, 'stops' => $rows, 'reasons' => gv_reason_codes(),
                'machines' => array_map(function ($k) use ($cn) {
                    $g = gv_groups($cn);
                    return array('key' => $k, 'label' => $g[$k]['label']);
                }, array_keys(gv_groups($cn))), 'shift' => gv_shift_now(),
                'operator' => $_SESSION['gv_name'], 'minSeconds' => $minSecs));
}

/* ------------------------------------------------- assign a stop reason */

if ($action === 'reason') {
    need_auth(); throttle();
    $b = body();
    $id = i($b, 'stateId');
    $code = s($b, 'code', 32);
    $note = s($b, 'note', 255);
    if ($id <= 0) { fail('stateId required'); }
    $codes = gv_reason_codes();
    if (!isset($codes[$code])) { fail('unknown reason code'); }
    if ($code === 'OTHER' && $note === '') { fail('a note is required for OTHER'); }

    $st = $cn->prepare("UPDATE iot_state SET reason_code=?, reason_note=?, reason_by=?, reason_at=NOW()
                        WHERE id=? AND (reason_code IS NULL OR reason_code='')");
    $by = $_SESSION['gv_name'];
    $st->bind_param('sssi', $code, $note, $by, $id);
    $st->execute();
    $n = $st->affected_rows;
    $st->close();
    if ($n === 0) { fail('that stop already has a reason, or no longer exists', 409); }
    reply(array('ok' => true, 'updated' => $n, 'code' => $code, 'label' => $codes[$code]));
}

/* ---------------------------------------------------- production entry */

if ($action === 'production') {
    need_auth(); throttle();
    $b = body();
    $key = s($b, 'machine', 64);
    $good = i($b, 'good');
    $rej  = i($b, 'reject');
    $prog = s($b, 'program', 128);
    $part = s($b, 'part', 128);
    $rr   = s($b, 'rejectReason', 64);
    $note = s($b, 'note', 255);

    if ($good < 0 || $rej < 0) { fail('counts cannot be negative'); }
    if ($good === 0 && $rej === 0) { fail('enter at least one piece'); }
    if ($good > 100000 || $rej > 100000) { fail('count looks wrong - check it'); }
    if ($rej > 0 && $rr === '') { fail('a reject needs a reason'); }

    $groups = gv_groups($cn);
    if (!isset($groups[$key])) { fail('unknown machine'); }
    $mid = $groups[$key]['ids'][0];

    $shift = gv_shift_now();
    $by = $_SESSION['gv_name'];
    $st = $cn->prepare("INSERT INTO iot_production
        (machine_id, entered_at, shift, program, part, good_qty, reject_qty,
         reject_reason, note, operator, created_at)
        VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $st->bind_param('isssiisss', $mid, $shift, $prog, $part, $good, $rej, $rr, $note, $by);
    $st->execute();
    $id = $st->insert_id;
    $st->close();
    reply(array('ok' => true, 'id' => $id, 'shift' => $shift,
                'good' => $good, 'reject' => $rej));
}

/* ------------------------------------------------------ recent entries */

if ($action === 'entries') {
    need_auth();
    $days = max(1, min(31, (int) (isset($_GET['days']) ? $_GET['days'] : 7)));
    $since = date('Y-m-d 00:00:00', strtotime("-" . ($days - 1) . " days"));
    $lab = gv_id_labels($cn);
    $rows = array();
    $q = $cn->query("SELECT * FROM iot_production WHERE entered_at >= '$since'
                     ORDER BY entered_at DESC LIMIT 200");
    while ($r = $q->fetch_assoc()) {
        $rows[] = array(
            'id' => (int) $r['id'],
            'machine' => isset($lab[(int) $r['machine_id']]) ? $lab[(int) $r['machine_id']] : '?',
            'at' => date('c', strtotime($r['entered_at'])), 'shift' => $r['shift'],
            'program' => $r['program'], 'part' => $r['part'],
            'good' => (int) $r['good_qty'], 'reject' => (int) $r['reject_qty'],
            'rejectReason' => $r['reject_reason'], 'note' => $r['note'],
            'operator' => $r['operator'],
        );
    }
    reply(array('ok' => true, 'days' => $days, 'entries' => $rows));
}

fail('unknown action', 400);
