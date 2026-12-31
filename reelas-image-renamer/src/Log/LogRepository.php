<?php
/**
 * Reads and writes the rename log.
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The log is a custom table; there is no WordPress API for it.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated; all values are prepared.

namespace ReelasImageRenamer\Log;

/**
 * Data access for reelas_image_renamer_log.
 */
class LogRepository {

	/**
	 * Insert a log row.
	 *
	 * @param array<string,mixed> $data Columns: attachment_id, old_name, new_name, old_stem, new_stem, old_urls (list), new_urls (list), refs_changed, batch_id.
	 * @return int New row ID, or 0 on failure.
	 */
	public function insert( array $data ): int {
		global $wpdb;

		$ok = $wpdb->insert(
			Installer::table(),
			array(
				'attachment_id' => (int) $data['attachment_id'],
				'old_name'      => (string) $data['old_name'],
				'new_name'      => (string) $data['new_name'],
				'old_stem'      => (string) $data['old_stem'],
				'new_stem'      => (string) $data['new_stem'],
				'old_urls'      => (string) wp_json_encode( array_values( (array) $data['old_urls'] ) ),
				'new_urls'      => (string) wp_json_encode( array_values( (array) $data['new_urls'] ) ),
				'refs_changed'  => (int) ( $data['refs_changed'] ?? 0 ),
				'batch_id'      => (string) ( $data['batch_id'] ?? '' ),
				'status'        => (string) ( $data['status'] ?? 'done' ),
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Mark a pending row as done.
	 *
	 * @param int $id           Row ID.
	 * @param int $refs_changed Number of places updated.
	 * @return bool
	 */
	public function complete( int $id, int $refs_changed ): bool {
		global $wpdb;

		return false !== $wpdb->update(
			Installer::table(),
			array(
				'status'       => 'done',
				'refs_changed' => $refs_changed,
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Remove a row (used when a rename was rolled back before it finished).
	 *
	 * @param int $id Row ID.
	 */
	public function delete( int $id ): void {
		global $wpdb;

		$wpdb->delete( Installer::table(), array( 'id' => $id ) );
	}

	/**
	 * The unfinished rename of an attachment, if a worker died in the middle of one.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return object|null
	 */
	public function pending_for( int $attachment_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_log WHERE attachment_id = %d AND status = 'pending' ORDER BY id DESC LIMIT 1", $attachment_id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Fetch one row.
	 *
	 * @param int $id Row ID.
	 * @return object|null
	 */
	public function get( int $id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_log WHERE id = %d", $id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Change a row's status.
	 *
	 * @param int    $id     Row ID.
	 * @param string $status New status (done, undone).
	 * @return bool
	 */
	public function set_status( int $id, string $status ): bool {
		global $wpdb;

		return false !== $wpdb->update( Installer::table(), array( 'status' => $status ), array( 'id' => $id ) );
	}

	/**
	 * Latest rows first.
	 *
	 * @param int $limit  Max rows.
	 * @param int $offset Offset.
	 * @return object[]
	 */
	public function recent( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_log ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Rows written by one batch, newest first (so an undo unwinds in reverse order).
	 *
	 * @param string $batch_id Batch identifier.
	 * @param string $status   Only rows with this status.
	 * @return object[]
	 */
	public function by_batch( string $batch_id, string $status = 'done' ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_log WHERE batch_id = %s AND status = %s ORDER BY id DESC", $batch_id, $status ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete rows older than the retention period. Undo is no longer possible for them.
	 *
	 * @param int $days Retention in days.
	 * @return int Rows deleted.
	 */
	public function prune( int $days ): int {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$count  = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}reelas_image_renamer_log WHERE created_at < %s", $cutoff ) );
		return (int) $count;
	}
}
