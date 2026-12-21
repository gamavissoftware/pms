<?php
/**
 * Set the MASTER DATA PIN. CLI only.
 *   php setmasterpin.php 123456
 *
 * Deliberately separate from the operator PIN. Standard cycle time is the
 * denominator of Performance, so whoever holds this PIN can move the number
 * their own shift is measured by. Give it to whoever owns the process data,
 * not to the floor.
 *
 * Stores only a bcrypt hash, and PRESERVES every other key in the file.
 */
if (PHP_SAPI !== 'cli') { exit("cli only\n"); }
$F = '/home/u537620103/iot-auth/operator-auth.json';
$pin = isset($argv[1]) ? trim($argv[1]) : '';
if (!preg_match('/^\d{4,12}$/', $pin)) { exit("give a PIN of 4-12 digits\n"); }
if ($pin === '000000' || $pin === '123456' || $pin === '1234') {
    exit("that PIN is one of the first anyone tries - choose another\n");
}

$cfg = array();
if (is_file($F)) {
    copy($F, $F . '.bak-' . date('Ymd-His'));
    $cfg = json_decode(file_get_contents($F), true);
    if (!is_array($cfg)) { $cfg = array(); }
} else {
    @mkdir(dirname($F), 0700, true);
}

/* keep the operator PIN exactly as it was */
$cfg['masterPinHash']      = password_hash($pin, PASSWORD_DEFAULT);
$cfg['masterPinChangedAt'] = date('c');
$cfg['_note'] = 'PINs for the IoT screens. Kept OUTSIDE public_html so they cannot be '
              . 'fetched over the web. pinHash = operator terminal (setpin.php). '
              . 'masterPinHash = master data editor (setmasterpin.php).';

file_put_contents($F, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
chmod($F, 0600);

$back = json_decode(file_get_contents($F), true);
$okNew = password_verify($pin, $back['masterPinHash']);
$keptOp = isset($back['pinHash']) && $back['pinHash'] !== '';
echo $okNew ? "Master-data PIN set and verified.\n" : "FAILED to verify - PIN NOT changed reliably.\n";
echo $keptOp ? "Operator PIN left untouched.\n" : "NOTE: no operator PIN is set in this file.\n";
echo "File mode " . substr(sprintf('%o', fileperms($F)), -4) . "\n";
