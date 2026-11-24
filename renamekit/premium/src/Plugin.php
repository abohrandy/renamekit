<?php
/**
 * RenameKit Pro bootstrap. Present only in the Pro build.
 *
 * @package RenameKit
 */

namespace RenameKit\Premium;

use RenameKit\Premium\Admin\AiScreen;
use RenameKit\Premium\Admin\BulkScreen;
use RenameKit\Premium\Admin\MediaBulkAction;
use RenameKit\Premium\Cli\AiCommands;
use RenameKit\Premium\Admin\RedirectsScreen;
use RenameKit\Premium\Admin\RulesScreen;
use RenameKit\Premium\Bulk\Scheduler;
use RenameKit\Premium\Db\Installer;
use RenameKit\Premium\Licensing\License;
use RenameKit\Premium\Redirects\Handler;
use RenameKit\Premium\Redirects\Recorder;
use RenameKit\Premium\Rules\PostTypeRules;

/**
 * Wires the Pro features into the free plugin.
 */
final class Plugin {

	/**
	 * Boot Pro. Called by the free plugin when the premium folder exists.
	 */
	public static function boot(): void {
		add_action( 'init', array( Installer::class, 'maybe_install' ) );

		// Redirects keep working after a licence expires; only creating new ones needs a licence.
		( new Handler() )->register();
		( new Recorder() )->register();

		( new Scheduler() )->register();
		( new PostTypeRules() )->register();

		if ( is_admin() ) {
			( new BulkScreen() )->register();
			( new RulesScreen() )->register();
			( new RedirectsScreen() )->register();
			( new AiScreen() )->register();
			( new MediaBulkAction() )->register();
			add_filter( 'renamekit_settings_tabs', array( self::class, 'add_tabs' ) );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'renamekit ai', AiCommands::class );
		}
	}

	/**
	 * Add the Pro tabs. Bulk rename and name rules need a licence; the redirects tab stays so the
	 * stored redirects remain visible after a licence expires.
	 *
	 * @param array<string,string> $tabs Existing tabs.
	 * @return array<string,string>
	 */
	public static function add_tabs( $tabs ) {
		$tabs = (array) $tabs;

		if ( License::is_active() ) {
			$tabs['bulk']    = __( 'Bulk rename', 'renamekit' );
			$tabs['ai']      = __( 'AI suggestions', 'renamekit' );
			$tabs['credits'] = __( 'Credits', 'renamekit' );
			$tabs['rules']   = __( 'Name rules', 'renamekit' );
		}
		$tabs['redirects'] = __( 'Redirects', 'renamekit' );

		// Keep the log last.
		if ( isset( $tabs['log'] ) ) {
			$log = $tabs['log'];
			unset( $tabs['log'] );
			$tabs['log'] = $log;
		}

		return $tabs;
	}
}
