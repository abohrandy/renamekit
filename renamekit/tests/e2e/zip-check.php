<?php
/**
 * Reports what an installed RenameKit zip actually contains and loads. Run through WP-CLI:
 *
 *   wp eval-file /tmp/zip-check.php
 *
 * Prints one line of JSON.
 *
 * @package RenameKit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$renamekit_tables = array();
foreach ( array( 'renamekit_log', 'renamekit_redirects', 'renamekit_bulk_jobs', 'renamekit_bulk_items', 'renamekit_suggestions' ) as $renamekit_table ) {
	$renamekit_name                       = $wpdb->prefix . $renamekit_table;
	$renamekit_tables[ $renamekit_table ] = $renamekit_name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $renamekit_name ) ); // phpcs:ignore WordPress.DB
}

echo wp_json_encode(
	array(
		'loaded'           => defined( 'RENAMEKIT_FILE' ),
		'file'             => defined( 'RENAMEKIT_FILE' ) ? str_replace( WP_PLUGIN_DIR . '/', '', RENAMEKIT_FILE ) : null,
		'version'          => defined( 'RENAMEKIT_VERSION' ) ? RENAMEKIT_VERSION : null,
		'premium_class'    => class_exists( 'RenameKit\\Premium\\Plugin' ),
		'action_scheduler' => function_exists( 'as_schedule_single_action' ),
		'cli_command'      => class_exists( 'WP_CLI' ),
		'tables'           => $renamekit_tables,
		'active_renamekit' => array_values(
			array_filter(
				(array) get_option( 'active_plugins', array() ),
				static function ( $p ) {
					return 0 === strpos( (string) $p, 'renamekit' );
				}
			)
		),
	)
) . "\n";
