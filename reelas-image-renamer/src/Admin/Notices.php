<?php
/**
 * One-time admin notices that survive a redirect.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Admin;

/**
 * Stores messages for the current user and shows them once.
 */
final class Notices {

	const KEY = 'reelas_image_renamer_notices_';

	/**
	 * Queue a notice for the current user.
	 *
	 * @param string $type    success, error or warning.
	 * @param string $message Plain-text message.
	 */
	public static function add( string $type, string $message ): void {
		$key = self::KEY . get_current_user_id();
		$all = get_transient( $key );
		$all = is_array( $all ) ? $all : array();

		$all[] = array(
			'type'    => $type,
			'message' => $message,
		);
		set_transient( $key, $all, 2 * MINUTE_IN_SECONDS );
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Print and clear queued notices.
	 */
	public function render(): void {
		$key = self::KEY . get_current_user_id();
		$all = get_transient( $key );
		if ( ! is_array( $all ) || array() === $all ) {
			return;
		}
		delete_transient( $key );

		foreach ( $all as $notice ) {
			$type = in_array( $notice['type'], array( 'success', 'error', 'warning' ), true ) ? $notice['type'] : 'info';
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $type ),
				esc_html( $notice['message'] )
			);
		}
	}

	/**
	 * Build the success message for a finished rename.
	 *
	 * @param array<string,mixed> $result Result from RenameService::rename().
	 * @return string
	 */
	public static function success_message( array $result ): string {
		return sprintf(
			/* translators: 1: number of files, 2: number of places updated */
			__( 'File renamed. %1$d files were renamed and %2$d places that use them were updated. You can undo this under Media > Reelas Image Renamer > Log.', 'reelas-image-renamer' ),
			(int) $result['files'],
			(int) $result['replacements']
		);
	}
}
