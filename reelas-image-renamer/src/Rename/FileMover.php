<?php
/**
 * Moves files through the WordPress filesystem API, all-or-nothing.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Rename;

/**
 * Renames a batch of files; if any move fails, the moves already done are reverted.
 */
class FileMover {

	/**
	 * Moves completed in the current batch, as [from, to] absolute paths.
	 *
	 * @var array<int,array{0:string,1:string}>
	 */
	private $done = array();

	/**
	 * Prepare the filesystem API.
	 *
	 * @return string|null Error message, or null when ready. Only direct file access is supported.
	 */
	public function prepare(): ?string {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( 'direct' !== get_filesystem_method() ) {
			return __( 'This site needs FTP or SSH credentials to change files, which Reelas Image Renamer does not support. Nothing was changed.', 'reelas-image-renamer' );
		}

		if ( ! WP_Filesystem() ) {
			return __( 'WordPress could not get access to the file system. Nothing was changed.', 'reelas-image-renamer' );
		}

		return null;
	}

	/**
	 * Move many files. Rolls back on the first failure.
	 *
	 * @param array<int,array{0:string,1:string}> $pairs [from, to] absolute paths.
	 * @return string|null Error message, or null on success.
	 */
	public function move_all( array $pairs ): ?string {
		$this->done = array();

		foreach ( $pairs as $pair ) {
			if ( ! $this->move_one( $pair[0], $pair[1] ) ) {
				$this->revert();
				/* translators: %s: file name */
				return sprintf( __( 'Could not rename %s. Everything was put back.', 'reelas-image-renamer' ), wp_basename( $pair[0] ) );
			}
		}

		return null;
	}

	/**
	 * Undo the moves done by the last move_all() call.
	 */
	public function revert(): void {
		foreach ( array_reverse( $this->done ) as $pair ) {
			$this->raw_move( $pair[1], $pair[0] );
		}
		$this->done = array();
	}

	/**
	 * Move one file, using a temporary name for case-only renames on case-insensitive disks.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	protected function move_one( string $from, string $to ): bool {
		if ( $from !== $to && strtolower( $from ) === strtolower( $to ) ) {
			$tmp = $from . '.reelas-image-renamer-tmp';
			if ( ! $this->raw_move( $from, $tmp ) ) {
				return false;
			}
			if ( ! $this->raw_move( $tmp, $to ) ) {
				$this->raw_move( $tmp, $from );
				return false;
			}
		} elseif ( ! $this->raw_move( $from, $to ) ) {
			return false;
		}

		$this->done[] = array( $from, $to );
		return true;
	}

	/**
	 * Single move without overwriting.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	protected function raw_move( string $from, string $to ): bool {
		global $wp_filesystem;

		return (bool) $wp_filesystem->move( $from, $to, false );
	}
}
