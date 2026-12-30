<?php
/**
 * The SIP profile "internal-tls": a copy of "internal" that listens only on
 * SIP over TLS (port 5061), for phones that support it. Every other profile is
 * left alone: phones on 5060 (UDP/TCP) keep working exactly as before.
 *
 *   php profile.php plan       what apply would write; changes nothing
 *   php profile.php apply      add the profile (stopped; install.sh starts it)
 *   php profile.php rollback   remove it (stop it in FreeSWITCH first: rollback.sh does)
 *   php profile.php status     the profile's TLS settings as stored
 *   php profile.php role       "primary" or "replica" (a replica gets the profile by replication)
 *   php profile.php flush      clear the cached sofia.conf (the GUI does this after a profile save)
 *
 *   options: --port N (TLS port, default 5061), --cert-dir DIR (default /etc/freeswitch/tls/internal-tls)
 *
 * Written the way FusionPBX stores a profile (SIP Profiles -> Copy makes the
 * same rows): v_sip_profiles, v_sip_profile_domains, v_sip_profile_settings.
 * FreeSWITCH reads them through the Lua xml_handler (sofia.conf), cached under
 * configuration:sofia.conf:<switchname>, which is cleared like
 * sip_profile_edit.php does. The profile shows up in the GUI under
 * Advanced -> SIP Profiles and can be edited there.
 *
 * Differences from "internal" (everything else is copied as it is):
 *   tls=true, tls-only=true, tls-sip-port=5061, tls-cert-dir=<cert dir>,
 *   tls-version=tlsv1.2,tlsv1.3, tls-bind-params=transport=tls,
 *   tls-verify-policy=none (phones need no client certificate),
 *   sip-port=5062 (required by FreeSWITCH, not opened because of tls-only),
 *   tcp-keepalive=25000 (keeps the phone's TLS connection open through NAT,
 *   so calls to the phone reach it),
 *   apply-inbound-acl off (no IP gets in without a password on this port),
 *   ws-binding / wss-binding / ws-allowed-origins off (the web phone stays on
 *   its own profile).
 *
 * FUSIONPBX_ROOT overrides the FusionPBX directory.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$fusionpbx_root = getenv('FUSIONPBX_ROOT');
if (!$fusionpbx_root) {
    $guess = dirname(__DIR__, 4);
    $fusionpbx_root = file_exists($guess . '/resources/require.php') ? $guess : '/var/www/fusionpbx';
}
chdir($fusionpbx_root);
set_include_path($fusionpbx_root);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = $fusionpbx_root;
}
require_once $fusionpbx_root . '/resources/require.php';

const TLS_PROFILE = 'internal-tls';
const TLS_SOURCE = 'internal';
const TLS_MARK = 'rest_api jobs/sip-tls';
const TLS_DESCRIPTION = 'SIP over TLS only (port %s) for phones that support it. A copy of internal made by rest_api jobs/sip-tls; remove with its rollback.sh.';

$args = $argv;
array_shift($args);
$cmd = array_shift($args) ?: '';
$port = '5061';
$cert_dir = '/etc/freeswitch/tls/internal-tls';
while ($args) {
    $a = array_shift($args);
    if ($a === '--port') { $port = (string) array_shift($args); }
    elseif ($a === '--cert-dir') { $cert_dir = (string) array_shift($args); }
    else { fwrite(STDERR, "unknown option $a\n"); exit(2); }
}
if (!preg_match('/^\d{2,5}$/', $port) || (int) $port < 1024 || (int) $port > 65535) {
    fwrite(STDERR, "bad --port $port\n");
    exit(2);
}
if (!preg_match('#^/[\w./-]+$#', $cert_dir)) {
    fwrite(STDERR, "bad --cert-dir $cert_dir\n");
    exit(2);
}

/**
 * name => array(value, enabled, why). A null value keeps the copied value and
 * only switches the setting off (skipped when internal does not have it).
 */
function tls_overrides($port, $cert_dir) {
    return array(
        'sip-port'           => array('5062', 'true', 'required by FreeSWITCH; not opened (tls-only)'),
        'tls'                => array('true', 'true', 'SIP over TLS'),
        'tls-only'           => array('true', 'true', 'no plain UDP/TCP port on this profile'),
        'tls-sip-port'       => array($port, 'true', 'the TLS port phones register to'),
        'tls-cert-dir'       => array($cert_dir, 'true', 'agent.pem (certificate + key) and cafile.pem'),
        'tls-version'        => array('tlsv1.2,tlsv1.3', 'true', 'no TLS 1.0/1.1'),
        'tls-bind-params'    => array('transport=tls', 'true', ''),
        'tls-verify-policy'  => array('none', 'true', 'phones need no client certificate'),
        'tcp-keepalive'      => array('25000', 'true', 'keeps the TLS connection open through NAT (ms)'),
        'apply-inbound-acl'  => array(null, 'false', 'off: every call on this port needs the password'),
        'ws-binding'         => array(null, 'false', 'off: the web phone has its own profile'),
        'wss-binding'        => array(null, 'false', 'off: the web phone has its own profile'),
        'ws-allowed-origins' => array(null, 'false', 'off: no websocket on this profile'),
    );
}

function tls_profile_rows($database, $name) {
    return $database->select(
        "select sip_profile_uuid, sip_profile_name, sip_profile_hostname, sip_profile_enabled, sip_profile_description "
        . "from v_sip_profiles where sip_profile_name = :n",
        array('n' => $name), 'all') ?: array();
}

function tls_settings($database, $profile_uuid) {
    return $database->select(
        "select sip_profile_setting_name as name, sip_profile_setting_value as value, sip_profile_setting_enabled as enabled, "
        . "sip_profile_setting_description as description from v_sip_profile_settings where sip_profile_uuid = :u "
        . "order by sip_profile_setting_name, sip_profile_setting_uuid",
        array('u' => $profile_uuid), 'all') ?: array();
}

/** the settings rows the new profile gets: internal's, with the overrides applied */
function tls_build($database, $source_uuid, $port, $cert_dir) {
    $overrides = tls_overrides($port, $cert_dir);
    $done = array();
    $rows = array();
    foreach (tls_settings($database, $source_uuid) as $r) {
        $name = $r['name'];
        $enabled = ($r['enabled'] === true || $r['enabled'] === 't' || $r['enabled'] === 'true') ? 'true' : 'false';
        $row = array('name' => $name, 'value' => $r['value'], 'enabled' => $enabled, 'description' => $r['description'], 'changed' => false);
        if (isset($overrides[$name])) {
            list($value, $en, $why) = $overrides[$name];
            if (isset($done[$name])) {
                // a second row with the same name: only one may count
                $row['enabled'] = 'false';
                $row['changed'] = ($enabled !== 'false');
            } else {
                $old = $row['value'] . '|' . $row['enabled'];
                if ($value !== null) { $row['value'] = $value; }
                $row['enabled'] = $en;
                $row['description'] = TLS_MARK . ($why !== '' ? ': ' . $why : '');
                $row['changed'] = ($old !== $row['value'] . '|' . $row['enabled']);
                $done[$name] = true;
            }
        }
        $rows[] = $row;
    }
    foreach ($overrides as $name => $o) {
        list($value, $en, $why) = $o;
        if (isset($done[$name]) || $value === null) { continue; }
        $rows[] = array('name' => $name, 'value' => $value, 'enabled' => $en,
            'description' => TLS_MARK . ($why !== '' ? ': ' . $why : ''), 'changed' => true);
    }
    return $rows;
}

function tls_role($database) {
    $r = $database->select("select pg_is_in_recovery() as r", null, 'row');
    $v = isset($r['r']) ? $r['r'] : false;
    return ($v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1') ? 'replica' : 'primary';
}

function tls_switchname() {
    $name = '';
    try {
        if (class_exists('event_socket') && method_exists('event_socket', 'api')) {
            $esl = event_socket::create();
            if ($esl && (!method_exists($esl, 'is_connected') || $esl->is_connected())) {
                $name = trim((string) event_socket::api('switchname'));
            }
        }
    } catch (Throwable $e) {
        $name = '';
    }
    if ($name === '' || stripos($name, '-ERR') === 0) {
        $name = trim((string) gethostname());
    }
    return $name;
}

/** what sip_profile_edit.php does after a save; install.sh also removes the cache file when FreeSWITCH is down */
function tls_flush() {
    $host = tls_switchname();
    if (class_exists('cache')) {
        try {
            $cache = new cache;
            $cache->delete("configuration:sofia.conf:" . $host);
        } catch (Throwable $e) {
            // install.sh removes the file as well
        }
    }
    echo "cache:   configuration:sofia.conf:$host cleared\n";
}

function tls_show_status($database) {
    $rows = tls_profile_rows($database, TLS_PROFILE);
    if (!$rows) { echo "profile: " . TLS_PROFILE . " not present\n"; return; }
    foreach ($rows as $p) {
        echo "profile: " . TLS_PROFILE . "  " . $p['sip_profile_uuid'] . "  enabled " . $p['sip_profile_enabled']
            . (strpos((string) $p['sip_profile_description'], 'jobs/sip-tls') !== false ? "  (made by this job)" : "  (NOT made by this job)") . "\n";
        foreach (tls_settings($database, $p['sip_profile_uuid']) as $s) {
            if (preg_match('/^(tls|tls-only|tls-sip-port|tls-cert-dir|tls-version|sip-port|sip-ip|ext-sip-ip|tcp-keepalive|apply-inbound-acl|context)$/', $s['name'])) {
                echo sprintf("  %-18s %-40s enabled %s\n", $s['name'], $s['value'], var_export($s['enabled'], true));
            }
        }
    }
}

$database = new database;

if ($cmd === 'role') {
    echo tls_role($database) . "\n";
    exit(0);
}

if ($cmd === 'status') {
    tls_show_status($database);
    exit(0);
}

if ($cmd === 'flush') {
    tls_flush();
    exit(0);
}

if ($cmd === 'plan' || $cmd === 'apply') {
    $role = tls_role($database);
    $existing = tls_profile_rows($database, TLS_PROFILE);
    if ($existing) {
        tls_show_status($database);
        $ours = count($existing) === 1 && strpos((string) $existing[0]['sip_profile_description'], 'jobs/sip-tls') !== false;
        if (!$ours) {
            fwrite(STDERR, "ABORT: a profile named " . TLS_PROFILE . " exists and was not made by this job; look at it in Advanced -> SIP Profiles\n");
            exit(1);
        }
        echo "profile: present, nothing to do (rollback.sh and install.sh again to rebuild it)\n";
        if ($cmd === 'apply') { tls_flush(); }
        exit(0);
    }

    $source = tls_profile_rows($database, TLS_SOURCE);
    if (count($source) !== 1) {
        fwrite(STDERR, "ABORT: expected one profile named " . TLS_SOURCE . ", found " . count($source) . "\n");
        exit(1);
    }
    $source_uuid = $source[0]['sip_profile_uuid'];
    $rows = tls_build($database, $source_uuid, $port, $cert_dir);
    $domains = $database->select(
        "select sip_profile_domain_name, sip_profile_domain_alias, sip_profile_domain_parse from v_sip_profile_domains where sip_profile_uuid = :u",
        array('u' => $source_uuid), 'all') ?: array();

    echo "profile: absent; apply adds '" . TLS_PROFILE . "' as a copy of '" . TLS_SOURCE . "' (" . count($rows) . " settings, "
        . count($domains) . " domain rows), with these differences:\n";
    foreach ($rows as $r) {
        if ($r['changed']) {
            echo sprintf("  %-18s %-32s %s\n", $r['name'], $r['enabled'] === 'true' ? $r['value'] : '(off)', $r['description']);
        }
    }
    if ($role === 'replica') {
        echo "this database is a replica: the profile arrives from the primary; apply writes nothing here\n";
        if ($cmd === 'apply') { tls_flush(); }
        exit(0);
    }
    if ($cmd === 'plan') { exit(0); }

    // the profile row first, disabled, so FreeSWITCH sees nothing until it is complete
    $uuid = uuid();
    $ok = $database->execute(
        "insert into v_sip_profiles (sip_profile_uuid, sip_profile_name, sip_profile_hostname, sip_profile_enabled, sip_profile_description, insert_date) "
        . "values (:u, :n, null, 'false', :d, now())",
        array('u' => $uuid, 'n' => TLS_PROFILE, 'd' => sprintf(TLS_DESCRIPTION, $port)));
    $fail = ($ok === false);
    foreach ($domains as $d) {
        if ($fail) { break; }
        $fail = $database->execute(
            "insert into v_sip_profile_domains (sip_profile_domain_uuid, sip_profile_uuid, sip_profile_domain_name, sip_profile_domain_alias, "
            . "sip_profile_domain_parse, insert_date) values (:du, :u, :n, :a, :p, now())",
            array('du' => uuid(), 'u' => $uuid, 'n' => $d['sip_profile_domain_name'], 'a' => $d['sip_profile_domain_alias'],
                  'p' => $d['sip_profile_domain_parse'])) === false;
    }
    foreach ($rows as $r) {
        if ($fail) { break; }
        $fail = $database->execute(
            "insert into v_sip_profile_settings (sip_profile_setting_uuid, sip_profile_uuid, sip_profile_setting_name, sip_profile_setting_value, "
            . "sip_profile_setting_enabled, sip_profile_setting_description, insert_date) values (:su, :u, :n, :v, :e, :d, now())",
            array('su' => uuid(), 'u' => $uuid, 'n' => $r['name'], 'v' => $r['value'], 'e' => $r['enabled'], 'd' => $r['description'])) === false;
    }
    if (!$fail) {
        $fail = $database->execute("update v_sip_profiles set sip_profile_enabled = 'true' where sip_profile_uuid = :u", array('u' => $uuid)) === false;
    }
    if ($fail) {
        fwrite(STDERR, "ABORT: a write failed; removing what was written\n");
        $database->execute("delete from v_sip_profile_settings where sip_profile_uuid = :u", array('u' => $uuid));
        $database->execute("delete from v_sip_profile_domains where sip_profile_uuid = :u", array('u' => $uuid));
        $database->execute("delete from v_sip_profiles where sip_profile_uuid = :u", array('u' => $uuid));
        exit(1);
    }
    $n = $database->select("select count(*) as n from v_sip_profile_settings where sip_profile_uuid = :u", array('u' => $uuid), 'row');
    echo "added $uuid (" . (isset($n['n']) ? $n['n'] : '?') . " settings)\n";
    tls_flush();
    exit(((int) $n['n']) === count($rows) ? 0 : 1);
}

if ($cmd === 'rollback') {
    if (tls_role($database) === 'replica') {
        echo "this database is a replica: rollback on the primary removes the profile here too\n";
        tls_flush();
        exit(0);
    }
    $existing = tls_profile_rows($database, TLS_PROFILE);
    if (!$existing) { echo "profile: not present\n"; tls_flush(); exit(0); }
    foreach ($existing as $p) {
        if (strpos((string) $p['sip_profile_description'], 'jobs/sip-tls') === false) {
            fwrite(STDERR, "SKIP " . $p['sip_profile_uuid'] . ": not made by this job; remove it in Advanced -> SIP Profiles if wanted\n");
            continue;
        }
        $database->execute("delete from v_sip_profile_settings where sip_profile_uuid = :u", array('u' => $p['sip_profile_uuid']));
        $database->execute("delete from v_sip_profile_domains where sip_profile_uuid = :u", array('u' => $p['sip_profile_uuid']));
        $database->execute("delete from v_sip_profiles where sip_profile_uuid = :u", array('u' => $p['sip_profile_uuid']));
        echo "removed " . $p['sip_profile_uuid'] . "\n";
    }
    tls_flush();
    exit(0);
}

fwrite(STDERR, "usage: php " . basename(__FILE__) . " plan | apply | rollback | status | role | flush [--port N] [--cert-dir DIR]\n");
exit(2);
