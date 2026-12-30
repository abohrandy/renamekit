<?php
/**
 * Pro licence check. A stub until the Freemius SDK is wired in.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Licensing;

/**
 * Single place that answers "is Pro unlocked?". Freemius integration will hook the filter below
 * (or replace this class) so nothing else has to change.
 */
final class License {

	/**
	 * Whether a valid, unexpired Pro licence is active on this site.
	 *
	 * Until Freemius is connected this is false unless REELAS_IMAGE_RENAMER_FORCE_PRO is defined (development and
	 * tests) or a filter says otherwise.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		$forced = defined( 'REELAS_IMAGE_RENAMER_FORCE_PRO' ) && REELAS_IMAGE_RENAMER_FORCE_PRO;

		/**
		 * Whether Pro features are unlocked.
		 *
		 * @param bool $active Current answer.
		 */
		return (bool) apply_filters( 'reelas_image_renamer_pro_active', $forced );
	}

	/**
	 * The licence key, sent once to the suggestion service to get a token. A stub until Freemius provides it:
	 * the REELAS_IMAGE_RENAMER_LICENSE_KEY constant or the reelas_image_renamer_license_key filter.
	 *
	 * @return string
	 */
	public static function key(): string {
		$key = defined( 'REELAS_IMAGE_RENAMER_LICENSE_KEY' ) ? (string) REELAS_IMAGE_RENAMER_LICENSE_KEY : '';

		/**
		 * The licence key for this site.
		 *
		 * @param string $key Key.
		 */
		return (string) apply_filters( 'reelas_image_renamer_license_key', $key );
	}
}
