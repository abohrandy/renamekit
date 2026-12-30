<?php
/**
 * Judges whether a file name could be cleaner. Pure PHP.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Naming;

/**
 * Powers the "Filename quality" column in the Media Library list.
 */
final class NameQuality {

	const CAMERA  = 'camera';
	const SYMBOLS = 'symbols';
	const UPPER   = 'uppercase';
	const LONG    = 'long';

	/**
	 * First problem found with a file name, or null when it looks fine.
	 *
	 * @param string $filename File name (with or without extension).
	 * @return string|null One of the class constants, or null.
	 */
	public function issue( string $filename ): ?string {
		$stem = (string) pathinfo( $filename, PATHINFO_FILENAME );

		// Camera and phone names: IMG_9402, DSC01234, PXL_20260101_123456789, 20260101_123456.
		if ( 1 === preg_match( '/^(?:IMG|DSC[NF]?|PXL|MVIMG|VID|P)[-_ ]?\d{3,}/i', $stem ) || 1 === preg_match( '/^\d{8}[-_]\d{4,}/', $stem ) ) {
			return self::CAMERA;
		}

		// Spaces, brackets, accents and other characters that make URLs ugly.
		if ( 1 === preg_match( '/[^A-Za-z0-9._-]/', $stem ) ) {
			return self::SYMBOLS;
		}

		if ( 1 === preg_match( '/[A-Z]/', $stem ) ) {
			return self::UPPER;
		}

		if ( strlen( $stem ) > FilenameSanitizer::DEFAULT_MAX_LENGTH ) {
			return self::LONG;
		}

		return null;
	}
}
