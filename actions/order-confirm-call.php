<?php
/**
 * order-confirm-call.php
 *
 * WEBHOOK ENTRY POINT. An e-commerce backend calls this after an order is
 * placed. It creates a job and immediately dials the customer with an IVR
 * ("press 1 confirm, 2 cancel, 0 support"). The pressed digit is POSTed back
 * to the merchant's confirm_url by the background worker.
 *
 * Request body:
 *   domain_uuid     (required) tenant
 *   phone           (required) customer number to call
 *   reference       (optional) order/appointment/invoice reference;
 *                   aliases: ref, order_id, orderId
 *   customer_name   (optional) used in the greeting
 *   language        (optional) 'en' | 'bn'   (default: domain config)
 *   confirm_url     (optional) override the domain default callback URL
 *   support_number  (optional) override the "press 0" transfer target
 *   metadata        (optional) object echoed back in the callback
 */

require_once __DIR__ . '/order-confirm-helper.php';

// Only the phone is genuinely required.
//
// This said array("phone", "order_id") until 2026-09-28, which made the four
// aliases below unreachable: rest.php checks required_params against the RAW
// body before do_action runs, so a caller sending "reference" -- the neutral
// name this action documents and the one the UI guide tells people to use --
// was rejected with missing_parameters:["order_id"] before the alias mapping
// ever executed. The reference is also genuinely optional: an appointment
// reminder or a delivery notice has nothing to put in it.
$required_params = array("phone");

function do_action($body) {
    global $domain_uuid;

    $db_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid :
                      (isset($body->domainUuid) ? $body->domainUuid : $domain_uuid);
    // Stored normalized: the worker dials it as part of an originate command (2026-12 incident)
    $phone    = isset($body->phone) ? rest_normalize_phone(trim((string) rest_str($body->phone))) : null;
    // Generic reference id. Accepts reference/ref (industry-neutral) as well as
    // order_id/orderId (legacy ecommerce) — all map to the same stored column, so
    // a hospital sends "reference": appointment-id, an ecommerce site "order_id".
    $order_id = isset($body->reference) ? trim($body->reference) :
                (isset($body->ref) ? trim($body->ref) :
                (isset($body->order_id) ? trim($body->order_id) :
                (isset($body->orderId) ? trim($body->orderId) : null)));

    // order_id stays NOT NULL in the table, so absent becomes '' rather than null.
    // A template that references {reference} simply renders it empty; a tenant
    // with no reference concept edits the clause out of their template.
    if ($order_id === null) { $order_id = ''; }
    if (empty($db_domain_uuid) || empty($phone)) {
        return array("success" => false, "error" => "domain_uuid and phone are required");
    }

    // Recipient name: recipient/contact (neutral) or customer_name (legacy).
    $name     = isset($body->recipient) ? $body->recipient :
                (isset($body->recipientName) ? $body->recipientName :
                (isset($body->customer_name) ? $body->customer_name :
                (isset($body->customerName) ? $body->customerName : '')));
    $language = isset($body->language) ? $body->language : null;
    $confirm_url    = isset($body->confirm_url) ? $body->confirm_url :
                      (isset($body->confirmUrl) ? $body->confirmUrl : '');
    $support_number = isset($body->support_number) ? $body->support_number :
                      (isset($body->supportNumber) ? $body->supportNumber : '');
    $metadata = isset($body->metadata) ? json_encode($body->metadata) : '{}';

    // The phone and the support number (the IVR's transfer target) go into the originate command for the call:
    // refuse anything that could inject into it (2026-12 incident)
    if (!rest_is_phone_number($phone)) {
        return array("success" => false) + rest_invalid('phone', 'digits, optionally led by +');
    }
    if (is_string($support_number)) $support_number = trim($support_number);
    if ($support_number !== '' && !rest_is_dial_number($support_number)) {
        return array("success" => false) + rest_invalid('support_number', 'an extension or phone number');
    }

    $database = new database;

    // Load config; if the domain has no language override on the request, use it.
    $config = oc_get_config($database, $db_domain_uuid);
    // Overlay any system-wide TTS keys the TelcoREST gateway injected (per-profile
    // application properties). Non-empty values win; blank ones keep domain config.
    $config = oc_apply_system_tts_keys($config, $body);
    if (empty($language)) $language = $config['default_language'] ?: 'en';
    if ($config['enabled'] === 'false' || $config['enabled'] === false || $config['enabled'] === 'f') {
        return array("success" => false, "error" => "Order confirmation calling is disabled for this domain");
    }

    $call_uuid = uuid();
    $max_attempts = ($config['retry_enabled'] === 'true' || $config['retry_enabled'] === true)
        ? max(1, intval($config['retry_max'])) : 1;

    $ok = $database->execute(
        "INSERT INTO v_order_confirm_calls
            (call_uuid, domain_uuid, order_id, customer_name, phone, language,
             confirm_url, support_number, metadata, status, max_attempts, next_attempt_date, insert_date,
             prompt_recording_uuid, dtmf_options)
         VALUES
            (:call_uuid, :domain_uuid, :order_id, :name, :phone, :language,
             :confirm_url, :support_number, CAST(:metadata AS JSONB), 'pending', :max_attempts, NOW(), NOW(),
             CAST(:prompt_recording_uuid AS UUID), CAST(:dtmf_options AS JSONB))",
        array(
            'call_uuid' => $call_uuid, 'domain_uuid' => $db_domain_uuid,
            'order_id' => $order_id, 'name' => $name, 'phone' => $phone, 'language' => $language,
            'confirm_url' => $confirm_url, 'support_number' => $support_number,
            'metadata' => $metadata, 'max_attempts' => $max_attempts,
            // Per-call recorded prompt. NULL rather than '' so the UUID cast
            // holds, and NULL is what tells the IVR to use the domain config.
            // Per-call keypad map. NULL, not '{}', so the IVR falls through to
            // the domain config rather than finding an empty option set.
            'dtmf_options' => (isset($body->dtmfOptions) && is_array($body->dtmfOptions) && count($body->dtmfOptions))
                ? json_encode($body->dtmfOptions) : null,
            'prompt_recording_uuid' => (isset($body->promptRecordingUuid)
                && preg_match('/^[0-9a-fA-F\-]{36}$/', trim($body->promptRecordingUuid)))
                    ? trim($body->promptRecordingUuid) : null,
        )
    );
    if ($ok === false) {
        return array("success" => false, "error" => "Failed to create call job (is the schema installed? run order-confirm-install.sql)");
    }

    // Place the call now. If ESL isn't reachable the worker will retry.
    $call = $database->select("SELECT * FROM v_order_confirm_calls WHERE call_uuid = :c",
        array('c' => $call_uuid), 'row');
    $res = oc_originate($database, $call, $config);

    return array(
        "success" => true,
        "message" => $res['ok'] ? "Call placed" : "Job queued (call will be retried by worker)",
        "callUuid" => $call_uuid,
        "orderId" => $order_id,
        "phone" => $phone,
        "language" => $language,
        "originated" => $res['ok'],
    );
}
