<?php
/**
 * active-call-hold.php
 * Places/unplaces an active call on hold by UUID
 */

$required_params = array("call_uuid");

function do_action($body) {
    $call_uuid = isset($body->call_uuid) ? $body->call_uuid : (isset($body->uuid) ? $body->uuid : null);
    $hold_action = isset($body->hold_action) ? strtolower($body->hold_action) : "toggle";

    if (empty($call_uuid)) {
        return array("error" => "Call UUID is required");
    }

    if (!preg_match("/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i", $call_uuid)) {
        return array("error" => "Invalid call UUID format");
    }

    try {
        if (!event_socket::create()->is_connected()) {
            return array("error" => "Could not connect to FreeSWITCH event socket");
        }

        if (trim(event_socket::api("uuid_exists " . $call_uuid)) !== "true") {
            return array("error" => "Call not found or no longer active", "uuid" => $call_uuid);
        }

        switch ($hold_action) {
            case "hold":
                $cmd = "uuid_hold " . $call_uuid;
                break;
            case "unhold":
                $cmd = "uuid_hold off " . $call_uuid;
                break;
            default:
                $cmd = "uuid_hold toggle " . $call_uuid;
                break;
        }

        $result = event_socket::api($cmd);

        if ($result === false || strpos($result, "-ERR") !== false) {
            return array("error" => "Failed to toggle hold", "uuid" => $call_uuid, "result" => trim($result));
        }

        return array(
            "success" => true,
            "message" => "Hold toggled successfully",
            "uuid" => $call_uuid,
            "hold_action" => $hold_action,
            "result" => trim($result)
        );

    } catch (Exception $e) {
        return array("error" => "Error toggling hold: " . $e->getMessage());
    }
}
?>
