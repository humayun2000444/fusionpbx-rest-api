<?php
/*
 * gateway-update — change a gateway AND make the switch use the change.
 *
 * "sofia profile <p> rescan" only ADDS gateways it has not seen; it never
 * reloads one that is already running. So an edit (proxy, credentials,
 * transport…) was saved to v_gateways and the running gateway kept its old
 * settings, and enabled=false left it registered and carrying calls — the CRM's
 * enable/disable goes through this action too. FusionPBX's own edit page has
 * the same gap; its separate Stop/Start buttons are what restart a gateway.
 *
 * So after the write: killgw the gateway (sofia knows it by its lowercased
 * uuid) on its old profile — and the new one if that changed — wait until
 * sofia has actually dropped it, then rescan, which loads it back from the
 * database with the new settings (or not at all when disabled). A call in
 * progress on this gateway may be cut, as it would be by the GUI's Stop.
 */
$required_params = array("gateway_uuid");

/** True once sofia no longer knows the gateway (killgw is asynchronous). */
function gw_update_gone($profile, $name) {
    $out = class_exists('event_socket')
        ? (string) event_socket::api("sofia status gateway " . $name)
        : (string) rest_fs_cli("sofia status gateway " . $name);
    return stripos($out, 'Invalid Gateway') !== false || trim($out) === '';
}

function do_action($body) {
    // gateway_uuid and profile end up in "sofia profile <p> killgw|rescan <uuid>"
    // ESL commands and fs_cli shell commands: a canonical uuid and a SIP profile
    // this switch has, nothing else.
    if (!rest_is_uuid($body->gateway_uuid)) {
        return rest_invalid('gateway_uuid');
    }
    if (isset($body->profile) && !rest_sofia_profile_exists($body->profile)) {
        return rest_invalid('profile', 'not a SIP profile on this switch');
    }

    // Check if gateway exists (and remember the profile it is running on now)
    $sql = "SELECT gateway_uuid, profile FROM v_gateways WHERE gateway_uuid = :gateway_uuid";
    $parameters["gateway_uuid"] = $body->gateway_uuid;
    $database = new database;
    $existing = $database->select($sql, $parameters, "row");

    if(!$existing) {
        return array("error" => "Gateway not found");
    }
    $old_profile = !empty($existing["profile"]) ? $existing["profile"] : "external";
    unset($parameters);

    // Build update query dynamically
    $updates = array();
    $parameters = array();
    $parameters["gateway_uuid"] = $body->gateway_uuid;

    if(isset($body->gateway)) {
        $updates[] = "gateway = :gateway";
        $parameters["gateway"] = $body->gateway;
    }
    if(isset($body->username)) {
        $updates[] = "username = :username";
        $parameters["username"] = $body->username;
    }
    if(isset($body->password)) {
        $updates[] = "password = :password";
        $parameters["password"] = $body->password;
    }
    if(isset($body->distinct_to)) {
        $updates[] = "distinct_to = :distinct_to";
        $parameters["distinct_to"] = $body->distinct_to;
    }
    if(isset($body->auth_username)) {
        $updates[] = "auth_username = :auth_username";
        $parameters["auth_username"] = $body->auth_username;
    }
    if(isset($body->realm)) {
        $updates[] = "realm = :realm";
        $parameters["realm"] = $body->realm;
    }
    if(isset($body->from_user)) {
        $updates[] = "from_user = :from_user";
        $parameters["from_user"] = $body->from_user;
    }
    if(isset($body->from_domain)) {
        $updates[] = "from_domain = :from_domain";
        $parameters["from_domain"] = $body->from_domain;
    }
    if(isset($body->proxy)) {
        $updates[] = "proxy = :proxy";
        $parameters["proxy"] = $body->proxy;
    }
    if(isset($body->register_proxy)) {
        $updates[] = "register_proxy = :register_proxy";
        $parameters["register_proxy"] = $body->register_proxy;
    }
    if(isset($body->outbound_proxy)) {
        $updates[] = "outbound_proxy = :outbound_proxy";
        $parameters["outbound_proxy"] = $body->outbound_proxy;
    }
    if(isset($body->expire_seconds)) {
        $updates[] = "expire_seconds = :expire_seconds";
        $parameters["expire_seconds"] = $body->expire_seconds;
    }
    if(isset($body->register)) {
        $updates[] = "register = :register";
        $parameters["register"] = $body->register;
    }
    if(isset($body->register_transport)) {
        $updates[] = "register_transport = :register_transport";
        $parameters["register_transport"] = $body->register_transport;
    }
    if(isset($body->contact_params)) {
        $updates[] = "contact_params = :contact_params";
        $parameters["contact_params"] = $body->contact_params;
    }
    if(isset($body->retry_seconds)) {
        $updates[] = "retry_seconds = :retry_seconds";
        $parameters["retry_seconds"] = $body->retry_seconds;
    }
    if(isset($body->extension)) {
        $updates[] = "extension = :extension";
        $parameters["extension"] = $body->extension;
    }
    if(isset($body->ping)) {
        $updates[] = "ping = :ping";
        $parameters["ping"] = $body->ping;
    }
    if(isset($body->channels)) {
        $updates[] = "channels = :channels";
        $parameters["channels"] = $body->channels;
    }
    if(isset($body->context)) {
        $updates[] = "context = :context";
        $parameters["context"] = $body->context;
    }
    if(isset($body->profile)) {
        $updates[] = "profile = :profile";
        $parameters["profile"] = $body->profile;
    }
    if(isset($body->hostname)) {
        $updates[] = "hostname = :hostname";
        $parameters["hostname"] = $body->hostname;
    }
    if(isset($body->enabled)) {
        $updates[] = "enabled = :enabled";
        $parameters["enabled"] = $body->enabled;
    }
    if(isset($body->description)) {
        $updates[] = "description = :description";
        $parameters["description"] = $body->description;
    }
    if(isset($body->caller_id_in_from)) {
        $updates[] = "caller_id_in_from = :caller_id_in_from";
        $parameters["caller_id_in_from"] = $body->caller_id_in_from;
    }
    if(isset($body->sip_cid_type)) {
        $updates[] = "sip_cid_type = :sip_cid_type";
        $parameters["sip_cid_type"] = $body->sip_cid_type;
    }
    if(isset($body->codec_prefs)) {
        $updates[] = "codec_prefs = :codec_prefs";
        $parameters["codec_prefs"] = $body->codec_prefs;
    }

    if(empty($updates)) {
        return array("error" => "No fields to update");
    }

    $updates[] = "update_date = NOW()";

    $sql = "UPDATE v_gateways SET " . implode(", ", $updates) . " WHERE gateway_uuid = :gateway_uuid";
    $database = new database;
    $database->execute($sql, $parameters);
    unset($parameters);

    // Get the profile for reload
    $sql = "SELECT profile FROM v_gateways WHERE gateway_uuid = :gateway_uuid";
    $parameters["gateway_uuid"] = $body->gateway_uuid;
    $database = new database;
    $gw = $database->select($sql, $parameters, "row");
    $profile = isset($gw["profile"]) ? $gw["profile"] : "external";
    unset($parameters);

    $reload_output = "";
    $reload_success = false;
    $name = strtolower($body->gateway_uuid);
    // Stored profile names are re-checked: they reach ESL and the shell.
    if (!rest_is_profile_name($profile)) {
        return array("error" => "stored profile name of this gateway is not usable", "code" => 500);
    }
    $profiles = array_values(array_unique(array_filter(array($old_profile, $profile), 'rest_is_profile_name')));
    $steps = array();

    $api = function ($cmd) {
        if (class_exists('event_socket') && event_socket::create()) {
            return trim((string) event_socket::api($cmd));
        }
        return trim((string) rest_fs_cli($cmd));
    };

    // The switch builds sofia.conf from the database; drop its cached copy.
    $hostname = $api('switchname');
    if (class_exists('cache')) {
        $cache = new cache;
        $cache->delete("configuration:sofia.conf:" . $hostname);
    }

    // Stop the running gateway so the rescan reloads it rather than skipping it.
    foreach ($profiles as $p) {
        $steps[] = "killgw $p: " . $api("sofia profile " . $p . " killgw " . $name);
    }
    for ($i = 0; $i < 25 && !gw_update_gone($profile, $name); $i++) {
        usleep(200000);
    }

    $reload_output = $api("sofia profile " . $profile . " rescan");
    $steps[] = "rescan $profile: " . $reload_output;
    $reload_success = (stripos($reload_output, '-ERR') === false);

    // What the switch is running now, so the caller is not told "updated"
    // about a gateway that did not come back.
    usleep(500000);
    $status = $api("sofia status gateway " . $name);
    $running = stripos($status, 'Invalid Gateway') === false && $status !== '';

    // Return updated gateway
    $sql = "SELECT gateway_uuid, domain_uuid, gateway, username, proxy, register_proxy,
            outbound_proxy, expire_seconds, register, register_transport, retry_seconds,
            from_user, from_domain, caller_id_in_from,
            channels, context, profile, hostname, enabled, description, update_date
            FROM v_gateways WHERE gateway_uuid = :gateway_uuid";
    $parameters["gateway_uuid"] = $body->gateway_uuid;
    $database = new database;
    $result = $database->select($sql, $parameters, "row");
    $result["reloaded"] = $reload_success;
    $result["running"] = $running;
    $result["reload_output"] = trim($reload_output);
    $result["reload_steps"] = $steps;
    // Enabled but not running after the reload is a real failure, not a success.
    if ($reload_success && ($result["enabled"] === "true" || $result["enabled"] === true) && !$running) {
        $result["warning"] = "Saved, but the switch did not start the gateway again — check its settings.";
    }
    return $result;
}
