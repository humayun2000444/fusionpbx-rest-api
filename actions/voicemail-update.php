<?php

// Update voicemail settings
//
// greeting (optional): "default", "none", "greeting:<n>" or "recording:<uuid>",
// see voicemail-greeting-helper.php. Without it the greeting stays as it is.

require_once __DIR__ . '/voicemail-greeting-helper.php';
require_once dirname(__DIR__) . '/lib/voicemail_password.php';

$required_params = array('voicemailUuid');

function do_action($body) {
    $voicemail_uuid = $body->voicemailUuid;
    $database = new database;

    // Verify voicemail exists
    $sql = "SELECT v.voicemail_uuid, v.voicemail_id, v.voicemail_password, v.domain_uuid, d.domain_name
            FROM v_voicemails v JOIN v_domains d ON d.domain_uuid = v.domain_uuid
            WHERE v.voicemail_uuid = :uuid";
    $vm = $database->select($sql, array('uuid' => $voicemail_uuid), 'row');
    if (empty($vm)) {
        return array('success' => false, 'message' => 'Voicemail not found');
    }

    // Build update fields
    $updates = array();
    $params = array('uuid' => $voicemail_uuid);

    if (isset($body->password)) {
        // The portal sends the whole form with every save. Only a CHANGED password is checked, or nobody
        // could change another field of a box whose password is an old one with letters.
        if ($body->password !== $vm['voicemail_password']) {
            $problem = voicemail_password_problem($body->password);
            if ($problem !== null) {
                return array('success' => false, 'message' => $problem);
            }
        }
        $updates[] = "voicemail_password = :password";
        $params['password'] = $body->password;
    }
    if (isset($body->mailTo)) {
        $updates[] = "voicemail_mail_to = :mail_to";
        $params['mail_to'] = $body->mailTo;
    }
    if (isset($body->enabled)) {
        $updates[] = "voicemail_enabled = :enabled";
        $params['enabled'] = $body->enabled;
    }
    if (isset($body->attachFile)) {
        $updates[] = "voicemail_attach_file = :attach_file";
        $params['attach_file'] = $body->attachFile;
    }
    if (isset($body->localAfterEmail)) {
        $updates[] = "voicemail_local_after_email = :local_after_email";
        $params['local_after_email'] = $body->localAfterEmail;
    }
    if (isset($body->greetingId) && !isset($body->greeting)) {
        $updates[] = "greeting_id = :greeting_id";
        $params['greeting_id'] = $body->greetingId;
    }
    if (isset($body->transcriptionEnabled)) {
        $updates[] = "voicemail_transcription_enabled = :transcription";
        $params['transcription'] = $body->transcriptionEnabled;
    }
    if (isset($body->description)) {
        $updates[] = "voicemail_description = :description";
        $params['description'] = $body->description;
    }

    // Last, because a recording is copied into the box here: every other field has
    // been read by now, and an error leaves the box as it was.
    if (isset($body->greeting)) {
        list($greeting_id, $greeting_error) = voicemail_greeting_resolve($body->greeting, $vm);
        if ($greeting_error !== null) {
            return array('success' => false, 'message' => $greeting_error);
        }
        $updates[] = "greeting_id = :greeting_id";
        $params['greeting_id'] = $greeting_id;
    }

    if (empty($updates)) {
        return array('success' => false, 'message' => 'No fields to update');
    }

    $sql = "UPDATE v_voicemails SET " . implode(', ', $updates) . " WHERE voicemail_uuid = :uuid";
    $database->execute($sql, $params);

    return array(
        'success' => true,
        'message' => 'Voicemail ' . $vm['voicemail_id'] . ' updated',
        'voicemailId' => $vm['voicemail_id']
    );
}
