<?php
/**
 * SMSPlus for WooCommerce - Uninstall.
 *
 * Removes all plugin options from the database when the plugin is uninstalled.
 *
 * @package SMSPlus_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Delete all smsplus_ options.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'smsplus\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
