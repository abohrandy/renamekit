<?php
/**
 * Talks to the Reelas Image Renamer suggestion service.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Ai;

use ReelasImageRenamer\Premium\Licensing\License;
use WP_Error;

/**
 * Every method checks first that Pro is licensed, that the owner has agreed, and that a service address is set.
 * Until all three are true no request is made, so no image or site data leaves the site.
 *
 * What is sent: the licence key and a one-way fingerprint of the site address (once, to get a token); then, per
 * suggestion, the request id, language, output type and the downscaled image. Never the site address, a file path
 * or any user data.
 */
class ApiClient {

	/**
	 * Why a request cannot be made yet, or null when it can.
	 *
	 * @return WP_Error|null
	 */
	public function not_ready(): ?WP_Error {
		if ( ! License::is_active() ) {
			return new WP_Error( 'no_licence', __( 'AI suggestions need an active Reelas Image Renamer Pro licence.', 'reelas-image-renamer' ) );
		}
		if ( ! Settings::has_consent() ) {
			return new WP_Error( 'no_consent', __( 'Turn on AI suggestions first. Nothing is sent until you agree.', 'reelas-image-renamer' ) );
		}
		if ( '' === Settings::api_url() ) {
			return new WP_Error( 'not_configured', __( 'The suggestion service address is not set up on this site yet.', 'reelas-image-renamer' ) );
		}
		return null;
	}

	/**
	 * Ask for a short-lived token. Sends the licence key and a site fingerprint, nothing else.
	 *
	 * @return WP_Error|null
	 */
	public function activate(): ?WP_Error {
		$not_ready = $this->not_ready();
		if ( null !== $not_ready ) {
			return $not_ready;
		}

		$key = License::key();
		if ( '' === $key ) {
			return new WP_Error( 'no_license_key', __( 'No licence key was found for this site.', 'reelas-image-renamer' ) );
		}

		$result = $this->send(
			'POST',
			'/v1/auth/activate',
			array(
				'license_key' => $key,
				// A one-way fingerprint so the service can count sites; the address itself is never sent.
				'site_id'     => hash( 'sha256', home_url() ),
			),
			false
		);
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		Settings::update(
			array(
				'token'         => (string) ( $result['token'] ?? '' ),
				'token_expires' => (int) strtotime( (string) ( $result['expires_at'] ?? '' ) ),
			)
		);
		return null;
	}

	/**
	 * A valid token, activating first when needed.
	 *
	 * @return string|WP_Error
	 */
	private function token() {
		$settings = Settings::get();
		if ( '' !== $settings['token'] && (int) $settings['token_expires'] > time() + 60 ) {
			return (string) $settings['token'];
		}

		$error = $this->activate();
		if ( null !== $error ) {
			return $error;
		}
		return (string) Settings::get()['token'];
	}

	/**
	 * Ask for a suggestion for one image.
	 *
	 * @param string $request_id Unique id; repeating it never charges twice.
	 * @param string $bytes      Image bytes (already downscaled).
	 * @param string $mime       image/jpeg, image/png or image/webp.
	 * @param string $mode       alt, filename or both.
	 * @return array<string,mixed>|WP_Error candidates, alt, credits_remaining, cached.
	 */
	public function suggest( string $request_id, string $bytes, string $mime, string $mode ) {
		$not_ready = $this->not_ready();
		if ( null !== $not_ready ) {
			return $not_ready;
		}

		$result = $this->authorised(
			'POST',
			'/v1/suggest',
			array(
				'request_id' => $request_id,
				'locale'     => str_replace( '_', '-', get_locale() ),
				'mode'       => $mode,
				'mime'       => $mime,
				'image'      => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transport encoding for the image, not obfuscation.
			),
			60
		);

		if ( is_array( $result ) && isset( $result['credits_remaining'] ) ) {
			$this->remember_balance( (int) $result['credits_remaining'] );
		}
		return $result;
	}

	/**
	 * Fetch the balance from the service.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public function credits() {
		$not_ready = $this->not_ready();
		if ( null !== $not_ready ) {
			return $not_ready;
		}

		$result = $this->authorised( 'GET', '/v1/credits', null, 20 );
		if ( is_array( $result ) && isset( $result['balance'] ) ) {
			$this->remember_balance( (int) $result['balance'] );
		}
		return $result;
	}

	/**
	 * Keep the last balance the service told us about.
	 *
	 * @param int $balance Credits left.
	 */
	private function remember_balance( int $balance ): void {
		Settings::update(
			array(
				'balance'    => $balance,
				'balance_at' => time(),
			)
		);
	}

	/**
	 * A request with the token; if the token was refused, get a new one and try once more.
	 *
	 * @param string                   $method  GET or POST.
	 * @param string                   $path    Path.
	 * @param array<string,mixed>|null $body    JSON body.
	 * @param int                      $timeout Seconds.
	 * @return array<string,mixed>|WP_Error
	 */
	private function authorised( string $method, string $path, ?array $body, int $timeout ) {
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$token = $this->token();
			if ( $token instanceof WP_Error ) {
				return $token;
			}

			$result = $this->send( $method, $path, $body, true, $timeout );
			if ( $result instanceof WP_Error && 'invalid_token' === $result->get_error_code() && 0 === $attempt ) {
				Settings::update(
					array(
						'token'         => '',
						'token_expires' => 0,
					)
				);
				continue;
			}
			return $result;
		}

		return new WP_Error( 'invalid_token', __( 'The suggestion service did not accept this site. Please try again.', 'reelas-image-renamer' ) );
	}

	/**
	 * One HTTP request.
	 *
	 * @param string                   $method  GET or POST.
	 * @param string                   $path    Path.
	 * @param array<string,mixed>|null $body    JSON body.
	 * @param bool                     $auth    Send the token.
	 * @param int                      $timeout Seconds.
	 * @return array<string,mixed>|WP_Error
	 */
	private function send( string $method, string $path, ?array $body, bool $auth, int $timeout = 20 ) {
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'Reelas Image Renamer/' . REELAS_IMAGE_RENAMER_VERSION,
		);
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( $auth ) {
			$headers['Authorization'] = 'Bearer ' . (string) Settings::get()['token'];
		}

		$response = wp_remote_request(
			Settings::api_url() . $path,
			array(
				'method'  => $method,
				'timeout' => $timeout,
				'headers' => $headers,
				'body'    => null === $body ? null : wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'service_unreachable', __( 'The suggestion service could not be reached. You were not charged. Please try again later.', 'reelas-image-renamer' ) );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		if ( $status >= 200 && $status < 300 ) {
			return $decoded;
		}

		$code    = (string) ( $decoded['error']['code'] ?? 'service_error' );
		$message = (string) ( $decoded['error']['message'] ?? __( 'The suggestion service returned an error.', 'reelas-image-renamer' ) );
		$error   = new WP_Error( 402 === $status ? 'insufficient_credits' : $code, $message, array( 'status' => $status ) );

		if ( 402 === $status && isset( $decoded['credits_remaining'] ) ) {
			$this->remember_balance( (int) $decoded['credits_remaining'] );
		}
		return $error;
	}
}
