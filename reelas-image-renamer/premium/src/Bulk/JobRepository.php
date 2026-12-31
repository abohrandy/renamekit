<?php
/**
 * Bulk jobs and their items.
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables; there is no WordPress API for them.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only table names are interpolated; all values are prepared.

namespace ReelasImageRenamer\Premium\Bulk;

use ReelasImageRenamer\Premium\Db\Installer;

/**
 * Data access for reelas_image_renamer_bulk_jobs and reelas_image_renamer_bulk_items. A job is a list of items; each
 * item is done at most once, which is what makes a killed run safe to resume.
 */
class JobRepository {

	/**
	 * Create a job with its items.
	 *
	 * @param string                           $type    rename or undo.
	 * @param array<int,array{0:int,1:string}> $items   [ref_id, new_stem] pairs. For undo, ref_id is a log ID.
	 * @param array<string,mixed>              $options Settings the job was created with.
	 * @return int Job ID, or 0 on failure.
	 */
	public function create( string $type, array $items, array $options = array() ): int {
		global $wpdb;

		$ok = $wpdb->insert(
			Installer::jobs_table(),
			array(
				'type'       => $type,
				'status'     => 'running',
				'total'      => count( $items ),
				'options'    => (string) wp_json_encode( $options ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( ! $ok ) {
			return 0;
		}
		$job_id = (int) $wpdb->insert_id;

		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array_chunk( $items, 200 ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $item ) {
				$placeholders[] = "( %d, %d, %s, 'pending', '', %s )";
				array_push( $values, $job_id, (int) $item[0], (string) $item[1], $now );
			}
			$table = Installer::items_table();
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}reelas_image_renamer_bulk_items ( job_id, ref_id, new_stem, status, message, updated_at ) VALUES " . implode( ', ', $placeholders ), $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders are assembled above.
			unset( $table );
		}

		return $job_id;
	}

	/**
	 * Fetch a job.
	 *
	 * @param int $job_id Job ID.
	 * @return object|null
	 */
	public function get( int $job_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_bulk_jobs WHERE id = %d", $job_id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Recent jobs, newest first.
	 *
	 * @param int $limit Max rows.
	 * @return object[]
	 */
	public function recent( int $limit = 10 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_bulk_jobs ORDER BY id DESC LIMIT %d", $limit ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Change a job's status.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $status running, paused, done, cancelled.
	 */
	public function set_status( int $job_id, string $status ): void {
		global $wpdb;

		$data = array( 'status' => $status );
		if ( in_array( $status, array( 'done', 'cancelled' ), true ) ) {
			$data['finished_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		$wpdb->update( Installer::jobs_table(), $data, array( 'id' => $job_id ) );
	}

	/**
	 * Remember why a job paused itself, so the owner can be told.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $note   Reason.
	 */
	public function set_note( int $job_id, string $note ): void {
		global $wpdb;

		$job = $this->get( $job_id );
		if ( null === $job ) {
			return;
		}

		$options         = json_decode( (string) $job->options, true );
		$options         = is_array( $options ) ? $options : array();
		$options['note'] = substr( $note, 0, 300 );
		$wpdb->update( Installer::jobs_table(), array( 'options' => (string) wp_json_encode( $options ) ), array( 'id' => $job_id ) );
	}

	/**
	 * The note saved with set_note(), or ''.
	 *
	 * @param object $job Job row.
	 * @return string
	 */
	public function note_of( object $job ): string {
		$options = json_decode( (string) $job->options, true );
		return is_array( $options ) && isset( $options['note'] ) ? (string) $options['note'] : '';
	}

	/**
	 * Item counts by status.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string,int> Includes pending, processing, done, failed and skipped (zero when none).
	 */
	public function counts( int $job_id ): array {
		global $wpdb;

		$counts = array(
			'pending'    => 0,
			'processing' => 0,
			'done'       => 0,
			'failed'     => 0,
			'skipped'    => 0,
		);
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}reelas_image_renamer_bulk_items WHERE job_id = %d GROUP BY status", $job_id ) );
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->status ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * Take the next pending items and mark them as being worked on.
	 *
	 * @param int $job_id Job ID.
	 * @param int $size   How many.
	 * @return object[]
	 */
	public function claim( int $job_id, int $size ): array {
		global $wpdb;

		$items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_bulk_items WHERE job_id = %d AND status = 'pending' ORDER BY id ASC LIMIT %d", $job_id, $size ) );
		if ( ! is_array( $items ) || array() === $items ) {
			return array();
		}

		$ids = array_map( 'intval', wp_list_pluck( $items, 'id' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}reelas_image_renamer_bulk_items SET status = 'processing', updated_at = %s WHERE id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )', array_merge( array( gmdate( 'Y-m-d H:i:s' ) ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders are assembled above.

		return $items;
	}

	/**
	 * Put items that were claimed but never finished (a killed worker) back in the queue.
	 *
	 * @param int $job_id  Job ID.
	 * @param int $seconds How long an item may stay "processing".
	 * @return int Items recovered.
	 */
	public function recover_stale( int $job_id, int $seconds ): int {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $seconds );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}reelas_image_renamer_bulk_items SET status = 'pending' WHERE job_id = %d AND status = 'processing' AND updated_at < %s", $job_id, $cutoff ) );
	}

	/**
	 * Give unfinished claimed items back to the queue (the batch ran out of time).
	 *
	 * @param int[] $item_ids Item IDs.
	 */
	public function release( array $item_ids ): void {
		global $wpdb;

		if ( array() === $item_ids ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}reelas_image_renamer_bulk_items SET status = 'pending' WHERE id IN ( " . implode( ', ', array_fill( 0, count( $item_ids ), '%d' ) ) . ' )', array_map( 'intval', $item_ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders are assembled above.
	}

	/**
	 * Record an item's outcome.
	 *
	 * @param int    $item_id Item ID.
	 * @param string $status  done, failed or skipped.
	 * @param string $message Short explanation shown to the user.
	 */
	public function mark( int $item_id, string $status, string $message ): void {
		global $wpdb;

		$wpdb->update(
			Installer::items_table(),
			array(
				'status'     => $status,
				'message'    => $message,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $item_id )
		);
	}

	/**
	 * Mark everything still pending as skipped (used when a job is cancelled).
	 *
	 * @param int $job_id Job ID.
	 */
	public function skip_pending( int $job_id ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}reelas_image_renamer_bulk_items SET status = 'skipped', message = %s WHERE job_id = %d AND status = 'pending'", __( 'Cancelled.', 'reelas-image-renamer' ), $job_id ) );
	}

	/**
	 * Items with problems (or all), for display.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $status Status to list.
	 * @param int    $limit  Max rows.
	 * @return object[]
	 */
	public function items( int $job_id, string $status, int $limit = 100 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_bulk_items WHERE job_id = %d AND status = %s ORDER BY id ASC LIMIT %d", $job_id, $status, $limit ) );
		return is_array( $rows ) ? $rows : array();
	}
}
