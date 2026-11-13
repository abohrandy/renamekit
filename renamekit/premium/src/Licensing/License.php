<?php
/**
 * Pro licence check. A stub until the Freemius SDK is wired in.
 *
 * @package RenameKit
 */

namespace RenameKit\Premium\Licensing;

/**
 * Single place that answers "is Pro unlocked?". Freemius integration will hook the filter below
 * (or replace this class) so nothing else has to change.
 */
final class License {

	/**
	 * Whether a valid, unexpired Pro licence is active on this site.
	 *
	 * Until Freemius is connected this is false unless RENAMEKIT_FORCE_PRO is defined (development and
	 * tests) or a filter says otherwise.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		$forced = defined( 'RENAMEKIT_FORCE_PRO' ) && RENAMEKIT_FORCE_PRO;

		/**
		 * Whether Pro features are unlocked.
		 *
		 * @param bool $active Current answer.
		 */
		return (bool) apply_filters( 'renamekit_pro_active', $forced );
	}
}
