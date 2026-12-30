<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Admin\AltTextReport;
use ReelasImageRenamer\Admin\MediaColumn;
use ReelasImageRenamer\Admin\SettingsPage;
use ReelasImageRenamer\Log\Installer as LogInstaller;
use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Premium\Admin\BulkScreen;
use ReelasImageRenamer\Premium\Admin\RedirectsScreen;
use ReelasImageRenamer\Premium\Bulk\BulkService;
use ReelasImageRenamer\Premium\Bulk\JobRepository;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Premium\Plugin;
use ReelasImageRenamer\Tests\Fixture\BulkFixture;
use WP_UnitTestCase;

/**
 * Accessibility, responsiveness and wording of the admin screens, from the audit.
 */
final class UiMarkupTest extends WP_UnitTestCase {

	/** @var BulkFixture */
	private $fx;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		LogInstaller::install();
		Installer::install();
		add_filter( 'reelas_image_renamer_pro_active', '__return_true' );
		add_filter( 'reelas_image_renamer_settings_tabs', array( Plugin::class, 'add_tabs' ) );
		add_action( 'reelas_image_renamer_render_tab_bulk', array( new BulkScreen(), 'render' ) );
		add_action( 'reelas_image_renamer_render_tab_redirects', array( new RedirectsScreen(), 'render' ) );

		$this->fx = new BulkFixture();
		$this->fx->destroy();
		$_GET = array();
	}

	public function tear_down(): void {
		$this->fx->destroy();
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		wp_dequeue_style( 'reelas-image-renamer-admin' );
		wp_dequeue_script( 'reelas-image-renamer-alt' );
		wp_dequeue_script( 'reelas-image-renamer-bulk' );
		$_GET = array();
		parent::tear_down();
	}

	private function page( string $tab, array $extra = array() ): string {
		$_GET = array_merge(
			array(
				'page' => 'reelas-image-renamer',
				'tab'  => $tab,
			),
			$extra
		);
		ob_start();
		( new SettingsPage() )->render();
		return (string) ob_get_clean();
	}

	private function image( string $file ): int {
		return (int) self::factory()->attachment->create_object(
			array(
				'post_title'     => $file,
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'file'           => $file,
			)
		);
	}

	public function test_tabs_are_a_labelled_navigation_with_the_current_page_marked(): void {
		$html = $this->page( 'upload' );

		$this->assertStringContainsString( '<nav class="nav-tab-wrapper" aria-label="Reelas Image Renamer sections">', $html );
		$this->assertStringNotContainsString( '<h2 class="nav-tab-wrapper"', $html, 'Tabs are links, not a heading.' );
		$this->assertSame( 1, substr_count( $html, 'aria-current="page"' ), 'Exactly one tab is the current page.' );
		$this->assertMatchesRegularExpression( '/class="nav-tab nav-tab-active" href="[^"]*tab=upload"\s+aria-current="page"/', $html );
	}

	public function test_every_tab_starts_with_a_heading(): void {
		foreach ( array( 'upload', 'alt', 'log', 'bulk' ) as $tab ) {
			$this->assertStringContainsString( '<h2>', $this->page( $tab ), "The {$tab} tab needs a heading." );
		}
	}

	public function test_alt_text_rows_name_the_image_in_every_label_and_button(): void {
		$this->image( 'ui-a11y-test.jpg' );

		$html = $this->page( 'alt' );

		$this->assertStringContainsString( 'Alt text for ui-a11y-test.jpg', $html );
		$this->assertStringContainsString( 'aria-label="Save alt text for ui-a11y-test.jpg"', $html );
		$this->assertStringContainsString( 'aria-label="Mark ui-a11y-test.jpg as decorative"', $html );
		$this->assertStringContainsString( '<th scope="row" data-label="File">', $html, 'The file name is the row header.' );
		$this->assertStringContainsString( 'reelas-image-renamer-responsive', $html );
		$this->assertStringContainsString( 'id="reelas-image-renamer-count" tabindex="-1"', $html, 'Focus needs somewhere to land when a row disappears.' );
	}

	public function test_the_alt_text_filters_have_labels(): void {
		$this->image( 'ui-a11y-filters.jpg' );
		$html = $this->page( 'alt' );

		foreach ( array( 'reelas-image-renamer-filter-show', 'reelas-image-renamer-filter-month', 'reelas-image-renamer-filter-search' ) as $id ) {
			$this->assertStringContainsString( 'for="' . $id . '"', $html );
			$this->assertStringContainsString( 'id="' . $id . '"', $html );
		}
	}

	public function test_table_cells_carry_their_column_name_for_the_phone_layout(): void {
		$this->image( 'ui-labels.jpg' );
		( new LogRepository() )->insert(
			array(
				'attachment_id' => 1,
				'old_name'      => 'a.jpg',
				'new_name'      => 'b.jpg',
				'old_stem'      => 'a',
				'new_stem'      => 'b',
				'old_urls'      => array( 'a.jpg' ),
				'new_urls'      => array( 'b.jpg' ),
			)
		);

		$alt = $this->page( 'alt' );
		$log = $this->page( 'log' );

		$this->assertStringContainsString( 'data-label="Alt text"', $alt );
		$this->assertStringContainsString( 'data-label="Actions"', $alt );
		foreach ( array( 'Date (UTC)', 'Media item', 'Old name', 'New name', 'Places updated', 'Status', 'Undo' ) as $label ) {
			$this->assertStringContainsString( 'data-label="' . $label . '"', $log );
		}
		$this->assertStringContainsString( 'class="widefat striped reelas-image-renamer-responsive"', $log );
	}

	public function test_the_log_says_in_progress_for_a_fresh_pending_rename_and_unfinished_for_an_old_one(): void {
		global $wpdb;
		$log   = new LogRepository();
		$row   = array(
			'attachment_id' => 1,
			'old_name'      => 'a.jpg',
			'new_name'      => 'b.jpg',
			'old_stem'      => 'a',
			'new_stem'      => 'b',
			'old_urls'      => array( 'a.jpg' ),
			'new_urls'      => array( 'b.jpg' ),
			'status'        => 'pending',
		);
		$fresh = $log->insert( $row );

		$this->assertStringContainsString( 'In progress', $this->page( 'log' ) );
		$this->assertStringNotContainsString( 'Unfinished', $this->page( 'log' ) );

		$wpdb->update( LogInstaller::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ) ), array( 'id' => $fresh ) );

		$html = $this->page( 'log' );
		$this->assertStringContainsString( 'Unfinished (will be completed automatically)', $html );
		$this->assertStringNotContainsString( 'In progress', $html );
	}

	public function test_undo_buttons_say_which_rename_they_undo(): void {
		( new LogRepository() )->insert(
			array(
				'attachment_id' => 1,
				'old_name'      => 'holiday-photo.jpg',
				'new_name'      => 'x.jpg',
				'old_stem'      => 'holiday-photo',
				'new_stem'      => 'x',
				'old_urls'      => array( 'holiday-photo.jpg' ),
				'new_urls'      => array( 'x.jpg' ),
			)
		);

		$this->assertStringContainsString( 'aria-label="Undo the rename of holiday-photo.jpg"', $this->page( 'log' ) );
	}

	public function test_the_job_progress_bar_is_exposed_to_assistive_technology(): void {
		$job = ( new JobRepository() )->create( 'rename', array( array( 1, 'a' ), array( 2, 'b' ) ), array() );

		$html = $this->page( 'bulk', array( 'job' => $job ) );

		$this->assertStringContainsString( 'role="progressbar"', $html );
		$this->assertStringContainsString( 'aria-valuemin="0"', $html );
		$this->assertStringContainsString( 'aria-valuemax="100"', $html );
		$this->assertStringContainsString( 'aria-valuenow="0"', $html );
		$this->assertStringContainsString( 'role="status"', $html, 'The text summary is still announced.' );
		$this->assertStringContainsString( 'Running. 0 done, 2 waiting, 0 failed.', $html, 'The placeholders must be filled in.' );
		$this->assertStringNotContainsString( '{status}', $html );
	}

	public function test_the_preview_says_the_usage_figure_is_an_estimate(): void {
		$this->fx->create( 2 );
		$service = new BulkService();
		$result  = $service->preview(
			array(
				'pattern'        => 'bulk-{original}',
				'strip_prefixes' => true,
			)
		);

		$html = $this->page( 'bulk', array( 'preview' => $result['token'] ) );

		$this->assertStringContainsString( 'Used in (estimate)', $html );
		$this->assertMatchesRegularExpression( '/About \d+ places?/', $html );
	}

	public function test_the_month_list_is_cached_and_cleared_when_images_change(): void {
		$report = new AltTextReport();
		$report->register();
		$this->image( 'ui-cache.jpg' );
		delete_transient( AltTextReport::MONTHS_CACHE );

		$this->page( 'alt' );
		$this->assertIsArray( get_transient( AltTextReport::MONTHS_CACHE ), 'The list is cached after the first visit.' );

		do_action( 'add_attachment', 1 );
		$this->assertFalse( get_transient( AltTextReport::MONTHS_CACHE ), 'A new image clears the cache.' );

		$this->page( 'alt' );
		do_action( 'delete_attachment', 1 );
		$this->assertFalse( get_transient( AltTextReport::MONTHS_CACHE ), 'A deleted image clears the cache.' );
	}

	public function test_the_stylesheet_loads_on_the_screen_and_scripts_get_translated_messages(): void {
		$_GET = array( 'tab' => 'alt' );
		( new SettingsPage() )->enqueue( 'media_page_reelas-image-renamer' );

		$this->assertTrue( wp_style_is( 'reelas-image-renamer-admin', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'reelas-image-renamer-alt', 'enqueued' ) );
		$this->assertStringContainsString( 'reelasImageRenamerAlt', (string) wp_scripts()->get_data( 'reelas-image-renamer-alt', 'data' ) );
		$this->assertStringContainsString( 'Network error', (string) wp_scripts()->get_data( 'reelas-image-renamer-alt', 'data' ) );

		wp_dequeue_style( 'reelas-image-renamer-admin' );
		( new SettingsPage() )->enqueue( 'edit.php' );
		$this->assertFalse( wp_style_is( 'reelas-image-renamer-admin', 'enqueued' ), 'Other admin screens are left alone.' );
	}

	public function test_the_bulk_script_gets_its_wording_from_php(): void {
		$_GET = array(
			'tab' => 'bulk',
			'job' => '1',
		);
		( new BulkScreen() )->enqueue( 'media_page_reelas-image-renamer' );

		$data = (string) wp_scripts()->get_data( 'reelas-image-renamer-bulk', 'data' );
		$this->assertStringContainsString( 'reelasImageRenamerBulk', $data );
		$this->assertStringContainsString( '{status}. {done} done, {waiting} waiting, {failed} failed.', $data );
		$this->assertStringContainsString( 'Finished. Updating this page in a moment.', $data );
	}

	public function test_server_rule_samples_are_named_and_unstyled_inline(): void {
		$html = $this->page( 'redirects' );

		$this->assertStringContainsString( 'class="reelas-image-renamer-code"', $html );
		$this->assertStringContainsString( 'aria-label="Nginx rule"', $html );
		$this->assertStringNotContainsString( 'style=', $html );
	}

	public function test_the_media_list_rename_link_names_the_file(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->image( 'IMG_5555.jpg' );

		ob_start();
		( new MediaColumn() )->render( MediaColumn::COLUMN, $id );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'aria-label="Rename IMG_5555.jpg"', $html );
	}

	public function test_the_stylesheet_has_the_phone_layout_and_follows_the_admin_colour_scheme(): void {
		$css = (string) file_get_contents( REELAS_IMAGE_RENAMER_DIR . 'assets/css/admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading our own file in a test.

		$this->assertStringContainsString( '@media (max-width: 782px)', $css );
		$this->assertStringContainsString( 'var(--wp-admin-theme-color', $css );
		$this->assertStringContainsString( 'prefers-reduced-motion', $css );
		$this->assertStringContainsString( 'min-height: 44px', $css );

		// The filter bar and settings fields get the same phone-sized targets as the table buttons.
		foreach ( array( '.reelas-image-renamer-screen select', '.reelas-image-renamer-screen input[type="search"]', '.reelas-image-renamer-screen input[type="number"]', '.reelas-image-renamer-screen .button' ) as $selector ) {
			$this->assertStringContainsString( $selector, $css );
		}
		$this->assertStringNotContainsString( 'transition: width', $css, 'Animate transform, not layout.' );
	}

	public function test_templates_have_no_hard_coded_colours_in_inline_styles(): void {
		$files = array_merge(
			(array) glob( REELAS_IMAGE_RENAMER_DIR . 'src/Admin/*.php' ),
			(array) glob( REELAS_IMAGE_RENAMER_DIR . 'premium/src/Admin/*.php' )
		);
		$this->assertNotEmpty( $files );

		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading our own source in a test.
			$this->assertDoesNotMatchRegularExpression( '/style="[^"]*#[0-9a-fA-F]{3,8}/', $code, basename( $file ) . ' has a hard-coded colour in an inline style; use the stylesheet.' );
		}
	}
}
