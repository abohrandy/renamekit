<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Admin\AltTextReport;
use ReelasImageRenamer\Admin\AttachmentUi;
use ReelasImageRenamer\Log\Installer;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Settings\Settings;
use ReelasImageRenamer\Upload\UploadCleaner;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * Regression tests for the review fixes: one field on the edit screen, sanitised pop-up names, private
 * post titles kept out of file names, month labels that do not shift, and a complete network uninstall.
 */
final class ReviewFixesTest extends WP_UnitTestCase {

	/** @var int[] */
	private $ids = array();

	public function set_up(): void {
		parent::set_up();
		Installer::install();
		delete_option( Settings::OPTION );
		unset( $_REQUEST['post_id'] );
	}

	public function tear_down(): void {
		foreach ( $this->ids as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->ids = array();
		unset( $_REQUEST['post_id'] );
		delete_option( 'timezone_string' );
		// The uninstall test drops the log table; put it back for the tests that run after this one.
		Installer::install();
		parent::tear_down();
	}

	private function admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * A real attachment with a file in the uploads folder.
	 */
	private function image( string $filename ): int {
		$path = wp_upload_dir()['path'] . '/' . $filename;
		$img  = imagecreatetruecolor( 60, 60 );
		imagejpeg( $img, $path );
		imagedestroy( $img );
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => pathinfo( $filename, PATHINFO_FILENAME ),
				'post_status'    => 'inherit',
			),
			$path
		);
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
		$this->ids[] = (int) $id;
		return (int) $id;
	}

	public function test_the_rename_field_is_not_shown_on_the_edit_screen(): void {
		$this->admin();
		$id     = $this->image( 'reviewfix-field.jpg' );
		$fields = ( new AttachmentUi() )->add_field( array(), get_post( $id ) );

		$this->assertArrayHasKey( 'reelas_image_renamer_name', $fields, 'The field stays in the media pop-up.' );
		$this->assertArrayHasKey( 'show_in_edit', $fields['reelas_image_renamer_name'] );
		$this->assertFalse( $fields['reelas_image_renamer_name']['show_in_edit'], 'The edit screen already has its own rename box.' );
	}

	public function test_a_name_typed_in_the_media_pop_up_is_sanitised(): void {
		$this->admin();
		$id = $this->image( 'reviewfix-popup.jpg' );

		( new AttachmentUi() )->save_field( array( 'ID' => $id ), array( 'reelas_image_renamer_name' => '<b>Golden</b> Sunset' ) );

		$this->assertSame( 'golden-sunset', ( new RenameService() )->current_stem( $id ), 'Markup must be stripped before the name is built.' );
	}

	public function test_a_private_post_title_is_not_put_in_the_file_name_of_someone_who_cannot_edit_it(): void {
		update_option( Settings::OPTION, array( 'pattern' => '{post_title}-{original}' ) );
		$author = self::factory()->user->create( array( 'role' => 'editor' ) );
		$post   = self::factory()->post->create(
			array(
				'post_title'  => 'Secret Merger Plan',
				'post_status' => 'private',
				'post_author' => $author,
			)
		);

		$_REQUEST['post_id'] = $post;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$outsider = ( new UploadCleaner() )->filter_upload( array( 'name' => 'IMG_5.JPG' ) );
		$this->assertStringNotContainsString( 'secret', $outsider['name'], 'A user who cannot edit the post must not see its title.' );

		wp_set_current_user( $author );
		$owner = ( new UploadCleaner() )->filter_upload( array( 'name' => 'IMG_5.JPG' ) );
		$this->assertStringContainsString( 'secret-merger-plan', $owner['name'], 'A user who can edit the post still gets its title.' );

		wp_set_current_user( 0 );
		$anonymous = ( new UploadCleaner() )->filter_upload( array( 'name' => 'IMG_5.JPG' ) );
		$this->assertStringNotContainsString( 'secret', $anonymous['name'] );
	}

	public function test_month_labels_do_not_shift_in_a_western_time_zone(): void {
		update_option( 'timezone_string', 'America/Los_Angeles' );
		$this->admin();
		$id = $this->image( 'reviewfix-month.jpg' );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_date'     => '2026-12-01 09:00:00',
				'post_date_gmt' => '2026-12-01 17:00:00',
			)
		);
		delete_transient( AltTextReport::MONTHS_CACHE );

		$method = new ReflectionMethod( AltTextReport::class, 'months' );
		$method->setAccessible( true );
		$months = $method->invoke( new AltTextReport() );
		delete_transient( AltTextReport::MONTHS_CACHE );

		$this->assertArrayHasKey( '202612', $months );
		$this->assertSame( 'December 2026', $months['202612'], 'The label must name the month the image was uploaded in.' );
	}

	public function test_uninstall_clears_the_months_cache_and_asks_for_every_site(): void {
		update_option( Settings::OPTION, array_merge( Settings::get(), array( 'delete_data_on_uninstall' => true ) ) );
		set_transient( AltTextReport::MONTHS_CACHE, array( '202612' => 'December 2026' ), HOUR_IN_SECONDS );

		$asked = array();
		add_action(
			'pre_get_sites',
			static function ( $query ) use ( &$asked ) {
				$asked[] = $query->query_vars['number'];
			}
		);

		define( 'WP_UNINSTALL_PLUGIN', 'reelas-image-renamer/reelas-image-renamer.php' );
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertFalse( get_transient( AltTextReport::MONTHS_CACHE ), 'The cached month list must be removed on uninstall.' );

		if ( is_multisite() ) {
			$this->assertNotEmpty( $asked, 'A network uninstall must list the sites.' );
			foreach ( $asked as $number ) {
				$this->assertSame( 0, (int) $number, 'get_sites() defaults to 100, so a larger network would be only partly cleaned.' );
			}
		}
	}
}
