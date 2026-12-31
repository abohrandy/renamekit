<?php
/**
 * Builds the dry-run preview for a bulk rename. Changes nothing.
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads attachment rows and their file path in one query per page.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only table names are interpolated; values are prepared.

namespace ReelasImageRenamer\Premium\Bulk;

use ReelasImageRenamer\Naming\NameBuilder;
use ReelasImageRenamer\Naming\NameQuality;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Settings\Settings;

/**
 * For every image in scope: the current name, the new name, conflicts and where it is used.
 */
class BulkPlanner {

	const PAGE = 500;

	/**
	 * Name builder.
	 *
	 * @var NameBuilder
	 */
	private $builder;

	/**
	 * Create the planner.
	 *
	 * @param NameBuilder|null $builder Name builder.
	 */
	public function __construct( ?NameBuilder $builder = null ) {
		$this->builder = $builder ?? new NameBuilder();
	}

	/**
	 * Build the preview.
	 *
	 * @param array<string,mixed> $args scope: needs_cleaning|all; pattern: name pattern; strip_prefixes: bool; month: YYYYMM; search: text.
	 * @return array{rows:array<int,array<string,mixed>>,counts:array<string,int>,truncated:bool} counts: ready (will be renamed), adjusted (of those, number added to avoid a clash), unchanged (already fine).
	 */
	public function preview( array $args ): array {
		$settings                   = Settings::get();
		$settings['pattern']        = (string) ( $args['pattern'] ?? '' );
		$settings['strip_prefixes'] = ! empty( $args['strip_prefixes'] );
		$scope                      = 'all' === ( $args['scope'] ?? '' ) ? 'all' : 'needs_cleaning';

		/**
		 * Most images one bulk run can cover.
		 *
		 * @param int $max Limit.
		 */
		$max = (int) apply_filters( 'reelas_image_renamer_bulk_max_items', 10000 );

		$service = new RenameService();
		$quality = new NameQuality();
		$basedir = wp_normalize_path( (string) realpath( (string) wp_upload_dir()['basedir'] ) );

		$rows      = array();
		$taken     = array();
		$stems     = array();
		$last      = 0;
		$truncated = false;
		$counts    = array(
			'ready'     => 0,
			'adjusted'  => 0,
			'unchanged' => 0,
		);

		while ( true ) {
			$page = $this->page( $last, $args );
			if ( array() === $page ) {
				break;
			}

			update_meta_cache( 'post', wp_list_pluck( $page, 'ID' ) );

			foreach ( $page as $item ) {
				$last = (int) $item['ID'];
				$id   = (int) $item['ID'];
				$file = (string) $item['file'];
				$stem = $service->current_stem( $id );

				if ( 'needs_cleaning' === $scope && null === $quality->issue( wp_basename( $file ) ) && '' === $settings['pattern'] ) {
					continue;
				}

				if ( count( $rows ) >= $max ) {
					$truncated = true;
					break 2;
				}

				$ext     = (string) pathinfo( $file, PATHINFO_EXTENSION );
				$context = Tokens::for_post( (int) $item['post_parent'], substr( (string) $item['post_date'], 0, 10 ) );
				$name    = $this->builder->build( $stem . ( '' === $ext ? '' : '.' . $ext ), $settings, $context );
				$new     = (string) pathinfo( $name, PATHINFO_FILENAME );
				$dir     = dirname( $file );
				$row     = array(
					'id'       => $id,
					'old_name' => wp_basename( $file ),
					'old_stem' => $stem,
					'new_stem' => $new,
					'new_name' => $this->new_main_name( wp_basename( $file ), $stem, $new ),
					'status'   => 'ready',
					'note'     => '',
					'uses'     => 0,
				);

				if ( $new === $stem || '' === $new ) {
					$row['status'] = 'unchanged';
					++$counts['unchanged'];
					$rows[] = $row;
					continue;
				}

				$unique = $this->make_unique( $new, $dir, $ext, $basedir, $taken );
				if ( $unique !== $new ) {
					$row['new_stem'] = $unique;
					$row['new_name'] = $this->new_main_name( wp_basename( $file ), $stem, $unique );
					$row['note']     = __( 'Name was taken, a number was added.', 'reelas-image-renamer' );
					++$counts['adjusted'];
				}
				$taken[ $dir . '/' . strtolower( $unique ) ] = true;

				++$counts['ready'];
				$stems[ $stem ][] = $id;
				$rows[]           = $row;
			}//end foreach

			if ( count( $page ) < self::PAGE ) {
				break;
			}
		}//end while

		$uses = ( new UsageIndex() )->count( $stems );
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['uses'] = (int) ( $uses[ $row['id'] ] ?? 0 );
		}

		return array(
			'rows'      => $rows,
			'counts'    => $counts,
			'truncated' => $truncated,
		);
	}

	/**
	 * One page of images with their file path, parent and date.
	 *
	 * @param int                 $after Last attachment ID already seen.
	 * @param array<string,mixed> $args  Filters: month, search.
	 * @return array<int,array<string,mixed>>
	 */
	private function page( int $after, array $args ): array {
		global $wpdb;

		$where  = "p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND p.ID > %d";
		$params = array( $after );

		$month = isset( $args['month'] ) ? preg_replace( '/\D/', '', (string) $args['month'] ) : '';
		if ( 6 === strlen( (string) $month ) ) {
			$where   .= ' AND YEAR(p.post_date) = %d AND MONTH(p.post_date) = %d';
			$params[] = (int) substr( (string) $month, 0, 4 );
			$params[] = (int) substr( (string) $month, 4, 2 );
		}

		$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' !== $search ) {
			$where   .= ' AND m.meta_value LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$params[] = self::PAGE;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT p.ID, p.post_parent, p.post_date, m.meta_value AS file FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file' WHERE {$where} ORDER BY p.ID ASC LIMIT %d", $params ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The WHERE clause is built from fixed fragments with placeholders.
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The new name of the main file, for display.
	 *
	 * @param string $old_base Current main file name.
	 * @param string $old_stem Current stem.
	 * @param string $new_stem New stem.
	 * @return string
	 */
	private function new_main_name( string $old_base, string $old_stem, string $new_stem ): string {
		return 0 === strpos( $old_base, $old_stem ) ? $new_stem . substr( $old_base, strlen( $old_stem ) ) : $new_stem;
	}

	/**
	 * Add -2, -3 ... until the name is free in this folder, among planned names and on disk.
	 *
	 * @param string             $stem    Wanted stem.
	 * @param string             $dir     Uploads-relative folder.
	 * @param string             $ext     Extension.
	 * @param string             $basedir Uploads base directory.
	 * @param array<string,bool> $taken   Planned "dir/stem" keys.
	 * @return string
	 */
	private function make_unique( string $stem, string $dir, string $ext, string $basedir, array $taken ): string {
		$candidate = $stem;
		$suffix    = 1;
		$folder    = '.' === $dir ? '' : $dir . '/';

		while (
			isset( $taken[ $dir . '/' . strtolower( $candidate ) ] )
			|| file_exists( $basedir . '/' . $folder . $candidate . '.' . $ext )
			|| file_exists( $basedir . '/' . $folder . $candidate . '-scaled.' . $ext )
		) {
			++$suffix;
			$candidate = $stem . '-' . $suffix;
			if ( $suffix > 99 ) {
				break;
			}
		}

		return $candidate;
	}
}
