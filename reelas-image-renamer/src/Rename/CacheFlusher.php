<?php
/**
 * Clears caches that may still hold the old file names after a rename or undo.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Rename;

/**
 * Page-builder CSS caches and common page caches are cleared when present.
 */
final class CacheFlusher {

	/**
	 * Flush caches related to an attachment rename.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function flush( int $attachment_id ): void {
		clean_post_cache( $attachment_id );
		wp_cache_delete( $attachment_id, 'post_meta' );

		// Elementor keeps generated CSS (with background image URLs) on disk.
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$elementor = call_user_func( array( '\Elementor\Plugin', 'instance' ) );
			if ( is_object( $elementor ) && isset( $elementor->files_manager ) && is_object( $elementor->files_manager ) && method_exists( $elementor->files_manager, 'clear_cache' ) ) {
				$elementor->files_manager->clear_cache();
			}
		}

		$callables = array(
			'FLBuilderModel::delete_asset_cache_for_all_posts',
			'rocket_clean_domain',
			'w3tc_flush_all',
			'wp_cache_clear_cache',
			'sg_cachepress_purge_cache',
		);
		foreach ( $callables as $callable ) {
			if ( is_callable( $callable ) ) {
				call_user_func( $callable );
			}
		}

		if ( class_exists( 'ET_Core_PageResource' ) && is_callable( array( 'ET_Core_PageResource', 'remove_static_resources' ) ) ) {
			call_user_func( array( 'ET_Core_PageResource', 'remove_static_resources' ), 'all', 'all' );
		}

		// LiteSpeed Cache listens to this action.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party hook.
		do_action( 'litespeed_purge_all' );

		/**
		 * Lets other code clear its own caches after a rename or undo.
		 *
		 * @param int $attachment_id Attachment ID.
		 */
		do_action( 'reelas_image_renamer_flush_caches', $attachment_id );
	}
}
