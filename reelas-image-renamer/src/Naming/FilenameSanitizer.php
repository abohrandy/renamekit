<?php
/**
 * Pure file-name sanitizer (FR-1). No WordPress dependencies so it is unit-testable.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Naming;

/**
 * Turns arbitrary upload names into clean, lowercase, ASCII, hyphenated names.
 */
final class FilenameSanitizer {

	const DEFAULT_MAX_LENGTH = 80;

	/**
	 * Transliteration map for common Latin characters.
	 *
	 * @var array<string,string>|null
	 */
	private static $map = null;

	/**
	 * Sanitize a full file name (base + extension).
	 *
	 * @param string   $filename Original file name.
	 * @param string[] $strip_prefixes Camera prefixes to strip from the start, e.g. "IMG_".
	 * @param int      $max_length Max total length including extension.
	 * @return string Clean file name (never empty base: falls back to "file").
	 */
	public function sanitize( string $filename, array $strip_prefixes = array(), int $max_length = self::DEFAULT_MAX_LENGTH ): string {
		$filename = $this->to_utf8( basename( str_replace( '\\', '/', trim( $filename ) ) ) );

		list( $base, $ext ) = $this->split_extension( $filename );

		$ext  = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', $this->transliterate( $ext ) ) );
		$base = $this->clean_base( $base, $strip_prefixes );

		if ( '' === $base ) {
			$base = 'file';
		}

		$max_length = max( 10, $max_length );
		$room       = $max_length - ( '' === $ext ? 0 : strlen( $ext ) + 1 );
		if ( strlen( $base ) > $room ) {
			$base = rtrim( substr( $base, 0, $room ), '-' );
			if ( '' === $base ) {
				$base = 'file';
			}
		}

		return '' === $ext ? $base : $base . '.' . $ext;
	}

	/**
	 * Clean a base name (no extension) into a hyphenated lowercase slug.
	 *
	 * @param string   $base Base name.
	 * @param string[] $strip_prefixes Prefixes to strip.
	 * @return string May be empty.
	 */
	public function clean_base( string $base, array $strip_prefixes = array() ): string {
		$base = $this->transliterate( $this->to_utf8( $base ) );

		foreach ( $strip_prefixes as $prefix ) {
			$prefix = trim( (string) $prefix );
			if ( '' === $prefix ) {
				continue;
			}
			$pattern = '/^' . preg_quote( $prefix, '/' ) . '/i';
			// Only strip if something meaningful remains.
			if ( preg_match( $pattern, $base ) && preg_match( '/[A-Za-z0-9]/', preg_replace( $pattern, '', $base, 1 ) ) ) {
				$base = preg_replace( $pattern, '', $base, 1 );
				break;
			}
		}

		$base = strtolower( $base );
		$base = preg_replace( '/[^a-z0-9]+/', '-', $base );

		return trim( (string) $base, '-' );
	}

	/**
	 * Split into base and extension. Dot-files and names without a dot have no extension.
	 *
	 * @param string $filename File name.
	 * @return array{0:string,1:string}
	 */
	private function split_extension( string $filename ): array {
		$pos = strrpos( $filename, '.' );
		if ( false === $pos || 0 === $pos ) {
			return array( ltrim( $filename, '.' ), '' );
		}
		return array( substr( $filename, 0, $pos ), substr( $filename, $pos + 1 ) );
	}

	/**
	 * Ensure valid UTF-8; drop non-ASCII bytes when input is not valid UTF-8.
	 *
	 * @param string $value Input.
	 * @return string
	 */
	private function to_utf8( string $value ): string {
		if ( 1 === preg_match( '//u', $value ) ) {
			return $value;
		}
		return (string) preg_replace( '/[^\x00-\x7F]/', '', $value );
	}

	/**
	 * Transliterate known Latin characters to ASCII and drop combining marks.
	 *
	 * @param string $value UTF-8 string.
	 * @return string
	 */
	private function transliterate( string $value ): string {
		if ( 1 === preg_match( '/^[\x00-\x7F]*$/', $value ) ) {
			return $value;
		}
		$value = (string) preg_replace( '/\p{Mn}/u', '', $value );
		$value = strtr( $value, self::map() );
		return (string) preg_replace( '/[^\x00-\x7F]/', '', $value );
	}

	/**
	 * Lazily built transliteration table.
	 *
	 * @return array<string,string>
	 */
	private static function map(): array {
		if ( null !== self::$map ) {
			return self::$map;
		}
		$groups = array(
			'a' => 'àáâãäåāăąǎ',
			'A' => 'ÀÁÂÃÄÅĀĂĄǍ',
			'c' => 'çćĉċč',
			'C' => 'ÇĆĈĊČ',
			'd' => 'ďđ',
			'D' => 'ĎĐ',
			'e' => 'èéêëēĕėęě',
			'E' => 'ÈÉÊËĒĔĖĘĚ',
			'g' => 'ĝğġģ',
			'G' => 'ĜĞĠĢ',
			'h' => 'ĥħ',
			'H' => 'ĤĦ',
			'i' => 'ìíîïĩīĭįıǐ',
			'I' => 'ÌÍÎÏĨĪĬĮİǏ',
			'j' => 'ĵ',
			'J' => 'Ĵ',
			'k' => 'ķ',
			'K' => 'Ķ',
			'l' => 'ĺļľŀł',
			'L' => 'ĹĻĽĿŁ',
			'n' => 'ñńņňŉ',
			'N' => 'ÑŃŅŇ',
			'o' => 'òóôõöøōŏőǒ',
			'O' => 'ÒÓÔÕÖØŌŎŐǑ',
			'r' => 'ŕŗř',
			'R' => 'ŔŖŘ',
			's' => 'śŝşš',
			'S' => 'ŚŜŞŠ',
			't' => 'ţťŧ',
			'T' => 'ŢŤŦ',
			'u' => 'ùúûüũūŭůűųǔ',
			'U' => 'ÙÚÛÜŨŪŬŮŰŲǓ',
			'w' => 'ŵ',
			'W' => 'Ŵ',
			'y' => 'ýÿŷ',
			'Y' => 'ÝŶŸ',
			'z' => 'źżž',
			'Z' => 'ŹŻŽ',
		);
		$map    = array(
			'ß' => 'ss',
			'æ' => 'ae',
			'Æ' => 'AE',
			'œ' => 'oe',
			'Œ' => 'OE',
			'þ' => 'th',
			'Þ' => 'TH',
			'ð' => 'd',
			'Ð' => 'D',
		);
		foreach ( $groups as $ascii => $chars ) {
			foreach ( preg_split( '//u', $chars, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
				$map[ $char ] = (string) $ascii;
			}
		}
		self::$map = $map;
		return $map;
	}
}
