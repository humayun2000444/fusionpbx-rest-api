<?php
/**
 * active-call-list.php
 * Lists all active calls/channels on the FreeSWITCH server
 */

require_once dirname(__DIR__) . '/lib/carrier_legs.php';

$required_params = array();

function do_action($body) {
    global $config, $database;

    // Get domain_uuid filter (optional)
    $domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid : null;

    // Initialize response
    $response = [
        'calls' => [],
        'total_count' => 0
    ];

    try {
        // Read the channel list the way FusionPBX's own Active Calls page does
        // (app/calls_active/calls_active_inc.php): through FusionPBX's event
        // socket connection, which takes the ESL address and password from
        // /etc/fusionpbx/config.conf - a file the web server can always read.
        //
        // The old code handed event_socket_create() $_SESSION values (never set
        // for an API call, so 'ClueCon') and then tested is_resource() on its
        // answer, which has been a bool since FusionPBX 5.1.11 - so it always
        // fell through to running fs_cli as the web user. That works only while
        // /etc/fs_cli.conf is readable by www-data; when it was not (the
        // 2026-12-05 rebuild of the .82 box), every list came back empty, for
        // every domain, with no error at all.
        $channels_data = null;

        try {
            if (class_exists('event_socket') && event_socket::create()->is_connected()) {
                $answer = event_socket::api('show channels as json');
                if (is_string($answer)) {
                    $channels_data = json_decode(trim($answer), true);
                }
            }
        } catch (Throwable $e) {
            $channels_data = null;   // fall back to fs_cli below
        }

        // Fallback: fs_cli, which works for the web user only while
        // /etc/fs_cli.conf is readable by it.
        if (!is_array($channels_data)) {
            $result = @shell_exec("/usr/bin/fs_cli -x 'show channels as json' 2>&1");
            if (!$result) {
                $result = @shell_exec("fs_cli -x 'show channels as json' 2>&1");
            }
            $channels_data = $result ? json_decode($result, true) : null;
        }

        // Neither way worked: say so, instead of answering "no calls".
        if (!is_array($channels_data)) {
            return ['error' => 'Could not read the channel list from FreeSWITCH'];
        }

        // Process channels data
        if (isset($channels_data['rows']) && is_array($channels_data['rows'])) {
            $calls = [];
            $domain_name = null;

            // Get domain name if filtering
            if ($domain_uuid && $database) {
                $sql = "SELECT domain_name FROM v_domains WHERE domain_uuid = :domain_uuid";
                $parameters = ['domain_uuid' => $domain_uuid];
                $domain_name = $database->select($sql, $parameters, 'column');
            }

            foreach ($channels_data['rows'] as $channel) {
                // Resolve the channel's domain EXACTLY as the FusionPBX GUI does
                // (app/calls_active/calls_active_inc.php): prefer `context`,
                // ignoring the shared "public"/"default" contexts and stripping
                // any user@ prefix, then fall back to `presence_id`.
                //
                // Precedence matters. Reversing it (presence_id first) made a
                // channel whose context and presence_id disagree land under a
                // different domain than FusionPBX shows it under, and a context
                // like "100@d.com" was compared raw so the call disappeared
                // from the dashboard while still being visible in FusionPBX.
                $channel_domain = null;
                $channel_context = isset($channel['context']) ? $channel['context'] : '';

                if ($channel_context !== '' && $channel_context !== 'public' && $channel_context !== 'default') {
                    $channel_domain = (strpos($channel_context, '@') !== false)
                        ? explode('@', $channel_context)[1]
                        : $channel_context;
                }
                elseif (!empty($channel['presence_id']) && strpos($channel['presence_id'], '@') !== false) {
                    $channel_domain = explode('@', $channel['presence_id'])[1];
                }

                // If domain filter is provided, skip non-matching calls
                if ($domain_name) {
                    // If we can't determine channel domain, skip it for safety
                    if (empty($channel_domain)) {
                        continue;
                    }
                    // If domains don't match, skip
                    if ($channel_domain !== $domain_name) {
                        continue;
                    }
                }

                $runs_nothing = only_let_it_out($channel['direction'] ?? null, $channel['application'] ?? null);
                $call = [
                    'uuid' => $channel['uuid'] ?? null,
                    'direction' => $channel['direction'] ?? null,
                    'created' => $channel['created'] ?? null,
                    'created_epoch' => $channel['created_epoch'] ?? null,
                    'name' => $channel['name'] ?? null,
                    'state' => $channel['state'] ?? null,
                    'cid_name' => $channel['cid_name'] ?? null,
                    'cid_num' => $channel['cid_num'] ?? null,
                    'ip_addr' => $channel['ip_addr'] ?? null,
                    'dest' => $channel['dest'] ?? null,
                    'application' => $runs_nothing ? '' : ($channel['application'] ?? null),
                    'application_data' => $runs_nothing ? '' : dialled_without_address($channel['application_data'] ?? null),
                    'dialplan' => $channel['dialplan'] ?? null,
                    'context' => $channel['context'] ?? null,
                    'read_codec' => $channel['read_codec'] ?? null,
                    'write_codec' => $channel['write_codec'] ?? null,
                    'secure' => $channel['secure'] ?? null,
                    'hostname' => $channel['hostname'] ?? null,
                    'presence_id' => $channel['presence_id'] ?? null,
                    'callstate' => $channel['callstate'] ?? null,
                    'callee_name' => $channel['callee_name'] ?? null,
                    'callee_num' => $channel['callee_num'] ?? null,
                    'call_uuid' => $channel['call_uuid'] ?? null,
                    'initial_cid_name' => $channel['initial_cid_name'] ?? null,
                    'initial_cid_num' => $channel['initial_cid_num'] ?? null,
                    'initial_dest' => $channel['initial_dest'] ?? null
                ];

                // Calculate call duration
                if (!empty($channel['created_epoch'])) {
                    $call['duration_seconds'] = time() - intval($channel['created_epoch']);
                    $call['duration_formatted'] = gmdate("H:i:s", $call['duration_seconds']);
                }

                $calls[] = $call;
            }

            $response['calls'] = $calls;
            $response['total_count'] = count($calls);
            $response['row_count'] = $channels_data['row_count'] ?? count($calls);
        }

        return $response;

    } catch (Exception $e) {
        return ['error' => 'Error fetching active calls: ' . $e->getMessage()];
    }
}
?>
