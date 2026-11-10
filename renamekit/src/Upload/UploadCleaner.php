<?php
/**
 * Hooks upload handling to clean file names (FR-1, FR-2).
 *
 * @package RenameKit
 */

namespace RenameKit\Upload;

use RenameKit\Naming\NameBuilder;
use RenameKit\Settings\Settings;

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

		$file['name'] = $this->builder->build( $file['name'], $settings, $this->context() );
		return $file;
	}

	/**
	 * Token values for the current upload.
	 *
	 * @return array<string,string>
	 */
	private function context(): array {
		// Read-only context for naming; no state is changed, so no nonce is required.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0;

		return array(
			'site'       => (string) get_bloginfo( 'name' ),
			'post_title' => $post_id > 0 ? (string) get_the_title( $post_id ) : '',
			'date'       => (string) current_time( 'Y-m-d' ),
		);
	}
}
