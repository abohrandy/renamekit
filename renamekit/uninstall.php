<?php
/**
 * Uninstall: remove settings (no custom tables yet).
 *
 * @package RenameKit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $renamekit_site_id ) {
		switch_to_blog( (int) $renamekit_site_id );
		delete_option( 'renamekit_settings' );
		restore_current_blog();
	}
} else {
	delete_option( 'renamekit_settings' );
}
