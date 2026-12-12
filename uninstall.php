<?php
/**
 * Uninstall cleanup for SMS Plus.
 *
 * Removes scheduled actions, plugin options, transients, and custom log storage.
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$ewa_smsplus_hooks = [
	'ewa_smsplus_process_reminders',
	'ewa_smsplus_poll_statuses',
	'ewa_smsplus_send_notifications',
	'ewa_smsplus_purge_logs',
];

foreach ( $ewa_smsplus_hooks as $ewa_smsplus_hook ) {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( $ewa_smsplus_hook, [], 'ewa_smsplus' );
	}
	wp_clear_scheduled_hook( $ewa_smsplus_hook );
}

$ewa_smsplus_options = [
	'ewa_smsplus_settings',
	'ewa_smsplus_setup_pending',
	'ewa_smsplus_circuit_breaker',
	'ewa_smsplus_db_version',
	'ewa_smsplus_order_page',
	'ewa_smsplus_dry_order_page',
	'ewa_smsplus_status_mismatches',
];

foreach ( $ewa_smsplus_options as $ewa_smsplus_option ) {
	delete_option( $ewa_smsplus_option );
}

delete_transient( 'ewa_smsplus_runner_lock' );

global $wpdb;

$ewa_smsplus_transient_like         = $wpdb->esc_like( '_transient_ewa_smsplus_' ) . '%';
$ewa_smsplus_transient_timeout_like = $wpdb->esc_like( '_transient_timeout_ewa_smsplus_' ) . '%';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup for plugin transients.
$wpdb->query(
	$wpdb->prepare(
		'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
		$wpdb->options,
		$ewa_smsplus_transient_like,
		$ewa_smsplus_transient_timeout_like
	)
);

$ewa_smsplus_log_table    = $wpdb->prefix . 'ewa_smsplus_logs';
$ewa_smsplus_claims_table = $wpdb->prefix . 'ewa_smsplus_dispatch_claims';
$ewa_smsplus_status_table = $wpdb->prefix . 'ewa_smsplus_status_events';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall schema cleanup.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i, %i', $ewa_smsplus_log_table, $ewa_smsplus_claims_table, $ewa_smsplus_status_table ) );
