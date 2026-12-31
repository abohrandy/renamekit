<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Tests\Fixture\FixtureBuilder;
use WP_UnitTestCase;

/**
 * Multisite: sub-sites keep their files under uploads/sites/N, and each site has its own log table.
 * These tests run only when the suite is started in multisite mode (WP_MULTISITE=1).
 */
final class MultisiteTest extends WP_UnitTestCase {

	public function test_rename_and_undo_work_on_a_sub_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only. Run the suite with WP_MULTISITE=1.' );
		}

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );

		Installer::install();
		$this->assertStringContainsString( '/sites/' . $blog_id, wp_upload_dir()['baseurl'], 'The sub-site must use its own uploads folder.' );

		$fx = new FixtureBuilder();
		$fx->cleanup();
		$fx->build();
		$before = $fx->snapshot();

		$service = new RenameService();
		$result  = $service->rename( $fx->hero, 'Golden Sunset!' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		$after = $fx->snapshot();
		foreach ( $fx->refs as $name => $ref ) {
			if ( $ref['hero'] ) {
				$this->assertStringNotContainsString( 'IMG_9402', $after['rows'][ $name ], "{$name} still mentions the old name" );
				$this->assertStringContainsString( 'golden-sunset', $after['rows'][ $name ], "{$name} was not updated" );
			} else {
				$this->assertSame( $before['rows'][ $name ], $after['rows'][ $name ], "{$name} must not change" );
			}
		}

		$undo = $service->undo( $result['log_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( $before['rows'], $fx->snapshot()['rows'] );
		$this->assertSame( $before['files'], $fx->file_hashes() );

		$fx->cleanup();
		restore_current_blog();
	}

	public function test_each_site_has_its_own_log_table(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only. Run the suite with WP_MULTISITE=1.' );
		}

		$blog_id = self::factory()->blog->create();
		$main    = Installer::table();

		switch_to_blog( $blog_id );
		$sub = Installer::table();
		restore_current_blog();

		$this->assertNotSame( $main, $sub );
		$this->assertStringContainsString( (string) $blog_id . '_reelas_image_renamer_log', $sub );
	}
}
