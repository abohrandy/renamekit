<?php
/**
 * Hooks upload handling to clean file names (FR-1, FR-2).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Upload;

use ReelasImageRenamer\Naming\NameBuilder;
use ReelasImageRenamer\Settings\Settings;

/**
 * Applies NameBuilder to every file passing through wp_handle_upload / wp_handle_sideload.
 */
final class UploadCleaner {

	/**
	 * Name builder.
	 *
	 * @var NameBuilder
	 */
	private $builder;

	/**
	 * Create the upload cleaner.
	 *
	 * @param NameBuilder|null $builder Name builder.
	 */
	public function __construct( ?NameBuilder $builder = null ) {
		$this->builder = $builder ?? new NameBuilder();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'filter_upload' ) );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'filter_upload' ) );
	}

	/**
	 * Rewrite $file['name'] before WordPress picks a unique name (WordPress appends -1, -2 on collision).
	 *
	 * @param array<string,mixed> $file Entry from $_FILES.
	 * @return array<string,mixed>
	 */
	public function filter_upload( $file ) {
		if ( ! is_array( $file ) || empty( $file['name'] ) || ! is_string( $file['name'] ) ) {
			return $file;
		}

		$settings = Settings::get();
		if ( empty( $settings['clean_on_upload'] ) ) {
			return $file;
		}

		// Read-only context for naming; no state is changed, so no nonce is required.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0;

		// Use the post only for someone who may edit it, so a private or draft title cannot end up in a file name.
		if ( $post_id > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
			$post_id = 0;
		}

		/**
		 * Extra name tokens for an upload. Return the array with more entries (token name => raw value).
		 *
		 * @param array<string,string> $context Token values.
		 * @param int                  $post_id The post the file is uploaded to, or 0.
		 */
		$context = (array) apply_filters( 'reelas_image_renamer_upload_context', $this->context( $post_id ), $post_id );

		/**
		 * Name pattern used for an upload. Lets extensions choose a pattern per post type.
		 *
		 * @param string               $pattern Pattern from the settings.
		 * @param int                  $post_id The post the file is uploaded to, or 0.
		 * @param array<string,string> $context Token values.
		 */
		$settings['pattern'] = (string) apply_filters( 'reelas_image_renamer_upload_pattern', (string) $settings['pattern'], $post_id, $context );

		$file['name'] = $this->builder->build( $file['name'], $settings, $context );
		return $file;
	}

	/**
	 * Token values for an upload.
	 *
	 * @param int $post_id The post the file is uploaded to, or 0.
	 * @return array<string,string>
	 */
	private function context( int $post_id ): array {
		return array(
			'site'       => (string) get_bloginfo( 'name' ),
			'post_title' => $post_id > 0 ? (string) get_the_title( $post_id ) : '',
			'date'       => (string) current_time( 'Y-m-d' ),
		);
	}
}
