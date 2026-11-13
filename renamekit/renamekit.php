<?php
/**
 * Plugin Name:       RenameKit
 * Description:       Clean media file names on upload. Rename existing images safely, with links updated and undo. Find images missing alt text.
 * Version:           0.3.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Reelas Technology Limited
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       renamekit
 * Domain Path:       /languages
 *
 * @package RenameKit
 */

defined( 'ABSPATH' ) || exit;

// The free and Pro builds use the same class names, so only one copy may load.
if ( defined( 'RENAMEKIT_FILE' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'RenameKit is already active from another folder. Deactivate one of the two copies.', 'renamekit' )
			);
		}
	);
	return;
}

define( 'RENAMEKIT_VERSION', '0.3.0' );
define( 'RENAMEKIT_FILE', __FILE__ );
define( 'RENAMEKIT_DIR', plugin_dir_path( __FILE__ ) );

if ( file_exists( RENAMEKIT_DIR . 'vendor/autoload.php' ) ) {
	require_once RENAMEKIT_DIR . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( $class_name ) {
			$premium = 'RenameKit\\Premium\\';
			$prefix  = 'RenameKit\\';
			if ( 0 === strpos( $class_name, $premium ) ) {
				$path = RENAMEKIT_DIR . 'premium/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $premium ) ) ) . '.php';
			} elseif ( 0 === strpos( $class_name, $prefix ) ) {
				$path = RENAMEKIT_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			} else {
				return;
			}
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
	);
}

// Present only in the Pro build: loads bundled Pro libraries (Action Scheduler) before plugins_loaded.
if ( is_readable( RENAMEKIT_DIR . 'premium/loader.php' ) ) {
	require_once RENAMEKIT_DIR . 'premium/loader.php';
}

register_activation_hook( __FILE__, array( 'RenameKit\\Log\\Installer', 'install' ) );
register_deactivation_hook( __FILE__, array( 'RenameKit\\Log\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'RenameKit\\Plugin', 'boot' ) );
