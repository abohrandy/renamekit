<?php
/**
 * Rewrites the strings inside PHP-serialized data without unserializing it.
 *
 * Parsing the format directly means no object injection risk, objects of classes that
 * are not loaded survive untouched, and every s:N: length is recomputed correctly.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Rename;

/**
 * Walks serialized data and passes each string value through a callback.
 */
final class SerializedRewriter {

	/**
	 * Rewrite all string values (not array keys or property names).
	 *
	 * @param string   $data      Serialized data.
	 * @param callable $transform Receives a string value, returns the new string.
	 * @return string|null Rewritten serialized data, or null if the input cannot be parsed safely.
	 */
	public function rewrite( string $data, callable $transform ): ?string {
		$pos = 0;
		$len = strlen( $data );
		$out = $this->parse_value( $data, $pos, $len, $transform, false );

		if ( null === $out || $pos !== $len ) {
			return null;
		}
		return $out;
	}

	/**
	 * Parse one serialized value starting at $p.
	 *
	 * @param string   $d      Data.
	 * @param int      $p      Current offset (advanced).
	 * @param int      $n      Data length.
	 * @param callable $transform     String transform.
	 * @param bool     $is_key True when the value is an array key or property name.
	 * @return string|null Re-serialized value, or null on a parse error.
	 */
	private function parse_value( string $d, int &$p, int $n, callable $transform, bool $is_key ): ?string {
		if ( $p >= $n ) {
			return null;
		}

		$type = $d[ $p ];

		if ( 'N' === $type ) {
			if ( 'N;' !== substr( $d, $p, 2 ) ) {
				return null;
			}
			$p += 2;
			return 'N;';
		}

		if ( 'b' === $type || 'i' === $type || 'd' === $type ) {
			return $this->take( '/\G(?:b:[01]|i:-?\d+|d:[^;]*);/', $d, $p );
		}

		if ( 'r' === $type || 'R' === $type ) {
			return $this->take( '/\G[rR]:\d+;/', $d, $p );
		}

		if ( 's' === $type ) {
			return $this->parse_string( $d, $p, $n, $transform, $is_key );
		}

		if ( 'a' === $type ) {
			if ( 1 !== preg_match( '/\Ga:(\d+):\{/', $d, $m, 0, $p ) ) {
				return null;
			}
			$p += strlen( $m[0] );
			return $this->parse_members( $d, $p, $n, $transform, (int) $m[1], $m[0] );
		}

		if ( 'O' === $type ) {
			if ( 1 !== preg_match( '/\GO:(\d+):"/', $d, $m, 0, $p ) ) {
				return null;
			}
			$name_start = $p + strlen( $m[0] );
			$name_len   = (int) $m[1];
			if ( $name_start + $name_len > $n ) {
				return null;
			}
			$header_end = $name_start + $name_len;
			if ( 1 !== preg_match( '/\G":(\d+):\{/', $d, $m2, 0, $header_end ) ) {
				return null;
			}
			$header = substr( $d, $p, $header_end + strlen( $m2[0] ) - $p );
			$p      = $header_end + strlen( $m2[0] );
			return $this->parse_members( $d, $p, $n, $transform, (int) $m2[1], $header );
		}

		if ( 'E' === $type ) {
			if ( 1 !== preg_match( '/\GE:(\d+):"/', $d, $m, 0, $p ) ) {
				return null;
			}
			$end = $p + strlen( $m[0] ) + (int) $m[1];
			if ( '";' !== substr( $d, $end, 2 ) ) {
				return null;
			}
			$raw = substr( $d, $p, $end + 2 - $p );
			$p   = $end + 2;
			return $raw;
		}

		// Custom-serialized objects (C:) and unknown types are not supported.
		return null;
	}

	/**
	 * Consume a token matched by a fixed pattern and return it unchanged.
	 *
	 * @param string $pattern Pattern anchored with \G.
	 * @param string $d       Data.
	 * @param int    $p       Offset (advanced).
	 * @return string|null
	 */
	private function take( string $pattern, string $d, int &$p ): ?string {
		if ( 1 !== preg_match( $pattern, $d, $m, 0, $p ) ) {
			return null;
		}
		$p += strlen( $m[0] );
		return $m[0];
	}

	/**
	 * Parse a serialized string by its declared byte length.
	 *
	 * @param string   $d      Data.
	 * @param int      $p      Offset (advanced).
	 * @param int      $n      Data length.
	 * @param callable $transform     String transform.
	 * @param bool     $is_key Whether this string is a key.
	 * @return string|null
	 */
	private function parse_string( string $d, int &$p, int $n, callable $transform, bool $is_key ): ?string {
		if ( 1 !== preg_match( '/\Gs:(\d+):"/', $d, $m, 0, $p ) ) {
			return null;
		}
		$length = (int) $m[1];
		$start  = $p + strlen( $m[0] );
		if ( $start + $length + 2 > $n || '";' !== substr( $d, $start + $length, 2 ) ) {
			return null;
		}
		$string = substr( $d, $start, $length );
		$p      = $start + $length + 2;

		if ( $is_key ) {
			return 's:' . $length . ':"' . $string . '";';
		}

		$new = (string) $transform( $string );
		return 's:' . strlen( $new ) . ':"' . $new . '";';
	}

	/**
	 * Parse the key/value members of an array or object.
	 *
	 * @param string   $d      Data.
	 * @param int      $p      Offset (advanced).
	 * @param int      $n      Data length.
	 * @param callable $transform     String transform.
	 * @param int      $count  Number of members.
	 * @param string   $header Already-consumed header text to prepend.
	 * @return string|null
	 */
	private function parse_members( string $d, int &$p, int $n, callable $transform, int $count, string $header ): ?string {
		$out = $header;
		for ( $i = 0; $i < $count; $i++ ) {
			$key = $this->parse_value( $d, $p, $n, $transform, true );
			if ( null === $key ) {
				return null;
			}
			$value = $this->parse_value( $d, $p, $n, $transform, false );
			if ( null === $value ) {
				return null;
			}
			$out .= $key . $value;
		}
		if ( $p >= $n || '}' !== $d[ $p ] ) {
			return null;
		}
		++$p;
		return $out . '}';
	}
}
