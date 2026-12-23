<?php
// Optional caller allow-list, checked before anything else runs.
//
// If /etc/fusionpbx/rest_api_allowed_ips exists, only the addresses listed in
// it may call this endpoint: one IP address (IPv4 or IPv6) per line, "#" starts
// a comment, blank lines are ignored. Anyone else gets 403 and an error_log
// line. If the file exists but lists nothing, or cannot be read, nobody gets
// in (fail closed). If the file does not exist there is no restriction, so
// installations that do not create it behave exactly as before.
//
// The address is REMOTE_ADDR as PHP sees it; X-Forwarded-For is ignored on
// purpose (any client can send it).
//
// Added after the 2026-12-02/03 incident on the BTCL PBX, where leaked API keys
// were used from addresses that never had any business calling the API. It
// replaces the hard-coded list that was put in place on that server during the
// incident: that list now lives in the file above.
(function () {
	$allow_file = '/etc/fusionpbx/rest_api_allowed_ips';
	if (!file_exists($allow_file)) {
		return;
	}
	// IPv4-mapped IPv6 (::ffff:a.b.c.d) is compared as the IPv4 address.
	$normalize = function ($ip) {
		$bin = @inet_pton(trim((string) $ip));
		if ($bin === false) {
			return false;
		}
		if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
			$bin = substr($bin, 12);
		}
		return $bin;
	};
	$remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	$remote_bin = $normalize($remote);
	$lines = @file($allow_file, FILE_IGNORE_NEW_LINES);
	if ($remote_bin !== false && is_array($lines)) {
		foreach ($lines as $line) {
			$line = trim(preg_replace('/#.*/', '', $line));
			if ($line !== '' && $normalize($line) === $remote_bin) {
				return;
			}
		}
	}
	error_log("rest_api: rejecting request from " . preg_replace('/[^0-9A-Fa-f:.]/', '', $remote)
		. ": not listed in " . $allow_file . (is_array($lines) ? "" : " (the file could not be read)"));
	http_response_code(403);
	header("Content-Type: application/json");
	echo json_encode(array("error" => "forbidden"));
	exit;
})();

require_once "root.php";
require_once "resources/require.php";
require_once "lib/input_validation.php";

// Every response this endpoint produces is JSON, but PHP was letting the default
// text/html content type stand. Clients that dispatch on Content-Type (rather
// than sniffing the body) treat a perfectly good JSON reply as an HTML error
// page. Declared once here so both the error and success paths inherit it.
if(!headers_sent()) {
	header("Content-Type: application/json");
}

function return_error($msg, $code=500) {
	http_response_code($code);
	echo json_encode(array("error" => $msg));
	die();
}

if(!isset($_SERVER['PHP_AUTH_USER'])) {
	error_log("rejecting request with no auth");
	return_error("unauthorized", 401);
}

// get the hash of the secret key for this key id out of the database
$sql = "SELECT key_secret FROM rest_api_keys WHERE key_uuid = :key_id";
$parameters['key_id'] = $_SERVER['PHP_AUTH_USER'];
$database = new database;
$secret = $database->select($sql, $parameters, 'column');
if(!$secret) {
	error_log("rejecting request with invalid token identifier (".$_SERVER['PHP_AUTH_USER'].")");
	return_error("unauthorized", 401);
}

// verify the hash
//
// password_verify() is password_verify($plaintext, $hash) and returns TRUE on a
// match. The call below used to pass the arguments the other way round AND treat
// a TRUE result as a failure. Because $_SERVER['PHP_AUTH_PW'] is not a valid
// hash, the swapped call always returned FALSE, the branch never fired, and
// *every* secret was accepted for any key_uuid that existed - a full auth
// bypass. Verified against the live key table: the stored secrets are bcrypt,
// password_verify($plaintext, $stored) is TRUE for a good secret and FALSE for
// a bad one, so legitimate clients keep working under the corrected call.
if(!password_verify($_SERVER['PHP_AUTH_PW'], $secret)) {
	error_log("rejecting request with valid token identifier but invalid secret");
	return_error("unauthorized", 401);
}

// set the key last used time
$sql = "UPDATE rest_api_keys SET last_used = NOW() WHERE key_uuid = :key_id";
$database = new database;
$result = $database->execute($sql, $parameters);
unset($parameters);

$body = json_decode(file_get_contents('php://input'));

// domain names and contexts never contain whitespace; strip pasted tabs/NBSPs before SQL, XML or a cache key sees them
if ($body instanceof stdClass) {
	$ws = '[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]';
	foreach (array('domain_name', 'domainName', 'domain', 'context', 'dialplan_context', 'destination_context', 'user_context', 'userContext', 'from_domain', 'realm') as $key) {
		if (isset($body->$key) && is_string($body->$key)) {
			$body->$key = preg_replace('/'.$ws.'+/u', '', $body->$key) ?? $body->$key;
		}
	}
	if (isset($body->accountcode) && is_string($body->accountcode)) {
		$body->accountcode = preg_replace('/^'.$ws.'+|'.$ws.'+$/u', '', $body->accountcode) ?? $body->accountcode;
	}
	unset($ws, $key);
}

// Values must be written in plain characters, or the checks that follow would not see what they say
// (see rest_has_char_reference). No value of any action has a use for a character reference.
$bad_field = rest_find_char_reference($body);
if($bad_field !== null) {
	return_error("invalid " . $bad_field . ": character references such as &#36; are not allowed", 400);
}

$validation_errors = ensure_parameters($body, array("action"));
if($validation_errors) {
	return_error($validation_errors, 400);
}

// action and app become file paths below. Unchecked, "../" in either one
// included any .php file on the box - such as one uploaded as a "recording"
// (2026-12 incident). Every real action is lowercase letters, digits and "-".
$action = is_string($body->action) ? strtolower($body->action) : '';
if(!preg_match('/\A[a-z0-9][a-z0-9-]{0,99}\z/', $action)) {
	return_error("unknown action", 400);
}
$file = __DIR__."/actions/".$action.".php";
if(isset($body->app) && $body->app) {
	$app = $body->app;
	if(!is_string($app) || !preg_match('/\A[a-z0-9_]{1,64}\z/', $app)) {
		return_error(array("error" => "unknown app"), 400);
	}
	$app_dir = __DIR__."/../".$app;
	$app_index = $app_dir."/app_api.php";
	if(!file_exists($app_index)) {
		return_error(array("error" => "unknown app"), 400);
	}
	include($app_index);
	if($app_api[$app][$action]) {
		$file = $app_dir."/".$app_api[$app][$action];
	}
}

if(!file_exists($file)) {
	return_error("unknown action", 400);
}

include($file);
$validation_errors = ensure_parameters($body, $required_params);
if($validation_errors) {
	return_error($validation_errors, 400);
}

if(function_exists('do_action')) {
	$resp = do_action($body);
	if($resp['code']) {
		http_response_code($resp['code']);
		unset($resp['code']);
	} elseif($resp['error']) {
		http_response_code(500);
	}

	echo json_encode($resp);
}
