<?php
/**
 * click-to-call.php
 * Originates an outbound call: rings the agent's extension first,
 * then bridges to the destination number via the XML dialplan.
 */

$required_params = array("agent_extension", "destination_number");

function do_action($body) {
    $agent_extension    = isset($body->agent_extension) ? $body->agent_extension : null;
    $destination_number = isset($body->destination_number) ? $body->destination_number : null;
    $caller_id_number   = isset($body->caller_id_number) ? $body->caller_id_number : $agent_extension;
    $domain_uuid        = isset($body->domain_uuid) ? $body->domain_uuid : "";
    $domain_name        = isset($body->domain_name) ? $body->domain_name : "";

    if (empty($agent_extension)) {
        return array("error" => "agent_extension is required");
    }
    if (empty($destination_number)) {
        return array("error" => "destination_number is required");
    }

    // Every value below goes into one originate command, sent over ESL or, as a
    // fallback, inside a double-quoted shell string (where $(...) and backticks
    // still ran). A comma or } in a value adds channel variables such as
    // execute_on_answer, a space adds originate arguments such as &system(...),
    // a newline starts a new ESL command. Accept only what each value is.
    if (!rest_is_extension($agent_extension)) {
        return rest_invalid('agent_extension', 'expected an extension');
    }
    if (!rest_is_dial_number($destination_number)) {
        return rest_invalid('destination_number', 'expected a number or extension');
    }
    if (isset($body->caller_id_number) && $caller_id_number !== "") {
        if (!rest_is_caller_id_number($caller_id_number)) {
            return rest_invalid('caller_id_number', 'digits and + only');
        }
    }
    if ($domain_uuid !== "" && !rest_is_uuid($domain_uuid)) {
        return rest_invalid('domain_uuid');
    }
    if ($domain_name !== "" && !rest_is_domain_name($domain_name)) {
        return rest_invalid('domain_name');
    }

    // Resolve domain_name if not provided
    if (empty($domain_name) && !empty($domain_uuid)) {
        global $db;
        if (isset($db)) {
            $sql = "SELECT domain_name FROM v_domains WHERE domain_uuid = :domain_uuid";
            $parameters = array();
            $parameters['domain_uuid'] = $domain_uuid;
            $row = $db->select($sql, $parameters, 'row');
            if (!empty($row['domain_name'])) {
                $domain_name = $row['domain_name'];
            }
        }
        if (empty($domain_name)) {
            $domain_name = "hippbx.btcliptelephony.gov.bd";
        }
        // Looked up from v_domains: checked like a domain_name from the request.
        if (!rest_is_domain_name($domain_name)) {
            return array("error" => "domain name of this domain is not usable", "code" => 500);
        }
    }

    // Build originate command: ring agent first, then connect to destination via dialplan
    $originate_cmd = "originate {origination_caller_id_number=" . $caller_id_number
        . ",origination_caller_id_name=" . $caller_id_number
        . ",domain_uuid=" . $domain_uuid
        . ",domain_name=" . $domain_name
        . ",ignore_early_media=true"
        . "}sofia/internal/" . $agent_extension . "@" . $domain_name
        . " " . $destination_number . " XML " . $domain_name;

    try {
        $event_socket_ip = isset($_SESSION["event_socket_ip_address"]) ? $_SESSION["event_socket_ip_address"] : "127.0.0.1";
        $event_socket_port = isset($_SESSION["event_socket_port"]) ? $_SESSION["event_socket_port"] : "8021";
        $event_socket_password = isset($_SESSION["event_socket_password"]) ? $_SESSION["event_socket_password"] : "ClueCon";

        $result = null;

        // Try ESL first
        if (function_exists("event_socket_create")) {
            $fp = @event_socket_create($event_socket_ip, $event_socket_port, $event_socket_password);

            if ($fp && is_resource($fp)) {
                $result = event_socket_request($fp, "api " . $originate_cmd);
                fclose($fp);
            }
        }

        // Fallback to fs_cli (the whole command as one shell argument)
        if ($result === null) {
            $result = @rest_fs_cli($originate_cmd);
        }

        if ($result !== null && strpos($result, "+OK") !== false) {
            $call_uuid = trim(str_replace("+OK ", "", $result));
            return array(
                "success" => true,
                "message" => "Call originated successfully",
                "call_uuid" => $call_uuid,
                "agent_extension" => $agent_extension,
                "destination" => $destination_number
            );
        }

        if ($result === false || $result === null || strpos($result, "-ERR") !== false) {
            return array("error" => "Failed to originate call: " . trim($result));
        }

        return array(
            "success" => true,
            "message" => "Originate command sent",
            "result" => trim($result)
        );

    } catch (Exception $e) {
        return array("error" => "Error originating call: " . $e->getMessage());
    }
}
?>
