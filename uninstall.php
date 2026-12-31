<?php

/**
 * Runs when the plugin is deleted from wp-admin: removes the shared
 * secret, all options, the event log table, pending scheduled actions
 * and the plugin's product/order meta.
 */
if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

foreach ([
    'ecomm_connector_shared_secret',
    'ecomm_connector_webhook_url',
    'ecomm_connector_connected_at',
    'ecomm_connector_event_log_db_version',
    'ecomm_connector_settings',
    'ecomm_connector_add_run',
    'ecomm_connector_add_stop',
] as $option) {
    delete_option($option);
}

delete_transient('ecomm_connector_overview');

if (function_exists('as_unschedule_all_actions')) {
    as_unschedule_all_actions('', [], 'ecomm-connector');
}

$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}ecomm_connector_event_log"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Mapping meta on products/variations (post meta; products are not HPOS).
$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_ecomm\\_connector\\_%'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Replay-protection transients.
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_ecomm\\_connector\\_seen\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ecomm\\_connector\\_seen\\_%'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
