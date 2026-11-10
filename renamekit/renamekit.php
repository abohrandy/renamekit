<?php
/**
 * Plugin Name:       RenameKit
 * Description:       Clean media file names on upload. Rename existing images safely, with links updated and undo. Find images missing alt text.
 * Version:           0.2.0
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

define( 'RENAMEKIT_VERSION', '0.2.0' );
define( 'RENAMEKIT_FILE', __FILE__ );
define( 'RENAMEKIT_DIR', plugin_dir_path( __FILE__ ) );

if ( file_exists( RENAMEKIT_DIR . 'vendor/autoload.php' ) ) {
	require_once RENAMEKIT_DIR . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( $class_name ) {
			$prefix = 'RenameKit\\';
			if ( 0 !== strpos( $class_name, $prefix ) ) {
				return;
			}
			$path = RENAMEKIT_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
	);
}

register_activation_hook( __FILE__, array( 'RenameKit\\Log\\Installer', 'install' ) );
register_deactivation_hook( __FILE__, array( 'RenameKit\\Log\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'RenameKit\\Plugin', 'boot' ) );
