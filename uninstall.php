<?php
/**
 * Removes the Square connection and results when the plugin is deleted.
 *
 * @package Shelfagree
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'shelfagree_square' );
delete_option( 'shelfagree_square_lock' );
wp_clear_scheduled_hook( 'shelfagree_keep_connection' );

global $wpdb;
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No API deletes transients by prefix.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_shelfagree_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_shelfagree_' ) . '%'
	)
);
