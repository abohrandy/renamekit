<?php
/**
 * Plugin bootstrap.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer;

use ReelasImageRenamer\Admin\AttachmentUi;
use ReelasImageRenamer\Admin\MediaColumn;
use ReelasImageRenamer\Admin\Notices;
use ReelasImageRenamer\Admin\SettingsPage;
use ReelasImageRenamer\Cli\Commands;
use ReelasImageRenamer\Log\Installer;
use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Settings\Settings;
use ReelasImageRenamer\Upload\UploadCleaner;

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

		// The premium folder exists only in the Pro build.
		if ( class_exists( 'ReelasImageRenamer\\Premium\\Plugin' ) ) {
			\ReelasImageRenamer\Premium\Plugin::boot();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'reelas-image-renamer', Commands::class );
		}
	}
}
