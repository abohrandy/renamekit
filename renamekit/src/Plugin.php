<?php
/**
 * Plugin bootstrap.
 *
 * @package RenameKit
 */

namespace RenameKit;

use RenameKit\Admin\SettingsPage;
use RenameKit\Upload\UploadCleaner;

/**
 * Wires components together.
 */
final class Plugin {

	/**
	 * Boot the plugin.
	 */
	public static function boot(): void {
		( new UploadCleaner() )->register();

		if ( is_admin() ) {
			( new SettingsPage() )->register();
		}
	}
}
