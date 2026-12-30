<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer;
use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Rename\FileMover;
use ReelasImageRenamer\Rename\ReferenceStore;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Rename\StringReplacer;
use ReelasImageRenamer\Tests\Fixture\FixtureBuilder;
use WP_Error;
use WP_UnitTestCase;

/**
 * FR-3 (rename with reference updates), FR-4 (undo) and FR-12 (refusals) on the fixture site.
 */
final class RenameEngineTest extends WP_UnitTestCase {

	/** @var FixtureBuilder */
	private $fx;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Installer::install();
		$this->fx = new FixtureBuilder();
		$this->fx->cleanup();
		$this->fx->build();
	}

	public function tear_down(): void {
		$this->fx->cleanup();
		remove_all_filters( 'reelas_image_renamer_offload_plugin_detected' );
		parent::tear_down();
	}

	private function service(): RenameService {
		return new RenameService();
	}

	private function basedir(): string {
		return wp_normalize_path( (string) realpath( wp_upload_dir()['basedir'] ) );
	}

	/**
	 * Rename the hero to a new name and return the result, failing the test on error.
	 */
	private function rename_hero( string $name = 'Golden Sunset!' ): array {
		$result = $this->service()->rename( $this->fx->hero, $name );
		$this->assertNotWPError( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	public function test_dry_run_reports_everything_and_changes_nothing(): void {
		$before = $this->fx->snapshot();
		$plan   = $this->service()->plan( $this->fx->hero, 'Golden Sunset!' );

		$this->assertTrue( $plan->ok(), implode( '; ', $plan->errors ) );
		$this->assertSame( 'IMG_9402', $plan->old_stem );
		$this->assertSame( 'golden-sunset', $plan->new_stem );

		$new_names = array_map( 'basename', array_values( $plan->map ) );
		foreach ( array( 'golden-sunset-scaled.jpg', 'golden-sunset.jpg', 'golden-sunset@2x.jpg', 'golden-sunset.jpg.webp', 'golden-sunset-scaled.jpg.webp', 'golden-sunset-640x480.jpg', 'golden-sunset-640x480.jpg.webp', 'golden-sunset-150x150.jpg' ) as $expected ) {
			$this->assertContains( $expected, $new_names );
		}

		// Hero references only: classic, block, divi, product posts; elementor, bricks, beaver meta; widget, theme mods, blob options.
		$this->assertSame( 4, $plan->refs['posts'] );
		$this->assertSame( 3, $plan->refs['postmeta'] );
		$this->assertSame( 3, $plan->refs['options'] );
		$this->assertSame( array(), $plan->refs['unsafe'] );
		$this->assertEquals( $before, $this->fx->snapshot(), 'A dry run must not change anything.' );
	}

	public function test_fr3_renames_files_meta_and_every_reference(): void {
		$before = $this->fx->snapshot();
		$plan   = $this->service()->plan( $this->fx->hero, 'Golden Sunset!' );
		$result = $this->rename_hero();

		$base = $this->basedir();

		// Files: old names gone, new names present with identical content.
		foreach ( $plan->map as $old => $new ) {
			$this->assertFileDoesNotExist( $base . '/' . $old );
			$this->assertFileExists( $base . '/' . $new );
			$this->assertSame( $before['files'][ basename( $old ) ], md5_file( $base . '/' . $new ), "Content changed for {$new}" );
		}

		// Attachment record.
		$this->assertSame( 'golden-sunset-scaled.jpg', wp_basename( (string) get_attached_file( $this->fx->hero ) ) );
		$this->assertSame( $before['guid'], get_post( $this->fx->hero )->guid, 'GUID must never change.' );
		$meta = wp_get_attachment_metadata( $this->fx->hero );
		$this->assertSame( 'golden-sunset.jpg', $meta['original_image'] );
		$dir = dirname( (string) get_attached_file( $this->fx->hero ) );
		foreach ( $meta['sizes'] as $size ) {
			$this->assertFileExists( $dir . '/' . $size['file'] );
			$this->assertStringStartsWith( 'golden-sunset-', $size['file'] );
		}
		$backup = get_post_meta( $this->fx->hero, '_wp_attachment_backup_sizes', true );
		$this->assertStringStartsWith( 'golden-sunset-', $backup['medium-orig']['file'] );
		$this->assertStringEndsWith( 'golden-sunset-scaled.jpg', (string) wp_get_attachment_url( $this->fx->hero ) );

		// References.
		$after = $this->fx->snapshot();
		foreach ( $this->fx->refs as $name => $ref ) {
			if ( $ref['hero'] ) {
				$this->assertStringNotContainsString( 'IMG_9402', $after['rows'][ $name ], "{$name} still mentions the old name" );
				$this->assertStringContainsString( 'golden-sunset', $after['rows'][ $name ], "{$name} was not updated" );
			} else {
				$this->assertSame( $before['rows'][ $name ], $after['rows'][ $name ], "{$name} must not change" );
			}
		}
		$this->assertGreaterThan( 0, $result['replacements'] );

		// Formats stay valid.
		$elementor = $after['rows']['elementor.data'];
		$this->assertNotNull( json_decode( $elementor, true ), 'Elementor JSON must stay valid.' );
		$this->assertStringContainsString( '\/uploads\/', $elementor, 'Escaped slashes must be kept.' );
		foreach ( array( 'bricks.content', 'widget.option', 'theme_mods.option', 'blob.option' ) as $name ) {
			$this->assertNotFalse( unserialize( $after['rows'][ $name ] ), "{$name} must stay valid serialized data." );
		}
		$beaver = unserialize( $after['rows']['beaver.data'] );
		$this->assertInstanceOf( \stdClass::class, $beaver['abc123'] );
		$this->assertStringContainsString( 'golden-sunset', $beaver['abc123']->settings->photo_src );
		$blob = unserialize( $after['rows']['blob.option'] );
		$this->assertNotNull( json_decode( $blob['css'], true ) );
	}

	public function test_fr3_no_image_url_in_rendered_content_points_to_a_missing_file(): void {
		$this->rename_hero();
		$base_url = (string) wp_upload_dir()['baseurl'];
		$base_dir = $this->basedir();
		$checked  = 0;

		foreach ( $this->fx->html_posts as $post_id ) {
			$html = apply_filters( 'the_content', (string) get_post_field( 'post_content', $post_id ) );
			preg_match_all( '#(?:https?:)?(?://[^\s"\'<>,]*)?/wp-content/uploads/([^\s"\'<>,?&)]+)#', $html, $m );
			foreach ( $m[1] as $relative ) {
				$this->assertFileExists( $base_dir . '/' . rawurldecode( $relative ), "Post {$post_id} points to a missing file: {$relative}" );
				++$checked;
			}
		}
		$this->assertGreaterThan( 10, $checked, 'The fixture should expose many image URLs.' );
		$this->assertNotEmpty( $base_url );
	}

	public function test_fr3_writes_a_log_row(): void {
		$result = $this->rename_hero();
		$row    = ( new LogRepository() )->get( $result['log_id'] );

		$this->assertSame( 'done', $row->status );
		$this->assertSame( 'IMG_9402-scaled.jpg', $row->old_name );
		$this->assertSame( 'golden-sunset-scaled.jpg', $row->new_name );
		$this->assertGreaterThan( 0, (int) $row->refs_changed );
		$this->assertSame( count( json_decode( $row->old_urls, true ) ), count( json_decode( $row->new_urls, true ) ) );
	}

	public function test_fr4_undo_restores_everything_byte_for_byte(): void {
		$before = $this->fx->snapshot();
		$result = $this->rename_hero();
		$this->assertNotEquals( $before['rows'], $this->fx->snapshot()['rows'] );

		$undo = $this->service()->undo( $result['log_id'] );
		$this->assertNotWPError( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );

		$this->assertSame( $before['rows'], $this->fx->snapshot()['rows'], 'Every stored value must be identical again.' );
		$this->assertSame( $before['files'], $this->fx->file_hashes(), 'Every file must be back with identical content.' );
		$this->assertSame( $before['meta'], $this->fx->attachment_meta( $this->fx->hero ) );
		$this->assertSame( $before['guid'], get_post( $this->fx->hero )->guid );
		$this->assertSame( 'undone', ( new LogRepository() )->get( $result['log_id'] )->status );

		$again = $this->service()->undo( $result['log_id'] );
		$this->assertWPError( $again );
		$this->assertSame( 'not_undoable', $again->get_error_code() );
	}

	public function test_fr4_undo_keeps_edits_made_after_the_rename(): void {
		global $wpdb;
		$before = $this->fx->snapshot();
		$result = $this->rename_hero();

		$post_id = $this->fx->refs['classic.content']['a'];
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $current . '<p>Edited later</p>' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		$undo = $this->service()->undo( $result['log_id'] );
		$this->assertNotWPError( $undo );

		$after = $this->fx->raw( $this->fx->refs['classic.content'] );
		$this->assertSame( $before['rows']['classic.content'] . '<p>Edited later</p>', $after );
	}

	public function test_fr4_undo_is_refused_when_the_original_name_is_taken_again(): void {
		$result = $this->rename_hero();
		$after  = $this->fx->snapshot();
		copy( $this->basedir() . '/' . get_post_meta( $this->fx->hero, '_wp_attached_file', true ), wp_upload_dir()['path'] . '/IMG_9402-scaled.jpg' );

		$undo = $this->service()->undo( $result['log_id'] );
		$this->assertWPError( $undo );
		$this->assertSame( 'conflict', $undo->get_error_code() );
		$this->assertSame( $after['rows'], $this->fx->snapshot()['rows'] );
		$this->assertSame( 'done', ( new LogRepository() )->get( $result['log_id'] )->status );
	}

	public function test_a_failed_database_step_puts_everything_back(): void {
		$before = $this->fx->snapshot();

		$store = new class() extends ReferenceStore {
			public function process( StringReplacer $replacer, array $stems, bool $apply, array $args = array() ): array {
				$result = parent::process( $replacer, $stems, $apply, $args );
				if ( $apply ) {
					throw new \RuntimeException( 'simulated failure after rows were written' );
				}
				return $result;
			}
		};

		$result = ( new RenameService( $store ) )->rename( $this->fx->hero, 'Golden Sunset!' );

		$this->assertWPError( $result );
		$this->assertSame( 'rename_failed', $result->get_error_code() );
		$this->assertEquals( $before, $this->fx->snapshot(), 'Files, rows and meta must all be back.' );
		$this->assertSame( array(), ( new LogRepository() )->recent() );
	}

	public function test_a_failed_file_move_puts_everything_back(): void {
		$before = $this->fx->snapshot();

		$mover = new class() extends FileMover {
			/** @var int */
			private $calls = 0;

			protected function raw_move( string $from, string $to ): bool {
				++$this->calls;
				if ( 4 === $this->calls ) {
					return false;
				}
				return parent::raw_move( $from, $to );
			}
		};

		$result = ( new RenameService( null, $mover ) )->rename( $this->fx->hero, 'Golden Sunset!' );

		$this->assertWPError( $result );
		$this->assertSame( 'move_failed', $result->get_error_code() );
		$this->assertEquals( $before, $this->fx->snapshot() );
	}

	public function test_fr12_refuses_files_outside_the_uploads_folder(): void {
		$outside = trailingslashit( sys_get_temp_dir() ) . 'reelas-image-renamer-outside.jpg';
		copy( (string) get_attached_file( $this->fx->decoy ), $outside );
		$id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $id, '_wp_attached_file', '../../../../../..' . $outside );
		$before = $this->fx->snapshot();

		$result = $this->service()->rename( $id, 'new-name' );

		$this->assertWPError( $result );
		$this->assertContains( $result->get_error_code(), array( 'outside_uploads', 'missing_file' ) );
		$this->assertFileExists( $outside );
		$this->assertEquals( $before, $this->fx->snapshot() );
		wp_delete_file( $outside );
	}

	public function test_fr12_refuses_when_a_media_offload_plugin_is_detected(): void {
		add_filter(
			'reelas_image_renamer_offload_plugin_detected',
			static function () {
				return 'Test Offload';
			}
		);
		$before = $this->fx->snapshot();
		$result = $this->service()->rename( $this->fx->hero, 'Golden Sunset!' );

		$this->assertWPError( $result );
		$this->assertSame( 'offload_detected', $result->get_error_code() );
		$this->assertStringContainsString( 'Test Offload', $result->get_error_message() );
		$this->assertEquals( $before, $this->fx->snapshot() );
	}

	public function test_fr12_detects_offload_plugins_by_folder_name(): void {
		update_option( 'active_plugins', array( 'amazon-s3-and-cloudfront/wordpress-s3.php' ) );
		$result = $this->service()->rename( $this->fx->hero, 'Golden Sunset!' );
		delete_option( 'active_plugins' );

		$this->assertWPError( $result );
		$this->assertSame( 'offload_detected', $result->get_error_code() );
	}

	public function test_refuses_a_name_that_already_exists_on_disk(): void {
		copy( (string) get_attached_file( $this->fx->decoy ), wp_upload_dir()['path'] . '/golden-sunset.jpg' );
		$before = $this->fx->snapshot();

		$result = $this->service()->rename( $this->fx->hero, 'Golden Sunset!' );

		$this->assertWPError( $result );
		$this->assertSame( 'collision', $result->get_error_code() );
		$this->assertSame( $before['rows'], $this->fx->snapshot()['rows'] );
		$this->assertSame( $before['meta'], $this->fx->attachment_meta( $this->fx->hero ) );
	}

	public function test_refuses_a_name_already_referenced_in_content(): void {
		wp_insert_post(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'x',
				'post_content' => '<img src="' . trailingslashit( wp_upload_dir()['url'] ) . 'golden-sunset-scaled.jpg" />',
			)
		);
		$result = $this->service()->rename( $this->fx->hero, 'Golden Sunset!' );

		$this->assertWPError( $result );
		$this->assertSame( 'new_name_referenced', $result->get_error_code() );
	}

	/**
	 * @dataProvider bad_requests
	 */
	public function test_rejects_bad_requests( string $name, string $code ): void {
		$result = $this->service()->rename( $this->fx->hero, $name );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function bad_requests(): array {
		return array(
			'empty name'   => array( '   ', 'invalid_name' ),
			'only symbols' => array( '!!!', 'invalid_name' ),
		);
	}

	public function test_renaming_to_the_current_name_is_rejected(): void {
		$this->rename_hero( 'Golden Sunset!' );

		$result = $this->service()->rename( $this->fx->hero, 'golden-sunset' );
		$this->assertWPError( $result );
		$this->assertSame( 'same_name', $result->get_error_code() );
	}

	public function test_a_messy_name_can_be_cleaned_in_place(): void {
		$plan = $this->service()->plan( $this->fx->hero, 'IMG_9402' );
		$this->assertTrue( $plan->ok() );
		$this->assertSame( 'img-9402', $plan->new_stem );
	}

	public function test_unknown_id_and_non_attachments_are_rejected(): void {
		$this->assertSame( 'not_attachment', $this->service()->rename( 999999, 'x' )->get_error_code() );
		$post = self::factory()->post->create();
		$this->assertSame( 'not_attachment', $this->service()->rename( $post, 'x' )->get_error_code() );
	}

	public function test_typed_extension_is_not_doubled(): void {
		$plan = $this->service()->plan( $this->fx->hero, 'Golden Sunset.JPG' );
		$this->assertTrue( $plan->ok() );
		$this->assertSame( 'golden-sunset', $plan->new_stem );
	}

	public function test_a_held_lock_blocks_a_second_rename_and_a_stale_lock_does_not(): void {
		add_option( RenameService::LOCK_PREFIX . $this->fx->hero, (string) time(), '', 'no' );
		$blocked = $this->service()->rename( $this->fx->hero, 'Golden Sunset!' );
		$this->assertWPError( $blocked );
		$this->assertSame( 'locked', $blocked->get_error_code() );

		update_option( RenameService::LOCK_PREFIX . $this->fx->hero, (string) ( time() - 3600 ) );
		$this->rename_hero();
		$this->assertFalse( get_option( RenameService::LOCK_PREFIX . $this->fx->hero ), 'The lock must be released.' );
	}

	public function test_case_only_rename_works(): void {
		$dir = wp_upload_dir()['path'];
		$src = $dir . '/PHOTOCASE.jpg';
		copy( (string) get_attached_file( $this->fx->decoy ), $src );
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'case',
				'post_status'    => 'inherit',
			),
			$src
		);
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $src ) );

		$result = $this->service()->rename( $id, 'photocase' );
		$this->assertNotWPError( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertFileExists( $dir . '/photocase.jpg' );
		$this->assertSame( 'photocase.jpg', wp_basename( (string) get_attached_file( $id ) ) );

		wp_delete_attachment( $id, true );
		$this->fx->delete_files_matching( array( 'photocase*', 'PHOTOCASE*' ) );
	}

	public function test_missing_size_files_do_not_block_a_rename(): void {
		$meta = get_post_meta( $this->fx->hero, '_wp_attachment_metadata', true );
		wp_delete_file( dirname( (string) get_attached_file( $this->fx->hero ) ) . '/' . $meta['sizes']['thumbnail']['file'] );

		$plan = $this->service()->plan( $this->fx->hero, 'Golden Sunset!' );
		$this->assertTrue( $plan->ok(), implode( '; ', $plan->errors ) );
		$this->assertNotEmpty( $plan->warnings );

		$this->rename_hero();
		$this->assertSame( 'golden-sunset-150x150.jpg', wp_get_attachment_metadata( $this->fx->hero )['sizes']['thumbnail']['file'] );
	}

	public function test_prune_removes_only_old_log_rows(): void {
		global $wpdb;
		$result = $this->rename_hero();
		$repo   = new LogRepository();

		$this->assertSame( 0, $repo->prune( 30 ) );
		$wpdb->update( Installer::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ), array( 'id' => $result['log_id'] ) );
		$this->assertSame( 1, $repo->prune( 30 ) );
		$this->assertNull( $repo->get( $result['log_id'] ) );
	}
}
