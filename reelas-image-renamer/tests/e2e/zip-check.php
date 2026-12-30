<?php
/**
 * Reports what an installed Reelas Image Renamer zip actually contains and loads. Run through WP-CLI:
 *
 *   wp eval-file /tmp/zip-check.php
 *
 * Prints one line of JSON.
 *
 * @package ReelasImageRenamer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$reelas_image_renamer_tables = array();
foreach ( array( 'reelas_image_renamer_log', 'reelas_image_renamer_redirects', 'reelas_image_renamer_bulk_jobs', 'reelas_image_renamer_bulk_items', 'reelas_image_renamer_suggestions' ) as $reelas_image_renamer_table ) {
	$reelas_image_renamer_name                                  = $wpdb->prefix . $reelas_image_renamer_table;
	$reelas_image_renamer_tables[ $reelas_image_renamer_table ] = $reelas_image_renamer_name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $reelas_image_renamer_name ) ); // phpcs:ignore WordPress.DB
}

echo wp_json_encode(
	array(
		'loaded'                      => defined( 'REELAS_IMAGE_RENAMER_FILE' ),
		'file'                        => defined( 'REELAS_IMAGE_RENAMER_FILE' ) ? str_replace( WP_PLUGIN_DIR . '/', '', REELAS_IMAGE_RENAMER_FILE ) : null,
		'version'                     => defined( 'REELAS_IMAGE_RENAMER_VERSION' ) ? REELAS_IMAGE_RENAMER_VERSION : null,
		'premium_class'               => class_exists( 'ReelasImageRenamer\\Premium\\Plugin' ),
		'action_scheduler'            => function_exists( 'as_schedule_single_action' ),
		'cli_command'                 => class_exists( 'WP_CLI' ),
		'tables'                      => $reelas_image_renamer_tables,
		'active_reelas-image-renamer' => array_values(
			array_filter(
				(array) get_option( 'active_plugins', array() ),
				static function ( $p ) {
					return 0 === strpos( (string) $p, 'reelas-image-renamer' );
				}
			)
		),
	)
) . "\n";
