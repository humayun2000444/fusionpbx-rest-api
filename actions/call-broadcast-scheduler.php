#!/usr/bin/php
<?php
/**
 * Call Broadcast Scheduler
 *
 * This script runs via cron every minute. It starts the campaigns whose time has
 * come, writes down how calls ended, places the retries that are due, and closes
 * campaigns that are finished. The work is in lib/call_broadcast.php.
 *
 * Cron entry: * * * * * /usr/bin/php /var/www/fusionpbx/app/rest_api/actions/call-broadcast-scheduler.php
 */

// Include FusionPBX config
$document_root = '/var/www/fusionpbx';
require_once $document_root . '/resources/require.php';
require_once $document_root . '/resources/classes/database.php';
require_once dirname(__DIR__) . '/lib/input_validation.php';
require_once dirname(__DIR__) . '/lib/call_broadcast.php';
// its do_action() starts a campaign: the clock does what the Start button does
require_once __DIR__ . '/call-broadcast-start.php';

// Set timezone
date_default_timezone_set('Asia/Dhaka');

// Logging function
function log_scheduler($message) {
    $log_file = '/var/log/fusionpbx/call_broadcast_scheduler.log';
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents($log_file, "[$timestamp] $message\n", FILE_APPEND);
}

log_scheduler("Scheduler started");

$database = new database;

// ==================== START BY THE CLOCK ====================
$started = broadcast_start_due($database, 'do_action', 'log_scheduler');
if ($started === 0) {
    log_scheduler("No campaign is due");
}

// ==================== RESULTS, RETRIES, FINISHED CAMPAIGNS ====================
broadcast_follow_up($database, 'log_scheduler');

// ==================== PREDICTIVE DIALER DAEMON CHECK ====================
// If any predictive broadcasts are running that RouteSphere does not run, ensure the dialer daemon is alive
$predictive_sql = "SELECT DISTINCT domain_uuid FROM v_call_broadcasts
                   WHERE broadcast_status = 'running' AND broadcast_pacing_mode = 'predictive'";
foreach ($database->select($predictive_sql, array(), "all") ?: array() as $predictive) {
    if (routesphere_runs_campaigns($database, $predictive['domain_uuid'])) continue;
    if (broadcast_ensure_dialer()) {
        log_scheduler("Predictive broadcasts running but dialer daemon not found. Started it.");
    }
    break;
}

log_scheduler("Scheduler completed");
