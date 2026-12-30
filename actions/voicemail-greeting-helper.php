<?php
/**
 * The greeting of a voicemail box. Used by voicemail-list.php and
 * voicemail-update.php; not an action itself (no do_action()).
 *
 * What FusionPBX keeps (app/voicemail_greetings/voicemail_greetings.php):
 *  - the audio as greeting_<n>.wav or .mp3, n = 1..9, in
 *    <switch/voicemail>/default/<domain>/<box>/
 *  - a row in v_voicemail_greetings (greeting_id = n, greeting_filename), plus
 *    the audio in greeting_base64 when voicemail/storage_type is base64
 *  - the choice in v_voicemails.greeting_id: null = the system's default
 *    greeting, "0" = none, "<n>" = greeting n
 *
 * One difference on purpose: the GUI names a new greeting "Greeting <n>", here
 * it gets the name of the recording it was made from, so that the portal and
 * the GUI can both show which one is in use.
 */
require_once __DIR__ . '/destination-helper.php';

if (!function_exists('voicemail_greetings_by_box')) {
	/** All greetings of a domain: array(voicemail_id => array(array(greetingId, name), ...)). */
	function voicemail_greetings_by_box($domain_uuid) {
		$database = new database;
		$rows = $database->select(
			"SELECT voicemail_id, greeting_id, greeting_name FROM v_voicemail_greetings "
			. "WHERE domain_uuid = :domain_uuid ORDER BY voicemail_id, greeting_id",
			array('domain_uuid' => $domain_uuid), 'all');
		$boxes = array();
		foreach (is_array($rows) ? $rows : array() as $row) {
			$id = (string) $row['greeting_id'];
			$name = trim((string) $row['greeting_name']);
			$boxes[(string) $row['voicemail_id']][] = array(
				'greetingId' => $id,
				'name' => $name !== '' ? $name : 'Greeting ' . $id
			);
		}
		return $boxes;
	}

	/** Where the greetings of a box are stored, or null when a name is not usable as a directory. */
	function voicemail_greeting_dir($domain_uuid, $domain_name, $voicemail_id) {
		if (!rest_is_domain_name($domain_name) || !preg_match('/\A[A-Za-z0-9]{1,32}\z/', (string) $voicemail_id)) {
			return null;
		}
		$settings = new settings(array('domain_uuid' => $domain_uuid));
		$base = (string) $settings->get('switch', 'voicemail', '');
		if ($base === '') {
			$base = '/var/lib/freeswitch/storage/voicemail';
		}
		return rtrim($base, '/') . '/default/' . $domain_name . '/' . $voicemail_id;
	}

	/**
	 * Turn the client's choice into the greeting_id to store.
	 *
	 *   "default"            the system's default greeting
	 *   "none"               no greeting, only the beep
	 *   "greeting:<n>"       a greeting this box already has
	 *   "recording:<uuid>"   a recording of the same domain; it is copied into
	 *                        the box, so changing or deleting the recording later
	 *                        does not change the greeting. A box that already has
	 *                        the same audio uses that greeting again.
	 *
	 * $vm: voicemail_id, domain_uuid and domain_name of the box.
	 * Returns array(greeting_id or null, error message or null). Nothing is
	 * written when there is an error.
	 */
	function voicemail_greeting_resolve($value, $vm) {
		$value = trim((string) rest_str($value));
		if ($value === 'default') { return array(null, null); }
		if ($value === 'none') { return array('0', null); }

		$database = new database;
		$box = array('domain_uuid' => $vm['domain_uuid'], 'voicemail_id' => $vm['voicemail_id']);

		$rows = $database->select(
			"SELECT greeting_id, greeting_filename FROM v_voicemail_greetings "
			. "WHERE domain_uuid = :domain_uuid AND voicemail_id = :voicemail_id", $box, 'all');
		$existing = array();
		foreach (is_array($rows) ? $rows : array() as $row) {
			$existing[(string) $row['greeting_id']] = basename((string) $row['greeting_filename']);
		}

		if (preg_match('/\Agreeting:([1-9][0-9]?)\z/', $value, $m)) {
			if (!isset($existing[$m[1]])) { return array(null, 'This mailbox has no greeting ' . $m[1]); }
			return array($m[1], null);
		}

		if (!preg_match('/\Arecording:(.+)\z/', $value, $m) || !rest_is_uuid($m[1])) {
			return array(null, 'Invalid greeting');
		}

		// The recording must belong to the domain of this mailbox.
		$recording = $database->select(
			"SELECT recording_name, recording_filename, recording_base64 FROM v_recordings "
			. "WHERE recording_uuid = :recording_uuid AND domain_uuid = :domain_uuid",
			array('recording_uuid' => $m[1], 'domain_uuid' => $vm['domain_uuid']), 'row');
		if (empty($recording)) { return array(null, 'That recording does not exist'); }

		$file = (string) $recording['recording_filename'];
		if ($file === '' || basename($file) !== $file || !preg_match('/\.(wav|mp3)\z/i', $file, $m)) {
			return array(null, 'A greeting must be a WAV or MP3 recording');
		}
		$ext = strtolower($m[1]);

		$settings = new settings(array('domain_uuid' => $vm['domain_uuid']));
		$base64 = $settings->get('voicemail', 'storage_type', '') === 'base64';
		if ($base64 && $ext !== 'wav') {
			// The voicemail script writes a base64 greeting back as .wav.
			return array(null, 'A greeting must be a WAV recording');
		}

		$dir = voicemail_greeting_dir($vm['domain_uuid'], $vm['domain_name'], $vm['voicemail_id']);
		if ($dir === null) { return array(null, 'This mailbox cannot store a greeting'); }

		$source = destination_recordings_dir() . '/' . $vm['domain_name'] . '/' . $file;
		$audio = is_file($source) ? file_get_contents($source) : base64_decode((string) $recording['recording_base64']);
		if (!is_string($audio) || strlen($audio) < 100) { return array(null, 'The audio of that recording is missing'); }

		// Same audio as a greeting this box already has: use that one again.
		foreach ($existing as $id => $name) {
			if (is_file($dir . '/' . $name) && md5_file($dir . '/' . $name) === md5($audio)) {
				return array((string) $id, null);
			}
		}

		// The next free number. The GUI only looks for a file with the same
		// extension; the voicemail script plays greeting_<n>.mp3 before .wav, so
		// both must be free, and the row too.
		$greeting_id = null;
		for ($i = 1; $i < 10; $i++) {
			if (!isset($existing[(string) $i]) && !file_exists("$dir/greeting_$i.wav") && !file_exists("$dir/greeting_$i.mp3")) {
				$greeting_id = (string) $i;
				break;
			}
		}
		if ($greeting_id === null) {
			return array(null, 'This mailbox already has 9 greetings, the most it can keep. Choose one of them.');
		}

		if (!is_dir($dir) && !mkdir($dir, 0770, true)) { return array(null, 'The greeting could not be stored'); }
		$filename = 'greeting_' . $greeting_id . '.' . $ext;
		if (file_put_contents($dir . '/' . $filename, $audio) !== strlen($audio)) {
			@unlink($dir . '/' . $filename);
			return array(null, 'The greeting could not be stored');
		}
		chmod($dir . '/' . $filename, 0660);

		$name = trim((string) $recording['recording_name']);
		$uuid = uuid();
		$array['voicemail_greetings'][0]['voicemail_greeting_uuid'] = $uuid;
		$array['voicemail_greetings'][0]['domain_uuid'] = $vm['domain_uuid'];
		$array['voicemail_greetings'][0]['voicemail_id'] = $vm['voicemail_id'];
		$array['voicemail_greetings'][0]['greeting_id'] = $greeting_id;
		$array['voicemail_greetings'][0]['greeting_name'] = $name !== '' ? $name : 'Greeting ' . $greeting_id;
		$array['voicemail_greetings'][0]['greeting_filename'] = $filename;
		$array['voicemail_greetings'][0]['greeting_description'] = '';
		if ($base64) {
			$array['voicemail_greetings'][0]['greeting_base64'] = base64_encode($audio);
		}

		// save() needs the permission of a logged-in user; there is none here.
		$permission = permissions::new();
		$permission->add('voicemail_greeting_add', 'temp');
		$permission->add('voicemail_greeting_edit', 'temp');
		$database = new database;
		$database->app_name = 'voicemail_greetings';
		$database->app_uuid = 'e4b4fbee-9e4d-8e46-3810-91ba663db0c2';
		$database->save($array);
		$permission->delete('voicemail_greeting_add', 'temp');
		$permission->delete('voicemail_greeting_edit', 'temp');

		$database = new database;
		$saved = $database->select("SELECT greeting_id FROM v_voicemail_greetings WHERE voicemail_greeting_uuid = :uuid",
			array('uuid' => $uuid), 'column');
		if ((string) $saved !== $greeting_id) {
			unlink($dir . '/' . $filename);
			return array(null, 'The greeting could not be saved');
		}
		return array($greeting_id, null);
	}
}
