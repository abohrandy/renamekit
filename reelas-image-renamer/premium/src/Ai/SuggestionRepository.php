<?php
/**
 * Stored AI suggestions and their review state.
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; there is no WordPress API for it.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated; all values are prepared.

namespace ReelasImageRenamer\Premium\Ai;

use ReelasImageRenamer\Premium\Db\Installer;

/**
 * Data access for reelas_image_renamer_suggestions. Status flow: requesting -> pending -> approved or rejected,
 * or requesting -> failed. A suggestion in "pending" has changed nothing about the file or its alt text.
 */
class SuggestionRepository {

	/**
	 * Write down a request before it is sent, so a retry can reuse the same id and never be charged twice.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $request_id    Request id.
	 * @param string $mode          alt, filename or both.
	 * @return int Row ID, or 0 on failure.
	 */
	public function insert_requesting( int $attachment_id, string $request_id, string $mode ): int {
		global $wpdb;

		$ok = $wpdb->insert(
			Installer::suggestions_table(),
			array(
				'attachment_id' => $attachment_id,
				'request_id'    => $request_id,
				'mode'          => $mode,
				'status'        => 'requesting',
				'candidates'    => '[]',
				'alt'           => '',
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Store what the service answered; the row becomes "pending" review.
	 *
	 * @param int      $id         Row ID.
	 * @param string[] $candidates File-name candidates.
	 * @param string   $alt        Alt text.
	 */
	public function set_result( int $id, array $candidates, string $alt ): void {
		global $wpdb;

		$wpdb->update(
			Installer::suggestions_table(),
			array(
				'status'     => 'pending',
				'candidates' => (string) wp_json_encode( array_values( $candidates ) ),
				'alt'        => $alt,
				'error'      => '',
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Mark a request as failed for good.
	 *
	 * @param int    $id      Row ID.
	 * @param string $message Short reason.
	 */
	public function set_failed( int $id, string $message ): void {
		global $wpdb;

		$wpdb->update(
			Installer::suggestions_table(),
			array(
				'status' => 'failed',
				'error'  => substr( $message, 0, 255 ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Record the review decision.
	 *
	 * @param int    $id     Row ID.
	 * @param string $status approved or rejected.
	 * @param string $chosen File name that was applied, if any.
	 * @return bool Whether a pending row was updated (false when it was already decided).
	 */
	public function decide( int $id, string $status, string $chosen = '' ): bool {
		global $wpdb;

		$updated = $wpdb->update(
			Installer::suggestions_table(),
			array(
				'status'      => $status,
				'chosen_name' => substr( $chosen, 0, 255 ),
				'decided_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'id'     => $id,
				'status' => 'pending',
			)
		);
		return 1 === (int) $updated;
	}

	/**
	 * Fetch one row.
	 *
	 * @param int $id Row ID.
	 * @return object|null
	 */
	public function get( int $id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_suggestions WHERE id = %d", $id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * The open (requesting or pending) suggestion for an attachment, if any.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return object|null
	 */
	public function find_open_for( int $attachment_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_suggestions WHERE attachment_id = %d AND status IN ( 'requesting', 'pending' ) ORDER BY id DESC LIMIT 1", $attachment_id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Suggestions waiting for review, newest first.
	 *
	 * @param int $limit  Max rows.
	 * @param int $offset Offset.
	 * @return object[]
	 */
	public function pending( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_suggestions WHERE status = 'pending' ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Number of rows per status.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		global $wpdb;

		$counts = array(
			'requesting' => 0,
			'pending'    => 0,
			'approved'   => 0,
			'rejected'   => 0,
			'failed'     => 0,
		);
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}reelas_image_renamer_suggestions GROUP BY status" ) as $row ) {
			$counts[ (string) $row->status ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * Latest rows of any status.
	 *
	 * @param int $limit Max rows.
	 * @return object[]
	 */
	public function recent( int $limit = 20 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reelas_image_renamer_suggestions ORDER BY id DESC LIMIT %d", $limit ) );
		return is_array( $rows ) ? $rows : array();
	}
}
