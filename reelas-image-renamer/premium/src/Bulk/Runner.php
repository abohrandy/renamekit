<?php
/**
 * Runs one batch of a bulk job (FR-6).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Bulk;

use ReelasImageRenamer\Premium\Ai\SuggestionService;
use ReelasImageRenamer\Premium\Licensing\License;
use ReelasImageRenamer\Rename\RenameService;
use Throwable;
use WP_Error;

/**
 * Batches are small (25 items or fewer) and safe to repeat: an item is claimed before it is
 * touched, a renamed item is recognised on a retry, and each rename is all-or-nothing, so a
 * worker that dies at any moment leaves nothing half-done and a resumed run never duplicates.
 */
class Runner {

	const BATCH_SIZE   = 25;
	const LOCK_PREFIX  = 'reelas_image_renamer_joblock_';
	const LOCK_TTL     = 120;
	const STALE_AFTER  = 120;
	const TIME_BUDGET  = 20;
	const MAX_SUFFIXES = 5;

	/**
	 * Job storage.
	 *
	 * @var JobRepository
	 */
	private $jobs;

	/**
	 * Rename service.
	 *
	 * @var RenameService
	 */
	private $service;

	/**
	 * Create the runner.
	 *
	 * @param JobRepository|null $jobs    Job storage.
	 * @param RenameService|null $service Rename service.
	 */
	public function __construct( ?JobRepository $jobs = null, ?RenameService $service = null ) {
		$this->jobs    = $jobs ?? new JobRepository();
		$this->service = $service ?? new RenameService();
	}

	/**
	 * Process the next batch.
	 *
	 * @param int $job_id Job ID.
	 * @param int $size   Items per batch; never more than 25.
	 * @return array<string,mixed> status, counts, processed (items handled now), locked (true when another worker holds the job).
	 */
	public function run_batch( int $job_id, int $size = self::BATCH_SIZE ): array {
		$job = $this->jobs->get( $job_id );
		if ( null === $job ) {
			return array(
				'status'    => 'missing',
				'counts'    => array(),
				'processed' => 0,
				'locked'    => false,
			);
		}

		if ( 'running' !== $job->status ) {
			return $this->state( $job_id, (string) $job->status, 0, false );
		}

		if ( ! License::is_active() ) {
			$this->jobs->set_status( $job_id, 'paused' );
			return $this->state( $job_id, 'paused', 0, false );
		}

		if ( ! $this->acquire_lock( $job_id ) ) {
			return $this->state( $job_id, 'running', 0, true );
		}

		$processed = 0;
		try {
			/**
			 * Seconds an item may stay "processing" before it is assumed to belong to a dead worker.
			 *
			 * @param int $seconds Default 120.
			 */
			$this->jobs->recover_stale( $job_id, max( 1, (int) apply_filters( 'reelas_image_renamer_bulk_stale_after', self::STALE_AFTER ) ) );
			$items   = $this->jobs->claim( $job_id, max( 1, min( self::BATCH_SIZE, $size ) ) );
			$started = microtime( true );

			foreach ( $items as $index => $item ) {
				if ( ( microtime( true ) - $started ) > self::TIME_BUDGET ) {
					// Out of time for this request: give the rest back for the next batch.
					$this->jobs->release( array_map( 'intval', wp_list_pluck( array_slice( $items, $index ), 'id' ) ) );
					break;
				}

				$this->process( $job, $item );
				++$processed;

				// A run can pause itself (no credits left, consent withdrawn) or be cancelled while it works.
				$fresh = $this->jobs->get( $job_id );
				if ( null === $fresh || 'running' !== $fresh->status ) {
					$this->jobs->release( array_map( 'intval', wp_list_pluck( array_slice( $items, $index + 1 ), 'id' ) ) );
					break;
				}
			}

			$counts = $this->jobs->counts( $job_id );
			if ( 0 === $counts['pending'] && 0 === $counts['processing'] ) {
				$this->jobs->set_status( $job_id, 'done' );

				/**
				 * Fires when a bulk job has handled every item.
				 *
				 * @param int $job_id Job ID.
				 */
				do_action( 'reelas_image_renamer_bulk_finished', $job_id );
			}
		} finally {
			$this->release_lock( $job_id );
		}//end try

		$fresh = $this->jobs->get( $job_id );
		return $this->state( $job_id, null === $fresh ? 'missing' : (string) $fresh->status, $processed, false );
	}

	/**
	 * Handle one item.
	 *
	 * @param object $job  Job row.
	 * @param object $item Item row.
	 */
	private function process( object $job, object $item ): void {
		try {
			if ( 'undo' === $job->type ) {
				$this->process_undo( $item );
			} elseif ( 'suggest' === $job->type ) {
				$this->process_suggest( $job, $item );
			} else {
				$this->process_rename( (int) $job->id, $item );
			}
		} catch ( Throwable $e ) {
			$this->jobs->mark( (int) $item->id, 'failed', $e->getMessage() );
		}
	}

	/**
	 * Ask the suggestion service about one image. Nothing is applied; the suggestion waits for review.
	 *
	 * Problems that need the owner (no credits, consent withdrawn) or that are probably temporary (service
	 * unreachable, rate limit) pause the whole job with the reason, instead of failing every remaining image.
	 *
	 * @param object $job  Job row.
	 * @param object $item Item row (ref_id is the attachment).
	 */
	private function process_suggest( object $job, object $item ): void {
		$result = ( new SuggestionService() )->request( (int) $item->ref_id );

		if ( $result instanceof WP_Error ) {
			$pausing = array_merge( SuggestionService::STOP_CODES, array( 'rate_limited', 'service_unreachable', 'service_error', 'provider_error' ) );
			if ( in_array( $result->get_error_code(), $pausing, true ) ) {
				$this->jobs->release( array( (int) $item->id ) );
				$this->jobs->set_note( (int) $job->id, $result->get_error_message() );
				$this->jobs->set_status( (int) $job->id, 'paused' );
				return;
			}

			$this->jobs->mark( (int) $item->id, 'failed', $result->get_error_message() );
			return;
		}

		$this->jobs->mark(
			(int) $item->id,
			'done',
			! empty( $result['existing'] ) ? __( 'A suggestion was already waiting for review.', 'reelas-image-renamer' ) : __( 'Suggestion ready for review.', 'reelas-image-renamer' )
		);
	}

	/**
	 * Rename one attachment, adding -2, -3 ... if the wanted name turns out to be taken.
	 *
	 * @param int    $job_id Job ID.
	 * @param object $item   Item row.
	 */
	private function process_rename( int $job_id, object $item ): void {
		$id   = (int) $item->ref_id;
		$stem = (string) $item->new_stem;

		if ( 'attachment' !== get_post_type( $id ) ) {
			$this->jobs->mark( (int) $item->id, 'skipped', __( 'The media item no longer exists.', 'reelas-image-renamer' ) );
			return;
		}

		// A worker that died mid-rename left a pending log entry: finish it first, so the rename is logged and
		// redirected like any other instead of being mistaken for "already done" below.
		$unfinished = $this->service->recover_pending( $id );
		if ( null !== $unfinished ) {
			if ( 'locked' === $unfinished->get_error_code() ) {
				$this->jobs->release( array( (int) $item->id ) );
				return;
			}
			$this->jobs->mark( (int) $item->id, 'failed', $unfinished->get_error_message() );
			return;
		}

		// A retry after a crash: the rename already happened (and is logged).
		if ( $this->service->current_stem( $id ) === $stem ) {
			$this->jobs->mark( (int) $item->id, 'done', __( 'Already has this name.', 'reelas-image-renamer' ) );
			return;
		}

		$wanted = $stem;
		for ( $try = 1; $try <= self::MAX_SUFFIXES; $try++ ) {
			$result = $this->service->rename( $id, $wanted, array( 'batch_id' => 'job-' . $job_id ) );

			if ( ! $result instanceof WP_Error ) {
				$this->jobs->mark( (int) $item->id, 'done', $this->done_message( $result ) );
				return;
			}

			if ( ! in_array( $result->get_error_code(), array( 'collision', 'collision_db', 'new_name_referenced' ), true ) ) {
				$this->jobs->mark( (int) $item->id, 'failed', $result->get_error_message() );
				return;
			}

			$wanted = $stem . '-' . ( $try + 1 );
		}

		$this->jobs->mark( (int) $item->id, 'failed', __( 'Every name tried was already taken.', 'reelas-image-renamer' ) );
	}

	/**
	 * Undo one logged rename.
	 *
	 * @param object $item Item row (ref_id is a log ID).
	 */
	private function process_undo( object $item ): void {
		$result = $this->service->undo( (int) $item->ref_id );

		if ( $result instanceof WP_Error ) {
			$this->jobs->mark( (int) $item->id, 'failed', $result->get_error_message() );
			return;
		}

		$this->jobs->mark( (int) $item->id, 'done', __( 'Restored.', 'reelas-image-renamer' ) );
	}

	/**
	 * Message for a finished rename.
	 *
	 * @param array<string,mixed> $result Result from RenameService::rename().
	 * @return string
	 */
	private function done_message( array $result ): string {
		return sprintf(
			/* translators: %d: number of places updated */
			__( 'Renamed. %d places updated.', 'reelas-image-renamer' ),
			(int) $result['replacements']
		);
	}

	/**
	 * Result array.
	 *
	 * @param int    $job_id    Job ID.
	 * @param string $status    Job status.
	 * @param int    $processed Items handled in this call.
	 * @param bool   $locked    Whether another worker holds the job.
	 * @return array<string,mixed>
	 */
	private function state( int $job_id, string $status, int $processed, bool $locked ): array {
		return array(
			'status'    => $status,
			'counts'    => $this->jobs->counts( $job_id ),
			'processed' => $processed,
			'locked'    => $locked,
		);
	}

	/**
	 * Take the per-job lock; stale locks expire.
	 *
	 * @param int $job_id Job ID.
	 * @return bool
	 */
	private function acquire_lock( int $job_id ): bool {
		$name = self::LOCK_PREFIX . $job_id;
		if ( add_option( $name, (string) time(), '', false ) ) {
			return true;
		}

		/**
		 * Seconds before a job lock left by a dead worker is ignored. A batch stops starting new items after
		 * 20 seconds, so a live worker never needs this long.
		 *
		 * @param int $seconds Default 120.
		 */
		$ttl   = max( 5, (int) apply_filters( 'reelas_image_renamer_bulk_lock_ttl', self::LOCK_TTL ) );
		$taken = (int) get_option( $name, 0 );
		if ( $taken > 0 && ( time() - $taken ) > $ttl ) {
			delete_option( $name );
			return add_option( $name, (string) time(), '', false );
		}
		return false;
	}

	/**
	 * Release the per-job lock.
	 *
	 * @param int $job_id Job ID.
	 */
	private function release_lock( int $job_id ): void {
		delete_option( self::LOCK_PREFIX . $job_id );
	}
}
