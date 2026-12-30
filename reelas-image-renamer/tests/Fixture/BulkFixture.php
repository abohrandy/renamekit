<?php
/**
 * Many small images with content that uses them, for bulk rename tests and the scale run.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Tests\Fixture;

final class BulkFixture {

	const OPTION = 'bulkfx_gallery';

	/**
	 * Attachment IDs.
	 *
	 * @var int[]
	 */
	public $attachments = array();

	/**
	 * Post IDs.
	 *
	 * @var int[]
	 */
	public $posts = array();

	/**
	 * Create the images and the content.
	 *
	 * @param int    $count  Number of images.
	 * @param string $prefix File name prefix, for example "IMG_".
	 * @return self
	 */
	public function create( int $count, string $prefix = 'IMG_' ): self {
		$dir = wp_upload_dir()['path'];

		// One tiny JPEG reused for every file keeps creation fast and memory flat.
		$img = imagecreatetruecolor( 24, 24 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 90, 140, 200 ) );
		ob_start();
		imagejpeg( $img, null, 50 );
		$bytes = (string) ob_get_clean();
		imagedestroy( $img );

		$urls = array();
		for ( $n = 1; $n <= $count; $n++ ) {
			$name = sprintf( '%s%04d.jpg', $prefix, $n );
			$path = $dir . '/' . $name;
			file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

			$id = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_title'     => pathinfo( $name, PATHINFO_FILENAME ),
					'post_status'    => 'inherit',
				),
				$path
			);
			wp_update_attachment_metadata(
				$id,
				array(
					'width'  => 24,
					'height' => 24,
					'file'   => ltrim( wp_upload_dir()['subdir'], '/' ) . '/' . $name,
					'sizes'  => array(),
				)
			);

			$this->attachments[] = (int) $id;
			$urls[ (int) $id ]   = (string) wp_get_attachment_url( $id );
		}

		$ids = array_keys( $urls );
		foreach ( array_chunk( $ids, 2 ) as $index => $pair ) {
			$html = '<p>Post ' . $index . '</p>';
			foreach ( $pair as $id ) {
				$html .= '<img class="wp-image-' . $id . '" src="' . $urls[ $id ] . '" alt="" />';
			}
			$post_id       = (int) wp_insert_post(
				array(
					'post_status'  => 'publish',
					'post_title'   => 'Bulk fixture ' . $index,
					'post_content' => wp_slash( $html ),
				)
			);
			$this->posts[] = $post_id;

			// Some pages also keep the image in page-builder style JSON.
			if ( 0 === $index % 10 ) {
				update_post_meta( $post_id, '_elementor_data', wp_slash( (string) wp_json_encode( array( array( 'settings' => array( 'image' => array( 'url' => $urls[ $pair[0] ] ) ) ) ) ) ) );
			}
		}

		update_option( self::OPTION, array_slice( array_values( $urls ), 0, 20 ) );

		return $this;
	}

	/**
	 * Upload URLs used by the fixture content whose file no longer exists.
	 *
	 * @return string[] Missing relative paths.
	 */
	public function broken_references(): array {
		global $wpdb;

		$base    = wp_normalize_path( (string) realpath( wp_upload_dir()['basedir'] ) );
		$missing = array();

		$values = array();
		foreach ( $this->posts as $post_id ) {
			$values[] = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ); // phpcs:ignore WordPress.DB
			$values[] = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_elementor_data'", $post_id ) ); // phpcs:ignore WordPress.DB
		}
		$values[] = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB

		foreach ( $values as $value ) {
			if ( preg_match_all( '#/wp-content/uploads/([^\s"\'<>,?&)\\\\]+)#', str_replace( '\\/', '/', $value ), $m ) ) {
				foreach ( $m[1] as $relative ) {
					if ( ! file_exists( $base . '/' . rawurldecode( $relative ) ) ) {
						$missing[] = $relative;
					}
				}
			}
		}

		return array_values( array_unique( $missing ) );
	}

	/**
	 * Remove everything this fixture created.
	 */
	public function destroy(): void {
		foreach ( $this->posts as $post_id ) {
			wp_delete_post( (int) $post_id, true );
		}
		foreach ( $this->attachments as $id ) {
			wp_delete_attachment( (int) $id, true );
		}
		delete_option( self::OPTION );

		// Renamed files keep a numbered or pattern-based name, so clean by what the fixture can produce.
		$dir = wp_upload_dir()['path'];
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( 1 === preg_match( '/^(?:IMG_\d{4}|img-\d{4}|\d{4}|holiday|photo|bulk-)/i', $entry ) && is_file( $dir . '/' . $entry ) ) {
				wp_delete_file( $dir . '/' . $entry );
			}
		}
	}
}
