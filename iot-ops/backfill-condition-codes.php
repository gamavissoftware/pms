<?php
/**
 * Give iot_current the native_code (and message, where one exists)
 * from the event that set each condition's current state.
 *
 * Without this the codes only appear as each condition happens to change, and
 * some sit unchanged for days - so the alerts panel would stay blank on the
 * very channels that matter most.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit("not found\n"); }

require_once '/home/u537620103/domains/shubhampack.in/public_html/pms/iot/_common.php';
$cn = gv_db();
$apply = (isset($argv[1]) && $argv[1] === 'apply');

$rows = array();
$q = $cn->query("SELECT machine_id, item_id, item_name, value_text, native_code, message, ts
                 FROM iot_current WHERE category='CONDITION'");
while ($r = $q->fetch_assoc()) { $rows[] = $r; }
echo "condition rows in iot_current: " . count($rows) . "\n";

$fix = 0; $none = 0;
$st = $cn->prepare("UPDATE iot_current SET native_code=?, message=? WHERE machine_id=? AND item_id=?");
foreach ($rows as $r) {
    if ($r['native_code'] !== null && $r['message'] !== null) { continue; }
    /* Only an ACTIVE condition owns a code. Carrying 319 onto a channel that
       has since gone Normal would label a cleared alarm as a live one. */
    $state = strtoupper(trim((string) $r['value_text']));
    if ($state === 'NORMAL' || $state === 'UNAVAILABLE' || $state === '') { $none++; continue; }
    /* the newest event for this item at or before the current row's timestamp */
    $e = $cn->query("SELECT native_code, message FROM iot_event
                     WHERE machine_id=" . (int) $r['machine_id'] . "
                       AND item_id='" . $cn->real_escape_string($r['item_id']) . "'
                       AND category='CONDITION'
                       AND ts <= '" . $cn->real_escape_string($r['ts']) . "'
                     ORDER BY ts DESC LIMIT 1")->fetch_assoc();
    if (!$e || ($e['native_code'] === null && $e['message'] === null)) { $none++; continue; }
    $code = $e['native_code'] !== null ? $e['native_code'] : $r['native_code'];
    $msg  = $e['message']     !== null ? $e['message']     : $r['message'];
    if ($apply) { $st->bind_param('ssis', $code, $msg, $r['machine_id'], $r['item_id']); $st->execute(); }
    $fix++;
    if ($fix <= 8) printf("  %-18s %-12s -> code=%s msg=%s\n", $r['item_name'], $r['value_text'],
                          var_export($code,true), var_export($msg,true));
}
echo ($apply ? "updated" : "would update") . ": $fix rows; $none had nothing to take\n";
if (!$apply) echo "DRY RUN - re-run with 'apply'\n";
