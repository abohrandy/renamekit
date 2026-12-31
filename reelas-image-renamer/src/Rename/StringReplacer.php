<?php
/**
 * Replaces old uploads paths with new ones inside any stored value.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Rename;

/**
 * Never runs a blind search and replace: only whole upload paths are matched, with boundary
 * checks, in plain, JSON-escaped (\/) and URL-encoded (%2F) forms. Serialized data is rewritten
 * with correct string lengths. Pure PHP, no WordPress calls.
 */
final class StringReplacer {

	/**
	 * Variant text => replacement text.
	 *
	 * @var array<string,string>
	 */
	private $lookup = array();

	/**
	 * Combined regular expression, empty when there is nothing to replace.
	 *
	 * @var string
	 */
	private $pattern = '';

	/**
	 * Serialized data rewriter.
	 *
	 * @var SerializedRewriter
	 */
	private $rewriter;

	/**
	 * Build a replacer.
	 *
	 * @param array<string,string> $map          Old uploads-relative path => new uploads-relative path.
	 * @param string               $uploads_path URL path of the uploads folder, e.g. "/wp-content/uploads".
	 */
	public function __construct( array $map, string $uploads_path ) {
		$this->rewriter = new SerializedRewriter();
		$uploads_path   = '/' . trim( $uploads_path, '/' );

		foreach ( $map as $old => $new ) {
			$old_variants = $this->variants( (string) $old, $uploads_path );
			$new_variants = $this->variants( (string) $new, $uploads_path );
			foreach ( $old_variants as $type => $needle ) {
				if ( $needle !== $new_variants[ $type ] ) {
					$this->lookup[ $needle ] = $new_variants[ $type ];
				}
			}
		}

		$this->pattern = $this->build_pattern( array_keys( $this->lookup ) );
	}

	/**
	 * Whether there is nothing to replace.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return '' === $this->pattern;
	}

	/**
	 * Apply the replacements to a stored value.
	 *
	 * @param string $value Raw stored value (text, JSON, HTML, shortcodes or serialized data).
	 * @return array{0:string,1:int,2:bool} New value, number of replacements, and whether the value
	 *                                       looked like serialized data that could not be parsed safely
	 *                                       (in which case it is returned unchanged).
	 */
	public function apply( string $value ): array {
		$count  = 0;
		$unsafe = false;
		$result = $this->transform( $value, $count, $unsafe );

		return array( $result, $count, $unsafe );
	}

	/**
	 * Recursive worker.
	 *
	 * @param string $value  Value.
	 * @param int    $count  Replacement counter.
	 * @param bool   $unsafe Set when serialized data cannot be parsed.
	 * @return string
	 */
	private function transform( string $value, int &$count, bool &$unsafe ): string {
		if ( '' === $this->pattern || '' === $value || 1 !== preg_match( $this->pattern, $value ) ) {
			return $value;
		}

		if ( $this->looks_serialized( $value ) ) {
			$rewritten = $this->rewriter->rewrite(
				$value,
				function ( string $inner ) use ( &$count, &$unsafe ): string {
					return $this->transform( $inner, $count, $unsafe );
				}
			);
			if ( null === $rewritten ) {
				$unsafe = true;
				return $value;
			}
			return $rewritten;
		}

		$replaced = preg_replace_callback(
			$this->pattern,
			function ( array $m ): string {
				return $this->lookup[ $m[0] ] ?? $m[0];
			},
			$value,
			-1,
			$n
		);

		$count += (int) $n;
		return null === $replaced ? $value : $replaced;
	}

	/**
	 * Cheap test for PHP serialized data.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private function looks_serialized( string $value ): bool {
		return 1 === preg_match( '/^(?:a:\d+:\{|O:\d+:"|s:\d+:"|[bid]:[^;]*;|N;)/', $value ) && 1 === preg_match( '/[;}]$/', $value );
	}

	/**
	 * All textual forms of one path.
	 *
	 * @param string $rel          Uploads-relative path.
	 * @param string $uploads_path Uploads URL path.
	 * @return array<string,string>
	 */
	private function variants( string $rel, string $uploads_path ): array {
		// A path with a folder (2026/11/a.jpg) is specific enough on its own and also matches
		// CDN or other-host URLs. A bare file name needs the uploads folder in front of it.
		$base    = false !== strpos( $rel, '/' ) ? $rel : $uploads_path . '/' . $rel;
		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $base ) ) );

		return array(
			'plain'     => $base,
			'json'      => str_replace( '/', '\\/', $base ),
			'url'       => str_replace( '/', '%2F', $base ),
			'enc_plain' => $encoded,
			'enc_json'  => str_replace( '/', '\\/', $encoded ),
			'enc_url'   => str_replace( '/', '%2F', $encoded ),
		);
	}

	/**
	 * Build one regular expression for all variants, longest first.
	 *
	 * @param string[] $needles Variants.
	 * @return string
	 */
	private function build_pattern( array $needles ): string {
		if ( array() === $needles ) {
			return '';
		}

		usort(
			$needles,
			static function ( string $a, string $b ): int {
				return strlen( $b ) - strlen( $a );
			}
		);

		$bare  = array();
		$slash = array();
		foreach ( $needles as $needle ) {
			$quoted = preg_quote( $needle, '~' );
			if ( 1 === preg_match( '~^[/\\\\%]~', $needle ) ) {
				$slash[] = $quoted;
			} else {
				$bare[] = $quoted;
			}
		}

		$parts = array();
		if ( array() !== $bare ) {
			// A bare path must not be glued to a preceding name character.
			$parts[] = '(?:(?<![A-Za-z0-9_\-])|(?<=%2F)|(?<=%2f))(?:' . implode( '|', $bare ) . ')';
		}
		if ( array() !== $slash ) {
			$parts[] = '(?:' . implode( '|', $slash ) . ')';
		}

		return '~(?:' . implode( '|', $parts ) . ')(?![A-Za-z0-9_\-])~';
	}
}
