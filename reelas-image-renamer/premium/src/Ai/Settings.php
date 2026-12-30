<?php
/**
 * AI suggestion settings: consent, connection and the cached credit balance.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Ai;

/**
 * Stored in one option that is not autoloaded. Nothing is sent to the suggestion service unless consent is on.
 */
final class Settings {

	const OPTION = 'reelas_image_renamer_ai';

	/**
	 * Defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'consent'       => false,
			'consent_at'    => 0,
			'consent_user'  => 0,
			'auto_apply'    => false,
			'token'         => '',
			'token_expires' => 0,
			'balance'       => null,
			'balance_at'    => 0,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Change some settings, keeping the rest.
	 *
	 * @param array<string,mixed> $patch New values.
	 */
	public static function update( array $patch ): void {
		update_option( self::OPTION, array_merge( self::get(), $patch ), false );
	}

	/**
	 * The service address: the REELAS_IMAGE_RENAMER_API_URL constant, or the reelas_image_renamer_api_url filter. Empty until configured.
	 *
	 * @return string
	 */
	public static function api_url(): string {
		$url = defined( 'REELAS_IMAGE_RENAMER_API_URL' ) ? (string) REELAS_IMAGE_RENAMER_API_URL : '';

		/**
		 * Address of the Reelas Image Renamer suggestion service.
		 *
		 * @param string $url Address without a trailing slash.
		 */
		return rtrim( (string) apply_filters( 'reelas_image_renamer_api_url', $url ), '/' );
	}

	/**
	 * Whether the owner agreed to send images to the suggestion service.
	 *
	 * @return bool
	 */
	public static function has_consent(): bool {
		return ! empty( self::get()['consent'] );
	}

	/**
	 * Record the owner's agreement.
	 *
	 * @param int $user_id Who agreed (0 for WP-CLI).
	 */
	public static function grant_consent( int $user_id ): void {
		self::update(
			array(
				'consent'      => true,
				'consent_at'   => time(),
				'consent_user' => $user_id,
			)
		);
	}

	/**
	 * Withdraw consent and forget the connection. The service is not contacted again.
	 */
	public static function revoke_consent(): void {
		self::update(
			array(
				'consent'       => false,
				'consent_at'    => 0,
				'consent_user'  => 0,
				'auto_apply'    => false,
				'token'         => '',
				'token_expires' => 0,
			)
		);
	}

	/**
	 * Last known credit balance, or null if never fetched.
	 *
	 * @return int|null
	 */
	public static function balance(): ?int {
		$balance = self::get()['balance'];
		return null === $balance ? null : (int) $balance;
	}
}
