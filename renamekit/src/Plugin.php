<?php
/**
 * Plugin bootstrap.
 *
 * @package RenameKit
 */

namespace RenameKit;

use RenameKit\Admin\AttachmentUi;
use RenameKit\Admin\MediaColumn;
use RenameKit\Admin\Notices;
use RenameKit\Admin\SettingsPage;
use RenameKit\Cli\Commands;
use RenameKit\Log\Installer;
use RenameKit\Log\LogRepository;
use RenameKit\Settings\Settings;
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

		add_action( 'init', array( Installer::class, 'maybe_install' ) );
		add_action(
			Installer::CRON_HOOK,
			static function (): void {
				( new LogRepository() )->prune( (int) Settings::get()['retention_days'] );
			}
		);

		if ( is_admin() ) {
			( new SettingsPage() )->register();
			( new AttachmentUi() )->register();
			( new MediaColumn() )->register();
			( new Notices() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'renamekit', Commands::class );
		}
	}
}
