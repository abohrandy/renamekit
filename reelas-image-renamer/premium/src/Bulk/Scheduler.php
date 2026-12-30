<?php
/**
 * Runs bulk batches in the background: Action Scheduler when present, WP-Cron otherwise.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Bulk;

/**
 * Each tick runs one batch and schedules the next, so a long job is a chain of short requests.
 */
final class Scheduler {

	const HOOK  = 'reelas_image_renamer_bulk_tick';
	const GROUP = 'reelas-image-renamer';

	/**
	 * Batch runner.
	 *
	 * @var Runner
	 */
	private $runner;

	/**
	 * Create the scheduler.
	 *
	 * @param Runner|null $runner Batch runner.
	 */
	public function __construct( ?Runner $runner = null ) {
		$this->runner = $runner ?? new Runner();
	}

	/**
	 * Register the tick handler.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'handle_tick' ) );
	}

	/**
	 * Whether Action Scheduler is available and allowed.
	 *
	 * @return bool
	 */
	public function uses_action_scheduler(): bool {
		/**
		 * Lets a site force the WP-Cron fallback.
		 *
		 * @param bool $allowed Whether to use Action Scheduler when it is loaded.
		 */
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) && (bool) apply_filters( 'reelas_image_renamer_use_action_scheduler', true );
	}

	/**
	 * Queue a tick for a job, unless one is already waiting.
	 *
	 * @param int $job_id Job ID.
	 * @param int $delay  Seconds from now.
	 */
	public function schedule( int $job_id, int $delay = 0 ): void {
		$args = array( $job_id );

		if ( $this->uses_action_scheduler() ) {
			if ( ! as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
				as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
			}
			return;
		}

		if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK, $args );
		}
	}

	/**
	 * Run one batch and queue the next while there is work left.
	 *
	 * @param int $job_id Job ID.
	 */
	public function handle_tick( $job_id ): void {
		$job_id = (int) $job_id;
		$state  = $this->runner->run_batch( $job_id );

		if ( 'running' === $state['status'] ) {
			$this->schedule( $job_id, $state['locked'] ? 10 : 2 );
		}
	}
}
