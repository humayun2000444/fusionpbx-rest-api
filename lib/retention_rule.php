<?php
/**
 * When does this server delete old call recordings and call records? The nightly
 * rollups, the portal and the e-mail to customers all take it from here.
 *
 *   monthly  on the 1st, what is more than 95 days old on that day. CCL, by
 *            jobs/recordings-sync/cleanup-old-recordings.sh
 *   daily    every night, what is more than 90 days old. BTCL, by
 *            /usr/local/bin/cleanup-old-recordings.sh on that server
 *
 * The default setting recordings / deletion_rule says which; without it, monthly.
 * It has to describe what the cleanup on that server really does. Until
 * 2026-12-23 the portal and the e-mails gave the 1st of the month as the date
 * while both platforms deleted every night, so customers lost recordings up to
 * two weeks before the day they had been told. jobs/deletion-rule/install.sh
 * sets it, after looking at the cleanup.
 *
 * Customers are told "at least 90 days" in both cases (display_days). Never keep
 * anything for a shorter time than that.
 *
 * purge_date and cutoff_date mean the same for both rules: by purge_date,
 * everything from before cutoff_date is gone. With the daily rule there is no
 * single date, so purge_date is 31 days ahead: the e-mail goes out once a month
 * and has to cover everything until the next one.
 */
function retention_rule($database) {
    $row = $database->select(
        "SELECT default_setting_value FROM v_default_settings
          WHERE default_setting_category='recordings' AND default_setting_subcategory='deletion_rule'
            AND default_setting_enabled=true LIMIT 1", array(), 'row');
    $daily = is_array($row) && trim((string) ($row['default_setting_value'] ?? '')) === 'daily';

    $today = getenv('RETENTION_TODAY') ?: date('Y-m-d');     // the variable is for tests
    $first = date('Y-m-01', strtotime("$today first day of next month"));
    $days  = $daily ? 90 : 95;
    $purge = $daily ? date('Y-m-d', strtotime("$today +31 days")) : $first;

    return array(
        'rule'           => $daily ? 'daily' : 'monthly',
        'today'          => $today,
        'retention_days' => $days,
        'purge_date'     => $purge,
        'cutoff_date'    => date('Y-m-d', strtotime("$purge -$days days")),
        'next_first'     => $first,       // the e-mails go out 14 and 3 days before this, with both rules
    );
}
