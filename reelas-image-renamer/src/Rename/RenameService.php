<?php
/**
 * Plans, performs and undoes attachment renames (FR-3, FR-4, FR-12).
 *
 * @package ReelasImageRenamer
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A single targeted uniqueness lookup on postmeta.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated.

namespace ReelasImageRenamer\Rename;

use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Naming\FilenameSanitizer;
use Throwable;
use WP_Error;
use WP_Post;

/**
 * Renames the original file and every generated size, the attachment metadata and every
 * reference in posts, post meta and options. Never touches the GUID.
 */
final class RenameService {

	const LOCK_PREFIX = 'reelas_image_renamer_lock_';
	const LOCK_TTL    = 300;

	/**
	 * File name sanitizer.
	 *
	 * @var FilenameSanitizer
	 */
	private $sanitizer;

	/**
	 * Reference scanner and rewriter.
	 *
	 * @var ReferenceStore
	 */
	private $store;

	/**
	 * Log repository.
	 *
	 * @var LogRepository
	 */
	private $log;

	/**
	 * Offload detector.
	 *
	 * @var OffloadDetector
	 */
	private $offload;

	/**
	 * File mover.
	 *
	 * @var FileMover
	 */
	private $mover;

	/**
	 * Metadata remapper.
	 *
	 * @var MetaRemapper
	 */
	private $remapper;

	/**
	 * Create the service. Collaborators can be replaced in tests.
	 *
	 * @param ReferenceStore|null  $store   Reference store.
	 * @param FileMover|null       $mover   File mover.
	 * @param LogRepository|null   $log     Log repository.
	 * @param OffloadDetector|null $offload Offload detector.
	 */
	public function __construct( ?ReferenceStore $store = null, ?FileMover $mover = null, ?LogRepository $log = null, ?OffloadDetector $offload = null ) {
		$this->sanitizer = new FilenameSanitizer();
		$this->store     = $store ?? new ReferenceStore();
		$this->mover     = $mover ?? new FileMover();
		$this->log       = $log ?? new LogRepository();
		$this->offload   = $offload ?? new OffloadDetector();
		$this->remapper  = new MetaRemapper();
	}

	/**
	 * The current stem of an attachment's file name (what the user sees and edits).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public function current_stem( int $attachment_id ): string {
		$rel  = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$meta = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) {
			return (string) pathinfo( (string) $meta['original_image'], PATHINFO_FILENAME );
		}
		return (string) pathinfo( $rel, PATHINFO_FILENAME );
	}

	/**
	 * Work out what a rename would do without changing anything (the dry run).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $new_name      Requested new name (extension optional).
	 * @return RenamePlan
	 */
	public function plan( int $attachment_id, string $new_name ): RenamePlan {
		global $wpdb;

		$plan                = new RenamePlan();
		$plan->attachment_id = $attachment_id;

		$post = get_post( $attachment_id );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return $plan->fail( 'not_attachment', __( 'That is not a media library file.', 'reelas-image-renamer' ) );
		}

		$offload = $this->offload->detect( $attachment_id );
		if ( null !== $offload ) {
			/* translators: %s: name of the offload plugin */
			return $plan->fail( 'offload_detected', sprintf( __( 'Renaming is turned off because media is offloaded by %s. Nothing was changed.', 'reelas-image-renamer' ), $offload ) );
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return $plan->fail( 'uploads_error', (string) $uploads['error'] );
		}
		$basedir = wp_normalize_path( (string) realpath( (string) $uploads['basedir'] ) );

		$rel = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $rel ) {
			return $plan->fail( 'no_file', __( 'This attachment has no file.', 'reelas-image-renamer' ) );
		}

		$real = realpath( $basedir . '/' . ltrim( $rel, '/' ) );
		if ( false === $real ) {
			return $plan->fail( 'missing_file', __( 'The file could not be found on disk, or it is outside the uploads folder. Nothing was changed.', 'reelas-image-renamer' ) );
		}
		$real = wp_normalize_path( $real );
		if ( 0 !== strpos( $real, $basedir . '/' ) ) {
			return $plan->fail( 'outside_uploads', __( 'This file is outside the uploads folder, so Reelas Image Renamer will not rename it. Nothing was changed.', 'reelas-image-renamer' ) );
		}

		$rel      = substr( $real, strlen( $basedir ) + 1 );
		$dir      = dirname( $rel );
		$dir      = '.' === $dir ? '' : $dir;
		$meta     = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		$meta     = is_array( $meta ) ? $meta : array();
		$backups  = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$backups  = is_array( $backups ) ? $backups : array();
		$old_stem = $this->current_stem( $attachment_id );
		$ext      = (string) pathinfo( $rel, PATHINFO_EXTENSION );

		$typed = trim( $new_name );
		if ( '' !== $ext && 0 === strcasecmp( (string) substr( $typed, -strlen( $ext ) - 1 ), '.' . $ext ) ) {
			$typed = (string) substr( $typed, 0, -strlen( $ext ) - 1 );
		}
		$new_stem = substr( $this->sanitizer->clean_base( $typed ), 0, 100 );

		if ( '' === $new_stem ) {
			return $plan->fail( 'invalid_name', __( 'Please enter a file name using letters or numbers.', 'reelas-image-renamer' ) );
		}
		if ( $new_stem === $old_stem ) {
			return $plan->fail( 'same_name', __( 'The file already has that name.', 'reelas-image-renamer' ) );
		}

		$plan->old_stem = $old_stem;
		$plan->new_stem = $new_stem;
		$plan->dir      = $dir;

		$files = $this->collect_files( $rel, $dir, $meta, $backups, $basedir, $old_stem );

		$old_lower = array();
		foreach ( $files as $file ) {
			$old_lower[ strtolower( $file ) ] = true;
		}

		foreach ( $files as $file ) {
			$base = basename( $file );
			$fdir = dirname( $file );
			$fdir = '.' === $fdir ? '' : $fdir;
			if ( 0 !== strpos( $base, $old_stem ) ) {
				/* translators: %s: file name */
				$plan->warnings[] = sprintf( __( 'Left as it is (name does not match): %s', 'reelas-image-renamer' ), $base );
				continue;
			}
			$plan->map[ $file ] = ( '' === $fdir ? '' : $fdir . '/' ) . $new_stem . substr( $base, strlen( $old_stem ) );
		}

		if ( ! isset( $plan->map[ $rel ] ) ) {
			return $plan->fail( 'unmapped_main', __( 'The main file name could not be matched. Nothing was changed.', 'reelas-image-renamer' ) );
		}

		foreach ( $plan->map as $old => $new ) {
			if ( file_exists( $basedir . '/' . $new ) && ! isset( $old_lower[ strtolower( $new ) ] ) ) {
				/* translators: %s: file name */
				return $plan->fail( 'collision', sprintf( __( 'A file named %s already exists. Choose a different name. Nothing was changed.', 'reelas-image-renamer' ), basename( $new ) ) );
			}
			if ( ! is_file( $basedir . '/' . $old ) ) {
				if ( $old === $rel ) {
					return $plan->fail( 'missing_file', __( 'The file could not be found on disk. Nothing was changed.', 'reelas-image-renamer' ) );
				}
				/* translators: %s: file name */
				$plan->warnings[] = sprintf( __( 'Not found on disk, only its record was renamed: %s', 'reelas-image-renamer' ), basename( $old ) );
			}
		}

		$taken = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1",
				$plan->map[ $rel ],
				$attachment_id
			)
		);
		if ( null !== $taken ) {
			return $plan->fail( 'collision_db', __( 'Another media item already uses that file name. Choose a different name. Nothing was changed.', 'reelas-image-renamer' ) );
		}

		if ( ! wp_is_writable( $basedir . ( '' === $dir ? '' : '/' . $dir ) ) ) {
			return $plan->fail( 'not_writable', __( 'The uploads folder is not writable. Nothing was changed.', 'reelas-image-renamer' ) );
		}

		$uploads_path = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		$exclude      = array( 'exclude_attachment_id' => $attachment_id );

		$plan->refs = $this->store->process( new StringReplacer( $plan->map, $uploads_path ), array( $old_stem ), false, $exclude );
		if ( array() !== $plan->refs['unsafe'] ) {
			$plan->warnings[] = __( 'Some stored data could not be read safely and will be left unchanged.', 'reelas-image-renamer' );
		}

		// If the new name is already referenced somewhere, undo could not tell the two apart.
		$reverse = $this->store->process( new StringReplacer( array_flip( $plan->map ), $uploads_path ), array( $new_stem ), false, $exclude );
		if ( $reverse['replacements'] > 0 ) {
			return $plan->fail( 'new_name_referenced', __( 'Content on this site already refers to a file with that name. Choose a different name. Nothing was changed.', 'reelas-image-renamer' ) );
		}

		return $plan;
	}

	/**
	 * Rename an attachment.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param string              $new_name      New name.
	 * @param array<string,mixed> $args          batch_id: optional batch identifier for the log.
	 * @return array<string,mixed>|WP_Error Result summary, or an error (nothing is left changed on error).
	 */
	public function rename( int $attachment_id, string $new_name, array $args = array() ) {
		// A worker that died in the middle of an earlier rename of this file is finished first.
		$unfinished = $this->recover_pending( $attachment_id );
		if ( null !== $unfinished ) {
			return $unfinished;
		}

		$plan = $this->plan( $attachment_id, $new_name );
		if ( ! $plan->ok() ) {
			return $plan->to_error();
		}

		if ( ! $this->acquire_lock( $attachment_id ) ) {
			return new WP_Error( 'locked', __( 'This file is already being renamed. Try again in a moment.', 'reelas-image-renamer' ) );
		}

		try {
			return $this->perform( $plan, $args );
		} finally {
			$this->release_lock( $attachment_id );
		}
	}

	/**
	 * Undo a logged rename. Only Reelas Image Renamer's own replacements are reversed, so edits made to
	 * posts after the rename are kept.
	 *
	 * @param int $log_id Log row ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function undo( int $log_id ) {
		$row = $this->log->get( $log_id );
		if ( null === $row ) {
			return new WP_Error( 'log_not_found', __( 'That log entry no longer exists. It may have expired.', 'reelas-image-renamer' ) );
		}
		if ( 'pending' === $row->status ) {
			return new WP_Error( 'unfinished', __( 'This rename did not finish. It will be completed automatically; then it can be undone.', 'reelas-image-renamer' ) );
		}
		if ( 'done' !== $row->status ) {
			return new WP_Error( 'not_undoable', __( 'This rename was already undone.', 'reelas-image-renamer' ) );
		}

		$attachment_id = (int) $row->attachment_id;
		if ( ! get_post( $attachment_id ) instanceof WP_Post ) {
			return new WP_Error( 'attachment_gone', __( 'The media item no longer exists, so the rename cannot be undone.', 'reelas-image-renamer' ) );
		}

		$offload = $this->offload->detect( $attachment_id );
		if ( null !== $offload ) {
			/* translators: %s: name of the offload plugin */
			return new WP_Error( 'offload_detected', sprintf( __( 'Undo is turned off because media is offloaded by %s.', 'reelas-image-renamer' ), $offload ) );
		}

		$old = json_decode( (string) $row->old_urls, true );
		$new = json_decode( (string) $row->new_urls, true );
		if ( ! is_array( $old ) || ! is_array( $new ) || count( $old ) !== count( $new ) || array() === $old ) {
			return new WP_Error( 'log_corrupt', __( 'The log entry is damaged and cannot be undone.', 'reelas-image-renamer' ) );
		}
		$forward = array_combine( $old, $new );
		$reverse = array_combine( $new, $old );

		$uploads = wp_upload_dir();
		$basedir = wp_normalize_path( (string) realpath( (string) $uploads['basedir'] ) );

		if ( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) !== $new[0] ) {
			return new WP_Error( 'changed_since', __( 'This file was changed after the rename, so it cannot be undone automatically.', 'reelas-image-renamer' ) );
		}

		$new_lower = array_change_key_case( array_flip( $new ), CASE_LOWER );
		foreach ( $reverse as $from => $to ) {
			if ( $from === $new[0] && ! file_exists( $basedir . '/' . $from ) ) {
				return new WP_Error( 'missing_file', __( 'The renamed file is missing, so the rename cannot be undone.', 'reelas-image-renamer' ) );
			}
			if ( file_exists( $basedir . '/' . $to ) && ! isset( $new_lower[ strtolower( $to ) ] ) ) {
				return new WP_Error( 'conflict', __( 'A file with the original name exists again, so the rename cannot be undone.', 'reelas-image-renamer' ) );
			}
		}

		if ( ! $this->acquire_lock( $attachment_id ) ) {
			return new WP_Error( 'locked', __( 'This file is busy. Try again in a moment.', 'reelas-image-renamer' ) );
		}

		try {
			return $this->perform_undo( $row, $forward, $reverse, $basedir, (string) $uploads['baseurl'] );
		} finally {
			$this->release_lock( $attachment_id );
		}
	}

	/**
	 * Move files, update metadata and references, and write the log.
	 *
	 * @param RenamePlan          $plan Plan.
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>|WP_Error
	 */
	private function perform( RenamePlan $plan, array $args ) {
		$uploads = wp_upload_dir();
		$basedir = wp_normalize_path( (string) realpath( (string) $uploads['basedir'] ) );
		$id      = $plan->attachment_id;
		$main    = (string) array_key_first( $plan->map );

		$prepare_error = $this->mover->prepare();
		if ( null !== $prepare_error ) {
			return new WP_Error( 'filesystem', $prepare_error );
		}

		// Write-ahead: record exactly what is about to happen BEFORE touching anything. If the process is
		// killed at any later point, this "pending" row is enough to finish the rename (see complete_pending()).
		$log_id = $this->log->insert(
			array(
				'attachment_id' => $id,
				'old_name'      => basename( $main ),
				'new_name'      => basename( $plan->map[ $main ] ),
				'old_stem'      => $plan->old_stem,
				'new_stem'      => $plan->new_stem,
				'old_urls'      => array_keys( $plan->map ),
				'new_urls'      => array_values( $plan->map ),
				'refs_changed'  => 0,
				'batch_id'      => (string) ( $args['batch_id'] ?? '' ),
				'status'        => 'pending',
			)
		);
		if ( 0 === $log_id ) {
			return new WP_Error( 'log_failed', __( 'The rename could not be recorded, so nothing was changed.', 'reelas-image-renamer' ) );
		}

		$pairs = array();
		foreach ( $plan->map as $old => $new ) {
			if ( is_file( $basedir . '/' . $old ) ) {
				$pairs[] = array( $basedir . '/' . $old, $basedir . '/' . $new );
			}
		}

		$move_error = $this->mover->move_all( $pairs );
		if ( null !== $move_error ) {
			$this->log->delete( $log_id );
			return new WP_Error( 'move_failed', $move_error );
		}

		$before  = $this->snapshot_meta( $id );
		$failure = null;
		$refs    = array( 'replacements' => 0 );

		try {
			$uploads_path = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
			$refs         = $this->store->process( new StringReplacer( $plan->map, $uploads_path ), array( $plan->old_stem ), true, array( 'exclude_attachment_id' => $id ) );

			$this->write_meta( $id, $plan->map, $plan->dir );

			if ( ! $this->log->complete( $log_id, (int) $refs['replacements'] ) ) {
				$failure = 'Could not finish the log entry.';
			}
		} catch ( Throwable $e ) {
			$failure = $e->getMessage();
		}//end try

		if ( null !== $failure ) {
			return $this->abort( $id, $before, 'rename_failed', __( 'Something went wrong, so everything was put back. Nothing was changed.', 'reelas-image-renamer' ), $failure, $log_id );
		}

		$this->store->commit();
		CacheFlusher::flush( $id );

		/**
		 * Fires after an attachment was renamed.
		 *
		 * @param int         $id     Attachment ID.
		 * @param RenamePlan  $plan   The plan that was carried out.
		 * @param int         $log_id Log row ID.
		 */
		do_action( 'reelas_image_renamer_renamed', $id, $plan, $log_id );

		return array(
			'log_id'       => $log_id,
			'files'        => count( $plan->map ),
			'refs'         => $refs,
			'replacements' => $refs['replacements'],
			'new_stem'     => $plan->new_stem,
			'warnings'     => $plan->warnings,
		);
	}

	/**
	 * Reverse a logged rename.
	 *
	 * @param object               $row      Log row.
	 * @param array<string,string> $forward  Old path => new path.
	 * @param array<string,string> $reverse  New path => old path.
	 * @param string               $basedir  Normalised uploads base directory.
	 * @param string               $baseurl  Uploads base URL.
	 * @return array<string,mixed>|WP_Error
	 */
	private function perform_undo( object $row, array $forward, array $reverse, string $basedir, string $baseurl ) {
		$id  = (int) $row->attachment_id;
		$dir = dirname( (string) array_key_first( $forward ) );
		$dir = '.' === $dir ? '' : $dir;

		$prepare_error = $this->mover->prepare();
		if ( null !== $prepare_error ) {
			return new WP_Error( 'filesystem', $prepare_error );
		}

		$pairs = array();
		foreach ( $reverse as $from => $to ) {
			if ( is_file( $basedir . '/' . $from ) ) {
				$pairs[] = array( $basedir . '/' . $from, $basedir . '/' . $to );
			}
		}
		$move_error = $this->mover->move_all( $pairs );
		if ( null !== $move_error ) {
			return new WP_Error( 'move_failed', $move_error );
		}

		$before  = $this->snapshot_meta( $id );
		$failure = null;
		$refs    = array( 'replacements' => 0 );

		try {
			$uploads_path = (string) wp_parse_url( $baseurl, PHP_URL_PATH );
			$refs         = $this->store->process( new StringReplacer( $reverse, $uploads_path ), array( (string) $row->new_stem ), true, array( 'exclude_attachment_id' => $id ) );

			$this->write_meta( $id, $reverse, $dir );

			if ( ! $this->log->set_status( (int) $row->id, 'undone' ) ) {
				$failure = 'Could not update the log entry.';
			}
		} catch ( Throwable $e ) {
			$failure = $e->getMessage();
		}

		if ( null !== $failure ) {
			return $this->abort( $id, $before, 'undo_failed', __( 'Something went wrong, so nothing was changed.', 'reelas-image-renamer' ), $failure );
		}

		$this->store->commit();
		CacheFlusher::flush( $id );

		/**
		 * Fires after a rename was undone.
		 *
		 * @param int $id     Attachment ID.
		 * @param int $log_id Log row ID.
		 */
		do_action( 'reelas_image_renamer_undone', $id, (int) $row->id );

		return array(
			'files'        => count( $reverse ),
			'refs'         => $refs,
			'replacements' => $refs['replacements'],
		);
	}

	/**
	 * Put everything back after a failure: database rows, attachment meta and files.
	 *
	 * @param int                 $id      Attachment ID.
	 * @param array<string,mixed> $before  Meta snapshot taken before the change.
	 * @param string              $code    Error code.
	 * @param string              $message Message for the user.
	 * @param string              $detail  Technical detail for logs.
	 * @param int                 $log_id  Pending log row to remove (0 for none).
	 * @return WP_Error
	 */
	private function abort( int $id, array $before, string $code, string $message, string $detail, int $log_id = 0 ): WP_Error {
		$this->store->rollback();
		$this->restore_meta( $id, $before );
		$this->mover->revert();
		if ( $log_id > 0 ) {
			$this->log->delete( $log_id );
		}
		CacheFlusher::flush( $id );

		return new WP_Error( $code, $message, $detail );
	}

	/**
	 * Finish a rename that a dead worker left half done, if there is one for this attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return WP_Error|null An error when the unfinished rename could not be completed; null when there was none or it is now complete.
	 */
	public function recover_pending( int $attachment_id ): ?WP_Error {
		$pending = $this->log->pending_for( $attachment_id );
		if ( null === $pending ) {
			return null;
		}

		$result = $this->complete_pending( (int) $pending->id );
		return $result instanceof WP_Error ? $result : null;
	}

	/**
	 * Carry a pending (unfinished) rename through to the end. Every step is safe to repeat, so this
	 * works wherever the earlier attempt stopped: before any file moved, after the files, after the
	 * links, or just before the log entry was marked done.
	 *
	 * @param int $log_id Pending log row.
	 * @return array<string,mixed>|WP_Error
	 */
	public function complete_pending( int $log_id ) {
		$row = $this->log->get( $log_id );
		if ( null === $row || 'pending' !== $row->status ) {
			return new WP_Error( 'not_pending', __( 'That rename is not waiting to be finished.', 'reelas-image-renamer' ) );
		}

		$id = (int) $row->attachment_id;
		if ( ! get_post( $id ) instanceof WP_Post ) {
			$this->log->delete( $log_id );
			return new WP_Error( 'attachment_gone', __( 'The media item no longer exists.', 'reelas-image-renamer' ) );
		}

		if ( ! $this->acquire_lock( $id ) ) {
			return new WP_Error( 'locked', __( 'This file is being renamed right now. Try again in a moment.', 'reelas-image-renamer' ) );
		}

		try {
			return $this->finish_pending( $row );
		} finally {
			$this->release_lock( $id );
		}
	}

	/**
	 * The repeatable steps of a rename, driven by the pending log row.
	 *
	 * @param object $row Pending log row.
	 * @return array<string,mixed>|WP_Error
	 */
	private function finish_pending( object $row ) {
		$old = json_decode( (string) $row->old_urls, true );
		$new = json_decode( (string) $row->new_urls, true );
		if ( ! is_array( $old ) || ! is_array( $new ) || count( $old ) !== count( $new ) || array() === $old ) {
			return new WP_Error( 'log_corrupt', __( 'The log entry is damaged and cannot be finished.', 'reelas-image-renamer' ) );
		}

		$map     = array_combine( $old, $new );
		$id      = (int) $row->attachment_id;
		$uploads = wp_upload_dir();
		$basedir = wp_normalize_path( (string) realpath( (string) $uploads['basedir'] ) );
		$dir     = dirname( (string) $old[0] );
		$dir     = '.' === $dir ? '' : $dir;

		$prepare_error = $this->mover->prepare();
		if ( null !== $prepare_error ) {
			return new WP_Error( 'filesystem', $prepare_error );
		}

		// Only files that have not moved yet.
		$pairs = array();
		foreach ( $map as $from => $to ) {
			if ( is_file( $basedir . '/' . $from ) && ! file_exists( $basedir . '/' . $to ) ) {
				$pairs[] = array( $basedir . '/' . $from, $basedir . '/' . $to );
			}
		}
		$move_error = $this->mover->move_all( $pairs );
		if ( null !== $move_error ) {
			return new WP_Error( 'move_failed', $move_error );
		}

		$before  = $this->snapshot_meta( $id );
		$failure = null;
		$refs    = array( 'replacements' => 0 );

		try {
			$uploads_path = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
			// Links that were already rewritten no longer match, so repeating this only finishes the rest.
			$refs = $this->store->process( new StringReplacer( $map, $uploads_path ), array( (string) $row->old_stem ), true, array( 'exclude_attachment_id' => $id ) );
			$this->write_meta( $id, $map, $dir );

			if ( ! $this->log->complete( (int) $row->id, max( (int) $row->refs_changed, (int) $refs['replacements'] ) ) ) {
				$failure = 'Could not finish the log entry.';
			}
		} catch ( Throwable $e ) {
			$failure = $e->getMessage();
		}

		if ( null !== $failure ) {
			// Undo only what this attempt changed. The files stay where they are, and the row stays pending so a later attempt can try again.
			$this->store->rollback();
			$this->restore_meta( $id, $before );
			CacheFlusher::flush( $id );
			return new WP_Error( 'recover_failed', __( 'The unfinished rename could not be completed yet. It will be tried again.', 'reelas-image-renamer' ), $failure );
		}

		$this->store->commit();
		CacheFlusher::flush( $id );

		$plan                = new RenamePlan();
		$plan->attachment_id = $id;
		$plan->old_stem      = (string) $row->old_stem;
		$plan->new_stem      = (string) $row->new_stem;
		$plan->dir           = $dir;
		$plan->map           = $map;

		/** This action is documented in RenameService::perform(). */
		do_action( 'reelas_image_renamer_renamed', $id, $plan, (int) $row->id );

		return array(
			'log_id'       => (int) $row->id,
			'files'        => count( $map ),
			'refs'         => $refs,
			'replacements' => $refs['replacements'],
			'new_stem'     => (string) $row->new_stem,
			'warnings'     => array(),
		);
	}

	/**
	 * List every file that belongs to the attachment, main file first.
	 *
	 * @param string              $rel      Main file, uploads-relative.
	 * @param string              $dir      Folder of the main file.
	 * @param array<string,mixed> $meta     Attachment metadata.
	 * @param array<string,mixed> $backups  Backup sizes meta.
	 * @param string              $basedir  Uploads base directory.
	 * @param string              $old_stem Current stem.
	 * @return string[]
	 */
	private function collect_files( string $rel, string $dir, array $meta, array $backups, string $basedir, string $old_stem ): array {
		$prefix = '' === $dir ? '' : $dir . '/';
		$files  = array( $rel );

		if ( ! empty( $meta['original_image'] ) ) {
			$files[] = $prefix . $meta['original_image'];
		}
		$this->collect_from_array( $meta, $prefix, $files );
		$this->collect_from_array( $backups, $prefix, $files );

		$absdir = $basedir . ( '' === $dir ? '' : '/' . $dir );
		$list   = is_dir( $absdir ) ? scandir( $absdir ) : false;
		$list   = is_array( $list ) ? $list : array();

		// Thumbnails created by other plugins that are not in the metadata. They must have this image's own
		// extension: logo-150x150.png belongs to logo.png, not to logo.jpg.
		$main_ext = pathinfo( $rel, PATHINFO_EXTENSION );
		if ( '' !== $main_ext ) {
			$pattern = '/^' . preg_quote( $old_stem, '/' ) . '-\d+x\d+\.(?i:' . preg_quote( $main_ext, '/' ) . ')(?:\.(?:webp|avif))?$/';
			foreach ( $list as $entry ) {
				if ( 1 === preg_match( $pattern, $entry ) ) {
					$files[] = $prefix . $entry;
				}
			}
		}

		// Format sidecars (photo.jpg.webp, photo.webp, photo.avif) and retina copies (photo@2x.jpg).
		foreach ( $files as $file ) {
			$info = pathinfo( $file );
			$stem = ( '.' === $info['dirname'] ? '' : $info['dirname'] . '/' ) . $info['filename'];
			$ext  = $info['extension'] ?? '';

			// photo.jpg.webp and photo.jpg.avif carry the original extension, so they are always this image's.
			$cand = array( $file . '.webp', $file . '.avif' );

			// photo.webp and photo.avif could have been made from photo.jpg or from a photo.png beside it.
			// Move them only when no other image format with the same name is in the folder.
			if ( $this->is_modern_format( $ext ) || $this->bare_copy_is_unambiguous( $info['filename'], $ext, $list ) ) {
				$cand[] = $stem . '.webp';
				$cand[] = $stem . '.avif';
			}
			if ( '' !== $ext ) {
				$cand[] = $stem . '@2x.' . $ext;
			}
			foreach ( $cand as $candidate ) {
				if ( is_file( $basedir . '/' . $candidate ) ) {
					$files[] = $candidate;
				}
			}
		}//end foreach

		return array_values( array_unique( $files ) );
	}

	/**
	 * Whether an extension is a modern format that is normally a converted copy (WebP, AVIF).
	 *
	 * @param string $ext File extension.
	 * @return bool
	 */
	private function is_modern_format( string $ext ): bool {
		return in_array( strtolower( $ext ), array( 'webp', 'avif' ), true );
	}

	/**
	 * Whether a bare format copy such as "logo.webp" can only belong to the image "logo.<ext>".
	 *
	 * It cannot when another image format with the same name (logo.png beside logo.jpg) is in the folder.
	 *
	 * @param string   $name Image name without its extension.
	 * @param string   $ext  Extension of the image being renamed.
	 * @param string[] $names File names in the folder.
	 * @return bool
	 */
	private function bare_copy_is_unambiguous( string $name, string $ext, array $names ): bool {
		$own = strtolower( $ext );
		foreach ( $names as $entry ) {
			if ( 0 !== strpos( $entry, $name . '.' ) ) {
				continue;
			}
			$other = strtolower( substr( $entry, strlen( $name ) + 1 ) );
			if ( 1 !== preg_match( '/^[a-z0-9]+$/', $other ) || $other === $own || $this->is_modern_format( $other ) ) {
				continue;
			}
			return false;
		}
		return true;
	}

	/**
	 * Gather "file" entries anywhere in a metadata array.
	 *
	 * @param array<mixed,mixed> $data   Array to walk.
	 * @param string             $prefix Folder prefix for bare file names.
	 * @param string[]           $files  Collected files (by reference).
	 */
	private function collect_from_array( array $data, string $prefix, array &$files ): void {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$this->collect_from_array( $value, $prefix, $files );
			} elseif ( 'file' === $key && is_string( $value ) && '' !== $value && false === strpos( $value, '/' ) ) {
				$files[] = $prefix . $value;
			}
		}
	}

	/**
	 * Capture the file-related meta so it can be restored.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,mixed>
	 */
	private function snapshot_meta( int $id ): array {
		return array(
			'_wp_attached_file'           => get_post_meta( $id, '_wp_attached_file', true ),
			'_wp_attachment_metadata'     => get_post_meta( $id, '_wp_attachment_metadata', true ),
			'_wp_attachment_backup_sizes' => get_post_meta( $id, '_wp_attachment_backup_sizes', true ),
		);
	}

	/**
	 * Put file-related meta back.
	 *
	 * @param int                 $id       Attachment ID.
	 * @param array<string,mixed> $snapshot Snapshot from snapshot_meta().
	 */
	private function restore_meta( int $id, array $snapshot ): void {
		foreach ( $snapshot as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $id, $key );
			} else {
				// update_post_meta() unslashes its input, so slash first to keep backslashes intact.
				update_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Apply a path map to the attachment's own file meta.
	 *
	 * @param int                  $id  Attachment ID.
	 * @param array<string,string> $map Path map.
	 * @param string               $dir Folder of the main file.
	 */
	private function write_meta( int $id, array $map, string $dir ): void {
		$attached = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( isset( $map[ $attached ] ) ) {
			update_post_meta( $id, '_wp_attached_file', wp_slash( $map[ $attached ] ) );
		}

		foreach ( array( '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) as $key ) {
			$value = get_post_meta( $id, $key, true );
			if ( is_array( $value ) ) {
				update_post_meta( $id, $key, wp_slash( $this->remapper->remap( $value, $map, $dir ) ) );
			}
		}
	}

	/**
	 * Take the per-attachment lock. Stale locks expire.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private function acquire_lock( int $id ): bool {
		$name = self::LOCK_PREFIX . $id;
		if ( add_option( $name, (string) time(), '', false ) ) {
			return true;
		}

		/**
		 * Seconds before an attachment lock left by a dead worker is ignored.
		 *
		 * @param int $seconds Default 300.
		 */
		$ttl   = max( 5, (int) apply_filters( 'reelas_image_renamer_attachment_lock_ttl', self::LOCK_TTL ) );
		$taken = (int) get_option( $name, 0 );
		if ( $taken > 0 && ( time() - $taken ) > $ttl ) {
			delete_option( $name );
			return add_option( $name, (string) time(), '', false );
		}
		return false;
	}

	/**
	 * Release the per-attachment lock.
	 *
	 * @param int $id Attachment ID.
	 */
	private function release_lock( int $id ): void {
		delete_option( self::LOCK_PREFIX . $id );
	}
}
