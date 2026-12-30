<?php
/**
 * Bulk rename and bulk undo: the entry point used by the admin screens.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Bulk;

use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Premium\Licensing\License;
use WP_Error;

/**
 * Enforces the rules: a bulk run always starts from a stored dry-run preview, and the owner must
 * confirm they have a backup.
 */
class BulkService {

	/**
	 * Planner.
	 *
	 * @var BulkPlanner
	 */
	private $planner;

	/**
	 * Preview storage.
	 *
	 * @var PreviewStore
	 */
	private $previews;

	/**
	 * Job storage.
	 *
	 * @var JobRepository
	 */
	private $jobs;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private $scheduler;

	/**
	 * Create the service.
	 *
	 * @param BulkPlanner|null   $planner   Planner.
	 * @param PreviewStore|null  $previews  Preview storage.
	 * @param JobRepository|null $jobs      Job storage.
	 * @param Scheduler|null     $scheduler Scheduler.
	 */
	public function __construct( ?BulkPlanner $planner = null, ?PreviewStore $previews = null, ?JobRepository $jobs = null, ?Scheduler $scheduler = null ) {
		$this->planner   = $planner ?? new BulkPlanner();
		$this->previews  = $previews ?? new PreviewStore();
		$this->jobs      = $jobs ?? new JobRepository();
		$this->scheduler = $scheduler ?? new Scheduler();
	}

	/**
	 * Dry run: work out and store what a bulk rename would do. Changes nothing.
	 *
	 * @param array<string,mixed> $args Form values (scope, pattern, strip_prefixes, month, search).
	 * @return array{token:string,preview:array<string,mixed>}|WP_Error
	 */
	public function preview( array $args ) {
		if ( ! License::is_active() ) {
			return new WP_Error( 'no_licence', __( 'Bulk rename needs an active Reelas Image Renamer Pro licence.', 'reelas-image-renamer' ) );
		}

		$preview = $this->planner->preview( $args );
		return array(
			'token'   => $this->previews->save( $preview, $args ),
			'preview' => $preview,
		);
	}

	/**
	 * Start a background job from a stored preview.
	 *
	 * @param string $token      Token returned by preview().
	 * @param bool   $backup_ack The owner confirmed a backup exists.
	 * @return int|WP_Error Job ID.
	 */
	public function start( string $token, bool $backup_ack ) {
		if ( ! License::is_active() ) {
			return new WP_Error( 'no_licence', __( 'Bulk rename needs an active Reelas Image Renamer Pro licence.', 'reelas-image-renamer' ) );
		}
		if ( ! $backup_ack ) {
			return new WP_Error( 'no_backup', __( 'Please confirm that you have a backup before renaming many files.', 'reelas-image-renamer' ) );
		}

		$stored = $this->previews->load( $token );
		if ( null === $stored ) {
			return new WP_Error( 'no_preview', __( 'Run a preview first. The preview was not found or has expired.', 'reelas-image-renamer' ) );
		}

		$items = array();
		foreach ( (array) $stored['preview']['rows'] as $row ) {
			if ( 'ready' === $row['status'] ) {
				$items[] = array( (int) $row['id'], (string) $row['new_stem'] );
			}
		}
		if ( array() === $items ) {
			return new WP_Error( 'nothing_to_do', __( 'There is nothing to rename.', 'reelas-image-renamer' ) );
		}

		$job_id = $this->jobs->create( 'rename', $items, (array) $stored['args'] );
		if ( 0 === $job_id ) {
			return new WP_Error( 'job_failed', __( 'The job could not be created.', 'reelas-image-renamer' ) );
		}

		$this->previews->forget( $token );
		$this->scheduler->schedule( $job_id );

		return $job_id;
	}

	/**
	 * Start a background job that asks the suggestion service about many images. Suggestions wait for review;
	 * nothing is renamed or described until a person approves it. At most $max_credits images are included,
	 * which is the spending limit for the run.
	 *
	 * @param int[] $attachment_ids Attachments.
	 * @param int   $max_credits    Most credits this run may use.
	 * @return int|WP_Error Job ID.
	 */
	public function start_suggest( array $attachment_ids, int $max_credits ) {
		if ( ! License::is_active() ) {
			return new WP_Error( 'no_licence', __( 'AI suggestions need an active Reelas Image Renamer Pro licence.', 'reelas-image-renamer' ) );
		}

		$not_ready = ( new \ReelasImageRenamer\Premium\Ai\ApiClient() )->not_ready();
		if ( null !== $not_ready ) {
			return $not_ready;
		}

		$ids = array();
		foreach ( array_unique( array_map( 'intval', $attachment_ids ) ) as $id ) {
			if ( $id > 0 && wp_attachment_is_image( $id ) && 'image/svg+xml' !== get_post_mime_type( $id ) ) {
				$ids[] = $id;
			}
		}
		$ids = array_slice( $ids, 0, max( 1, $max_credits ) );
		if ( array() === $ids ) {
			return new WP_Error( 'nothing_to_do', __( 'None of the selected files are images that can be described.', 'reelas-image-renamer' ) );
		}

		$items = array();
		foreach ( $ids as $id ) {
			$items[] = array( $id, '' );
		}

		$job_id = $this->jobs->create( 'suggest', $items, array( 'max_credits' => $max_credits ) );
		if ( 0 === $job_id ) {
			return new WP_Error( 'job_failed', __( 'The job could not be created.', 'reelas-image-renamer' ) );
		}

		$this->scheduler->schedule( $job_id );
		return $job_id;
	}

	/**
	 * Start a job that undoes every rename a finished job made.
	 *
	 * @param int $rename_job_id The rename job to reverse.
	 * @return int|WP_Error Undo job ID.
	 */
	public function start_undo( int $rename_job_id ) {
		if ( ! License::is_active() ) {
			return new WP_Error( 'no_licence', __( 'Bulk undo needs an active Reelas Image Renamer Pro licence.', 'reelas-image-renamer' ) );
		}

		$job = $this->jobs->get( $rename_job_id );
		if ( null === $job || 'rename' !== $job->type ) {
			return new WP_Error( 'no_job', __( 'That bulk rename was not found.', 'reelas-image-renamer' ) );
		}

		$items = array();
		foreach ( ( new LogRepository() )->by_batch( 'job-' . $rename_job_id ) as $log ) {
			$items[] = array( (int) $log->id, '' );
		}
		if ( array() === $items ) {
			return new WP_Error( 'nothing_to_undo', __( 'Nothing from this bulk rename can be undone. The log entries may have expired.', 'reelas-image-renamer' ) );
		}

		$undo_id = $this->jobs->create( 'undo', $items, array( 'undoes' => $rename_job_id ) );
		if ( 0 === $undo_id ) {
			return new WP_Error( 'job_failed', __( 'The job could not be created.', 'reelas-image-renamer' ) );
		}

		$this->scheduler->schedule( $undo_id );
		return $undo_id;
	}

	/**
	 * Pause, resume or cancel a job.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $action pause, resume or cancel.
	 * @return bool Whether the job exists and the action applied.
	 */
	public function control( int $job_id, string $action ): bool {
		$job = $this->jobs->get( $job_id );
		if ( null === $job ) {
			return false;
		}

		if ( 'pause' === $action && 'running' === $job->status ) {
			$this->jobs->set_status( $job_id, 'paused' );
			return true;
		}

		if ( 'resume' === $action && 'paused' === $job->status && License::is_active() ) {
			$this->jobs->set_status( $job_id, 'running' );
			$this->scheduler->schedule( $job_id );
			return true;
		}

		if ( 'cancel' === $action && in_array( $job->status, array( 'running', 'paused' ), true ) ) {
			$this->jobs->set_status( $job_id, 'cancelled' );
			$this->jobs->skip_pending( $job_id );
			return true;
		}

		return false;
	}
}
