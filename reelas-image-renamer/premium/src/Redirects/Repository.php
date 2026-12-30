<?php
/**
 * Stores and looks up 301 redirects from old file URLs to new ones (FR-7).
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; there is no WordPress API for it. Lookups run only on 404 requests under the uploads path.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated; all values are prepared.

namespace ReelasImageRenamer\Premium\Redirects;

use ReelasImageRenamer\Premium\Db\Installer;

/**
 * Data access for reelas_image_renamer_redirects.
 */
class Repository {

	const MAX_HOPS = 5;

	/**
	 * Record redirects for one rename.
	 *
	 * @param array<string,string> $paths  Old URL path => new URL path (for example "/wp-content/uploads/2026/11/a.jpg").
	 * @param int                  $log_id Log row the redirects belong to, so undo can remove them.
	 * @return int Rows added.
	 */
	public function add_many( array $paths, int $log_id ): int {
		global $wpdb;

		$added = 0;
		foreach ( $paths as $old => $new ) {
			$ok = $wpdb->insert(
				Installer::redirects_table(),
				array(
					'old_path_hash' => md5( $old ),
					'old_path'      => $old,
					'new_path'      => $new,
					'log_id'        => $log_id,
					'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			if ( $ok ) {
				++$added;
			}
		}
		return $added;
	}

	/**
	 * Remove the redirects created by a rename (used by undo).
	 *
	 * @param int $log_id Log row ID.
	 * @return int Rows removed.
	 */
	public function remove_by_log( int $log_id ): int {
		global $wpdb;

		return (int) $wpdb->delete( Installer::redirects_table(), array( 'log_id' => $log_id ) );
	}

	/**
	 * Remove the redirects for one old path.
	 *
	 * @param string $path Old URL path.
	 * @return int Rows removed.
	 */
	public function remove_by_path( string $path ): int {
		global $wpdb;

		return (int) $wpdb->delete( Installer::redirects_table(), array( 'old_path_hash' => md5( $path ) ) );
	}

	/**
	 * Where a requested path should go, following chains (A to B to C) up to a safe limit.
	 *
	 * @param string $path Requested URL path, percent-decoded.
	 * @return string|null Final path, or null when there is no redirect.
	 */
	public function resolve( string $path ): ?string {
		$seen    = array( $path => true );
		$current = $path;

		for ( $hop = 0; $hop < self::MAX_HOPS; $hop++ ) {
			$next = $this->lookup( $current );
			if ( null === $next ) {
				break;
			}
			if ( isset( $seen[ $next ] ) ) {
				// A loop (A to B to A) would bounce the visitor forever, so redirect nowhere.
				return null;
			}
			$seen[ $next ] = true;
			$current       = $next;
		}

		return $current === $path ? null : $current;
	}

	/**
	 * Number of stored redirects.
	 *
	 * @return int
	 */
	public function count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}reelas_image_renamer_redirects" );
	}

	/**
	 * Newest redirect for a path.
	 *
	 * @param string $path Percent-decoded URL path.
	 * @return string|null
	 */
	private function lookup( string $path ): ?string {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT new_path FROM {$wpdb->prefix}reelas_image_renamer_redirects WHERE old_path_hash = %s AND old_path = %s ORDER BY id DESC LIMIT 1",
				md5( $path ),
				$path
			)
		);

		return is_object( $row ) ? (string) $row->new_path : null;
	}
}
