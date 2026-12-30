<?php
/**
 * Keeps a dry-run preview until it is applied. A bulk run can only start from a stored preview.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Bulk;

/**
 * Previews live in a transient, are tied to the user who made them, and expire after an hour.
 */
final class PreviewStore {

	const PREFIX = 'reelas_image_renamer_preview_';
	const TTL    = HOUR_IN_SECONDS;

	/**
	 * Store a preview.
	 *
	 * @param array<string,mixed> $preview Output of BulkPlanner::preview().
	 * @param array<string,mixed> $args    The form values the preview was built from.
	 * @return string Token to pass back when applying.
	 */
	public function save( array $preview, array $args ): string {
		$token = wp_generate_password( 20, false, false );

		set_transient(
			self::PREFIX . $token,
			array(
				'user'    => get_current_user_id(),
				'preview' => $preview,
				'args'    => $args,
			),
			self::TTL
		);

		return $token;
	}

	/**
	 * Load a preview made by the current user.
	 *
	 * @param string $token Token from save().
	 * @return array{preview:array<string,mixed>,args:array<string,mixed>}|null Null when missing, expired or someone else's.
	 */
	public function load( string $token ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9]{20}$/', $token ) ) {
			return null;
		}

		$stored = get_transient( self::PREFIX . $token );
		if ( ! is_array( $stored ) || (int) ( $stored['user'] ?? 0 ) !== get_current_user_id() ) {
			return null;
		}

		return array(
			'preview' => (array) $stored['preview'],
			'args'    => (array) $stored['args'],
		);
	}

	/**
	 * Remove a preview once it has been applied.
	 *
	 * @param string $token Token.
	 */
	public function forget( string $token ): void {
		delete_transient( self::PREFIX . $token );
	}
}
