<?php
/**
 * Renders name patterns such as "{site}-{post_title}-{date}" (FR-2).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Naming;

/**
 * Token substitution. Unknown tokens are dropped, never printed raw.
 */
final class PatternRenderer {

	/**
	 * Token names available in the free plugin.
	 *
	 * @var string[]
	 */
	const FREE_TOKENS = array( 'site', 'post_title', 'date', 'original' );

	/**
	 * Replace {tokens} in a pattern.
	 *
	 * @param string               $pattern Pattern.
	 * @param array<string,string> $tokens  Token name => value.
	 * @return string
	 */
	public function render( string $pattern, array $tokens ): string {
		$out = preg_replace_callback(
			'/\{([A-Za-z_]+)\}/',
			static function ( array $m ) use ( $tokens ): string {
				$key = strtolower( $m[1] );
				return isset( $tokens[ $key ] ) ? (string) $tokens[ $key ] : '';
			},
			$pattern
		);

		// Drop any stray, unmatched braces.
		return str_replace( array( '{', '}' ), '', (string) $out );
	}
}
