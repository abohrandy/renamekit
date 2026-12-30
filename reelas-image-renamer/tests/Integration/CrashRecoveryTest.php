<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer as LogInstaller;
use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Rename\MetaRemapper;
use ReelasImageRenamer\Rename\ReferenceStore;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Rename\StringReplacer;
use ReelasImageRenamer\Tests\Fixture\FixtureBuilder;
use WP_UnitTestCase;

/**
 * A worker can be killed at any moment. A rename writes a pending log row first, so whatever point it
 * stopped at, the rename can be finished: files moved, links rewritten, attachment updated, logged,
 * redirected, and still undoable byte for byte.
 */
final class CrashRecoveryTest extends WP_UnitTestCase {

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
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		parent::tear_down();
	}

	private function basedir(): string {
		return wp_normalize_path( (string) realpath( wp_upload_dir()['basedir'] ) );
	}

	/**
	 * Leave the site exactly as a worker killed at the given phase would.
	 *
	 * @param string $phase before_moves, after_files, after_links or after_meta.
	 * @return int Pending log row ID.
	 */
	private function crash_at( string $phase ): int {
		$plan = ( new RenameService() )->plan( $this->fx->hero, 'Golden Sunset!' );
		$this->assertTrue( $plan->ok(), implode( '; ', $plan->errors ) );

		$main   = (string) array_key_first( $plan->map );
		$log_id = ( new LogRepository() )->insert(
			array(
				'attachment_id' => $this->fx->hero,
				'old_name'      => basename( $main ),
				'new_name'      => basename( $plan->map[ $main ] ),
				'old_stem'      => $plan->old_stem,
				'new_stem'      => $plan->new_stem,
				'old_urls'      => array_keys( $plan->map ),
				'new_urls'      => array_values( $plan->map ),
				'batch_id'      => 'job-crash',
				'status'        => 'pending',
			)
		);
		$this->assertGreaterThan( 0, $log_id );

		if ( 'before_moves' === $phase ) {
			return $log_id;
		}

		foreach ( $plan->map as $old => $new ) {
			if ( is_file( $this->basedir() . '/' . $old ) ) {
				rename( $this->basedir() . '/' . $old, $this->basedir() . '/' . $new ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulating a worker that moved the files.
			}
		}
		if ( 'after_files' === $phase ) {
			return $log_id;
		}

		$uploads_path = (string) wp_parse_url( (string) wp_upload_dir()['baseurl'], PHP_URL_PATH );
		( new ReferenceStore() )->process( new StringReplacer( $plan->map, $uploads_path ), array( $plan->old_stem ), true, array( 'exclude_attachment_id' => $this->fx->hero ) );
		if ( 'after_links' === $phase ) {
			return $log_id;
		}

		$remapper = new MetaRemapper();
		update_post_meta( $this->fx->hero, '_wp_attached_file', wp_slash( $plan->map[ $main ] ) );
		foreach ( array( '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) as $key ) {
			$value = get_post_meta( $this->fx->hero, $key, true );
			if ( is_array( $value ) ) {
				update_post_meta( $this->fx->hero, $key, wp_slash( $remapper->remap( $value, $plan->map, $plan->dir ) ) );
			}
		}

		return $log_id;
	}

	/**
	 * @dataProvider phases
	 */
	public function test_a_rename_killed_at_any_point_can_be_finished( string $phase ): void {
		$before = $this->fx->snapshot();
		$log_id = $this->crash_at( $phase );

		$recovered = ( new RenameService() )->recover_pending( $this->fx->hero );
		$this->assertNull( $recovered, $recovered ? $recovered->get_error_message() : '' );

		$after = $this->fx->snapshot();
		foreach ( $this->fx->refs as $name => $ref ) {
			if ( $ref['hero'] ) {
				$this->assertStringNotContainsString( 'IMG_9402', $after['rows'][ $name ], "{$name} still mentions the old name" );
				$this->assertStringContainsString( 'golden-sunset', $after['rows'][ $name ], "{$name} was not updated" );
			} else {
				$this->assertSame( $before['rows'][ $name ], $after['rows'][ $name ], "{$name} must not change" );
			}
		}
		$this->assertSame( 'golden-sunset', ( new RenameService() )->current_stem( $this->fx->hero ) );
		$this->assertSame( 'golden-sunset-scaled.jpg', wp_basename( (string) get_attached_file( $this->fx->hero ) ) );

		$files = $this->fx->file_hashes();
		$this->assertArrayNotHasKey( 'IMG_9402-scaled.jpg', $files, 'Old files must be gone.' );
		$this->assertSame( $before['files']['IMG_9402-scaled.jpg'], $files['golden-sunset-scaled.jpg'], 'File content must be unchanged.' );

		$row = ( new LogRepository() )->get( $log_id );
		$this->assertSame( 'done', $row->status, 'The rename must now be logged as done.' );
		$this->assertCount( 1, ( new LogRepository() )->by_batch( 'job-crash' ) );
		$this->assertNull( ( new LogRepository() )->pending_for( $this->fx->hero ), 'Nothing may stay pending.' );
	}

	public function phases(): array {
		return array(
			'before any file moved'          => array( 'before_moves' ),
			'after the files moved'          => array( 'after_files' ),
			'after the links were rewritten' => array( 'after_links' ),
			'after the attachment was saved' => array( 'after_meta' ),
		);
	}

	/**
	 * @dataProvider phases
	 */
	public function test_a_recovered_rename_can_be_undone_byte_for_byte( string $phase ): void {
		$before = $this->fx->snapshot();
		$log_id = $this->crash_at( $phase );

		$this->assertNull( ( new RenameService() )->recover_pending( $this->fx->hero ) );
		$undo = ( new RenameService() )->undo( $log_id );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );

		$this->assertSame( $before['rows'], $this->fx->snapshot()['rows'] );
		$this->assertSame( $before['files'], $this->fx->file_hashes() );
		$this->assertSame( $before['meta'], $this->fx->attachment_meta( $this->fx->hero ) );
	}

	/**
	 * @dataProvider phases
	 */
	public function test_a_recovered_rename_gets_its_redirects( string $phase ): void {
		global $wpdb;
		$log_id = $this->crash_at( $phase );

		$this->assertNull( ( new RenameService() )->recover_pending( $this->fx->hero ) );

		$table = Installer::redirects_table();
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE log_id = %d", $log_id ) ); // phpcs:ignore WordPress.DB
		$this->assertGreaterThan( 5, $count, 'The crashed rename must not be left without redirects.' );
	}

	public function test_an_unfinished_rename_is_hidden_from_undo_and_batch_lists(): void {
		$log_id = $this->crash_at( 'after_files' );

		$undo = ( new RenameService() )->undo( $log_id );
		$this->assertWPError( $undo );
		$this->assertSame( 'unfinished', $undo->get_error_code() );
		$this->assertCount( 0, ( new LogRepository() )->by_batch( 'job-crash' ), 'A bulk undo must not pick up an unfinished rename.' );
	}

	public function test_a_new_rename_first_finishes_the_unfinished_one(): void {
		$this->crash_at( 'after_files' );

		$result = ( new RenameService() )->rename( $this->fx->hero, 'Another Name' );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'another-name', ( new RenameService() )->current_stem( $this->fx->hero ) );
		$this->assertCount( 2, ( new LogRepository() )->recent() );
		$this->assertNull( ( new LogRepository() )->pending_for( $this->fx->hero ) );
	}

	public function test_finishing_twice_changes_nothing(): void {
		$this->crash_at( 'after_meta' );
		$this->assertNull( ( new RenameService() )->recover_pending( $this->fx->hero ) );
		$once = $this->fx->snapshot();

		$this->assertNull( ( new RenameService() )->recover_pending( $this->fx->hero ), 'Nothing is pending any more.' );
		$this->assertEquals( $once, $this->fx->snapshot() );
	}

	public function test_a_pending_entry_for_a_deleted_attachment_is_discarded(): void {
		global $wpdb;
		$log_id = $this->crash_at( 'before_moves' );
		wp_delete_attachment( $this->fx->hero, true );

		$result = ( new RenameService() )->complete_pending( $log_id );

		$this->assertWPError( $result );
		$this->assertSame( 'attachment_gone', $result->get_error_code() );
		$this->assertNull( ( new LogRepository() )->get( $log_id ) );
		unset( $wpdb );
	}

	public function test_a_held_lock_defers_the_recovery(): void {
		$this->crash_at( 'after_files' );
		add_option( RenameService::LOCK_PREFIX . $this->fx->hero, (string) time(), '', false );

		$result = ( new RenameService() )->recover_pending( $this->fx->hero );

		$this->assertWPError( $result );
		$this->assertSame( 'locked', $result->get_error_code() );
		$this->assertNotNull( ( new LogRepository() )->pending_for( $this->fx->hero ), 'The entry stays pending until the other worker is done.' );
		delete_option( RenameService::LOCK_PREFIX . $this->fx->hero );
	}

	public function test_a_normal_rename_never_leaves_a_pending_row(): void {
		$result = ( new RenameService() )->rename( $this->fx->hero, 'Golden Sunset!' );

		$this->assertIsArray( $result );
		$this->assertNull( ( new LogRepository() )->pending_for( $this->fx->hero ) );
		$this->assertSame( 'done', ( new LogRepository() )->get( $result['log_id'] )->status );
	}
}
