<?php
/**
 * Reelas Image Renamer Pro bootstrap. Present only in the Pro build.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium;

use ReelasImageRenamer\Premium\Admin\AiScreen;
use ReelasImageRenamer\Premium\Admin\BulkScreen;
use ReelasImageRenamer\Premium\Admin\MediaBulkAction;
use ReelasImageRenamer\Premium\Cli\AiCommands;
use ReelasImageRenamer\Premium\Admin\RedirectsScreen;
use ReelasImageRenamer\Premium\Admin\RulesScreen;
use ReelasImageRenamer\Premium\Bulk\Scheduler;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Premium\Licensing\License;
use ReelasImageRenamer\Premium\Redirects\Handler;
use ReelasImageRenamer\Premium\Redirects\Recorder;
use ReelasImageRenamer\Premium\Rules\PostTypeRules;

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
			add_filter( 'reelas_image_renamer_settings_tabs', array( self::class, 'add_tabs' ) );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'reelas-image-renamer ai', AiCommands::class );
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
			$tabs['bulk']    = __( 'Bulk rename', 'reelas-image-renamer' );
			$tabs['ai']      = __( 'AI suggestions', 'reelas-image-renamer' );
			$tabs['credits'] = __( 'Credits', 'reelas-image-renamer' );
			$tabs['rules']   = __( 'Name rules', 'reelas-image-renamer' );
		}
		$tabs['redirects'] = __( 'Redirects', 'reelas-image-renamer' );

		// Keep the log last.
		if ( isset( $tabs['log'] ) ) {
			$log = $tabs['log'];
			unset( $tabs['log'] );
			$tabs['log'] = $log;
		}

		return $tabs;
	}
}
