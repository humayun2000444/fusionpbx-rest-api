<?php
/**
 * active-call-mute.php
 * Mutes/unmutes audio on an active call by UUID
 * Uses uuid_audio for muting agent mic
 */

$required_params = array("call_uuid");

function do_action($body) {
    $call_uuid = isset($body->call_uuid) ? $body->call_uuid : (isset($body->uuid) ? $body->uuid : null);
    $mute = true;
    if (isset($body->mute)) {
        $mute = ($body->mute === true || $body->mute === "true" || $body->mute === 1 || $body->mute === "1");
    }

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

        // read = what FreeSWITCH gets from this phone, 1 = silence in its place
        $result = event_socket::api("uuid_audio " . $call_uuid . ($mute ? " start read mute 1" : " stop"));

        if ($result === false || strpos($result, "-ERR") !== false) {
            return array("error" => "Failed to toggle mute", "uuid" => $call_uuid, "result" => trim($result));
        }

        return array(
            "success" => true,
            "message" => $mute ? "Call muted" : "Call unmuted",
            "uuid" => $call_uuid,
            "muted" => $mute,
            "result" => trim($result)
        );

    } catch (Exception $e) {
        return array("error" => "Error toggling mute: " . $e->getMessage());
    }
}
?>
