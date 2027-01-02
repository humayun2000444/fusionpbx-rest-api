<?php
/**
 * active-call-transfer.php
 * Transfers an active call to another destination
 */

$required_params = array('call_uuid', 'destination');

function do_action($body) {
    global $config;

    // Get call UUID (required)
    $call_uuid = isset($body->call_uuid) ? $body->call_uuid : (isset($body->uuid) ? $body->uuid : null);

    // Get transfer destination (required)
    $destination = isset($body->destination) ? $body->destination : (isset($body->transfer_to) ? $body->transfer_to : null);

    // Get dialplan and context (optional)
    $dialplan = isset($body->dialplan) ? $body->dialplan : 'XML';
    $context = isset($body->context) ? $body->context : null;

    if (empty($call_uuid)) {
        return ['error' => 'Call UUID is required'];
    }

    if (empty($destination)) {
        return ['error' => 'Transfer destination is required'];
    }

    // Validate UUID format
    if (!rest_is_uuid($call_uuid)) {
        return ['error' => 'Invalid call UUID format'];
    }

    // All of these go into "uuid_transfer <uuid> <destination> <dialplan> <context>",
    // sent over ESL and, as a fallback, through a shell. A newline there starts a
    // new ESL command, a space adds arguments, and the "inline" dialplan runs the
    // destination as application:argument pairs (e.g. system:...). Only an
    // extension/number, the XML dialplan and a plain context name are accepted.
    if (!rest_is_dial_number($destination)) {
        return rest_invalid('destination', 'expected an extension or number');
    }
    if ($dialplan === null || $dialplan === '') {
        $dialplan = 'XML';
    }
    if (!is_string($dialplan) || strcasecmp($dialplan, 'XML') !== 0) {
        return rest_invalid('dialplan', 'only XML is supported');
    }
    if ($context !== null && $context !== '' && !rest_is_context($context)) {
        return rest_invalid('context');
    }

    try {
        $result = null;

        // FusionPBX's class and not event_socket_create(), for the reason that active-call-list.php names
        if (class_exists('event_socket') && event_socket::create()->is_connected()) {
            if (trim(event_socket::api("uuid_exists " . $call_uuid)) !== 'true') {
                return [
                    'error' => 'Call not found or no longer active',
                    'uuid' => $call_uuid
                ];
            }

            // Nobody said where the destination is: in the domain of the call. There is no context "default" in FusionPBX
            if (empty($context)) {
                $context = trim(event_socket::api("uuid_getvar " . $call_uuid . " context"));
                if ($context === '_undef_' || !rest_is_context($context)) {
                    $context = 'default';
                }
            }

            $result = event_socket::api("uuid_transfer " . $call_uuid . " " . $destination . " " . $dialplan . " " . $context);
        }

        // Fallback to fs_cli
        if ($result === null) {
            // Check if call exists (the whole command is one shell argument)
            $exists_result = @rest_fs_cli("uuid_exists " . $call_uuid);
            if (!$exists_result) {
                $exists_result = @rest_fs_cli("uuid_exists " . $call_uuid, 'fs_cli');
            }

            if (trim($exists_result) !== 'true') {
                return [
                    'error' => 'Call not found or no longer active',
                    'uuid' => $call_uuid
                ];
            }

            // Get context if not provided
            if (empty($context)) {
                $context = 'default';
            }

            // Execute transfer. The old string put escapeshellarg() output inside
            // '...', which UNquoted those values, and dialplan/context were not
            // escaped at all. Now the validated command is one shell argument.
            $cmd = "uuid_transfer " . $call_uuid . " " . $destination . " " . $dialplan . " " . $context;
            $result = @rest_fs_cli($cmd);
            if (!$result) {
                $result = @rest_fs_cli($cmd, 'fs_cli');
            }
        }

        // Check result
        if ($result === false || strpos($result, '-ERR') !== false) {
            return [
                'error' => 'Failed to transfer call',
                'uuid' => $call_uuid,
                'destination' => $destination,
                'result' => trim($result)
            ];
        }

        return [
            'success' => true,
            'message' => 'Call transferred successfully',
            'uuid' => $call_uuid,
            'destination' => $destination,
            'dialplan' => $dialplan,
            'context' => $context,
            'result' => trim($result)
        ];

    } catch (Exception $e) {
        return ['error' => 'Error transferring call: ' . $e->getMessage()];
    }
}
?>
