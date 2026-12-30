<?php
/**
 * Uninstall: remove data only if the owner opted in (Settings > "When the plugin is deleted").
 *
 * @package RenameKit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove RenameKit data for the current site when the owner opted in.
 */
function renamekit_uninstall_site(): void {
	global $wpdb;

	$settings = get_option( 'renamekit_settings', array() );
	if ( empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	wp_clear_scheduled_hook( 'renamekit_prune_log' );

	// Removing our own table on explicit opt-in.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}renamekit_log" );

	delete_option( 'renamekit_settings' );
	delete_option( 'renamekit_db_version' );
	delete_transient( 'renamekit_months' );

	// Per-attachment locks and queued notices.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'renamekit_lock_' ) . '%', $wpdb->esc_like( '_transient_renamekit_notices_' ) . '%' ) );

	// Alt-text report flags. One-off cleanup on uninstall, so the unindexed meta_key lookup is fine.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_renamekit_decorative' ) );
}

if ( is_multisite() ) {
	// 'number' => 0 lists every site; the default stops at 100 and would leave larger networks half cleaned.
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $renamekit_site_id ) {
		switch_to_blog( (int) $renamekit_site_id );
		renamekit_uninstall_site();
		restore_current_blog();
	}
} else {
	renamekit_uninstall_site();
}
