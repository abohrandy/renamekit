<?php
/**
 * Name tokens available in Reelas Image Renamer Pro.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Bulk;

/**
 * Builds the token values for a post: {post_title}, {post_type}, {year}, {month}, plus the free
 * {site}, {date} and {original}.
 */
final class Tokens {

	/**
	 * Tokens for an upload or an existing attachment.
	 *
	 * @param int    $post_id The parent post, or 0.
	 * @param string $date    Date as Y-m-d (the upload date or the attachment date).
	 * @return array<string,string> Token name => raw value.
	 */
	public static function for_post( int $post_id, string $date ): array {
		$time = strtotime( $date );
		$time = false === $time ? time() : $time;

		return array(
			'site'       => (string) get_bloginfo( 'name' ),
			'post_title' => $post_id > 0 ? (string) get_the_title( $post_id ) : '',
			'post_type'  => $post_id > 0 ? (string) get_post_type( $post_id ) : '',
			'date'       => gmdate( 'Y-m-d', $time ),
			'year'       => gmdate( 'Y', $time ),
			'month'      => gmdate( 'm', $time ),
		);
	}

	/**
	 * Token names shown in the interface.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array( 'site', 'post_title', 'post_type', 'date', 'year', 'month', 'original' );
	}
}
