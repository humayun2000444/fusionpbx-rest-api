<?php
/*
 * The password of a voicemail box is typed on a phone: for the messages (*97, *98), and for the
 * codes that ask for it, such as call forward for another extension. FusionPBX's scripts take only
 * digits there, 2 to 20 of them, and call_forward.lua at least 3. With a letter or another sign in
 * the password nobody gets in, whatever they type.
 *
 * Until 2027-01-01 this API gave a new box a password with letters. jobs/voicemail-passwords gives
 * those boxes a new one.
 */

/**
 * Null when the password can be typed, otherwise a message that can be shown to the customer as it
 * is. An empty one is none: whoever types nothing would be in.
 */
function voicemail_password_problem($password) {
    if (is_scalar($password) && preg_match('/\A[0-9]{3,20}\z/', (string)$password)) {
        return null;
    }
    return "The voicemail password is typed on a phone, so it must be 3 to 20 digits, without letters or other signs.";
}

/**
 * A new one as FusionPBX's page makes it: as many digits as the setting voicemail / password_length
 * says, 6 without it
 */
function generate_voicemail_password($database, $domain_uuid) {
    $sql = "select coalesce(
                (select domain_setting_value from v_domain_settings where domain_uuid = :domain_uuid and domain_setting_category = 'voicemail'
                    and domain_setting_subcategory = 'password_length' and domain_setting_enabled = 'true' limit 1),
                (select default_setting_value from v_default_settings where default_setting_category = 'voicemail'
                    and default_setting_subcategory = 'password_length' and default_setting_enabled = 'true' limit 1))";
    $length = (int)$database->select($sql, array('domain_uuid' => $domain_uuid), 'column');
    $length = $length > 0 ? min(max($length, 3), 20) : 6;
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= random_int(0, 9);
    }
    return $password;
}
