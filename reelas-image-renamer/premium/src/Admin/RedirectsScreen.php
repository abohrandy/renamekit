<?php
/**
 * Redirects screen: status and a server self-test (FR-7).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Admin;

use ReelasImageRenamer\Admin\Notices;
use ReelasImageRenamer\Premium\Redirects\Repository;

/**
 * Media > Reelas Image Renamer > Redirects.
 */
final class RedirectsScreen {

	const TAB = 'redirects';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'reelas_image_renamer_render_tab_' . self::TAB, array( $this, 'render' ) );
		add_action( 'admin_post_reelas_image_renamer_redirect_test', array( $this, 'handle_test' ) );
	}

	/**
	 * Check that the web server lets WordPress answer for a missing upload, by requesting a
	 * temporary redirect through the site itself.
	 */
	public function handle_test(): void {
		check_admin_referer( 'reelas_image_renamer_redirect_test' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'reelas-image-renamer' ), '', array( 'response' => 403 ) );
		}

		$uploads      = wp_upload_dir();
		$uploads_path = rtrim( (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ), '/' );
		$token        = wp_generate_password( 8, false, false );
		$old          = $uploads_path . '/reelas-image-renamer-test-' . $token . '.jpg';
		$new          = $uploads_path . '/reelas-image-renamer-test-target.jpg';

		$repository = new Repository();
		$repository->add_many( array( $old => $new ), 0 );

		$response = wp_remote_head(
			rtrim( (string) $uploads['baseurl'], '/' ) . '/reelas-image-renamer-test-' . $token . '.jpg',
			array(
				'redirection' => 0,
				'timeout'     => 10,
				// Same rule WordPress itself uses for requests to its own site.
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
			)
		);
		$repository->remove_by_path( $old );

		if ( is_wp_error( $response ) ) {
			Notices::add( 'warning', __( 'The test could not reach this site from the server itself, so it is unknown whether redirects work. Open an old image URL in a private window to check.', 'reelas-image-renamer' ) );
		} elseif ( 301 === (int) wp_remote_retrieve_response_code( $response ) ) {
			Notices::add( 'success', __( 'Redirects work on this server: a request for a renamed file gets a 301 to the new one.', 'reelas-image-renamer' ) );
		} else {
			Notices::add( 'error', __( 'Your web server answered the missing file itself instead of passing it to WordPress, so old image URLs will not redirect. See the server rules below.', 'reelas-image-renamer' ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'reelas-image-renamer',
					'tab'  => self::TAB,
				),
				admin_url( 'upload.php' )
			)
		);
		exit;
	}

	/**
	 * Output the tab.
	 */
	public function render(): void {
		$count = ( new Repository() )->count();
		?>
		<h2><?php esc_html_e( 'Redirects from old file URLs', 'reelas-image-renamer' ); ?></h2>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: number of redirects */
					_n( '%d redirect is stored.', '%d redirects are stored.', $count, 'reelas-image-renamer' ),
					$count
				)
			);
			?>
		</p>
		<p class="description"><?php esc_html_e( 'When you rename an image, its old address sends visitors and search engines to the new one with a permanent (301) redirect. Undoing a rename removes its redirects. Existing redirects keep working even if your licence expires.', 'reelas-image-renamer' ); ?></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="reelas_image_renamer_redirect_test" />
			<?php wp_nonce_field( 'reelas_image_renamer_redirect_test' ); ?>
			<?php submit_button( __( 'Test redirects on this server', 'reelas-image-renamer' ), 'secondary' ); ?>
		</form>

		<h3><?php esc_html_e( 'If the test fails', 'reelas-image-renamer' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Some servers answer a missing image themselves and never ask WordPress. Add one of these rules so that missing files in the uploads folder are handed to WordPress.', 'reelas-image-renamer' ); ?></p>
		<p><strong>Nginx</strong></p>
		<pre class="reelas-image-renamer-code" tabindex="0" aria-label="<?php esc_attr_e( 'Nginx rule', 'reelas-image-renamer' ); ?>">location ~* ^/wp-content/uploads/ {
	try_files $uri /index.php?$args;
}</pre>
		<p><strong>Apache (.htaccess)</strong></p>
		<pre class="reelas-image-renamer-code" tabindex="0" aria-label="<?php esc_attr_e( 'Apache rule', 'reelas-image-renamer' ); ?>">RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^wp-content/uploads/ /index.php [L]</pre>
		<?php
	}
}
