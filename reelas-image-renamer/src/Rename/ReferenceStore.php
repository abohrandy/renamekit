<?php
/**
 * Finds and rewrites references to uploads in posts, post meta and options.
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reference replacement needs row-level reads and writes that the WordPress API cannot do for arbitrary meta and options. Caches are cleared explicitly below.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only table names, column names and fixed fragments are interpolated; every value goes through $wpdb->prepare().

namespace ReelasImageRenamer\Rename;

use RuntimeException;

/**
 * Candidate rows are found with a LIKE query on the old file stem, then each value is
 * rewritten by StringReplacer (serialized-safe). Original values are journaled so a
 * failed run can be rolled back exactly.
 */
class ReferenceStore {

	const BATCH = 50;

	/**
	 * Rows changed so far in apply mode.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $journal = array();

	/**
	 * Scan (or apply) replacements across posts, post meta and options.
	 *
	 * @param StringReplacer      $replacer Replacer.
	 * @param string[]            $stems    File stems used to find candidate rows.
	 * @param bool                $apply    True to write changes, false for a dry run.
	 * @param array<string,mixed> $args     exclude_attachment_id: attachment whose own file meta is handled elsewhere.
	 * @return array{posts:int,postmeta:int,options:int,replacements:int,post_ids:int[],unsafe:array<int,array<string,mixed>>}
	 * @throws RuntimeException When a database write fails (journaled changes are NOT rolled back automatically).
	 */
	public function process( StringReplacer $replacer, array $stems, bool $apply, array $args = array() ): array {
		global $wpdb;

		$result = array(
			'posts'        => 0,
			'postmeta'     => 0,
			'options'      => 0,
			'replacements' => 0,
			'post_ids'     => array(),
			'unsafe'       => array(),
		);

		if ( $replacer->is_empty() ) {
			return $result;
		}

		$patterns = array();
		foreach ( array_unique( $stems ) as $stem ) {
			foreach ( array_unique( array( $stem, rawurlencode( $stem ) ) ) as $variant ) {
				$patterns[] = '%' . $wpdb->esc_like( $variant ) . '%';
			}
		}

		$exclude_id = isset( $args['exclude_attachment_id'] ) ? (int) $args['exclude_attachment_id'] : 0;

		$this->scan_table(
			$replacer,
			$patterns,
			$apply,
			array(
				'table'   => $wpdb->posts,
				'pk'      => 'ID',
				'columns' => array( 'post_content', 'post_excerpt', 'post_content_filtered' ),
				'type'    => 'posts',
				'post_id' => 'ID',
			),
			'',
			array(),
			$result
		);

		$this->scan_table(
			$replacer,
			$patterns,
			$apply,
			array(
				'table'   => $wpdb->postmeta,
				'pk'      => 'meta_id',
				'columns' => array( 'meta_value' ),
				'type'    => 'postmeta',
				'post_id' => 'post_id',
				'extra'   => array( 'post_id', 'meta_key' ),
			),
			'NOT ( post_id = %d AND meta_key IN ( %s, %s, %s ) )',
			array( $exclude_id, '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ),
			$result
		);

		$this->scan_table(
			$replacer,
			$patterns,
			$apply,
			array(
				'table'   => $wpdb->options,
				'pk'      => 'option_id',
				'columns' => array( 'option_value' ),
				'type'    => 'options',
				'extra'   => array( 'option_name' ),
			),
			'option_name NOT LIKE %s',
			array( $wpdb->esc_like( 'reelas_image_renamer_' ) . '%' ),
			$result
		);

		if ( $apply && $result['options'] > 0 ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}

		$result['post_ids'] = array_values( array_unique( $result['post_ids'] ) );
		return $result;
	}

	/**
	 * Restore every row changed by process( ..., true ) to its original value.
	 */
	public function rollback(): void {
		global $wpdb;

		foreach ( array_reverse( $this->journal ) as $entry ) {
			$wpdb->update( $entry['table'], $entry['orig'], array( $entry['pk'] => $entry['id'] ) );
			$this->clear_caches( $entry );
		}
		$this->journal = array();
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Forget the journal after a successful run.
	 */
	public function commit(): void {
		$this->journal = array();
	}

	/**
	 * Scan one table in id-ordered batches.
	 *
	 * @param StringReplacer      $replacer    Replacer.
	 * @param string[]            $patterns    LIKE patterns.
	 * @param bool                $apply       Write changes.
	 * @param array<string,mixed> $spec        Table spec.
	 * @param string              $extra_where Extra WHERE fragment with %d / %s placeholders.
	 * @param array<int,mixed>    $extra_args  Values for the extra WHERE fragment.
	 * @param array<string,mixed> $result      Result accumulator.
	 * @throws RuntimeException When a write fails.
	 */
	private function scan_table( StringReplacer $replacer, array $patterns, bool $apply, array $spec, string $extra_where, array $extra_args, array &$result ): void {
		global $wpdb;

		$table   = $spec['table'];
		$pk      = $spec['pk'];
		$columns = $spec['columns'];
		$select  = implode( ', ', array_merge( array( $pk ), $columns, $spec['extra'] ?? array() ) );

		$likes     = array();
		$like_args = array();
		foreach ( $columns as $column ) {
			foreach ( $patterns as $pattern ) {
				$likes[]     = "{$column} LIKE %s";
				$like_args[] = $pattern;
			}
		}
		$where = '( ' . implode( ' OR ', $likes ) . ' )';
		if ( '' !== $extra_where ) {
			$where .= ' AND ' . $extra_where;
		}

		$last     = 0;
		$has_more = true;
		while ( $has_more ) {
			// Table and column names come from the fixed specs in process(); every value is a prepared placeholder.
			$sql  = "SELECT {$select} FROM {$table} WHERE {$pk} > %d AND {$where} ORDER BY {$pk} ASC LIMIT %d";
			$rows = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- See comment above.
				$wpdb->prepare( $sql, array_merge( array( $last ), $like_args, $extra_args, array( self::BATCH ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are assembled above.
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$last = (int) $row[ $pk ];
				$this->handle_row( $replacer, $apply, $spec, $row, $result );
			}

			$has_more = count( $rows ) === self::BATCH;
		}
	}

	/**
	 * Rewrite one row.
	 *
	 * @param StringReplacer      $replacer Replacer.
	 * @param bool                $apply    Write changes.
	 * @param array<string,mixed> $spec     Table spec.
	 * @param array<string,mixed> $row      Row.
	 * @param array<string,mixed> $result   Result accumulator.
	 * @throws RuntimeException When the write fails.
	 */
	private function handle_row( StringReplacer $replacer, bool $apply, array $spec, array $row, array &$result ): void {
		global $wpdb;

		$updates  = array();
		$original = array();

		foreach ( $spec['columns'] as $column ) {
			$value = $row[ $column ];
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}

			list( $new, $count, $unsafe ) = $replacer->apply( $value );

			if ( $unsafe ) {
				$result['unsafe'][] = array(
					'type'   => $spec['type'],
					'id'     => (int) $row[ $spec['pk'] ],
					'column' => $column,
					'key'    => $row['meta_key'] ?? ( $row['option_name'] ?? '' ),
				);
				continue;
			}

			if ( $count > 0 && $new !== $value ) {
				$updates[ $column ]      = $new;
				$original[ $column ]     = $value;
				$result['replacements'] += $count;
			}
		}//end foreach

		if ( array() === $updates ) {
			return;
		}

		++$result[ $spec['type'] ];
		if ( isset( $spec['post_id'] ) ) {
			$result['post_ids'][] = (int) $row[ $spec['post_id'] ];
		}

		if ( ! $apply ) {
			return;
		}

		$entry = array(
			'table' => $spec['table'],
			'pk'    => $spec['pk'],
			'id'    => (int) $row[ $spec['pk'] ],
			'orig'  => $original,
			'type'  => $spec['type'],
			'row'   => $row,
		);

		if ( false === $wpdb->update( $spec['table'], $updates, array( $spec['pk'] => $entry['id'] ) ) ) {
			throw new RuntimeException( esc_html( 'Database write failed for ' . $spec['type'] . ' #' . $entry['id'] ) );
		}

		$this->journal[] = $entry;
		$this->clear_caches( $entry );
	}

	/**
	 * Clear object caches for a changed row.
	 *
	 * @param array<string,mixed> $entry Journal entry.
	 */
	private function clear_caches( array $entry ): void {
		$row = $entry['row'];

		if ( 'posts' === $entry['type'] ) {
			clean_post_cache( (int) $row['ID'] );
		} elseif ( 'postmeta' === $entry['type'] ) {
			wp_cache_delete( (int) $row['post_id'], 'post_meta' );
		} elseif ( 'options' === $entry['type'] ) {
			wp_cache_delete( (string) $row['option_name'], 'options' );
		}
	}
}
