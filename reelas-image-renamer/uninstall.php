<?php
/**
 * Uninstall: remove data only if the owner opted in (Settings > "When the plugin is deleted").
 *
 * @package ReelasImageRenamer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove Reelas Image Renamer data for the current site when the owner opted in.
 */
function reelas_image_renamer_uninstall_site(): void {
	global $wpdb;

	$settings = get_option( 'reelas_image_renamer_settings', array() );
	if ( empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	wp_clear_scheduled_hook( 'reelas_image_renamer_prune_log' );

	// Removing our own table on explicit opt-in.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}reelas_image_renamer_log" );

	delete_option( 'reelas_image_renamer_settings' );
	delete_option( 'reelas_image_renamer_db_version' );
	delete_transient( 'reelas_image_renamer_months' );

	// Per-attachment locks and queued notices.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'reelas_image_renamer_lock_' ) . '%', $wpdb->esc_like( '_transient_reelas_image_renamer_notices_' ) . '%' ) );

	// Alt-text report flags. One-off cleanup on uninstall, so the unindexed meta_key lookup is fine.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_reelas_image_renamer_decorative' ) );
}

if ( is_multisite() ) {
	// 'number' => 0 lists every site; the default stops at 100 and would leave larger networks half cleaned.
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $reelas_image_renamer_site_id ) {
		switch_to_blog( (int) $reelas_image_renamer_site_id );
		reelas_image_renamer_uninstall_site();
		restore_current_blog();
	}
} else {
	reelas_image_renamer_uninstall_site();
}
