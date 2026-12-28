<?php
/*
 * The PBX-wide dial setting (Advanced -> Default Settings -> Domain ->
 * dial_string) for encrypted audio on the TLS port. See README.md; install.sh
 * and rollback.sh run this.
 *
 *   php dial-string.php plan       what apply would do; changes nothing
 *   php dial-string.php apply
 *   php dial-string.php rollback
 *   php dial-string.php verify     compares, for every phone registered now, what
 *                                  would be dialled with and without the change;
 *                                  changes nothing
 *   php dial-string.php live       checks that FreeSWITCH uses the new setting
 *
 * FusionPBX dials an extension with ${sofia_contact(*\/user@domain)}, the list of
 * its registered phones: sofia/internal/sip:...,sofia/internal-tls/sip:...
 * The change puts [rtp_secure_media_outbound=mandatory] in front of each one on
 * internal-tls. Each pass of regex handles the last one that does not have it
 * yet, so PASSES is the number of TLS phones one extension can have.
 */
if (PHP_SAPI !== 'cli') { exit(1); }

const PASSES = 3;
const PLAIN = '${sofia_contact(*/${dialed_user}@${dialed_domain})}';
const MARK = '[rtp_secure_media_outbound=mandatory]';

function wrap($s) {
    for ($i = 0; $i < PASSES; $i++) {
        $s = '${regex(' . $s . '|^((?:.*,)?)sofia/internal-tls/(.*)$|%1' . MARK . 'sofia/internal-tls/%2)}';
    }
    return $s;
}
/** the new value, or null when the setting is not one this job knows */
function to_new($v) {
    if (substr_count($v, 'sofia_contact') !== 1 || substr($v, -strlen(PLAIN)) !== PLAIN || strpos($v, 'regex(') !== false) { return null; }
    return substr($v, 0, -strlen(PLAIN)) . wrap(PLAIN);
}
function to_old($v) {
    $w = wrap(PLAIN);
    return substr($v, -strlen($w)) === $w ? substr($v, 0, -strlen($w)) . PLAIN : null;
}

$fs_cli = getenv('FS_CLI') ?: 'fs_cli';
function fs($cmd) {
    global $fs_cli;
    return trim((string) shell_exec($fs_cli . ' -x ' . escapeshellarg($cmd) . ' 2>/dev/null'));
}
/** user@domain of every registered phone */
function registered() {
    $out = array(); $h = null;
    foreach (explode("\n", fs('show registrations as delim |')) as $l) {
        $p = explode('|', trim($l));
        if ($h === null) { $h = array_flip($p); if (!isset($h['reg_user'], $h['realm'])) { return array(); } continue; }
        if (count($p) < 5) { continue; }
        $k = $p[$h['reg_user']] . '@' . $p[$h['realm']];
        if (preg_match('/^[\w.+-]+@[\w.-]+$/', $k)) { $out[$k] = 1; }
    }
    return array_keys($out);
}

$cmd = $argv[1] ?? '';

if ($cmd === 'verify') {
    $tls = 0; $bad = array(); $users = registered();
    foreach ($users as $k) {
        for ($try = 0; $try < 3; $try++) {          // a phone can re-register in between
            $a = fs("sofia_contact */$k");
            $b = fs('expand echo ' . wrap('${sofia_contact(*/' . $k . ')}'));
            $want = str_replace('sofia/internal-tls/', MARK . 'sofia/internal-tls/', $a);
            if ($b === $want) { break; }
        }
        if ($b !== $want) { $bad[] = $k; }
        if (strpos($a, 'sofia/internal-tls/') !== false) { $tls++; }
    }
    echo 'compare:  ' . count($users) . " registered extensions, $tls on TLS: " . ($bad ? count($bad) . ' WRONG: ' . implode(' ', array_slice($bad, 0, 5)) : 'all as expected') . "\n";
    exit($bad ? 1 : 0);
}
if ($cmd === 'live') {
    $users = array_slice(registered(), 0, 5); $n = 0;
    foreach ($users as $k) {
        if (to_old(fs("user_data $k param dial-string")) !== null) { $n++; }
    }
    echo "live:     $n of " . count($users) . " extensions looked at have the new setting\n";
    exit($n === count($users) ? 0 : 1);
}
if (!in_array($cmd, array('plan', 'apply', 'rollback'), true)) {
    fwrite(STDERR, "usage: php " . basename(__FILE__) . " plan | apply | rollback | verify | live\n");
    exit(2);
}

$root = getenv('FUSIONPBX_ROOT') ?: '/var/www/fusionpbx';
chdir($root);
set_include_path($root);
if (empty($_SERVER['DOCUMENT_ROOT'])) { $_SERVER['DOCUMENT_ROOT'] = $root; }
require_once $root . '/resources/require.php';
$database = new database;

$r = $database->select("select pg_is_in_recovery() as r", null, 'row');
if (in_array($r['r'] ?? false, array(true, 1, '1', 't', 'true'), true)) {
    echo "setting:  this database is a replica, the change arrives from the other node\n";
    exit(0);
}

$todo = array(); $unknown = 0;
foreach (array('default', 'domain') as $t) {
    $rows = $database->select("select {$t}_setting_uuid as uuid, {$t}_setting_value as value from v_{$t}_settings "
        . "where {$t}_setting_category = 'domain' and {$t}_setting_subcategory = 'dial_string'", null, 'all') ?: array();
    foreach ($rows as $row) {
        $new = $cmd === 'rollback' ? to_old($row['value']) : to_new($row['value']);
        $done = $cmd === 'rollback' ? to_new($row['value']) !== null : to_old($row['value']) !== null;
        if ($done) { echo "setting:  $t setting " . ($cmd === 'rollback' ? 'is the original one' : 'has the change already') . "\n"; }
        elseif ($new === null) { echo "setting:  $t setting {$row['uuid']} is not one this job knows:\n          {$row['value']}\n"; $unknown++; }
        else { $todo[] = array($t, $row['uuid'], $row['value'], $new); }
    }
    if ($t === 'default' && !$rows) { echo "setting:  there is no dial_string default setting\n"; $unknown++; }
}
$own = $database->select("select count(*) as n from v_extensions where coalesce(dial_string, '') <> ''", null, 'row');
if ($cmd === 'plan' && !empty($own['n'])) { echo "note:     {$own['n']} extension(s) have their own dial string; those stay as they are\n"; }
if ($cmd === 'plan') {
    $manual = $database->select("select e.extension, d.domain_name from v_extension_settings s join v_extensions e on e.extension_uuid = s.extension_uuid "
        . "join v_domains d on d.domain_uuid = e.domain_uuid where s.extension_setting_name = 'dial-var-rtp_secure_media' order by 2, 1", null, 'all') ?: array();
    foreach ($manual as $m) { echo "note:     {$m['extension']}@{$m['domain_name']} has the manual setting dial-var-rtp_secure_media; not needed any more, remove it in the GUI\n"; }
}
if ($unknown) { echo "ABORT: nothing was changed\n"; exit(1); }
if ($cmd === 'plan') {
    foreach ($todo as $x) { echo "setting:  would change the {$x[0]} setting\n  from {$x[2]}\n  to   {$x[3]}\n"; }
    exit(0);
}
foreach ($todo as $x) {
    list($t, $uuid, $old, $new) = $x;
    $database->execute("update v_{$t}_settings set {$t}_setting_value = :new where {$t}_setting_uuid = :uuid and {$t}_setting_value = :old",
        array('new' => $new, 'uuid' => $uuid, 'old' => $old));
    $now = $database->select("select {$t}_setting_value as value from v_{$t}_settings where {$t}_setting_uuid = :uuid", array('uuid' => $uuid), 'row');
    if (($now['value'] ?? null) !== $new) { echo "ABORT: the $t setting was not saved\n"; exit(1); }
    echo "setting:  $t setting " . ($cmd === 'rollback' ? 'is the original one again' : 'changed') . "\n";
}
exit(0);
