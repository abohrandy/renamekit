<?php
/**
 * "Filename quality" column in the Media Library list.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Admin;

use ReelasImageRenamer\Naming\NameQuality;

/**
 * Shows whether each file name is fine or could be cleaner, with a link to rename it.
 */
final class MediaColumn {

	const COLUMN = 'reelas_image_renamer_quality';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_filter( 'manage_media_columns', array( $this, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render' ), 10, 2 );
	}

	/**
	 * Add the column.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public function add_column( $columns ) {
		$columns[ self::COLUMN ] = __( 'Filename quality', 'reelas-image-renamer' );
		return $columns;
	}

	/**
	 * Output the cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Attachment ID.
	 */
	public function render( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$issue = ( new NameQuality() )->issue( wp_basename( (string) get_attached_file( (int) $post_id ) ) );
		if ( null === $issue ) {
			echo esc_html__( 'Good', 'reelas-image-renamer' );
			return;
		}

		$reasons = array(
			NameQuality::CAMERA  => __( 'Camera name', 'reelas-image-renamer' ),
			NameQuality::SYMBOLS => __( 'Spaces or symbols', 'reelas-image-renamer' ),
			NameQuality::UPPER   => __( 'Capital letters', 'reelas-image-renamer' ),
			NameQuality::LONG    => __( 'Very long', 'reelas-image-renamer' ),
		);

		echo esc_html( $reasons[ $issue ] );

		if ( current_user_can( 'edit_post', (int) $post_id ) ) {
			$link = get_edit_post_link( (int) $post_id );
			if ( $link ) {
				$file  = wp_basename( (string) get_attached_file( (int) $post_id ) );
				$label = sprintf(
					/* translators: %s: file name */
					__( 'Rename %s', 'reelas-image-renamer' ),
					$file
				);
				echo ' &middot; <a href="' . esc_url( $link ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'Rename', 'reelas-image-renamer' ) . '</a>';
			}
		}
	}
}
