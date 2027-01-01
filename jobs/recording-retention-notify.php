<?php
/**
 * Monthly retention notice: tell every customer what is on the system and when
 * the oldest of it goes.
 *
 *   php recording-retention-notify.php [--dry-run] [--urgent-only]
 *
 * Run daily from cron. It sends on ONE day a month (NOTICE_DAYS_BEFORE_PURGE
 * before the purge date) and does nothing on the others, so the schedule lives
 * here rather than in five cron lines.
 *
 * Mail goes to the PARTNER's address -- one per customer, from RTC's `partner`
 * table -- not to every portal user. A customer is an organisation; ten people
 * getting the same warning is how it gets ignored.
 *
 * ── Rules this job exists to enforce ────────────────────────────────────────
 *
 *  Only email domains that are actually behind. pending_count is "older than the
 *  cutoff AND never downloaded". A customer whose backups are current gets
 *  nothing. If all 52 domains are warned every month regardless, everyone learns
 *  to ignore it -- including the one customer who needed it. Alert fatigue is the
 *  main way this feature fails.
 *
 *  Send each notice once. v_recording_notice_log is keyed on
 *  (domain, purge_date, milestone), so a daily cron cannot re-send yesterday's
 *  warning.
 *
 *  Say what the cleanup on this server really does, see lib/retention_rule.php.
 *  Where everything old goes on the 1st (CCL), the mail names that date and
 *  offers to hold the recordings: KEEP_DAYS in /etc/default/recordings does it.
 *  Where they go every night after 90 days (BTCL), it says so, covers the 31
 *  days until the next mail, and does not offer to hold anything.
 */

require_once dirname(__DIR__, 3) . '/resources/require.php';
require_once dirname(__DIR__) . '/lib/retention_rule.php';

// Through the gateway. An earlier version posted straight to 10.10.194.249:7001
// assuming that was TelcoREST; it is a different service and returned 404 for
// every send. Override with RTC_BASE_URL on CCL (iptsp.cosmocom.net:8001).

/**
 * This platform's own RTC gateway and portal.
 *
 * There is deliberately NO default. BTCL and CCL are separate organisations,
 * and a default pointing at either one means the other silently sends its
 * customers' mail through a third party's gateway -- logged in their database,
 * delivered from their sender identity.
 *
 * That is not hypothetical: on 2026-09-21 a CCL SFTP notice for
 * 103.95.96.100 went out through vbs.alaapcloud.gov.bd and landed in BTCL's
 * email_log as row 125, because the provisioner cron did not set RTC_BASE_URL
 * and the code fell back to the BTCL URL baked into it.
 *
 * Resolution order, each strictly this platform's own:
 *   1. the environment (what the cron lines set)
 *   2. v_default_settings, category 'recordings'
 *   3. nothing -- and then we refuse to send rather than guess
 *
 * Guessing wrong here leaks one organisation's customer data into another's
 * systems, so not sending is the safer failure.
 */
function oc_service_key($database) {
    $v = getenv('SYSTEM_ACCESS_KEY');
    if ($v !== false && trim($v) !== '') { return trim($v); }
    try {
        $row = $database->select(
            "SELECT default_setting_value FROM v_default_settings
              WHERE default_setting_category='recordings'
                AND default_setting_subcategory='system_access_key'
                AND default_setting_enabled=true LIMIT 1", array(), 'row');
        if (!empty($row['default_setting_value'])) { return trim($row['default_setting_value']); }
    } catch (Exception $e) { /* fall through */ }
    return '';
}

function oc_platform_setting($database, $subcategory, $env_name) {
    $v = getenv($env_name);
    if ($v !== false && trim($v) !== '') { return rtrim(trim($v), '/'); }
    try {
        $row = $database->select(
            "SELECT default_setting_value FROM v_default_settings
              WHERE default_setting_category='recordings'
                AND default_setting_subcategory=:s
                AND default_setting_enabled=true LIMIT 1",
            array('s' => $subcategory), 'row');
        if (!empty($row['default_setting_value'])) { return rtrim(trim($row['default_setting_value']), '/'); }
    } catch (Exception $e) { /* fall through to the refusal below */ }
    return '';
}

$oc_db_for_settings = new database;
define('RTC_BASE',   oc_platform_setting($oc_db_for_settings, 'rtc_base_url', 'RTC_BASE_URL'));
define('EMAIL_ENDPOINT',   RTC_BASE . '/api/v1/email/send');
// The portal a customer actually signs in to. Differs per platform, so it is
// configurable: BTCL https://ippbx.alaapcloud.gov.bd:5174,
// CCL https://selfcare.cosmocom.net (set PORTAL_URL in that box's cron).
define('PORTAL_URL', oc_platform_setting($oc_db_for_settings, 'portal_url', 'PORTAL_URL'));
if (RTC_BASE === '' || PORTAL_URL === '') {
    fwrite(STDERR, "REFUSING TO SEND: this platform's own rtc_base_url / portal_url is not set.\n"
        . "Set RTC_BASE_URL and PORTAL_URL in the cron line, or add them to v_default_settings\n"
        . "under category 'recordings'. There is no default on purpose: guessing sends one\n"
        . "organisation's customer mail through another's gateway.\n");
    exit(1);
}
define('PARTNERS_ENDPOINT', RTC_BASE . '/partner/get-partners');
// auth_user holds pbx_uuid alongside partner_id; nothing else does. Asking it
// beats parsing the partner id out of the domain name.
define('PARTNER_BY_DOMAIN_ENDPOINT', RTC_BASE . '/partner/partner-by-pbx-uuid');
// The whole domain -> partner map in one call, built from route.RouteName.
// This is the primary source: route names ARE domain names, no RouteName maps
// to two partners, and every domain it covers reaches a real address.
define('DOMAIN_MAP_ENDPOINT', RTC_BASE . '/partner/domain-partner-map');
define('NOTIFY_ENDPOINT',   RTC_BASE . '/api/v1/notifications/create');
// Internal-only endpoint; the shared service key is the gate. Read from the
// environment so the key is not duplicated into this file. Empty means the bell
// is skipped entirely -- which is the correct behaviour anywhere the endpoint
// does not exist, such as a platform still running an older TelcoREST.
// This platform's own service key. Read the same way as rtc_base_url, and for
// the same reason: BTCL and CCL are separate organisations running separate
// TelcoREST instances with DIFFERENT keys. Copying one platform's key into the
// other's cron does not authenticate -- it just fails 403 on every send.
//
// That happened on 2026-09-23: /api/v1/email/send became service-key gated,
// CCL's cron still carried BTCL's key, and every CCL notice failed silently.
//
//   1. the environment (what the cron line sets)
//   2. v_default_settings, category 'recordings', subcategory 'system_access_key'
//   3. empty -- and then the preflight below refuses to send rather than
//      hammering the gateway once per customer
define('SERVICE_KEY', oc_service_key($oc_db_for_settings));

/**
 * Prove the key works BEFORE mailing anyone.
 *
 * Without this a wrong key means one 403 per customer, buried in a log nobody
 * reads, and the run looks like it did something. One probe up front turns
 * that into a single actionable line.
 *
 * Returns '' when the endpoint is reachable and the key is accepted.
 */
function oc_check_service_key($endpoint, $key) {
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => '{}',
        CURLOPT_HTTPHEADER => array('Content-Type: application/json',
                                    'system-access-key: ' . $key),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 15));
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    // 400 is success here: the key was accepted and only the empty body was
    // rejected. 403 is the key being refused.
    if ($code === 403) {
        return "the gateway refused this platform's service key (HTTP 403).\n"
             . "  Set the key THIS platform's TelcoREST uses, not another's:\n"
             . "    SYSTEM_ACCESS_KEY=... on the cron line, or\n"
             . "    v_default_settings category 'recordings' subcategory 'system_access_key'\n"
             . "  It is the SYSTEM_ACCESS_KEY in this platform's TelcoREST environment.";
    }
    if ($code === 0) { return "could not reach $endpoint"; }
    return '';
}
// One notice a month, this many days before the purge date. Also the urgent
// follow-up days, sent ONLY to customers who still have un-downloaded data.
define('NOTICE_DAYS_BEFORE_PURGE', 14);
// Don't email a customer about a handful of recordings. A domain with one call
// on file gets a message that reads like spam and teaches them to ignore the
// next one, which might matter. Override with --min=N.
define('MIN_RECORDINGS', 10);
define('URGENT_DAYS', array(3));

// The HTML body lives in a template file rather than inline here so that a test
// renderer and this job produce byte-identical mail. If it is missing we fall
// back to the plain-text body rather than sending a broken page.
define('MAIL_TEMPLATE', __DIR__ . '/templates/retention-notice.html');

/** "2026-10-01" -> "1 October 2026". Customers read dates, not ISO strings. */
function rn_date($iso) {
    $t = strtotime($iso);
    return $t ? date('j F Y', $t) : $iso;
}

/**
 * Megabytes below a gigabyte. "0.1 GB" reads as nothing at all and undersells
 * what the customer is about to lose.
 */
function rn_size($bytes) {
    $b = (float) $bytes;
    if ($b >= 1073741824) { return number_format($b / 1073741824, 1) . ' GB'; }
    return number_format($b / 1048576, 0) . ' MB';
}

/**
 * "1 recording" / "2 recordings". A customer with a single recording at risk
 * got "1 call recordings to download", which reads as carelessness in a mail
 * whose whole purpose is to be taken seriously.
 */
function rn_plural($n, $one, $many) { return ((int) $n === 1) ? $one : $many; }

/** One row of the summary table. $strong paints the number red. */
function rn_row($label, $value, $strong = false, $last = false) {
    $border = $last ? '' : 'border-bottom:1px solid #eef1f4;';
    $colour = $strong ? '#b42318' : '#1f2d3d';
    $weight = $strong ? '700' : '600';
    return '<tr><td style="padding:11px 16px;' . $border . ' color:#5a6875;font-size:13px;">'
         . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
         . '</td><td align="right" style="padding:11px 16px;' . $border
         . ' color:' . $colour . ';font-size:14px;font-weight:' . $weight . ';">'
         . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</td></tr>';
}

$dry_run     = in_array('--dry-run', $argv);

// Check the key once, before touching a single customer. A dry run skips it --
// it sends nothing, so a bad key cannot hurt anyone, and being able to preview
// recipients without a working key is useful.
if (!in_array('--dry-run', $argv)) {
    $key_problem = (SERVICE_KEY === '')
        ? "no service key for this platform.\n"
        . "  Set SYSTEM_ACCESS_KEY on the cron line, or v_default_settings\n"
        . "  category 'recordings' subcategory 'system_access_key'."
        : oc_check_service_key(EMAIL_ENDPOINT, SERVICE_KEY);
    if ($key_problem !== '') {
        fwrite(STDERR, "REFUSING TO SEND: " . $key_problem . "\n"
            . "  Nothing was sent. Fix the key and re-run; the notice log is untouched,\n"
            . "  so no customer will be skipped when it works.\n");
        exit(1);
    }
}
$urgent_only = in_array('--urgent-only', $argv);
// Send the monthly notice regardless of the schedule. For the first run, or to
// catch up after a missed window. Still deduplicated by v_recording_notice_log,
// so it cannot double-send within the same purge cycle.
$send_now    = in_array('--send-now', $argv);
$show_body   = in_array('--show-body', $argv);
$min_recordings = MIN_RECORDINGS;
foreach ($argv as $a) { if (strpos($a, '--min=') === 0) { $min_recordings = (int) substr($a, 6); } }

$database = new database;
$rule  = retention_rule($database);
$daily = $rule['rule'] === 'daily';

// What customers are told. The purge keeps longer than this on purpose, so
// "at least N days" is always true. Never quote the real figure to a customer:
// promising the larger number is what turns a late deletion into a complaint.
$display_days = 90;
$row_dd = $database->select(
    "SELECT default_setting_value FROM v_default_settings
      WHERE default_setting_category='recordings' AND default_setting_subcategory='display_days'
        AND default_setting_enabled=true LIMIT 1", array(), 'row');
if (!empty($row_dd['default_setting_value'])) { $display_days = (int) $row_dd['default_setting_value']; }

/**
 * Partner email per domain, from RTC over HTTP.
 *
 * No MySQL involved. An earlier version opened a PDO connection to RTC's
 * database, which needed a grant the PBX host does not have and would not get
 * without someone issuing one. /partner/get-partners takes the service key and
 * returns exactly what is needed, so the job asks RTC rather than reaching past
 * it into its database.
 *
 * Mapping domain -> partner is the awkward half. The route table holds it
 * properly, but those endpoints require a token (403). The domain name carries
 * the id by convention -- pbx-stax-349 -> partner 349 -- which covers 37 of 52
 * domains on BTCL. The remaining 15 fall back to the configured address and are
 * NAMED in the output, so the gap is visible rather than a silent no-op.
 */
/**
 * Keep only the addresses that are actually addresses. auth_user.email holds
 * "admintelco.com" for at least one partner -- no @ -- and accepting it sends
 * the notice nowhere while still returning 200 from the gateway queue.
 */
function rn_valid_emails($raw) {
    if ($raw === null) { return ''; }
    $ok = array();
    foreach (explode(',', (string) $raw) as $part) {
        $e = trim($part);
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) { $ok[] = $e; }
    }
    return implode(', ', $ok);
}

function rtc_partner_emails($domains) {
    $by_domain = array();

    // 1. route -> partner -> email, the whole table in one call.
    //
    // Preferred over auth_user because it is unambiguous. A domain can have
    // several auth_user rows across several partners -- samsung has three,
    // spanning the platform admin and the actual tenant -- and auth_user.email
    // is a login, holding values like "admintelco.com" with no @ in it. Route
    // names map one-to-one to a partner, and that partner's own address is a
    // contact address.
    $ch = curl_init(DOMAIN_MAP_ENDPOINT);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => '{}',
        CURLOPT_HTTPHEADER => array('Content-Type: application/json',
                                    'system-access-key: ' . SERVICE_KEY),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 30));
    $map_raw  = curl_exec($ch);
    $map_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $by_name = array();
    if ($map_code === 200) {
        $m = json_decode((string) $map_raw, true);
        if (is_array($m)) {
            foreach ($m as $dname => $info) {
                if (!is_array($info) || empty($info['email'])) { continue; }
                $valid = rn_valid_emails($info['email']);
                if ($valid !== '') { $by_name[strtolower($dname)] = $valid; }
            }
        }
    } else {
        fwrite(STDERR, "domain-partner map lookup: HTTP $map_code (falling back)\n");
    }
    foreach ($domains as $d) {
        $k = strtolower($d['domain_name']);
        if (isset($by_name[$k])) { $by_domain[strtolower($d['domain_uuid'])] = $by_name[$k]; }
    }

    $ch = curl_init(PARTNERS_ENDPOINT);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => '{}',
        CURLOPT_HTTPHEADER => array('Content-Type: application/json',
                                    'system-access-key: ' . SERVICE_KEY),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT => 30,
    ));
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || empty($raw)) {
        fwrite(STDERR, "partner lookup failed: HTTP $code\n");
        return $by_domain;
    }
    $partners = json_decode($raw, true);
    if (!is_array($partners)) { fwrite(STDERR, "partner lookup: unexpected payload\n"); return $by_domain; }

    $email_by_id = array();
    foreach ($partners as $p) {
        if (!empty($p['idPartner']) && !empty($p['email'])) {
            $valid = rn_valid_emails($p['email']);
            if ($valid !== '') { $email_by_id[(int) $p['idPartner']] = $valid; }
        }
    }

    // Ask who owns each domain. auth_user maps pbx_uuid to partner_id, so this
    // is the real answer; the name-parsing below is only a fallback for
    // platforms whose gateway predates the endpoint.
    //
    // It matters: four BTCL domains (samsung, hcc_samsung, hcc-manager,
    // pbx-manager) carry no partner id in their name, matched nothing, and so
    // had their notices sent to a catch-all address instead of their partner.
    foreach ($domains as $d) {
        // Already answered by the route map above.
        if (isset($by_domain[strtolower($d['domain_uuid'])])) { continue; }
        $ch = curl_init(PARTNER_BY_DOMAIN_ENDPOINT);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(array('pbxUuid' => $d['domain_uuid'])),
            // Service-key gated -- it returns a partner's address.
            CURLOPT_HTTPHEADER => array('Content-Type: application/json',
                                        'system-access-key: ' . SERVICE_KEY),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 15));
        $raw2  = curl_exec($ch);
        $code2 = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code2 === 200) {
            $owner = json_decode((string) $raw2, true);
            if (is_array($owner) && !empty($owner['email'])) {
                $valid = rn_valid_emails($owner['email']);
                if ($valid !== '') {
                    $by_domain[strtolower($d['domain_uuid'])] = $valid;
                    continue;
                }
                fwrite(STDERR, sprintf("owner of %s has an unusable address (%s)\n",
                    $d['domain_name'], $owner['email']));
            }
            // Owned, but that user has no address -- the partner list may still
            // have one against the same id.
            if (is_array($owner) && !empty($owner['idPartner'])
                && isset($email_by_id[(int) $owner['idPartner']])) {
                $by_domain[strtolower($d['domain_uuid'])] = $email_by_id[(int) $owner['idPartner']];
                continue;
            }
        }
        // Fallback: pbx-stax-349.alaapcloud.gov.bd -> 349
        if (preg_match('/-(\d+)\./', $d['domain_name'], $m)) {
            $id = (int) $m[1];
            if (isset($email_by_id[$id])) {
                $by_domain[strtolower($d['domain_uuid'])] = $email_by_id[$id];
            }
        }
    }
    return $by_domain;
}

// Global fallback recipient, e.g. the NOC, for domains with nothing configured.
$fallback = null;
$row = $database->select(
    "SELECT default_setting_value FROM v_default_settings
      WHERE default_setting_category='recordings' AND default_setting_subcategory='notify_email'
        AND default_setting_enabled=true LIMIT 1", array(), 'row');
if (!empty($row['default_setting_value'])) { $fallback = trim($row['default_setting_value']); }

$rows = $database->select(
    "SELECT s.domain_uuid, d.domain_name, s.purge_date, s.cutoff_date,
            s.total_count, s.at_risk_count, s.pending_count, s.pending_bytes, s.pending_oldest,
            f.notify_email
       FROM v_recording_export_status s
       JOIN v_domains d USING (domain_uuid)
       LEFT JOIN v_recording_sftp f USING (domain_uuid)
      WHERE s.total_count > 0 AND s.purge_date IS NOT NULL
      ORDER BY s.pending_count DESC", array(), 'all');

if (empty($rows)) { echo "no domain has recordings — nothing to send\n"; exit(0); }

$partner_email = rtc_partner_emails($rows);

$today = new DateTime($rule['today']);
$sent = 0; $skipped = 0; $unaddressed = array(); $preview = array(); $below_threshold = array();

// Every domain shares the same purge date, so report the schedule once. A job
// that prints nothing on a quiet day looks identical to a broken one.
$sample_days = null;
$sample_date = $daily ? $rule['next_first'] : $rows[0]['purge_date'];
if (!empty($sample_date)) {
    $sample_days = (int) $today->diff(new DateTime($sample_date))->format('%r%a');
    printf(($daily ? "recordings go every night; the 1st, %s," : "purge date %s") . " is %d day(s) away. Notices go out at %d days (everyone) and %s days (only those behind).\n",
        $sample_date, $sample_days, NOTICE_DAYS_BEFORE_PURGE, implode('/', URGENT_DAYS));
    $is_notice_day = ($sample_days === NOTICE_DAYS_BEFORE_PURGE) || in_array($sample_days, URGENT_DAYS, true);
    if ($send_now)          { echo "--send-now: sending the monthly notice regardless of the schedule.\n\n"; }
    else if ($is_notice_day){ echo "Today IS a notice day.\n\n"; }
    else                    { echo "Today is not a notice day — nothing will be sent.\n\n"; }
}

foreach ($rows as $r) {
    // The mails go out 14 and 3 days before the 1st, whatever the rule. With the
    // daily one purge_date is not that day but the end of the window we look at.
    $cycle  = $daily ? $rule['next_first'] : $r['purge_date'];
    $days   = (int) $today->diff(new DateTime($cycle))->format('%r%a');
    $window = (int) $today->diff(new DateTime($r['purge_date']))->format('%r%a');

    // The monthly notice goes to EVERY customer. The urgent follow-up goes only
    // to customers who still have un-downloaded data -- there is no reason to
    // chase someone whose backups are current.
    $milestone = null;
    if ($send_now) {
        $milestone = NOTICE_DAYS_BEFORE_PURGE;   // logged as the monthly notice
    } else if (!$urgent_only && $days === NOTICE_DAYS_BEFORE_PURGE) {
        $milestone = NOTICE_DAYS_BEFORE_PURGE;
    } else if (in_array($days, URGENT_DAYS, true) && (int) $r['pending_count'] > 0) {
        $milestone = $days;
    }
    if ($milestone === null) { continue; }   // not a notice day for this domain

    // Too few recordings to be worth an email -- unless they are actually at
    // risk, in which case say so however few there are.
    if ((int) $r['total_count'] < $min_recordings && (int) $r['pending_count'] === 0) {
        $below_threshold[] = $r['domain_name'] . ' (' . (int) $r['total_count'] . ')';
        continue;
    }

    // Partner address first (one per customer), then a per-domain override,
    // then the global fallback.
    $key = strtolower($r['domain_uuid']);
    $to = isset($partner_email[$key]) ? $partner_email[$key]
        : (!empty($r['notify_email']) ? $r['notify_email'] : $fallback);
    if (empty($to)) {
        $unaddressed[] = $r['domain_name'];
        continue;
    }

    // Already sent for this purge cycle and milestone?
    $dup = $database->select(
        "SELECT 1 FROM v_recording_notice_log
          WHERE domain_uuid=:d AND purge_date=:p AND milestone=:m",
        array('d'=>$r['domain_uuid'], 'p'=>$cycle, 'm'=>$milestone), 'row');
    if (!empty($dup)) { $skipped++; continue; }

    $gb      = number_format(((float) $r['pending_bytes']) / 1073741824, 1);
    $count   = number_format((int) $r['pending_count']);
    $cutoff  = date('j F Y', strtotime($r['cutoff_date']));
    $removal = date('j F Y', strtotime($r['purge_date']));
    $oldest  = $r['pending_oldest'] ? date('j F Y', strtotime($r['pending_oldest'])) : null;

    $total   = number_format((int) $r['total_count']);
    $pending = (int) $r['pending_count'];

    // The subject must not promise a removal the body then says is not happening.
    $at_risk_subj = (int) $r['at_risk_count'];
    if ($pending > 0 && $daily) {
        $subject = ($milestone <= 3 ? 'Action needed: ' : '') . "$count call "
                 . rn_plural($pending, 'recording', 'recordings') . " will be deleted in the next $window days";
    } else if ($pending > 0 && $milestone <= 3) {
        $subject = "Action needed: $count call " . rn_plural($pending, 'recording', 'recordings')
                 . " will be removed on $removal";
    } else if ($pending > 0) {
        $subject = "$count call " . rn_plural($pending, 'recording', 'recordings')
                 . " to download before $removal";
    } else {
        $subject = "Your call " . rn_plural((int) $r['total_count'], 'recording', 'recordings')
                 . " — $total on file";
    }

    $body  = "Dear customer,\n\n";
    $body .= "Your Cloud PBX currently holds $total call "
           . rn_plural((int) $r['total_count'], 'recording', 'recordings') . " for "
           . $r['domain_name'] . ".\n\n";
    // Only announce a removal when something is actually old enough to be
    // removed. Saying "scheduled for removal on <date>" when nothing qualifies
    // is alarming, generates support calls, and spends the credibility needed
    // for the notice that does matter.
    $at_risk = (int) $r['at_risk_count'];

    if ($daily) {
        $body .= "Every recording is deleted $display_days days after the call. ";
        if ($at_risk > 0) {
            $body .= "In the next $window days\nthat will be the recordings from before $cutoff.\n\n";
        } else {
            $body .= "Nothing is due in the\nnext $window days.\n\n";
        }
        if ($pending > 0) {
            $body .= "$count of them (about $gb GB) " . rn_plural($pending, 'has', 'have') . " not been downloaded yet";
            $body .= $oldest ? ", the oldest from $oldest.\n" : ".\n";
            $body .= "The oldest ones go first, every night.\n\n";
            $body .= "If you need to keep these, please download them now.\n\n";
        } else if ($at_risk > 0) {
            $body .= "All of them have already been downloaded, so nothing will be lost.\n\n";
        }
    } else if ($at_risk > 0) {
        $body .= "Recordings are kept for at least $display_days days. Recordings from before "
               . "$cutoff are scheduled for removal on $removal.\n\n";
        if ($pending > 0) {
            $body .= "$count of them (about $gb GB) have not been downloaded yet";
            $body .= $oldest ? ", the oldest from $oldest.\n\n" : ".\n\n";
            $body .= "If you need to keep these, please download them before $removal.\n\n";
            $body .= "If you need more time, reply to this email before $removal and we\n";
            $body .= "will hold them.\n\n";
        } else {
            $body .= "All of them have already been downloaded, so nothing will be lost.\n\n";
        }
    } else {
        $body .= "Recordings are kept for at least $display_days days. Nothing is due for removal\n"
               . "yet — your oldest recordings are still well within that window.\n\n";
        $body .= "We send this once a month so you always know what is on the system\n"
               . "and can keep your own copy of anything you need long term.\n\n";
    }

    $body .= "HOW TO DOWNLOAD\n";
    $body .= "  " . PORTAL_URL . "/call-recordings\n\n";
    $body .= "  1. Sign in and open Call Recordings.\n";
    $body .= "  2. Filter by date, extension or phone number.\n";
    $body .= "  3. Use the download icon on a row to save one recording, or tick\n";
    $body .= "     several rows and choose Download selected to get them as a ZIP.\n\n";
    $body .= "Each ZIP also contains the call details - who called whom, when, and\n";
    $body .= "how long - so the recordings stay meaningful once they are on your\n";
    $body .= "own system.\n\n";
    $body .= "Domain: " . $r['domain_name'] . "\n";

    // ---- HTML body -------------------------------------------------------
    // Same facts as the plain-text body above, same order. If the two ever
    // disagree the plain-text one is the bug: it is what --show-body prints
    // and therefore what gets reviewed.
    $html = '';
    $tpl = is_readable(MAIL_TEMPLATE) ? file_get_contents(MAIL_TEMPLATE) : false;
    if ($tpl !== false) {
        $questions = $daily ? 'Questions?' : 'Questions, or need more time?';
        if ($pending > 0) {
            $preheader = "$count " . rn_plural($pending, 'recording', 'recordings')
                       . " have not been downloaded yet. "
                       . ($daily ? "They will be deleted in the next $window days."
                                 : "They are removed on " . rn_date($r['purge_date']) . ".");
            $alert = '<tr><td style="padding:0 28px;"><div style="margin-top:20px;background:#fef3f2;'
                   . 'border:1px solid #fecdca;border-left:4px solid #d92d20;border-radius:6px;padding:14px 16px;">'
                   . '<div style="color:#b42318;font-size:13px;font-weight:700;letter-spacing:.4px;'
                   . 'text-transform:uppercase;">Action needed</div>'
                   . '<div style="color:#7a271a;font-size:14px;line-height:1.6;padding-top:5px;">'
                   . '<strong>' . $count . ' ' . rn_plural($pending, 'recording', 'recordings')
                   . ' (' . rn_size($r['pending_bytes']) . ')</strong>'
                   . ' have not been downloaded yet. '
                   . ($daily ? 'They will be deleted in the next <strong>' . $window . ' days</strong>, the oldest first.'
                             : 'They will be removed on <strong>' . rn_date($r['purge_date']) . '</strong>.')
                   . '</div></div></td></tr>';
        } else {
            $preheader = "$total call " . rn_plural((int) $r['total_count'], 'recording', 'recordings')
                       . " on file. " . ($daily && $at_risk > 0 ? "Everything due for removal has been downloaded."
                                                                 : "Nothing is due for removal.");
            $alert = '';
        }

        if ($daily) {
            $intro = 'Your Cloud PBX currently holds <strong>' . $total . ' call '
                   . rn_plural((int) $r['total_count'], 'recording', 'recordings') . '</strong>.<br><br>'
                   . 'Every recording is deleted <strong>' . $display_days . ' days</strong> after the call. '
                   . ($at_risk > 0
                       ? 'In the next <strong>' . $window . ' days</strong> that will be the recordings made before <strong>'
                         . rn_date($r['cutoff_date']) . '</strong>.'
                       : 'Nothing is due in the next ' . $window . ' days.');
        } else if ($at_risk > 0) {
            $intro = 'Your Cloud PBX currently holds <strong>' . $total . ' call '
                   . rn_plural((int) $r['total_count'], 'recording', 'recordings') . '</strong>.<br><br>'
                   . 'Recordings are kept for at least <strong>' . $display_days . ' days</strong>. '
                   . 'Those made before <strong>' . rn_date($r['cutoff_date']) . '</strong> are scheduled '
                   . 'for removal on <strong>' . rn_date($r['purge_date']) . '</strong>.';
        } else {
            $intro = 'Your Cloud PBX currently holds <strong>' . $total . ' call '
                   . rn_plural((int) $r['total_count'], 'recording', 'recordings') . '</strong>.<br><br>'
                   . 'Recordings are kept for at least <strong>' . $display_days . ' days</strong>. '
                   . 'Nothing is due for removal yet &mdash; your oldest recordings are still well '
                   . 'inside that window.';
        }

        // Call records share the same retention story, so they share the same
        // monthly email. Two separate notices about the same deletion date
        // trains customers to ignore both.
        $cdr = $database->select(
            "SELECT total_count, at_risk_count, pending_count, pending_oldest, display_days
               FROM v_cdr_export_status WHERE domain_uuid = :d",
            array('d' => $r['domain_uuid']), 'row');

        $table = rn_row('Total recordings on file', $total);
        if ($at_risk > 0) {
            $table .= rn_row($daily ? "To be deleted in the next $window days"
                                   : 'Due for removal on ' . rn_date($r['purge_date']), number_format($at_risk));
            $table .= rn_row('Not yet downloaded',
                            $count . '  (' . rn_size($r['pending_bytes']) . ')', $pending > 0);
            $table .= rn_row('Oldest not yet downloaded',
                            $oldest ? $oldest : 'n/a', false, true);
        } else {
            $table .= rn_row('Due for removal', 'none', false, true);
        }

        // CDR section, only when there is something to say. A customer with no
        // call records does not need a line telling them so.
        if (!empty($cdr) && (int) $cdr['total_count'] > 0) {
            $cdr_total   = number_format((int) $cdr['total_count']);
            $cdr_at_risk = (int) $cdr['at_risk_count'];
            $cdr_pending = (int) $cdr['pending_count'];
            $table .= rn_row('Call records on file', $cdr_total);
            if ($cdr_at_risk > 0) {
                $table .= rn_row('Call records due for removal', number_format($cdr_at_risk));
                if ($cdr_pending > 0) {
                    $table .= rn_row('Call records not yet downloaded',
                                    number_format($cdr_pending), true, true);
                }
            }
        }

        $html = str_replace(
            array('{{PREHEADER}}', '{{ALERT_BLOCK}}', '{{INTRO_HTML}}',
                  '{{SUMMARY_ROWS}}', '{{PORTAL_URL}}', '{{QUESTIONS}}', '{{DOMAIN}}'),
            array(htmlspecialchars($preheader, ENT_QUOTES, 'UTF-8'), $alert, $intro,
                  $table, PORTAL_URL, $questions, htmlspecialchars($r['domain_name'], ENT_QUOTES, 'UTF-8')),
            $tpl);

        // An unreplaced token is visible in the customer's inbox. Send the
        // plain-text body instead of shipping "{{DOMAIN}}" to a customer.
        if (preg_match('/\{\{[A-Z_]+\}\}/', $html)) {
            fwrite(STDERR, sprintf("TEMPLATE has unreplaced tokens for %s - sending plain text\n",
                $r['domain_name']));
            $html = '';
        }
    }

    // Raise a bell notification alongside the email. The portal's notification
    // feed has no free-text field -- the UI renders the enum's description -- so
    // this is a nudge, and the page it points at carries the actual figures.
    // Best-effort by design: a customer who gets the email but no bell entry has
    // still been told, and failing the whole notice over a bell entry would be
    // the wrong trade.
    $notify_partner = null;
    if (preg_match('/-(\d+)\./', $r['domain_name'], $mp)) { $notify_partner = (int) $mp[1]; }

    if (!$dry_run && $notify_partner && SERVICE_KEY !== '') {
        $nch = curl_init(NOTIFY_ENDPOINT);
        curl_setopt_array($nch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(array(
                'idPartner' => $notify_partner, 'type' => 'RECORDING_RETENTION')),
            CURLOPT_HTTPHEADER => array('Content-Type: application/json',
                                        'system-access-key: ' . SERVICE_KEY),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT => 15,
        ));
        curl_exec($nch);
        $ncode = curl_getinfo($nch, CURLINFO_HTTP_CODE);
        curl_close($nch);
        if ($ncode !== 200) {
            fwrite(STDERR, sprintf("notification failed for %s (partner %d): HTTP %d\n",
                $r['domain_name'], $notify_partner, $ncode));
        }
    }

    if ($dry_run) {
        printf("[dry-run] %-42s -> %s\n           %s\n", $r['domain_name'], $to, $subject);
        if ($show_body) { echo "\n---------- body ----------\n$body------------------------\n\n"; }
        continue;
    }

    $payload = json_encode(array(
        'to'      => (strpos($to, ',') !== false) ? array_map('trim', explode(',', $to)) : $to,
        'subject' => $subject,
        'body'    => $html !== '' ? $html : $body,
        'isHtml'  => $html !== '',
    ));

    $ch = curl_init(EMAIL_ENDPOINT);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        // /api/v1/email/send is service-key gated. It used to be anonymous,
        // which made it an open relay: anyone who knew the URL could send mail
        // from a .gov.bd sender to any recipient.
        CURLOPT_HTTPHEADER => array('Content-Type: application/json',
                                    'system-access-key: ' . SERVICE_KEY),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ));
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($code !== 200) {
        fwrite(STDERR, sprintf("SEND FAILED %s day-%d http=%d %s %s\n",
            $r['domain_name'], $milestone, $code, $err, substr((string) $resp, 0, 200)));
        continue;   // no log row, so the next run retries
    }

    // Only logged after a successful send: a failure must come back tomorrow.
    $database->execute(
        "INSERT INTO v_recording_notice_log (domain_uuid, purge_date, milestone, recipients, pending_count)
         VALUES (:d, :p, :m, :r, :c)
         ON CONFLICT (domain_uuid, purge_date, milestone) DO NOTHING",
        array('d'=>$r['domain_uuid'], 'p'=>$cycle, 'm'=>$milestone,
              'r'=>$to, 'c'=>(int) $r['pending_count']));

    printf("sent %-42s day-%-2d -> %s\n", $r['domain_name'], $milestone, $to);
    $sent++;
}

// Preview of the next run, so the recipient list can be checked before any mail
// is sent rather than after.
if ($sent === 0 && $skipped === 0) {
    echo "Recipients that WOULD be used on the next notice day:\n";
    $shown = 0;
    foreach ($rows as $r) {
        $key = strtolower($r['domain_uuid']);
        $to  = isset($partner_email[$key]) ? $partner_email[$key]
             : (!empty($r['notify_email']) ? $r['notify_email'] : $fallback);
        $src = isset($partner_email[$key]) ? 'partner'
             : (!empty($r['notify_email']) ? 'per-domain' : ($fallback ? 'fallback' : 'NONE'));
        printf("  %-42s %-9s %-34s recordings=%s pending=%s\n",
            $r['domain_name'], $src, $to ?: '-',
            number_format((int) $r['total_count']), number_format((int) $r['pending_count']));
        if (++$shown >= 15) { echo "  ... and " . (count($rows) - $shown) . " more\n"; break; }
    }
    echo "\npartner addresses resolved from RTC: " . count($partner_email) . "\n";
    if (count($partner_email) === 0) {
        echo "  (RTC's /partner/get-partners returned nothing usable — everyone falls back.\n";
        echo "   Fine if the fallback address is monitored; see RECIPIENTS.md.)\n";
    }
}

if (!empty($below_threshold)) {
    echo "\nskipped (under $min_recordings recordings and nothing at risk): " . count($below_threshold) . "\n";
    echo "  " . implode(', ', $below_threshold) . "\n";
}

echo "\nsent=$sent already-sent=$skipped\n";
if (!empty($unaddressed)) {
    echo "\nNO RECIPIENT CONFIGURED for " . count($unaddressed) . " domain(s) that are behind:\n";
    foreach ($unaddressed as $d) { echo "  $d\n"; }
    echo "Set v_recording_sftp.notify_email per domain, or a global fallback in\n";
    echo "v_default_settings (category 'recordings', subcategory 'notify_email').\n";
    echo "These customers are NOT being warned.\n";
}
