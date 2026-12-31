<?php
/**
 * Per post type name rules and extra tokens for uploads (Pro).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Rules;

use ReelasImageRenamer\Premium\Bulk\Tokens;
use ReelasImageRenamer\Premium\Licensing\License;

/**
 * Stored in one option. Applies to new uploads through the free plugin's filters and to bulk renames.
 */
final class PostTypeRules {

	const OPTION = 'reelas_image_renamer_pro_settings';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_filter( 'reelas_image_renamer_upload_pattern', array( $this, 'pattern_for_upload' ), 10, 2 );
		add_filter( 'reelas_image_renamer_upload_context', array( $this, 'context_for_upload' ), 10, 2 );
	}

	/**
	 * Saved rules: post type => pattern.
	 *
	 * @return array<string,string>
	 */
	public static function rules(): array {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $stored ) ? $stored : array() )['post_type_rules'];
	}

	/**
	 * Clean submitted settings.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array{post_type_rules:array<string,string>}
	 */
	public static function sanitize( array $input ): array {
		$clean = array();
		foreach ( (array) ( $input['post_type_rules'] ?? array() ) as $post_type => $pattern ) {
			$post_type = sanitize_key( (string) $post_type );
			$pattern   = substr( trim( (string) preg_replace( '/[^A-Za-z0-9{}_\-. ]/', '', (string) $pattern ) ), 0, 100 );
			if ( '' !== $post_type && '' !== $pattern ) {
				$clean[ $post_type ] = $pattern;
			}
		}

		return array( 'post_type_rules' => $clean );
	}

	/**
	 * Use the rule for the post a file is uploaded to.
	 *
	 * @param string $pattern Pattern from the free settings.
	 * @param int    $post_id Parent post, or 0.
	 * @return string
	 */
	public function pattern_for_upload( $pattern, $post_id = 0 ) {
		if ( ! License::is_active() || (int) $post_id < 1 ) {
			return $pattern;
		}

		$rules = self::rules();
		$type  = (string) get_post_type( (int) $post_id );

		return isset( $rules[ $type ] ) ? $rules[ $type ] : $pattern;
	}

	/**
	 * Add the Pro tokens to an upload.
	 *
	 * @param array<string,string> $context Token values.
	 * @param int                  $post_id Parent post, or 0.
	 * @return array<string,string>
	 */
	public function context_for_upload( $context, $post_id = 0 ) {
		if ( ! License::is_active() ) {
			return $context;
		}

		return array_merge( (array) $context, Tokens::for_post( (int) $post_id, (string) current_time( 'Y-m-d' ) ) );
	}
}
