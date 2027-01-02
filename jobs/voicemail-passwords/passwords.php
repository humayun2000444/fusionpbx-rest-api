<?php
/**
 * Give the voicemail boxes whose password cannot be typed on a phone a new one, of digits.
 *
 *   php passwords.php plan                how many boxes of each domain need one; changes nothing
 *   php passwords.php apply               give them new ones; the old ones are kept in a folder for root only
 *   php passwords.php rollback <folder>   put the old ones back, where nobody has set another one since
 *
 * lib/voicemail_password.php says what can be typed, and makes the new ones. No password is printed.
 * No restart: FusionPBX's scripts read the password from the database in every call.
 * FUSIONPBX_ROOT overrides the FusionPBX directory.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$fusionpbx_root = getenv('FUSIONPBX_ROOT') ?: '/var/www/fusionpbx';
chdir($fusionpbx_root);
set_include_path($fusionpbx_root);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = $fusionpbx_root;
}
require_once $fusionpbx_root . '/resources/require.php';
require_once dirname(dirname(__DIR__)) . '/lib/voicemail_password.php';

function vp_stop($message) {
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/** every box of a domain that exists, by its id */
function vp_boxes($database) {
    $rows = $database->select("select v.voicemail_uuid, v.voicemail_id, v.voicemail_password, v.domain_uuid, d.domain_name "
        . "from v_voicemails v join v_domains d using (domain_uuid) order by d.domain_name, v.voicemail_id", null, 'all');
    if (!is_array($rows)) { vp_stop("the boxes cannot be read"); }
    return array_column($rows, null, 'voicemail_uuid');
}

/** $from is in the condition too: a password that somebody sets in this moment stays */
function vp_write($database, $uuid, $from, $to) {
    $database->execute("update v_voicemails set voicemail_password = :to, update_date = now() "
        . "where voicemail_uuid = :uuid and voicemail_password is not distinct from :from",
        array('to' => $to, 'uuid' => $uuid, 'from' => $from));
}

function vp_print_by_domain($boxes, $what) {
    foreach (array_count_values(array_column($boxes, 'domain_name')) as $domain => $count) {
        echo str_pad($count, 5, ' ', STR_PAD_LEFT) . "  $domain\n";
    }
    echo count($boxes) . " $what\n";
}

$command = isset($argv[1]) ? $argv[1] : '';
$database = new database;

if ($command === 'rollback') {
    $file = (isset($argv[2]) ? $argv[2] : '') . '/passwords.json';
    $kept = is_file($file) ? json_decode(file_get_contents($file), true) : null;
    if (!$kept) { vp_stop("usage: php passwords.php rollback <the folder that apply named>"); }
    $now = vp_boxes($database);
    $back = array();
    foreach ($kept as $box) {
        $uuid = $box['voicemail_uuid'];
        // not given a new one, or somebody has set another one since, or the box is gone
        if (!isset($now[$uuid]) || !password_verify((string)$now[$uuid]['voicemail_password'], $box['new_one'])) { continue; }
        vp_write($database, $uuid, $now[$uuid]['voicemail_password'], $box['voicemail_password']);
        $back[] = $box;
    }
    // read it back: an update through a connection pool can be lost without an error
    $now = vp_boxes($database);
    $lost = array_filter($back, function ($box) use ($now) { return $now[$box['voicemail_uuid']]['voicemail_password'] !== $box['voicemail_password']; });
    vp_print_by_domain($lost, "could NOT be put back");
    echo (count($back) - count($lost)) . " put back, " . (count($kept) - count($back)) . " left as they are: they have another password by now\n";
    exit($lost ? 1 : 0);
}
if (!in_array($command, array('plan', 'apply'), true)) { vp_stop("usage: php passwords.php plan | apply | rollback <folder>"); }

$boxes = vp_boxes($database);
$needed = array_filter($boxes, function ($box) { return voicemail_password_problem($box['voicemail_password']) !== null; });
vp_print_by_domain($needed, "of " . count($boxes) . " boxes have a password that cannot be typed on a phone");
if ($command === 'plan' || !$needed) { exit(0); }

$new = $kept = array();
foreach ($needed as $uuid => $box) {
    $new[$uuid] = generate_voicemail_password($database, $box['domain_uuid']);
    // rollback has to know whether it is still the one from here, and the file needs not say it
    $kept[] = $box + array('new_one' => password_hash($new[$uuid], PASSWORD_BCRYPT, array('cost' => 4)));
}
umask(077);
$folder = '/var/backups/fusionpbx-patches/' . date('Ymd-His') . '-voicemail-passwords';
if (!mkdir($folder, 0700, true) || file_put_contents($folder . '/passwords.json', json_encode($kept, JSON_PRETTY_PRINT)) === false) {
    vp_stop("could not keep the old passwords in $folder; nothing was changed");
}
foreach ($needed as $uuid => $box) { vp_write($database, $uuid, $box['voicemail_password'], $new[$uuid]); }

// read it back, as above
$now = vp_boxes($database);
$left = array_filter($needed, function ($box) use ($now, $new) {
    $uuid = $box['voicemail_uuid'];
    return isset($now[$uuid]) && $now[$uuid]['voicemail_password'] !== $new[$uuid];
});
if ($left) { vp_print_by_domain($left, "did NOT get the new one"); }
echo (count($needed) - count($left)) . " boxes have a new password of digits\nrollback: sudo php " . __FILE__ . " rollback $folder\n";
exit($left ? 1 : 0);
