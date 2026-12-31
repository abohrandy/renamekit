<?php
/**
 * Sends a 301 for requests to old file URLs (FR-7).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Redirects;

/**
 * Runs on every request but does work only for 404s under the uploads path. It keeps working
 * after a licence expires, so lapsing never breaks links that were already redirected.
 */
final class Handler {

	/**
	 * Redirect storage.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Create the handler.
	 *
	 * @param Repository|null $repository Redirect storage.
	 */
	public function __construct( ?Repository $repository = null ) {
		$this->repository = $repository ?? new Repository();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 1 );
	}

	/**
	 * Redirect when a missing upload has a recorded new location.
	 */
	public function maybe_redirect(): void {
		if ( ! is_404() ) {
			return;
		}

		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( '' === $uri ) {
			return;
		}

		$path = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );

		$baseurl      = (string) wp_upload_dir()['baseurl'];
		$uploads_path = rtrim( (string) wp_parse_url( $baseurl, PHP_URL_PATH ), '/' ) . '/';
		if ( 0 !== strpos( $path, $uploads_path ) ) {
			return;
		}

		$target = $this->repository->resolve( $path );
		if ( null === $target ) {
			return;
		}

		$parts  = (array) wp_parse_url( $baseurl );
		$origin = ( $parts['scheme'] ?? 'http' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$query  = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$url    = $origin . implode( '/', array_map( 'rawurlencode', explode( '/', $target ) ) ) . ( '' !== $query ? '?' . $query : '' );

		wp_redirect( $url, 301, 'Reelas Image Renamer' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The target is built from our own table on this site's uploads host.
		exit;
	}
}
