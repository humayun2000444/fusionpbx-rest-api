<?php
/*
 * SIP password policy for extension passwords set through this API.
 *
 * 2026-12-05 (BTCL PBX, after the 2026-12-02/03 compromise): customers had set
 * passwords such as 123456, and 4-character ones, through the portal, and the
 * attacker logged in to 24 SIP accounts with passwords like that. Every portal
 * or CRM change of a SIP password arrives through extension-create or
 * extension-update, so the rule is enforced here, for every client.
 *
 * Rule:
 *   - 12 to 64 characters;
 *   - only letters, digits and the symbols ! # % + , - . / : = ? @ ^ _ ~
 *     (no quotes, < > &, $, { }, spaces, newlines or other syntax that XML,
 *     FreeSWITCH or a shell would interpret);
 *   - at least two of: lowercase letters, uppercase letters, digits, symbols;
 *   - must not contain the extension number.
 *
 * Returns null when the password is acceptable, otherwise a message that can be
 * shown to the customer as it is. The patterns anchor with \A ... \z because
 * PHP's "$" also matches before a trailing newline.
 */
function sip_password_problem($password, $extension = null) {
    if (!is_string($password)) {
        return "The SIP password must be text.";
    }
    $length = strlen($password);
    if ($length < 12 || $length > 64) {
        return "The SIP password must be 12 to 64 characters long.";
    }
    if (!preg_match('/\A[A-Za-z0-9!#%+,\-.\/:=?@^_~]+\z/', $password)) {
        return "The SIP password may only use letters, digits and these symbols: ! # % + , - . / : = ? @ ^ _ ~";
    }
    $kinds = 0;
    foreach (array('/[a-z]/', '/[A-Z]/', '/[0-9]/', '/[^A-Za-z0-9]/') as $pattern) {
        if (preg_match($pattern, $password)) {
            $kinds++;
        }
    }
    if ($kinds < 2) {
        return "The SIP password must mix at least two of: lowercase letters, uppercase letters, digits, symbols.";
    }
    $extension = trim((string) $extension);
    if (strlen($extension) >= 3 && strpos($password, $extension) !== false) {
        return "The SIP password must not contain the extension number.";
    }
    return null;
}
