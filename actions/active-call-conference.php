<?php
/**
 * active-call-conference.php
 * Creates a 3-way conference: transfers current call into ad-hoc conference
 * and originates a new call to the third party into the same conference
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

        $cid = trim(event_socket::api("uuid_getvar " . $call_uuid . " effective_caller_id_number"));
        // The caller's number comes from the call (an outside caller can
        // put almost anything in it) and is pasted into the originate
        // {..} block below: only digits and + get through.
        if (empty($cid) || strpos($cid, "-ERR") !== false || !rest_is_caller_id_number($cid)) {
            $cid = "Conference";
        }

        $conf_name = "conf_" . substr(str_replace("-", "", $call_uuid), 0, 8);

        $transfer_result = event_socket::api("uuid_transfer " . $call_uuid . " conference:" . $conf_name . " inline");

        usleep(500000);

        $domain_suffix = !empty($domain_name) ? "@" . $domain_name : "";
        // Answers when the third party has answered, or not in time
        $originate_result = event_socket::api("originate {origination_caller_id_number=" . $cid . ",originate_timeout=30}user/" . $destination . $domain_suffix . " &conference(" . $conf_name . ")");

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
?>
