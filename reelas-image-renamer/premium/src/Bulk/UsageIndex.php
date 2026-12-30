<?php
/**
 * Counts, in one pass over the database, how many places use each image.
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A single read-only scan of posts, post meta and options in id order.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only table and column names are interpolated; values are prepared.

namespace ReelasImageRenamer\Premium\Bulk;

/**
 * The dry-run preview shows "used in N places" for every file. Asking the database once per file
 * would mean thousands of full scans, so this reads each candidate row once and counts the file
 * stems it mentions. The figure is an estimate for the preview; the rename itself is exact.
 */
final class UsageIndex {

	const BATCH = 200;

	/**
	 * Image file names inside any stored value (plain, JSON-escaped or URL-encoded paths).
	 */
	const FILE_PATTERN = '~(?:/|\\\\/|%2F)([^/\\\\\s"\'<>?&%)]+?)\.(?:jpe?g|png|gif|webp|avif|svg|bmp|tiff?)(?![A-Za-z0-9])~i';

	/**
	 * Count rows per attachment.
	 *
	 * @param array<string,int[]> $stems Current file stem => attachment IDs that use that stem.
	 * @return array<int,int> Attachment ID => number of rows that mention it.
	 */
	public function count( array $stems ): array {
		global $wpdb;

		$counts = array();
		if ( array() === $stems ) {
			return $counts;
		}

		$like = '%' . $wpdb->esc_like( 'uploads' ) . '%';

		$tables = array(
			array( $wpdb->posts, 'ID', array( 'post_content', 'post_excerpt', 'post_content_filtered' ), '' ),
			array( $wpdb->postmeta, 'meta_id', array( 'meta_value' ), "AND meta_key NOT IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' )" ),
			array( $wpdb->options, 'option_id', array( 'option_value' ), "AND option_name NOT LIKE 'reelas-image-renamer\\_%'" ),
		);

		foreach ( $tables as list( $table, $pk, $columns, $extra ) ) {
			$conditions = array();
			$args       = array( 0 );
			foreach ( $columns as $column ) {
				$conditions[] = "{$column} LIKE %s";
				$args[]       = $like;
			}
			$args[] = self::BATCH;
			$select = implode( ', ', array_merge( array( $pk ), $columns ) );
			$where  = '( ' . implode( ' OR ', $conditions ) . ' )';

			$last     = 0;
			$has_more = true;
			while ( $has_more ) {
				$args[0] = $last;
				$rows    = $wpdb->get_results(
					$wpdb->prepare( "SELECT {$select} FROM {$table} WHERE {$pk} > %d AND {$where} {$extra} ORDER BY {$pk} ASC LIMIT %d", $args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names are fixed above.
					ARRAY_A
				);
				if ( ! is_array( $rows ) ) {
					break;
				}

				foreach ( $rows as $row ) {
					$last = (int) $row[ $pk ];
					$this->tally( $row, $columns, $stems, $counts );
				}
				$has_more = count( $rows ) === self::BATCH;
			}
		}//end foreach

		return $counts;
	}

	/**
	 * The stem a stored file name belongs to: without extensions, size suffix, -scaled or @2x.
	 *
	 * @param string $name File name without its final extension.
	 * @return string
	 */
	public function stem_of( string $name ): string {
		$name = (string) preg_replace( '/\.(?:jpe?g|png|gif|webp|avif|svg|bmp|tiff?)$/i', '', $name );
		$name = (string) preg_replace( '/@2x$/', '', $name );
		$name = (string) preg_replace( '/-(?:scaled|\d+x\d+)$/', '', $name );
		return $name;
	}

	/**
	 * Add one row's mentions to the counters.
	 *
	 * @param array<string,mixed> $row     Row.
	 * @param string[]            $columns Value columns.
	 * @param array<string,int[]> $stems   Stem => attachment IDs.
	 * @param array<int,int>      $counts  Counters (by reference).
	 */
	private function tally( array $row, array $columns, array $stems, array &$counts ): void {
		$seen = array();
		foreach ( $columns as $column ) {
			$value = (string) $row[ $column ];
			if ( '' === $value || 1 > preg_match_all( self::FILE_PATTERN, $value, $matches ) ) {
				continue;
			}
			foreach ( $matches[1] as $name ) {
				$stem = $this->stem_of( rawurldecode( (string) $name ) );
				if ( isset( $stems[ $stem ] ) ) {
					foreach ( $stems[ $stem ] as $id ) {
						$seen[ $id ] = true;
					}
				}
			}
		}

		foreach ( array_keys( $seen ) as $id ) {
			$counts[ $id ] = ( $counts[ $id ] ?? 0 ) + 1;
		}
	}
}
