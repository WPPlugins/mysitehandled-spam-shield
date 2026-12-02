<?php
/**
 * Deleting the plugin removes its own table, options and schedule. Only its own:
 * the old msh-spam-shield/ copy keeps its data (and its own uninstall removes it).
 *
 * @package MshSpamShield
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own table on uninstall.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'mysitehandled_ss_held' ) );

foreach ( array( 'mysitehandled_ss_key', 'mysitehandled_ss_quota_reached', 'mysitehandled_ss_billing_pending', 'mysitehandled_ss_db_version', 'mysitehandled_ss_legacy_import', 'mysitehandled_ss_moved', 'mysitehandled_ss_site_mismatch' ) as $msh_ss_option ) {
	delete_option( $msh_ss_option );
}
delete_metadata( 'user', 0, 'mysitehandled_ss_quota_dismissed', '', true );
delete_metadata( 'user', 0, 'mysitehandled_ss_moved_dismissed', '', true );
delete_transient( 'mysitehandled_ss_usage' );
wp_clear_scheduled_hook( 'mysitehandled_ss_prune' );
