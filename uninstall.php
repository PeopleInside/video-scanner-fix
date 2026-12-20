<?php
/**
 * Video Scanner Fix Uninstall Handler
 * Author: peopleinside
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Delete plugin options
delete_option('vsf_settings');
delete_option('vsf_recheck_queue');

// Clear cron schedule
$timestamp = wp_next_scheduled('vsf_cron_scan_event');
if ($timestamp) {
    wp_unschedule_event($timestamp, 'vsf_cron_scan_event');
}

// Clear the re-check event
$recheck_timestamp = wp_next_scheduled('vsf_recheck_event');
while ($recheck_timestamp) {
    wp_unschedule_event($recheck_timestamp, 'vsf_recheck_event');
    $recheck_timestamp = wp_next_scheduled('vsf_recheck_event');
}

// Drop log table
$table_name = $wpdb->prefix . 'vsf_logs';
$wpdb->query("DROP TABLE IF EXISTS {$table_name}");
