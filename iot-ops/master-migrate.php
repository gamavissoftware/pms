<?php
/**
 * Creates the master-data tables and seeds them from master.json.
 * Idempotent: safe to run twice. CLI only.
 *
 * Why a table and not master.json: the JSON lives inside public_html and is
 * served to the browser. Making it writable by the web user would mean the
 * only thing standing between a stranger and a file on the document root is
 * one PIN. The tables also give us who changed a cycle time and when, which
 * is a question that gets asked the moment OEE is used in a review.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit("not found\n"); }
require_once '/home/u537620103/domains/shubhampack.in/public_html/pms/iot/_common.php';
$cn = gv_db(); if (!$cn) { fwrite(STDERR, "db unavailable\n"); exit(1); }
$apply = (isset($argv[1]) && $argv[1] === 'apply');
echo $apply ? "APPLY\n\n" : "DRY RUN - pass 'apply' to execute\n\n";

$ddl = array(
"CREATE TABLE IF NOT EXISTS iot_master_program (
  program           VARCHAR(64)      NOT NULL,
  part              VARCHAR(120)     NULL,
  std_cycle_seconds INT UNSIGNED     NULL,
  parts_per_cycle   SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  target_per_shift  INT UNSIGNED     NULL,
  updated_by        VARCHAR(60)      NULL,
  updated_at        DATETIME         NOT NULL,
  PRIMARY KEY (program)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS iot_master_machine (
  serial                VARCHAR(64)   NOT NULL,
  planned_hours_per_day DECIMAL(4,1)  NULL,
  updated_by            VARCHAR(60)   NULL,
  updated_at            DATETIME      NOT NULL,
  PRIMARY KEY (serial)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

/* Every change, kept. A standard cycle time is an input to Performance, so
   'who set this to 400 seconds' must be answerable. */
"CREATE TABLE IF NOT EXISTS iot_master_log (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ts        DATETIME     NOT NULL,
  who       VARCHAR(60)  NULL,
  scope     VARCHAR(16)  NOT NULL,
  ref       VARCHAR(64)  NOT NULL,
  field     VARCHAR(32)  NOT NULL,
  old_value VARCHAR(160) NULL,
  new_value VARCHAR(160) NULL,
  PRIMARY KEY (id),
  KEY k_ref (scope, ref, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
foreach ($ddl as $s) {
    preg_match('/EXISTS (\w+)/', $s, $m);
    echo "  table {$m[1]} ... ";
    if (!$apply) { echo "would create\n"; continue; }
    if ($cn->query($s)) { echo "ok\n"; } else { echo "FAILED: " . $cn->error . "\n"; exit(1); }
}

/* seed from master.json so nothing already entered is lost */
$mj = json_decode(file_get_contents('/home/u537620103/domains/shubhampack.in/public_html/pms/iot/master.json'), true);
$now = gmdate('Y-m-d H:i:s');
$np = 0;
foreach ($mj['programs'] as $prog => $def) {
    if (!is_array($def)) { continue; }
    $p  = trim((string) (isset($def['part']) ? $def['part'] : ''));
    $c  = empty($def['stdCycleSeconds']) ? null : (int) $def['stdCycleSeconds'];
    $t  = empty($def['targetPerShift'])  ? null : (int) $def['targetPerShift'];
    $np++;
    if (!$apply) { continue; }
    $st = $cn->prepare("INSERT IGNORE INTO iot_master_program
        (program, part, std_cycle_seconds, parts_per_cycle, target_per_shift, updated_by, updated_at)
        VALUES (?,?,?,1,?,'seed',?)");
    $pp = ($p === '') ? null : $p;
    $st->bind_param('ssiis', $prog, $pp, $c, $t, $now);
    $st->execute(); $st->close();
}
echo "\n  programmes seeded from master.json: $np\n";
$nm = 0;
foreach ($mj['machines'] as $serial => $def) {
    $h = empty($def['plannedHoursPerDay']) ? null : (float) $def['plannedHoursPerDay'];
    $nm++;
    if (!$apply) { continue; }
    $st = $cn->prepare("INSERT IGNORE INTO iot_master_machine
        (serial, planned_hours_per_day, updated_by, updated_at) VALUES (?,?,'seed',?)");
    $st->bind_param('sds', $serial, $h, $now);
    $st->execute(); $st->close();
}
echo "  machines seeded:   $nm\n";

/* every programme the machines have actually run becomes editable too */
$q = $cn->query("SELECT DISTINCT program FROM iot_state
                 WHERE program IS NOT NULL AND program <> ''");
$extra = 0;
while ($r = $q->fetch_assoc()) {
    $p = trim($r['program']);
    if ($p === '' || strlen($p) > 64) { continue; }
    if (isset($mj['programs'][$p])) { continue; }
    $extra++;
    if (!$apply) { continue; }
    $st = $cn->prepare("INSERT IGNORE INTO iot_master_program
        (program, parts_per_cycle, updated_by, updated_at) VALUES (?,1,'seen-on-machine',?)");
    $st->bind_param('ss', $p, $now);
    $st->execute(); $st->close();
}
echo "  programmes seen on the machines, added blank: $extra\n";
if ($apply) {
    $n = (int) $cn->query("SELECT COUNT(*) n FROM iot_master_program")->fetch_assoc()['n'];
    echo "\n  iot_master_program now holds $n rows\n";
}
$cn->close();
