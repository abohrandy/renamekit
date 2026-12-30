<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer as LogInstaller;
use ReelasImageRenamer\Premium\Admin\BulkScreen;
use ReelasImageRenamer\Premium\Bulk\BulkService;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Premium\Plugin;
use ReelasImageRenamer\Premium\Rules\PostTypeRules;
use ReelasImageRenamer\Settings\Settings;
use ReelasImageRenamer\Tests\Fixture\BulkFixture;
use ReelasImageRenamer\Upload\UploadCleaner;
use WP_Ajax_UnitTestCase;

/**
 * Pro admin screens, tabs and per post type rules.
 */
final class ProAdminTest extends WP_Ajax_UnitTestCase {

	/** @var BulkFixture */
	private $fx;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		LogInstaller::install();
		Installer::install();
		add_filter( 'reelas_image_renamer_pro_active', '__return_true' );
		delete_option( Settings::OPTION );
		delete_option( PostTypeRules::OPTION );

		$this->fx = new BulkFixture();
		$this->fx->destroy();
		( new BulkScreen() )->register();
		$_GET  = array();
		$_POST = array();
	}

	public function tear_down(): void {
		$this->fx->destroy();
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		$_GET  = array();
		$_POST = array();
		parent::tear_down();
	}

	private function html( callable $draw ): string {
		ob_start();
		$draw();
		return (string) ob_get_clean();
	}

	private function ajax( int $job_id, ?string $nonce = null ): array {
		$_POST = array(
			'nonce' => $nonce ?? wp_create_nonce( 'reelas_image_renamer_bulk_run' ),
			'job'   => $job_id,
		);
		try {
			$this->_handleAjax( 'reelas_image_renamer_bulk_run' );
		} catch ( \WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( \WPAjaxDieStopException $e ) {
			unset( $e );
		}
		$response             = json_decode( $this->_last_response, true );
		$this->_last_response = '';
		return is_array( $response ) ? $response : array();
	}

	public function test_pro_tabs_appear_with_a_licence_and_the_log_stays_last(): void {
		$tabs = Plugin::add_tabs(
			array(
				'upload' => 'U',
				'alt'    => 'A',
				'log'    => 'L',
			)
		);

		$this->assertSame( array( 'upload', 'alt', 'bulk', 'ai', 'credits', 'rules', 'redirects', 'log' ), array_keys( $tabs ) );
	}

	public function test_only_the_redirects_tab_remains_after_the_licence_lapses(): void {
		remove_all_filters( 'reelas_image_renamer_pro_active' );

		$tabs = Plugin::add_tabs(
			array(
				'upload' => 'U',
				'alt'    => 'A',
				'log'    => 'L',
			)
		);

		$this->assertSame( array( 'upload', 'alt', 'redirects', 'log' ), array_keys( $tabs ) );
	}

	public function test_a_name_rule_applies_to_uploads_for_that_post_type(): void {
		update_option( PostTypeRules::OPTION, array( 'post_type_rules' => array( 'page' => '{post_type}-{post_title}-{original}' ) ) );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About Us',
			)
		);
		$post = self::factory()->post->create( array( 'post_title' => 'News' ) );

		$_REQUEST['post_id'] = $page;
		$on_page             = ( new UploadCleaner() )->filter_upload( array( 'name' => 'IMG_5.JPG' ) );
		$_REQUEST['post_id'] = $post;
		$on_post             = ( new UploadCleaner() )->filter_upload( array( 'name' => 'IMG_5.JPG' ) );
		unset( $_REQUEST['post_id'] );

		$this->assertSame( 'page-about-us-5.jpg', $on_page['name'] );
		$this->assertSame( '5.jpg', $on_post['name'], 'A post type without a rule keeps the normal behaviour.' );
	}

	public function test_name_rules_are_ignored_without_a_licence(): void {
		update_option( PostTypeRules::OPTION, array( 'post_type_rules' => array( 'page' => 'page-{original}' ) ) );
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$_REQUEST['post_id'] = $page;
		$result              = ( new UploadCleaner() )->filter_upload( array( 'name' => 'IMG_5.JPG' ) );
		unset( $_REQUEST['post_id'] );

		$this->assertSame( '5.jpg', $result['name'] );
	}

	public function test_pro_tokens_are_available_in_the_upload_pattern(): void {
		$settings = Settings::get();
		update_option( Settings::OPTION, array_merge( $settings, array( 'pattern' => '{year}-{post_type}-{original}' ) ) );
		$post = self::factory()->post->create();

		$_REQUEST['post_id'] = $post;
		$result              = ( new UploadCleaner() )->filter_upload( array( 'name' => 'IMG_7.JPG' ) );
		unset( $_REQUEST['post_id'] );

		$this->assertSame( gmdate( 'Y' ) . '-post-7.jpg', $result['name'] );
	}

	public function test_rules_are_sanitized(): void {
		$clean = PostTypeRules::sanitize(
			array(
				'post_type_rules' => array(
					'Page' => '<b>{post_title}</b>',
					'post' => '   ',
					'x y'  => 'a',
				),
			)
		);

		$this->assertSame(
			array(
				'page' => 'b{post_title}b',
				'xy'   => 'a',
			),
			$clean['post_type_rules']
		);
	}

	public function test_the_preview_page_lists_names_and_requires_a_backup_checkbox(): void {
		$this->fx->create( 3 );
		$result = ( new BulkService() )->preview(
			array(
				'scope'          => 'needs_cleaning',
				'pattern'        => 'bulk-{original}',
				'strip_prefixes' => true,
			)
		);

		$_GET = array( 'preview' => $result['token'] );
		$html = $this->html( array( new BulkScreen(), 'render' ) );

		$this->assertStringContainsString( 'nothing has been changed yet', $html );
		$this->assertStringContainsString( 'IMG_0001.jpg', $html );
		$this->assertStringContainsString( 'bulk-0001.jpg', $html );
		$this->assertStringContainsString( 'name="backup"', $html );
		$this->assertStringContainsString( 'value="reelas_image_renamer_bulk_apply"', $html );
		$this->assertStringContainsString( 'Rename 3 images', $html );
	}

	public function test_an_expired_preview_asks_for_a_new_one(): void {
		$_GET = array( 'preview' => 'abcdefghij0123456789' );
		$html = $this->html( array( new BulkScreen(), 'render' ) );

		$this->assertStringContainsString( 'expired', $html );
		$this->assertStringNotContainsString( 'reelas_image_renamer_bulk_apply', $html );
	}

	public function test_the_job_page_shows_progress_and_controls(): void {
		$this->fx->create( 3 );
		$service = new BulkService();
		$preview = $service->preview(
			array(
				'pattern'        => 'bulk-{original}',
				'strip_prefixes' => true,
			)
		);
		$job_id  = $service->start( $preview['token'], true );

		$_GET = array( 'job' => $job_id );
		$html = $this->html( array( new BulkScreen(), 'render' ) );

		$this->assertStringContainsString( 'id="reelas-image-renamer-progress"', $html );
		$this->assertStringContainsString( 'data-status="running"', $html );
		$this->assertStringContainsString( 'value="pause"', $html );
		$this->assertStringContainsString( 'value="cancel"', $html );
		$this->assertStringNotContainsString( 'value="undo"', $html, 'Undo is offered only once work has been done.' );
	}

	public function test_the_ajax_endpoint_runs_a_batch_and_reports_progress(): void {
		$this->fx->create( 4 );
		$service = new BulkService();
		$job_id  = $service->start(
			$service->preview(
				array(
					'pattern'        => 'bulk-{original}',
					'strip_prefixes' => true,
				)
			)['token'],
			true
		);

		$response = $this->ajax( (int) $job_id );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'done', $response['data']['status'] );
		$this->assertSame( 100, $response['data']['percent'] );
		$this->assertSame( 4, $response['data']['counts']['done'] );
		$this->assertSame( array(), $this->fx->broken_references() );
	}

	public function test_the_ajax_endpoint_refuses_other_users_and_bad_nonces(): void {
		$this->fx->create( 2 );
		$service = new BulkService();
		$job_id  = (int) $service->start( $service->preview( array( 'pattern' => 'bulk-{original}' ) )['token'], true );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$response = $this->ajax( $job_id );
		$this->assertFalse( $response['success'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST = array(
			'nonce' => 'bad',
			'job'   => $job_id,
		);
		$this->expectException( \WPAjaxDieStopException::class );
		$this->_handleAjax( 'reelas_image_renamer_bulk_run' );
	}
}
