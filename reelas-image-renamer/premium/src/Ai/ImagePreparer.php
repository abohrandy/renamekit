<?php
/**
 * Prepares an image for the suggestion service: smaller, re-encoded, with no metadata.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Ai;

use WP_Error;

/**
 * The service gets a JPEG of at most 1024 pixels on the long edge, quality 80. Re-encoding removes EXIF data
 * such as GPS position and camera serial numbers.
 */
final class ImagePreparer {

	const MAX_EDGE  = 1024;
	const MAX_BYTES = 1500000;

	/**
	 * Build the image to send.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{bytes:string,mime:string,width:int,height:int}|WP_Error
	 */
	public function prepare( int $attachment_id ) {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'not_image', __( 'This file is not an image.', 'reelas-image-renamer' ) );
		}

		$mime = (string) get_post_mime_type( $attachment_id );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
			return new WP_Error( 'unsupported_image', __( 'This image type cannot be described. Only JPEG, PNG, WebP and GIF are supported.', 'reelas-image-renamer' ) );
		}

		$path = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $attachment_id ) : false;
		$path = is_string( $path ) && is_readable( $path ) ? $path : (string) get_attached_file( $attachment_id );
		if ( '' === $path || ! is_readable( $path ) ) {
			return new WP_Error( 'missing_file', __( 'The image file could not be read.', 'reelas-image-renamer' ) );
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return new WP_Error( 'image_editor', __( 'The image could not be opened to make a smaller copy.', 'reelas-image-renamer' ) );
		}

		$size = $editor->get_size();
		if ( max( (int) $size['width'], (int) $size['height'] ) > self::MAX_EDGE ) {
			$resized = $editor->resize( self::MAX_EDGE, self::MAX_EDGE, false );
			if ( is_wp_error( $resized ) ) {
				return new WP_Error( 'image_editor', __( 'The image could not be made smaller.', 'reelas-image-renamer' ) );
			}
		}

		// Imagick keeps metadata unless told to drop it; GD never writes any.
		// The method is protected in WordPress's Imagick editor, so call it from inside the object.
		if ( method_exists( $editor, 'strip_meta' ) ) {
			$strip = \Closure::bind(
				static function ( $editor ) {
					$editor->strip_meta();
				},
				null,
				get_class( $editor )
			);
			$strip( $editor );
		}

		foreach ( array( 80, 60, 40 ) as $quality ) {
			$editor->set_quality( $quality );
			$temp  = wp_tempnam( 'reelas-image-renamer' );
			$saved = $editor->save( $temp, 'image/jpeg' );
			if ( is_wp_error( $saved ) ) {
				wp_delete_file( $temp );
				return new WP_Error( 'image_editor', __( 'The smaller copy of the image could not be saved.', 'reelas-image-renamer' ) );
			}

			$bytes = (string) file_get_contents( (string) $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary file.
			wp_delete_file( (string) $saved['path'] );
			wp_delete_file( $temp );

			if ( '' !== $bytes && strlen( $bytes ) <= self::MAX_BYTES ) {
				return array(
					'bytes'  => $bytes,
					'mime'   => 'image/jpeg',
					'width'  => (int) $saved['width'],
					'height' => (int) $saved['height'],
				);
			}
		}//end foreach

		return new WP_Error( 'image_too_large', __( 'The image is still too large after making it smaller.', 'reelas-image-renamer' ) );
	}
}
