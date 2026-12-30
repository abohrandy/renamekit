<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Settings\Settings;
use WP_UnitTestCase;

/**
 * FR-1 and FR-2 acceptance tests in a real WordPress.
 */
final class UploadCleanerTest extends WP_UnitTestCase {

	/**
	 * Create a real JPEG in the temp dir and sideload it under a given original name.
	 *
	 * @return int Attachment ID.
	 */
	private function upload( string $original_name, int $post_id = 0 ): int {
		$tmp = wp_tempnam( 'reelas-image-renamer' );
		$img = imagecreatetruecolor( 40, 40 );
		imagejpeg( $img, $tmp );
		imagedestroy( $img );

		$id = media_handle_sideload(
			array(
				'name'     => $original_name,
				'tmp_name' => $tmp,
			),
			$post_id
		);
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$this->created[] = $id;
		return $id;
	}

	private function stored_name( int $id ): string {
		return wp_basename( (string) get_attached_file( $id ) );
	}

	/**
	 * Attachments created by the current test, deleted with their files afterwards.
	 *
	 * @var int[]
	 */
	private $created = array();

	public function set_up(): void {
		parent::set_up();
		$this->created = array();
		$this->remove_leftover_files();
		delete_option( Settings::OPTION );
		unset( $_REQUEST['post_id'] );
	}

	public function tear_down(): void {
		foreach ( $this->created as $id ) {
			wp_delete_attachment( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * Files from earlier runs survive database rollbacks and would cause name collisions.
	 */
	private function remove_leftover_files(): void {
		$dir      = wp_upload_dir()['path'];
		$patterns = array( 'my-photo*', 'big-photo*', '9402*', 'img-9402*', 'x-photo*', 'MixedCase*', '*-' . gmdate( 'Y-m-d' ) . '*' );
		foreach ( $patterns as $pattern ) {
			foreach ( (array) glob( $dir . '/' . $pattern ) as $file ) {
				wp_delete_file( $file );
			}
		}
	}

	public function test_fr1_prd_acceptance_example(): void {
		$id = $this->upload( 'My Photo (1) é.JPG' );
		$this->assertSame( 'my-photo-1-e.jpg', $this->stored_name( $id ) );
	}

	public function test_fr1_second_upload_gets_numeric_suffix(): void {
		$first  = $this->upload( 'My Photo (1) é.JPG' );
		$second = $this->upload( 'My Photo (1) é.JPG' );
		$this->assertSame( 'my-photo-1-e.jpg', $this->stored_name( $first ) );
		$this->assertSame( 'my-photo-1-e-1.jpg', $this->stored_name( $second ) );
	}

	public function test_fr1_generated_sizes_use_clean_base(): void {
		$tmp = wp_tempnam( 'reelas-image-renamer' );
		$img = imagecreatetruecolor( 1600, 1200 );
		imagejpeg( $img, $tmp );
		imagedestroy( $img );
		$id              = media_handle_sideload(
			array(
				'name'     => 'Big Photo ÄÖ.JPG',
				'tmp_name' => $tmp,
			),
			0
		);
		$this->created[] = $id;
		$meta            = wp_get_attachment_metadata( $id );
		$this->assertStringStartsWith( 'big-photo-ao', wp_basename( $meta['file'] ) );
		foreach ( $meta['sizes'] as $size ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9\-.]+$/', $size['file'] );
		}
	}

	public function test_fr2_camera_prefix_stripped(): void {
		$id = $this->upload( 'IMG_9402.JPG' );
		$this->assertSame( '9402.jpg', $this->stored_name( $id ) );
	}

	public function test_fr2_camera_prefix_kept_when_disabled(): void {
		update_option( Settings::OPTION, array( 'strip_prefixes' => false ) );
		$id = $this->upload( 'IMG_9402.JPG' );
		$this->assertSame( 'img-9402.jpg', $this->stored_name( $id ) );
	}

	public function test_fr2_pattern_tokens_render(): void {
		update_option( Settings::OPTION, array( 'pattern' => '{site}-{post_title}-{date}' ) );
		// The post title is used only for someone who may edit that post.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$post                = self::factory()->post->create( array( 'post_title' => 'Summer Sale' ) );
		$_REQUEST['post_id'] = $post;

		$id       = $this->upload( 'PXL_1.JPG', $post );
		$expected = sanitize_title( get_bloginfo( 'name' ) ) . '-summer-sale-' . current_time( 'Y-m-d' ) . '.jpg';
		$this->assertSame( $expected, $this->stored_name( $id ) );
	}

	public function test_fr2_unknown_tokens_never_printed_raw(): void {
		update_option( Settings::OPTION, array( 'pattern' => 'x-{bogus}-{original}' ) );
		$id   = $this->upload( 'Photo.JPG' );
		$name = $this->stored_name( $id );
		$this->assertSame( 'x-photo.jpg', $name );
		$this->assertStringNotContainsString( 'bogus', $name );
	}

	public function test_disabled_leaves_wordpress_default_behaviour(): void {
		update_option( Settings::OPTION, array( 'clean_on_upload' => false ) );
		$id = $this->upload( 'MixedCase.JPG' );
		$this->assertSame( 'MixedCase.jpg', $this->stored_name( $id ) );
	}

	public function test_settings_sanitized_on_save_through_settings_api(): void {
		( new \ReelasImageRenamer\Admin\SettingsPage() )->register_setting();
		update_option(
			Settings::OPTION,
			array(
				'pattern'        => '<script>{site}</script>',
				'max_length'     => 5,
				'retention_days' => 9999,
			)
		);
		$saved = get_option( Settings::OPTION );
		$this->assertStringNotContainsString( '<', $saved['pattern'] );
		$this->assertSame( 20, $saved['max_length'] );
		$this->assertSame( 365, $saved['retention_days'] );
	}

	public function test_settings_page_requires_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'dashboard' );
		$page = new \ReelasImageRenamer\Admin\SettingsPage();
		ob_start();
		$page->render();
		$this->assertSame( '', ob_get_clean() );
	}
}
