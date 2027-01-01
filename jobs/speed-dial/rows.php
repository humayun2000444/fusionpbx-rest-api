<?php
/**
 * Renew the row "Speed Dial" of the domains that have one (actions/speed-dial-dialplan.php writes it).
 *
 *   php rows.php plan                the domains that have the row, and whether it is today's; changes nothing
 *   php rows.php apply               renew the older ones; what they were is kept in a folder
 *   php rows.php rollback <folder>   put those texts back
 *
 * The older row was the last one for every code from *0 to *999. So *97, *98, *78, *72 and all other codes of up to three digits were
 * dead in such a domain. Today's row lets the others follow. It needs the script of this folder: run install.sh first.
 *
 * The domain's dialplan cache is cleared as the GUI does it. No restart, and calls that are up are not touched.
 * FUSIONPBX_ROOT overrides the FusionPBX directory, SCRIPTS_DIR the one of FreeSWITCH's scripts.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$fusionpbx_root = getenv('FUSIONPBX_ROOT') ?: '/var/www/fusionpbx';
$scripts = getenv('SCRIPTS_DIR') ?: '/usr/share/freeswitch/scripts';
chdir($fusionpbx_root);
set_include_path($fusionpbx_root);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = $fusionpbx_root;
}
require_once $fusionpbx_root . '/resources/require.php';
require_once $fusionpbx_root . '/app/rest_api/lib/input_validation.php';
require_once $fusionpbx_root . '/app/rest_api/actions/speed-dial-dialplan.php';

function sd_stop($message) {
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function sd_rows($database) {
    return $database->select("select p.dialplan_uuid, p.domain_uuid, p.dialplan_enabled, p.dialplan_xml, p.dialplan_continue, d.domain_name "
        . "from v_dialplans p join v_domains d using (domain_uuid) where p.app_uuid = :a order by d.domain_name",
        array('a' => SPEED_DIAL_APP_UUID), 'all') ?: array();
}

/** 'current', 'older' (this API wrote it before the others followed), or 'other' (somebody has changed it) */
function sd_state($row) {
    $now = build_speed_dial_xml($row['dialplan_uuid'], $row['domain_name']);
    $xml = rtrim($row['dialplan_xml']);
    if ($xml === $now) { return 'current'; }
    return $xml === str_replace(array(' continue="true"', ' others-follow"'), array(' continue="false"', '"'), $now) ? 'older' : 'other';
}

function sd_write($database, $uuid, $xml, $continue) {
    $database->execute("update v_dialplans set dialplan_xml = :x, dialplan_continue = :c, update_date = now() where dialplan_uuid = :u",
        array('x' => $xml, 'c' => $continue, 'u' => $uuid));
}

/** always for every domain that has the row: an earlier run may have been cut short, and on a second server the rows can come from the first one's database */
function sd_clear_caches($rows) {
    foreach ($rows as $row) { clear_speed_dial_cache($row['domain_name']); }
}

$command = isset($argv[1]) ? $argv[1] : '';
$database = new database;

if ($command === 'rollback') {
    $file = (isset($argv[2]) ? $argv[2] : '') . '/rows.json';
    $kept = is_file($file) ? json_decode(file_get_contents($file), true) : null;
    if (!$kept) { sd_stop("usage: php rows.php rollback <the folder that apply named>"); }
    foreach ($kept as $row) { sd_write($database, $row['dialplan_uuid'], $row['dialplan_xml'], $row['dialplan_continue']); }
    // read it back: an update through a connection pool can be lost without an error
    $rows = sd_rows($database);
    sd_clear_caches($rows);
    $now = array_column($rows, 'dialplan_xml', 'dialplan_uuid');
    $missing = 0;
    foreach ($kept as $row) {
        $is_back = isset($now[$row['dialplan_uuid']]) && $now[$row['dialplan_uuid']] === $row['dialplan_xml'];
        $missing += $is_back ? 0 : 1;
        echo ($is_back ? "put back      " : "NOT put back  ") . $row['domain_name'] . "\n";
    }
    exit($missing ? 1 : 0);
}
if (!in_array($command, array('plan', 'apply'), true)) { sd_stop("usage: php rows.php plan | apply | rollback <folder>"); }
if (strpos(build_speed_dial_xml('x', 'x'), 'others-follow') === false) {
    sd_stop("the installed REST API still writes the older row: install this version of it first");
}
$script = $scripts . '/speed-dial-lookup.lua';
if ($command === 'apply' && (!is_file($script) || strpos(file_get_contents($script), 'others-follow') === false)) {
    sd_stop("the script $script does not know the new row yet: run install.sh first");
}

$rows = sd_rows($database);
$older = array();
foreach ($rows as $row) {
    $state = sd_state($row);
    echo str_pad($state, 9) . ($row['dialplan_enabled'] === 'true' ? 'on   ' : 'off  ') . $row['domain_name'] . ($state === 'other' ? '   somebody has changed it; it stays as it is' : '') . "\n";
    if ($state === 'older') { $older[] = $row; }
}
echo count($older) . " to renew\n";
if ($command === 'plan') { exit(0); }
if (!$older) {
    sd_clear_caches($rows);
    echo "the dialplan caches of these domains are cleared\n";
    exit(0);
}

$folder = '/var/backups/fusionpbx-patches/' . date('Ymd-His') . '-speed-dial-rows';
if (!mkdir($folder, 0700, true) || file_put_contents($folder . '/rows.json', json_encode($older, JSON_PRETTY_PRINT)) === false) {
    sd_stop("could not keep the old rows in $folder; nothing was changed");
}
foreach ($older as $row) {
    sd_write($database, $row['dialplan_uuid'], build_speed_dial_xml($row['dialplan_uuid'], $row['domain_name']), 'true');
}
sd_clear_caches($rows);
// read it back, as above
$left = array_filter(sd_rows($database), function ($row) { return sd_state($row) === 'older'; });
foreach ($left as $row) { echo "NOT renewed  " . $row['domain_name'] . "\n"; }
echo (count($older) - count($left)) . " renewed, and the dialplan caches are cleared\nrollback: sudo php " . __FILE__ . " rollback $folder\n";
exit($left ? 1 : 0);
