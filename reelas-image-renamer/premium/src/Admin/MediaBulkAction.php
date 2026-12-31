<?php
/**
 * "Suggest with AI" bulk action in the Media Library list.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Admin;

use ReelasImageRenamer\Admin\Notices;
use ReelasImageRenamer\Premium\Ai\Settings;
use ReelasImageRenamer\Premium\Bulk\PreviewStore;
use ReelasImageRenamer\Premium\Licensing\License;

/**
 * Choosing the action never sends anything: it opens a confirmation page that shows the cost, and the run
 * only starts when the owner confirms there.
 */
final class MediaBulkAction {

	const ACTION = 'reelas_image_renamer_suggest';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_filter( 'bulk_actions-upload', array( $this, 'add_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle' ), 10, 3 );
	}

	/**
	 * Add the action for administrators with an active licence.
	 *
	 * @param array<string,string> $actions Actions.
	 * @return array<string,string>
	 */
	public function add_action( $actions ) {
		if ( License::is_active() && current_user_can( 'manage_options' ) ) {
			$actions[ self::ACTION ] = __( 'Suggest with AI', 'reelas-image-renamer' );
		}
		return $actions;
	}

	/**
	 * Remember the selection and go to the confirmation page.
	 *
	 * @param string $redirect Where WordPress would go next.
	 * @param string $action   Chosen action.
	 * @param int[]  $ids      Selected attachments.
	 * @return string
	 */
	public function handle( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action ) {
			return $redirect;
		}
		if ( ! License::is_active() || ! current_user_can( 'manage_options' ) ) {
			return $redirect;
		}

		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ), 'wp_attachment_is_image' ) );
		if ( array() === $ids ) {
			Notices::add( 'warning', __( 'None of the selected files are images.', 'reelas-image-renamer' ) );
			return $redirect;
		}

		$args = array(
			'page' => 'reelas-image-renamer',
			'tab'  => 'ai',
		);
		if ( Settings::has_consent() ) {
			$args['suggest'] = ( new PreviewStore() )->save( array( 'ids' => $ids ), array( 'kind' => 'suggest' ) );
		} else {
			Notices::add( 'warning', __( 'Read how AI suggestions work and turn them on first. Nothing has been sent.', 'reelas-image-renamer' ) );
		}

		return add_query_arg( $args, admin_url( 'upload.php' ) );
	}
}
