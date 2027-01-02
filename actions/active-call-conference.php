<?php
/**
 * active-call-conference.php
 * Creates a 3-way conference: transfers current call into ad-hoc conference
 * and originates a new call to the third party into the same conference.
 * Both sides of the call go into it. It ends when fewer than two are left.
 * Called again for the same call, it adds one more party.
 */

$required_params = array("call_uuid", "destination");

function do_action($body) {
    $call_uuid = isset($body->call_uuid) ? $body->call_uuid : (isset($body->uuid) ? $body->uuid : null);
    $destination = isset($body->destination) ? $body->destination : null;
    $domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid : null;

    if (empty($call_uuid)) {
        return array("error" => "Call UUID is required");
    }

    if (empty($destination)) {
        return array("error" => "Destination is required");
    }

    if (!rest_is_uuid($call_uuid)) {
        return array("error" => "Invalid call UUID format");
    }
    // The destination is dialled as user/<destination>@<domain> inside an
    // originate command: an extension, nothing that adds arguments/variables.
    if (!rest_is_extension($destination)) {
        return rest_invalid('destination', 'expected an extension');
    }

    try {
        $domain_name = "";
        if ($domain_uuid) {
            $database = new database;
            $sql = "SELECT domain_name FROM v_domains WHERE domain_uuid = :domain_uuid";
            $result = $database->select($sql, array("domain_uuid" => $domain_uuid), "column");
            $domain_name = $result ? $result : "";
            if ($domain_name !== "" && !rest_is_domain_name($domain_name)) {
                return array("error" => "domain name of this domain is not usable", "code" => 500);
            }
        }

        if (!event_socket::create()->is_connected()) {
            return array("error" => "Could not connect to FreeSWITCH event socket");
        }

        if (trim(event_socket::api("uuid_exists " . $call_uuid)) !== "true") {
            return array("error" => "Call not found or no longer active", "uuid" => $call_uuid);
        }

        // The gateway puts the caller's own domain into the request. A call of another domain is not found.
        $call_domain = domain_of_call($call_uuid);
        if ($domain_name === "") {
            $domain_name = $call_domain;
        }
        if ($domain_name === "" || $domain_name !== $call_domain) {
            return array("error" => "Call not found or no longer active", "uuid" => $call_uuid);
        }

        $cid = trim(event_socket::api("uuid_getvar " . $call_uuid . " effective_caller_id_number"));
        // The caller's number comes from the call (an outside caller can
        // put almost anything in it) and is pasted into the originate
        // {..} block below: only digits and + get through.
        if (empty($cid) || strpos($cid, "-ERR") !== false || !rest_is_caller_id_number($cid)) {
            $cid = "Conference";
        }

        // A call that is in such a conference already stays in it: whoever left it, even for a moment, could end it for the others
        $conf_name = conference_of_leg($call_uuid);
        $transfer_result = "+OK already in the conference";
        if ($conf_name === "") {
            if (!rest_is_uuid(trim((string) event_socket::api("uuid_getvar " . $call_uuid . " bridge_uuid")))) {
                return array("error" => "The call is not connected yet", "uuid" => $call_uuid);
            }
            $conf_name = "conf_" . substr(str_replace("-", "", $call_uuid), 0, 8);
            $transfer_result = both_into_conference($call_uuid, $conf_name);
            if ($transfer_result === "") {
                return array("error" => "Call not found or no longer active", "uuid" => $call_uuid);
            }
        }

        // Answers when the third party has answered, or not in time
        $originate_result = event_socket::api("originate {origination_caller_id_number=" . $cid . ",originate_timeout=30}user/" . $destination . "@" . $domain_name . " &conference(" . $conf_name . "@default+flags{mintwo})");

        $success = (strpos($originate_result, "+OK") !== false);

        return array(
            "success" => $success,
            "message" => $success ? "Conference created successfully" : "Failed to add third party",
            "uuid" => $call_uuid,
            "conference" => $conf_name,
            "destination" => $destination,
            "transfer_result" => trim($transfer_result),
            "originate_result" => trim($originate_result)
        );

    } catch (Exception $e) {
        return array("error" => "Error creating conference: " . $e->getMessage());
    }
}

/**
 * Moves both sides of a call into the conference and waits until they are there. FreeSWITCH's answer; "" = one of them has hung up meanwhile, so the call is over.
 *
 * Not with uuid_transfer's "-both": that moves the other side first. Now and then this side notices that its bridge is over before its own turn has come, goes to the end of its dialplan and hangs up,
 * and the other side stays in the conference alone until it hangs up itself. So this side is told beforehand where it goes when its bridge is over, and then only the other side is moved.
 */
function both_into_conference($call_uuid, $conf_name) {
    $room = "conference:" . $conf_name . "@default+flags{mintwo}";
    $other_uuid = trim((string) event_socket::api("uuid_getvar " . $call_uuid . " bridge_to"));
    if (!rest_is_uuid($other_uuid)) { // it talks to nobody at the moment
        $result = trim((string) event_socket::api("uuid_transfer " . $call_uuid . " " . $room . " inline"));
        usleep(500000);
        return $result;
    }
    // "^^|" makes "|" the separator, because there is a ":" in the first part
    $then = "^^|" . $room . "|inline";
    event_socket::api("uuid_setvar_multi " . $call_uuid . " park_after_bridge=;exec_after_bridge_app=;transfer_after_bridge=" . $then . ";transfer_after_early_bridge=" . $then);
    $result = trim((string) event_socket::api("uuid_transfer " . $other_uuid . " " . $room . " inline"));
    for ($tries = 0; $tries < 20; $tries++) {
        usleep(100000);
        $who_is_there = (string) event_socket::api("conference " . $conf_name . " list");
        if (strpos($who_is_there, $call_uuid) !== false && strpos($who_is_there, $other_uuid) !== false) {
            break;
        }
        foreach (array($call_uuid => $other_uuid, $other_uuid => $call_uuid) as $leg => $who_is_left) {
            if (trim((string) event_socket::api("uuid_exists " . $leg)) === "false") {
                // Alone it would stay there: the conference ends when one of two goes, but there never were two
                event_socket::api("uuid_kill " . $who_is_left);
                return "";
            }
        }
    }
    return $result;
}

/** The domain that a call belongs to, by the rule of active-call-list.php; "" when none can be told */
function domain_of_call($call_uuid) {
    foreach (array("context", "presence_id") as $where) {
        $value = trim((string) event_socket::api("uuid_getvar " . $call_uuid . " " . $where));
        $name = strpos($value, "@") !== false ? explode("@", $value)[1] : ($where === "context" ? $value : "");
        if ($name !== "" && $name !== "public" && $name !== "default" && rest_is_domain_name($name)) {
            return $name;
        }
    }
    return "";
}

/** The conference of this action that a leg is in at the moment; "" = in none */
function conference_of_leg($call_uuid) {
    $name = trim((string) event_socket::api("uuid_getvar " . $call_uuid . " conference_name"));
    if (!preg_match('/^conf_[0-9a-f]{8}$/D', $name)) {
        return "";
    }
    return strpos((string) event_socket::api("conference " . $name . " list"), $call_uuid) !== false ? $name : "";
}
?>
