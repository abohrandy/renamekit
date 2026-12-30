<?php
/**
 * Creates redirects when a file is renamed, and removes them when the rename is undone.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Redirects;

use ReelasImageRenamer\Premium\Licensing\License;
use ReelasImageRenamer\Rename\RenamePlan;

/**
 * Listens to Reelas Image Renamer's rename and undo actions.
 */
final class Recorder {

	/**
	 * Redirect storage.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Create the recorder.
	 *
	 * @param Repository|null $repository Redirect storage.
	 */
	public function __construct( ?Repository $repository = null ) {
		$this->repository = $repository ?? new Repository();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'reelas_image_renamer_renamed', array( $this, 'on_renamed' ), 10, 3 );
		add_action( 'reelas_image_renamer_undone', array( $this, 'on_undone' ), 10, 2 );
	}

	/**
	 * Record one redirect per renamed file. Creating redirects needs an active licence.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param RenamePlan $plan          The plan that was carried out.
	 * @param int        $log_id        Log row ID.
	 */
	public function on_renamed( $attachment_id, $plan, $log_id ): void {
		if ( ! License::is_active() || ! $plan instanceof RenamePlan ) {
			return;
		}

		$uploads_path = rtrim( (string) wp_parse_url( (string) wp_upload_dir()['baseurl'], PHP_URL_PATH ), '/' );
		$paths        = array();
		foreach ( $plan->map as $old => $new ) {
			$paths[ $uploads_path . '/' . $old ] = $uploads_path . '/' . $new;
		}

		$this->repository->add_many( $paths, (int) $log_id );
	}

	/**
	 * Remove the redirects of an undone rename: the old URLs work again.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $log_id        Log row ID.
	 */
	public function on_undone( $attachment_id, $log_id ): void {
		$this->repository->remove_by_log( (int) $log_id );
	}
}
