<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer as LogInstaller;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Premium\Redirects\Handler;
use ReelasImageRenamer\Premium\Redirects\Repository;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Tests\Fixture\FixtureBuilder;
use WP_UnitTestCase;

/**
 * FR-7: a request to an old file URL returns 301 to the new one.
 */
final class RedirectsTest extends WP_UnitTestCase {

	/** @var FixtureBuilder */
	private $fx;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		LogInstaller::install();
		Installer::install();
		add_filter( 'reelas_image_renamer_pro_active', '__return_true' );

		$this->fx = new FixtureBuilder();
		$this->fx->cleanup();
		$this->fx->build();
	}

	public function tear_down(): void {
		$this->fx->cleanup();
		remove_all_filters( 'wp_redirect' );
		remove_filter( 'reelas_image_renamer_pro_active', '__return_true' );
		parent::tear_down();
	}

	private function uploads_path(): string {
		return rtrim( (string) wp_parse_url( (string) wp_upload_dir()['baseurl'], PHP_URL_PATH ), '/' );
	}

	private function old_path( string $name = 'IMG_9402-scaled.jpg' ): string {
		// The upload sub-directory already starts with a slash (for example "/2026/11").
		return $this->uploads_path() . wp_upload_dir()['subdir'] . '/' . $name;
	}

	private function rename_hero( string $name = 'Golden Sunset!' ): array {
		$result = ( new RenameService() )->rename( $this->fx->hero, $name );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	/**
	 * Request a URL path as a visitor would and return the redirect, or null when none is sent.
	 */
	private function request( string $uri ): ?RedirectCaught {
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) {
				throw new RedirectCaught( (string) $location, (int) $status );
			},
			10,
			2
		);

		$this->go_to( $uri );
		$GLOBALS['wp_query']->set_404();

		try {
			( new Handler() )->maybe_redirect();
		} catch ( RedirectCaught $caught ) {
			remove_all_filters( 'wp_redirect' );
			return $caught;
		}

		remove_all_filters( 'wp_redirect' );
		return null;
	}

	public function test_a_redirect_is_recorded_for_every_renamed_file(): void {
		$plan   = ( new RenameService() )->plan( $this->fx->hero, 'Golden Sunset!' );
		$result = $this->rename_hero();

		global $wpdb;
		$table = Installer::redirects_table();
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE log_id = %d", $result['log_id'] ) ); // phpcs:ignore WordPress.DB

		$this->assertSame( count( $plan->map ), $count );
		$this->assertGreaterThan( 5, $count );
	}

	public function test_fr7_an_old_url_returns_301_to_the_new_one(): void {
		$this->rename_hero();

		$caught = $this->request( $this->old_path() );

		$this->assertNotNull( $caught, 'The old URL must redirect.' );
		$this->assertSame( 301, $caught->status );
		$this->assertStringEndsWith( $this->uploads_path() . wp_upload_dir()['subdir'] . '/golden-sunset-scaled.jpg', $caught->location );
		$this->assertStringStartsWith( 'http', $caught->location );
	}

	public function test_every_old_size_redirects_to_the_matching_new_size(): void {
		$this->rename_hero();

		foreach ( array(
			'IMG_9402-150x150.jpg' => 'golden-sunset-150x150.jpg',
			'IMG_9402.jpg'         => 'golden-sunset.jpg',
			'IMG_9402@2x.jpg'      => 'golden-sunset@2x.jpg',
			'IMG_9402.jpg.webp'    => 'golden-sunset.jpg.webp',
		) as $old => $new ) {
			$caught = $this->request( $this->old_path( $old ) );
			$this->assertNotNull( $caught, "{$old} must redirect" );
			// The Location header is percent-encoded (@ becomes %40), which is the same file for any client.
			$this->assertStringEndsWith( '/' . $new, rawurldecode( $caught->location ) );
		}
	}

	public function test_the_query_string_is_kept(): void {
		$this->rename_hero();

		$caught = $this->request( $this->old_path() . '?ver=3&foo=bar' );

		$this->assertNotNull( $caught );
		$this->assertStringEndsWith( 'golden-sunset-scaled.jpg?ver=3&foo=bar', $caught->location );
	}

	public function test_a_percent_encoded_request_is_matched(): void {
		$this->rename_hero();

		$encoded = str_replace( '_', '%5F', $this->old_path() );
		$caught  = $this->request( $encoded );

		$this->assertNotNull( $caught );
		$this->assertStringEndsWith( 'golden-sunset-scaled.jpg', $caught->location );
	}

	public function test_missing_files_without_a_redirect_are_left_alone(): void {
		$this->rename_hero();

		$this->assertNull( $this->request( $this->old_path( 'never-existed.jpg' ) ) );
		$this->assertNull( $this->request( '/some/other/missing-page/' ) );
		$this->assertNull( $this->request( '/wp-content/themes/x/IMG_9402-scaled.jpg' ) );
	}

	public function test_pages_that_exist_are_never_redirected(): void {
		$this->rename_hero();
		$post = self::factory()->post->create();

		add_filter(
			'wp_redirect',
			static function ( $location, $status ) {
				throw new RedirectCaught( (string) $location, (int) $status );
			},
			10,
			2
		);
		$this->go_to( get_permalink( $post ) );
		( new Handler() )->maybe_redirect();
		$this->assertTrue( true, 'No redirect was sent for a page that exists.' );
	}

	public function test_undo_removes_the_redirects(): void {
		$result = $this->rename_hero();
		$this->assertNotNull( $this->request( $this->old_path() ) );

		$this->assertIsArray( ( new RenameService() )->undo( $result['log_id'] ) );

		$this->assertNull( ( new Repository() )->resolve( $this->old_path() ), 'The old URL works again, so its redirect must be gone.' );
	}

	public function test_chains_resolve_to_the_final_file_and_undo_peels_one_layer(): void {
		$first  = $this->rename_hero( 'Golden Sunset!' );
		$second = $this->rename_hero( 'Sunset Final' );
		$this->assertIsArray( $first );

		$caught = $this->request( $this->old_path() );
		$this->assertNotNull( $caught );
		$this->assertStringEndsWith( 'sunset-final-scaled.jpg', $caught->location, 'A to B to C must go straight to C.' );

		$this->assertIsArray( ( new RenameService() )->undo( $second['log_id'] ) );

		$caught = $this->request( $this->old_path() );
		$this->assertNotNull( $caught );
		$this->assertStringEndsWith( 'golden-sunset-scaled.jpg', $caught->location, 'After undoing the second rename the first redirect still applies.' );
	}

	public function test_a_loop_redirects_nowhere(): void {
		$repo = new Repository();
		$a    = $this->uploads_path() . '/2026/11/a.jpg';
		$b    = $this->uploads_path() . '/2026/11/b.jpg';
		$repo->add_many( array( $a => $b ), 901 );
		$repo->add_many( array( $b => $a ), 902 );

		$this->assertNull( $repo->resolve( $a ) );
		$this->assertNull( $repo->resolve( $b ) );
	}

	public function test_redirects_keep_working_after_the_licence_lapses_but_none_are_created(): void {
		$this->rename_hero();

		remove_filter( 'reelas_image_renamer_pro_active', '__return_true' );
		add_filter( 'reelas_image_renamer_pro_active', '__return_false' );

		$this->assertNotNull( $this->request( $this->old_path() ), 'Existing redirects must keep working.' );

		$result = ( new RenameService() )->rename( $this->fx->hero, 'Another Name' );
		$this->assertIsArray( $result );

		global $wpdb;
		$table = Installer::redirects_table();
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE log_id = %d", $result['log_id'] ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, $count, 'Creating redirects needs an active licence.' );

		remove_filter( 'reelas_image_renamer_pro_active', '__return_false' );
	}
}
