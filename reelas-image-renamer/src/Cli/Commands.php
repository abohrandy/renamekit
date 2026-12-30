<?php
/**
 * WP-CLI commands (FR-10).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Cli;

use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Rename\RenameService;
use WP_CLI;

/**
 * Rename media files and undo renames from the command line.
 */
final class Commands {

	/**
	 * Rename one media file and update every place that uses it.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID.
	 *
	 * <new-name>
	 * : New file name. The extension is kept.
	 *
	 * [--dry-run]
	 * : Show what would change without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp reelas-image-renamer rename 123 "golden sunset"
	 *     wp reelas-image-renamer rename 123 "golden sunset" --dry-run
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function rename( $args, $assoc_args ): void {
		$id      = (int) $args[0];
		$name    = (string) $args[1];
		$service = new RenameService();

		if ( isset( $assoc_args['dry-run'] ) ) {
			$plan = $service->plan( $id, $name );
			if ( ! $plan->ok() ) {
				WP_CLI::error( (string) reset( $plan->errors ) );
			}
			foreach ( $plan->map as $old => $new ) {
				WP_CLI::log( $old . '  ->  ' . $new );
			}
			foreach ( $plan->warnings as $warning ) {
				WP_CLI::warning( $warning );
			}
			WP_CLI::success(
				sprintf(
					'Dry run: %d files, %d posts, %d meta rows and %d options would change. Nothing was changed.',
					count( $plan->map ),
					$plan->refs['posts'],
					$plan->refs['postmeta'],
					$plan->refs['options']
				)
			);
			return;
		}//end if

		$result = $service->rename( $id, $name );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		foreach ( (array) $result['warnings'] as $warning ) {
			WP_CLI::warning( (string) $warning );
		}
		WP_CLI::success(
			sprintf(
				'Renamed %d files and updated %d places. Log entry %d (undo with: wp reelas-image-renamer undo %d).',
				$result['files'],
				$result['replacements'],
				$result['log_id'],
				$result['log_id']
			)
		);
	}

	/**
	 * Undo a rename.
	 *
	 * ## OPTIONS
	 *
	 * <log-id>
	 * : Log entry ID (see `wp reelas-image-renamer log`).
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function undo( $args ): void {
		$result = ( new RenameService() )->undo( (int) $args[0] );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Undone: %d files restored and %d places updated back.', $result['files'], $result['replacements'] ) );
	}

	/**
	 * List recent renames.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : How many entries to show.
	 * ---
	 * default: 20
	 * ---
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function log( $args, $assoc_args ): void {
		$rows = array();
		foreach ( ( new LogRepository() )->recent( max( 1, (int) ( $assoc_args['limit'] ?? 20 ) ) ) as $row ) {
			$rows[] = array(
				'id'            => (int) $row->id,
				'attachment_id' => (int) $row->attachment_id,
				'old_name'      => $row->old_name,
				'new_name'      => $row->new_name,
				'refs_changed'  => (int) $row->refs_changed,
				'status'        => $row->status,
				'created_at'    => $row->created_at,
			);
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'attachment_id', 'old_name', 'new_name', 'refs_changed', 'status', 'created_at' ) );
	}
}
