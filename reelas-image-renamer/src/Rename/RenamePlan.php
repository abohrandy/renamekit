<?php
/**
 * The result of planning a rename: what would change, and why it might not be allowed.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Rename;

use WP_Error;

/**
 * Value object returned by RenameService::plan(). The plan has no side effects.
 */
final class RenamePlan {

	/**
	 * Attachment ID.
	 *
	 * @var int
	 */
	public $attachment_id = 0;

	/**
	 * Current file stem (without extension, size suffix or -scaled).
	 *
	 * @var string
	 */
	public $old_stem = '';

	/**
	 * Requested file stem.
	 *
	 * @var string
	 */
	public $new_stem = '';

	/**
	 * Uploads-relative folder of the main file.
	 *
	 * @var string
	 */
	public $dir = '';

	/**
	 * Old uploads-relative path => new path. The main file is always first.
	 *
	 * @var array<string,string>
	 */
	public $map = array();

	/**
	 * Blocking problems, code => message.
	 *
	 * @var array<string,string>
	 */
	public $errors = array();

	/**
	 * Non-blocking notes.
	 *
	 * @var string[]
	 */
	public $warnings = array();

	/**
	 * Reference scan result (counts per source).
	 *
	 * @var array<string,mixed>
	 */
	public $refs = array();

	/**
	 * Whether the rename may go ahead.
	 *
	 * @return bool
	 */
	public function ok(): bool {
		return array() === $this->errors;
	}

	/**
	 * Add a blocking problem.
	 *
	 * @param string $code    Machine-readable code.
	 * @param string $message Human-readable message.
	 * @return self
	 */
	public function fail( string $code, string $message ): self {
		$this->errors[ $code ] = $message;
		return $this;
	}

	/**
	 * Convert the problems to a WP_Error.
	 *
	 * @return WP_Error
	 */
	public function to_error(): WP_Error {
		$code = (string) array_key_first( $this->errors );
		return new WP_Error( $code, (string) reset( $this->errors ), array( 'errors' => $this->errors ) );
	}
}
