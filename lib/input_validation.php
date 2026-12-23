<?php

// Convert camelCase to snake_case
function camelToSnake($input) {
    return strtolower(preg_replace("/([a-z])([A-Z])/", "\$1_\$2", $input));
}

// Convert snake_case to camelCase
function snakeToCamel($input) {
    return lcfirst(str_replace(" ", "", ucwords(str_replace("_", " ", $input))));
}

function ensure_parameters($body, $required) {
    $missing = array();
    foreach($required as $param) {
        // Check snake_case version
        $snakeParam = camelToSnake($param);
        // Check camelCase version
        $camelParam = snakeToCamel($param);
        
        $hasCamel = isset($body->{$camelParam}) && $body->{$camelParam} !== "";
        $hasSnake = isset($body->{$snakeParam}) && $body->{$snakeParam} !== "";
        
        if(!$hasCamel && !$hasSnake) {
            $missing[] = $param;
        }
    }
    if(sizeof($missing) == 0) {
        return false;
    }

    return array("error" => "missing required parameter(s)", "missing_parameters" => $missing);
}

/*
 * ---------------------------------------------------------------------------
 * Validators for values that reach a shell, an ESL (event socket) command or
 * dialplan XML.
 *
 * 2026-12-02/03 (BTCL PBX): an attacker holding leaked API keys
 * uploaded a Lua file as a "recording" and created dialplans that ran it on
 * every call. A review then found request values going unchecked into
 * fs_cli shell strings, ESL api/bgapi commands and dialplan XML across many
 * actions. FreeSWITCH gives each of those sinks its own syntax, and every one
 * of them can run code:
 *
 *   - a shell string: quotes, $(...) and backticks run commands as www-data;
 *   - an ESL command: a newline ends the command and starts a new one
 *     ("api system ..."), a space adds arguments (uuid_transfer ... inline),
 *     and an originate dial string takes {var=value} blocks where variables
 *     such as api_on_answer / execute_on_answer run commands;
 *   - dialplan XML: a quote or < breaks out of the attribute, and FreeSWITCH
 *     expands ${name(args)} in action data by CALLING the API "name" - so
 *     ${system(...)} runs a command even inside a correctly escaped attribute.
 *
 * So each value is checked against what it is (an extension, a domain, a
 * caller ID ...) before it is used, and XML is escaped on top of that. The
 * patterns anchor with \A ... \z: PHP's "$" also matches before a trailing
 * newline, which is exactly the character that splits an ESL command.
 * ---------------------------------------------------------------------------
 */

/** A string (or number) as a string; anything else (array, object, null) as null. */
function rest_str($v) {
    if (is_string($v)) return $v;
    if (is_int($v) || is_float($v)) return (string) $v;
    return null;
}

/** The API's usual error reply for a value that failed validation (HTTP 400). */
function rest_invalid($field, $why = '') {
    return array("error" => "invalid " . $field . ($why !== '' ? ": " . $why : ""), "code" => 400);
}

/** Canonical UUID: 8-4-4-4-12 hex digits. */
function rest_is_uuid($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $v) === 1;
}

/**
 * Extension / number to dial: letters and digits plus . _ - * # +, 1-64
 * characters, not starting with - . or _ (a leading "-" reads as an option to
 * several FreeSWITCH APIs, e.g. uuid_transfer -bleg). Covers extensions,
 * feature codes such as *9664 and E.164 numbers; excludes whitespace, quotes,
 * braces, commas, | : ; @ / $ ( ) and every other character with a meaning in
 * a dial string, an ESL command or a shell.
 */
function rest_is_extension($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A[A-Za-z0-9*#+][A-Za-z0-9_.*#+-]{0,63}\z/', $v) === 1;
}

/** Same rule as rest_is_extension, named for transfer / originate targets. */
function rest_is_dial_number($v) {
    return rest_is_extension($v);
}

/** Domain name in hostname syntax (labels of letters, digits, - and _ joined by dots). */
function rest_is_domain_name($v) {
    $v = rest_str($v);
    return $v !== null && strlen($v) <= 253
        && preg_match('/\A[A-Za-z0-9_](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?(?:\.[A-Za-z0-9_](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?)*\z/', $v) === 1;
}

/** Dialplan context: [A-Za-z0-9._-]+ (a domain name, "public", "default" ...). */
function rest_is_context($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A[A-Za-z0-9._-]{1,255}\z/', $v) === 1;
}

/** Sofia (SIP) profile name syntax: [A-Za-z0-9._-]+. */
function rest_is_profile_name($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $v) === 1;
}

/** A sofia profile this switch actually has (v_sip_profiles), checked by name. */
function rest_sofia_profile_exists($name) {
    if (!rest_is_profile_name($name)) return false;
    $database = new database;
    $found = $database->select(
        "SELECT sip_profile_name FROM v_sip_profiles WHERE sip_profile_name = :name",
        array("name" => $name), "column");
    return $found !== null && $found !== false && $found !== '';
}

/** Caller ID number: digits, optionally led by +. */
function rest_is_caller_id_number($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A\+?[0-9]{1,32}\z/', $v) === 1;
}

/** A comma-separated pool of caller ID numbers ("09611, 09612"); empty items are ignored. */
function rest_is_caller_id_number_list($v) {
    $v = rest_str($v);
    if ($v === null) return false;
    foreach (explode(',', $v) as $item) {
        $item = trim($item);
        if ($item !== '' && !rest_is_caller_id_number($item)) return false;
    }
    return true;
}

/**
 * Free text that is placed between single quotes inside an originate {...}
 * block or a dialplan attribute: printable, no quotes (' " `), no braces of any
 * kind ({ } [ ] < >), no backslash (it escapes the closing quote), at most
 * $max characters. Letters of any script are fine.
 */
function rest_is_quotable_text($v, $max = 255) {
    $v = rest_str($v);
    if ($v === null || $v === '') return false;
    return preg_match('/\A[^\p{Cc}\'"`{}\[\]<>\\\\]{1,' . intval($max) . '}\z/u', $v) === 1;
}

/** Caller ID name: printable without quotes, braces or commas (see rest_is_quotable_text). */
function rest_is_caller_id_name($v, $max = 128) {
    $v = rest_str($v);
    return $v !== null && strpos($v, ',') === false && rest_is_quotable_text($v, $max);
}

/** toll_allow: a list of class names such as "local,domestic,international". */
function rest_is_toll_allow($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A[A-Za-z0-9_.:, -]{0,255}\z/', $v) === 1;
}

/** A phone number as clients type it, with spaces, dashes, dots and brackets removed. */
function rest_normalize_phone($v) {
    $v = rest_str($v);
    return $v === null ? '' : preg_replace('/[\s().-]/', '', $v);
}

/** Phone number to dial: digits, optionally led by + (normalize with rest_normalize_phone first). */
function rest_is_phone_number($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A\+?[0-9]{3,24}\z/', $v) === 1;
}

/** Whole number 0..999999999 (a timeout, a delay, a count) given as a number or a digit string. */
function rest_is_uint($v) {
    $v = rest_str($v);
    return $v !== null && preg_match('/\A[0-9]{1,9}\z/', $v) === 1;
}

/**
 * A dial string such as an agent contact ("user/1001@example.com",
 * "{call_timeout=20}user/1001@example.com", "sofia/gateway/<uuid>/017..."),
 * which is sent inside single quotes in an ESL command and dialled later:
 * no quotes or backslash, and nothing rest_dialplan_data_error refuses (no
 * newline, no ${api()}, no api_* / *exec* variables, no inline dialplan).
 */
function rest_is_dial_string($v) {
    $v = rest_str($v);
    return $v !== null && $v !== '' && strlen($v) <= 1024
        && strpbrk($v, "'\"`\\") === false && rest_dialplan_data_error($v) === null;
}

/** XML attribute / text escaping for values written into dialplan XML. */
function rest_xml($v) {
    return htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Run one FreeSWITCH API command through fs_cli, the whole command passed as
 * ONE shell argument. Replaces "fs_cli -x '" . $cmd . "'", where a quote in
 * $cmd ended the quoting and the rest ran as shell.
 */
function rest_fs_cli($command, $binary = '/usr/bin/fs_cli') {
    return shell_exec(escapeshellarg($binary) . ' -x ' . escapeshellarg((string) $command) . ' 2>&1');
}

/**
 * Ringback / music value (IVR ringback, transfer_ringback): either a plain
 * variable reference such as ${us-ring} or $${hold_music}, or a stream / file
 * (local_stream://default, tone_stream://..., /path/file.wav) with no braces,
 * quotes, < > or control characters - so no ${api(...)} call can hide in it.
 */
function rest_is_ringback($v) {
    $v = rest_str($v);
    if ($v === null || $v === '' || strlen($v) > 512) return false;
    if (preg_match('/\A\$?\$\{[A-Za-z0-9_.-]+\}\z/', $v) === 1) return true;
    return preg_match('/\A[^\p{Cc}{}<>"]+\z/u', $v) === 1;
}

/**
 * True when text holds a numeric character reference, such as "&#36;" or
 * "&#x24;".
 *
 * A value may be written into XML without its "&" escaped, and is then read
 * back as the character. The checks here see the text before that happens, so
 * a value has to say what it means in plain characters. Leading zeros and
 * "&#x0x24;" are read back too (checked against the FreeSWITCH 1.10.12
 * library). The pattern is a little wider than that: it also refuses spaces or
 * a sign before the digits.
 *
 * One form is let through: "&#36;{name}", a plain variable. It says no more than
 * "${name}", which is allowed, and it is the only way for an IVR option to name
 * a variable that ivr.conf.lua strips. The CRM's campaign ID depends on it.
 */
function rest_has_char_reference($v) {
    $v = (string) $v;
    if (strpos($v, '&#') === false) return false;
    $v = preg_replace('/&#36;\{[A-Za-z0-9_.-]+\}/', '', $v);
    return preg_match('/&#(?:x\s*[+-]?(?:0x)?[0-9a-f]+|\s*[+-]?[0-9]+);/i', $v) === 1;
}

/**
 * The name of the first field of a request that holds one, or null. rest.php
 * asks this about every request, so it also covers the many fields (names,
 * descriptions, caller IDs) that no other check looks at.
 */
function rest_find_char_reference($value, $name = 'value') {
    if (is_string($value)) return rest_has_char_reference($value) ? $name : null;
    if (is_array($value) || is_object($value)) {
        foreach ($value as $key => $item) {
            $found = rest_find_char_reference($item, is_int($key) ? $name . '[' . $key . ']' : (string) $key);
            if ($found !== null) return $found;
        }
    }
    return null;
}

/**
 * Why a value may not be used as the data of a dialplan action (or of a dial
 * string / an IVR option), or null when it may. It refuses:
 *  - control characters (a newline ends an ESL command, and has no business
 *    in an action), and double quotes;
 *  - character references, which can spell any of the things refused below
 *    (see rest_has_char_reference);
 *  - "${" other than a plain ${name} / ${name:offset:length} reference:
 *    ${system(...)} and ${lua(...)} call those APIs when the action runs, and
 *    a nested ${..${x}..} can assemble such a call;
 *  - a channel variable that runs something, set anywhere in the data
 *    ("set api_on_answer=...", "{execute_on_answer=...}user/100",
 *    "export nolocal:api_hangup_hook=..."): every variable whose name starts
 *    with api_ or contains "exec";
 *  - the "inline" dialplan (transfer / execute_extension / loopback .../inline
 *    run their destination as application:argument pairs) and the LUA one.
 */
function rest_dialplan_data_error($data) {
    $data = rest_str($data);
    if ($data === null) return "must be a string";
    if (preg_match('/[\x00-\x1F\x7F]/', $data)) return "control characters are not allowed";
    // Some of these values are written into XML attributes by FusionPBX itself
    // (ivr.conf, callcenter.conf, the dialplan class), whose escaping this API
    // cannot vouch for; a double quote is what ends an attribute. (< and > stay
    // allowed: Alert-Info values and regex groups such as (?<name>...) use them.)
    if (strpos($data, '"') !== false) return "double quotes are not allowed";
    if (rest_has_char_reference($data)) return "character references such as &#36; are not allowed";
    $rest = preg_replace('/\$\{[A-Za-z0-9_.-]+(?::-?[0-9]+){0,2}\}/', '', $data);
    if (strpos($rest, '${') !== false) return "only plain \${variable} references are allowed";
    // A variable starts the data, or follows a separator of set/export
    // (space, "nolocal:"), of a {..}/[..]/<..> block (, ^^:) or of a dial
    // string (|). Not ? or &, so a URL query such as ?execute=1 is left alone.
    if (preg_match('/(?:^|[\s{\[<,:|^])(?:api_[A-Za-z0-9_]*|[A-Za-z0-9_]*exec[A-Za-z0-9_]*)\s*=/i', $data)) {
        return "variables that execute commands (api_*, *exec*) are not allowed";
    }
    // "transfer 100 inline [ctx]": the dialplan is a word of its own.
    // "loopback/100/ctx/inline": the last segment of a leg of a dial string
    // (followed by the end, or by , | or :_: and the next leg).
    if (preg_match('/(?:^|\s)(?:inline|lua)(?=$|[\s,|])|\/(?:inline|lua)(?=\s*(?:$|[,|:]))/i', $data)) {
        return "the inline and lua dialplans are not allowed";
    }
    return null;
}

/**
 * Why application $app with data $data may not be put in a dialplan (or an
 * IVR option, a ring group / queue timeout action ...), or null when it may.
 * Applications that run code are refused outright, and so are the ones that
 * listen in on or take over OTHER calls on the switch (eavesdrop, userspy,
 * three_way, intercept - any tenant's, as a timeout or IVR action would run
 * them for whoever calls); lua may only run a script
 * from FreeSWITCH's scripts directory by relative name - not inline code
 * ("~..."), not an absolute path, nothing with ".." (an uploaded "recording"
 * lives outside that directory). The data must pass rest_dialplan_data_error.
 */
function rest_dialplan_app_error($app, $data) {
    $app = rest_str($app);
    if ($app === null || preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $app) !== 1) return "invalid application name";
    $denied = array('system', 'bgsystem', 'bg_system', 'spawn', 'spawn_stream', 'python', 'perl',
        'javascript', 'js', 'jsrun', 'luarun', 'socket', 'bind_digit_action', 'bind_meta_app',
        'sched_broadcast', 'tone_detect', 'eavesdrop', 'userspy', 'three_way', 'intercept');
    if (in_array(strtolower($app), $denied, true)) return "application " . $app . " is not allowed";
    $data = rest_str($data === null ? '' : $data);
    if ($data === null) return "application data must be a string";
    if (strtolower($app) === 'lua') {
        $script = preg_split('/\s+/', trim($data), 2);
        $script = $script[0];
        if ($script === '' || $script[0] === '~' || $script[0] === '/' || strpos($script, '..') !== false
            || strpos($script, '\\') !== false || strpos($script, '~') !== false) {
            return "lua may only run a script from the scripts directory by its relative name";
        }
    }
    return rest_dialplan_data_error($data);
}
