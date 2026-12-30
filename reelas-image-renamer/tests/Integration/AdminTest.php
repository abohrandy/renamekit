<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Admin\AltTextReport;
use ReelasImageRenamer\Admin\AttachmentUi;
use ReelasImageRenamer\Admin\Notices;
use ReelasImageRenamer\Admin\SettingsPage;
use ReelasImageRenamer\Log\Installer;
use ReelasImageRenamer\Settings\Settings;
use ReelasImageRenamer\Tests\Fixture\FixtureBuilder;
use WP_Ajax_UnitTestCase;

/**
 * Admin screens: rename field, log and undo screen, alt-text report (FR-5).
 */
final class AdminTest extends WP_Ajax_UnitTestCase {

	/** @var FixtureBuilder */
	private $fx;

	public function set_up(): void {
		parent::set_up();
		Installer::install();
		$this->fx = new FixtureBuilder();
		$this->fx->cleanup();
		$this->fx->build();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new AltTextReport() )->register();
		$_GET = array();
	}

	public function tear_down(): void {
		$this->fx->cleanup();
		$_GET  = array();
		$_POST = array();
		delete_transient( Notices::KEY . get_current_user_id() );
		parent::tear_down();
	}

	private function image_without_alt( string $title ): int {
		$id = self::factory()->attachment->create_object(
			array(
				'post_title'     => $title,
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'file'           => $title . '.jpg',
			)
		);
		return (int) $id;
	}

	private function report_html( array $query = array() ): string {
		$_GET = array_merge(
			array(
				'page' => 'reelas-image-renamer',
				'tab'  => 'alt',
			),
			$query
		);
		ob_start();
		( new AltTextReport() )->render();
		return (string) ob_get_clean();
	}

	private function ajax( array $post ): array {
		$_POST = array_merge( array( 'nonce' => wp_create_nonce( AltTextReport::NONCE_ACTION ) ), $post );
		try {
			$this->_handleAjax( 'reelas_image_renamer_save_alt' );
		} catch ( \WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( \WPAjaxDieStopException $e ) {
			unset( $e );
		}
		$response             = json_decode( $this->_last_response, true );
		$this->_last_response = '';
		return is_array( $response ) ? $response : array();
	}

	public function test_fr5_lists_every_image_without_alt_text_and_only_those(): void {
		$missing_a = $this->image_without_alt( 'needs-alt-a' );
		$missing_b = $this->image_without_alt( 'needs-alt-b' );
		$has_alt   = $this->image_without_alt( 'has-alt' );
		update_post_meta( $has_alt, '_wp_attachment_image_alt', 'A real description' );
		$empty_alt = $this->image_without_alt( 'empty-alt' );
		update_post_meta( $empty_alt, '_wp_attachment_image_alt', '' );

		$html = $this->report_html();

		$this->assertStringContainsString( 'needs-alt-a.jpg', $html );
		$this->assertStringContainsString( 'needs-alt-b.jpg', $html );
		$this->assertStringContainsString( 'empty-alt.jpg', $html, 'An empty alt value counts as missing.' );
		$this->assertStringNotContainsString( 'has-alt.jpg', $html );
		$this->assertStringContainsString( 'data-id="' . $missing_a . '"', $html );
		$this->assertStringContainsString( 'data-id="' . $missing_b . '"', $html );
	}

	public function test_fr5_saving_writes_the_alt_meta(): void {
		$id = $this->image_without_alt( 'save-me' );

		$response = $this->ajax(
			array(
				'id'   => $id,
				'mode' => 'save',
				'alt'  => '  A red bicycle <b>leaning</b> on a wall ',
			)
		);

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'A red bicycle leaning on a wall', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertStringNotContainsString( 'save-me.jpg', $this->report_html(), 'Once saved it leaves the missing list.' );
	}

	public function test_fr5_empty_alt_is_rejected(): void {
		$id       = $this->image_without_alt( 'empty-try' );
		$response = $this->ajax(
			array(
				'id'   => $id,
				'mode' => 'save',
				'alt'  => '   ',
			)
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( '', (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_fr5_decorative_images_are_hidden_and_can_be_restored(): void {
		$id = $this->image_without_alt( 'just-a-divider' );

		$this->assertTrue(
			$this->ajax(
				array(
					'id'   => $id,
					'mode' => 'decorative',
				)
			)['success']
		);
		$this->assertStringNotContainsString( 'just-a-divider.jpg', $this->report_html() );
		$this->assertStringContainsString( 'just-a-divider.jpg', $this->report_html( array( 'show' => 'decorative' ) ) );

		$this->assertTrue(
			$this->ajax(
				array(
					'id'   => $id,
					'mode' => 'undecorate',
				)
			)['success']
		);
		$this->assertStringContainsString( 'just-a-divider.jpg', $this->report_html() );
	}

	public function test_fr5_search_filter(): void {
		$this->image_without_alt( 'beach-sunset' );
		$this->image_without_alt( 'mountain-view' );

		$html = $this->report_html( array( 's' => 'beach' ) );
		$this->assertStringContainsString( 'beach-sunset.jpg', $html );
		$this->assertStringNotContainsString( 'mountain-view.jpg', $html );
	}

	public function test_fr5_users_who_cannot_edit_the_image_are_refused(): void {
		$id = $this->image_without_alt( 'not-yours' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$response = $this->ajax(
			array(
				'id'   => $id,
				'mode' => 'save',
				'alt'  => 'Hacked',
			)
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( '', (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_fr5_a_bad_nonce_is_refused(): void {
		$id    = $this->image_without_alt( 'bad-nonce' );
		$_POST = array(
			'nonce' => 'nope',
			'id'    => $id,
			'mode'  => 'save',
			'alt'   => 'x',
		);
		$this->expectException( \WPAjaxDieStopException::class );
		$this->_handleAjax( 'reelas_image_renamer_save_alt' );
	}

	public function test_media_modal_field_renames_when_the_attachment_is_saved(): void {
		$ui   = new AttachmentUi();
		$post = array( 'ID' => $this->fx->hero );

		$out = $ui->save_field( $post, array( 'reelas_image_renamer_name' => 'Golden Sunset' ) );

		$this->assertArrayNotHasKey( 'errors', $out );
		$this->assertSame( 'golden-sunset-scaled.jpg', wp_basename( (string) get_attached_file( $this->fx->hero ) ) );
	}

	public function test_media_modal_field_reports_a_refusal_without_changing_anything(): void {
		add_filter(
			'reelas_image_renamer_offload_plugin_detected',
			static function () {
				return 'Test Offload';
			}
		);
		$before = $this->fx->snapshot();

		$out = ( new AttachmentUi() )->save_field( array( 'ID' => $this->fx->hero ), array( 'reelas_image_renamer_name' => 'Golden Sunset' ) );
		remove_all_filters( 'reelas_image_renamer_offload_plugin_detected' );

		$this->assertStringContainsString( 'Test Offload', $out['errors']['reelas_image_renamer_name']['errors'][0] );
		$this->assertEquals( $before, $this->fx->snapshot() );
	}

	public function test_media_modal_field_does_nothing_when_the_name_is_unchanged(): void {
		$before = $this->fx->snapshot();
		( new AttachmentUi() )->save_field( array( 'ID' => $this->fx->hero ), array( 'reelas_image_renamer_name' => 'IMG_9402' ) );
		$this->assertEquals( $before, $this->fx->snapshot() );
	}

	public function test_users_without_permission_cannot_rename_through_the_field(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$before = $this->fx->snapshot();

		( new AttachmentUi() )->save_field( array( 'ID' => $this->fx->hero ), array( 'reelas_image_renamer_name' => 'Golden Sunset' ) );

		$this->assertEquals( $before, $this->fx->snapshot() );
	}

	public function test_edit_screen_box_requires_a_valid_nonce(): void {
		$_POST  = array(
			'reelas_image_renamer_nonce' => 'bad',
			'reelas_image_renamer_name'  => 'Golden Sunset',
		);
		$before = $this->fx->snapshot();
		( new AttachmentUi() )->save_meta_box( $this->fx->hero );
		$this->assertEquals( $before, $this->fx->snapshot() );

		$_POST = array(
			'reelas_image_renamer_nonce' => wp_create_nonce( 'reelas_image_renamer_rename_' . $this->fx->hero ),
			'reelas_image_renamer_name'  => 'Golden Sunset',
		);
		( new AttachmentUi() )->save_meta_box( $this->fx->hero );
		$this->assertSame( 'golden-sunset-scaled.jpg', wp_basename( (string) get_attached_file( $this->fx->hero ) ) );
	}

	public function test_log_screen_lists_renames_with_an_undo_form(): void {
		$result = ( new \ReelasImageRenamer\Rename\RenameService() )->rename( $this->fx->hero, 'Golden Sunset' );
		$this->assertIsArray( $result );

		$_GET = array(
			'page' => 'reelas-image-renamer',
			'tab'  => 'log',
		);
		ob_start();
		( new SettingsPage() )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'IMG_9402-scaled.jpg', $html );
		$this->assertStringContainsString( 'golden-sunset-scaled.jpg', $html );
		$this->assertStringContainsString( 'name="action" value="reelas_image_renamer_undo"', $html );
		$this->assertStringContainsString( 'name="log_id" value="' . $result['log_id'] . '"', $html );
		$this->assertStringContainsString( '_wpnonce', $html );
	}

	public function test_settings_page_is_empty_for_users_without_permission(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		( new SettingsPage() )->render();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_uninstall_choice_is_stored(): void {
		( new SettingsPage() )->register_setting();
		update_option( Settings::OPTION, array( 'delete_data_on_uninstall' => '1' ) );
		$this->assertTrue( Settings::get()['delete_data_on_uninstall'] );
	}
}
