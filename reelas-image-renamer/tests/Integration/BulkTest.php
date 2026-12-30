<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer as LogInstaller;
use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Premium\Bulk\BulkService;
use ReelasImageRenamer\Premium\Bulk\JobRepository;
use ReelasImageRenamer\Premium\Bulk\PreviewStore;
use ReelasImageRenamer\Premium\Bulk\Runner;
use ReelasImageRenamer\Premium\Bulk\Scheduler;
use ReelasImageRenamer\Premium\Bulk\UsageIndex;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Premium\Redirects\Repository as RedirectRepository;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Settings\Settings;
use ReelasImageRenamer\Tests\Fixture\BulkFixture;
use WP_UnitTestCase;

/**
 * FR-6: bulk rename with a dry-run preview, background batches, resume and bulk undo.
 */
final class BulkTest extends WP_UnitTestCase {

	/** @var BulkFixture */
	private $fx;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		LogInstaller::install();
		Installer::install();
		add_filter( 'reelas_image_renamer_pro_active', '__return_true' );
		delete_option( Settings::OPTION );

		$this->fx = new BulkFixture();
		$this->fx->destroy();
		$this->fx->create( 12 );
	}

	public function tear_down(): void {
		$this->fx->destroy();
		remove_filter( 'reelas_image_renamer_pro_active', '__return_true' );
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		parent::tear_down();
	}

	private function service(): BulkService {
		return new BulkService();
	}

	/**
	 * Preview with a pattern that gives every image a clean, distinct name.
	 */
	private function preview( array $args = array() ): array {
		$result = $this->service()->preview(
			array_merge(
				array(
					'scope'          => 'needs_cleaning',
					'pattern'        => 'bulk-{original}',
					'strip_prefixes' => true,
				),
				$args
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	/**
	 * Run a job to the end, one batch at a time, like the background worker would.
	 */
	private function run_all( int $job_id, int $size = 25 ): void {
		$runner = new Runner();
		for ( $i = 0; $i < 200; $i++ ) {
			$state = $runner->run_batch( $job_id, $size );
			if ( 'running' !== $state['status'] ) {
				return;
			}
		}
		$this->fail( 'The job did not finish.' );
	}

	private function stem( int $id ): string {
		return ( new RenameService() )->current_stem( $id );
	}

	public function test_the_preview_shows_old_and_new_names_and_changes_nothing(): void {
		$before = array_map( array( $this, 'stem' ), $this->fx->attachments );

		$result = $this->preview();
		$rows   = $result['preview']['rows'];

		$this->assertCount( 12, $rows );
		$this->assertSame( 12, $result['preview']['counts']['ready'] );
		$this->assertSame( 'IMG_0001.jpg', $rows[0]['old_name'] );
		$this->assertSame( 'bulk-0001.jpg', $rows[0]['new_name'], 'The camera prefix is stripped, then the pattern is applied.' );
		// IMG_0001 is in a post, in that post's page-builder data and in the gallery option; IMG_0002 in the post and the option.
		$this->assertSame( 3, $rows[0]['uses'] );
		$this->assertSame( 2, $rows[1]['uses'] );
		$this->assertSame( $before, array_map( array( $this, 'stem' ), $this->fx->attachments ), 'A preview must not rename anything.' );
		$this->assertSame( 0, ( new JobRepository() )->recent()[0]->id ?? 0, 'A preview must not create a job.' );
	}

	public function test_a_run_cannot_start_without_a_preview(): void {
		$result = $this->service()->start( 'not-a-real-token-1234', true );
		$this->assertWPError( $result );
		$this->assertSame( 'no_preview', $result->get_error_code() );
	}

	public function test_a_preview_made_by_another_user_cannot_be_applied(): void {
		$preview = $this->preview();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->service()->start( $preview['token'], true );
		$this->assertWPError( $result );
		$this->assertSame( 'no_preview', $result->get_error_code() );
	}

	public function test_the_owner_must_confirm_a_backup(): void {
		$preview = $this->preview();
		$result  = $this->service()->start( $preview['token'], false );

		$this->assertWPError( $result );
		$this->assertSame( 'no_backup', $result->get_error_code() );
		$this->assertNotNull( ( new PreviewStore() )->load( $preview['token'] ), 'The preview stays valid so the owner can try again.' );
	}

	public function test_the_licence_is_required(): void {
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		$result = $this->service()->preview( array( 'pattern' => 'x-{original}' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'no_licence', $result->get_error_code() );
	}

	public function test_fr6_a_bulk_run_renames_everything_with_zero_broken_references(): void {
		$preview = $this->preview();
		$job_id  = $this->service()->start( $preview['token'], true );
		$this->assertIsInt( $job_id );

		$this->run_all( $job_id );

		$counts = ( new JobRepository() )->counts( $job_id );
		$this->assertSame( 12, $counts['done'] );
		$this->assertSame( 0, $counts['failed'] + $counts['pending'] + $counts['processing'] );
		$this->assertSame( 'done', ( new JobRepository() )->get( $job_id )->status );

		foreach ( $this->fx->attachments as $index => $id ) {
			$this->assertSame( sprintf( 'bulk-%04d', $index + 1 ), $this->stem( $id ) );
		}
		$this->assertSame( array(), $this->fx->broken_references(), 'No reference may point to a missing file.' );
		$this->assertCount( 12, ( new LogRepository() )->by_batch( 'job-' . $job_id ) );
		$this->assertFalse( ( new PreviewStore() )->load( $preview['token'] ) !== null, 'An applied preview cannot be reused.' );
	}

	public function test_a_batch_never_handles_more_than_25_items(): void {
		$this->fx->create( 40, 'PHOTO_' );
		$preview = $this->preview( array( 'pattern' => 'photo-{original}' ) );
		$job_id  = $this->service()->start( $preview['token'], true );

		$state = ( new Runner() )->run_batch( $job_id, 500 );

		$this->assertLessThanOrEqual( 25, $state['processed'] );
		$this->assertSame( 'running', $state['status'] );
		$this->assertGreaterThan( 0, $state['counts']['pending'] );
	}

	public function test_clashing_names_get_a_number_and_nothing_is_overwritten(): void {
		$preview = $this->preview( array( 'pattern' => 'holiday' ) );
		$names   = wp_list_pluck( $preview['preview']['rows'], 'new_stem' );

		$this->assertCount( 12, array_unique( $names ), 'Every planned name must be different.' );
		$this->assertContains( 'holiday', $names );
		$this->assertContains( 'holiday-2', $names );
		$this->assertSame( 11, $preview['preview']['counts']['adjusted'] );

		$job_id = $this->service()->start( $preview['token'], true );
		$this->run_all( $job_id );

		$stems = array_map( array( $this, 'stem' ), $this->fx->attachments );
		$this->assertCount( 12, array_unique( $stems ) );
		$this->assertSame( array(), $this->fx->broken_references() );
	}

	public function test_a_resumed_run_does_not_rename_anything_twice(): void {
		$preview = $this->preview();
		$job_id  = $this->service()->start( $preview['token'], true );
		$jobs    = new JobRepository();

		// A worker that died after renaming an item but before recording it: the item is stuck "processing".
		$stuck = $jobs->claim( $job_id, 3 );
		$this->assertCount( 3, $stuck );
		$renamed = ( new RenameService() )->rename( (int) $stuck[0]->ref_id, (string) $stuck[0]->new_stem, array( 'batch_id' => 'job-' . $job_id ) );
		$this->assertIsArray( $renamed );

		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}reelas_image_renamer_bulk_items SET updated_at = '2000-01-01 00:00:00' WHERE status = 'processing'" ); // phpcs:ignore WordPress.DB

		$this->run_all( $job_id );

		$counts = $jobs->counts( $job_id );
		$this->assertSame( 12, $counts['done'] );
		$this->assertSame( 0, $counts['failed'] );
		$stems = array_map( array( $this, 'stem' ), $this->fx->attachments );
		$this->assertCount( 12, array_unique( $stems ) );
		foreach ( $stems as $stem ) {
			$this->assertMatchesRegularExpression( '/^bulk-\d{4}$/', $stem, 'No name may have picked up a "-2" from a repeated rename.' );
		}
		$this->assertCount( 12, ( new LogRepository() )->by_batch( 'job-' . $job_id ), 'Each image is logged exactly once.' );
		$this->assertSame( array(), $this->fx->broken_references() );
	}

	public function test_pause_resume_and_cancel(): void {
		$job_id = $this->service()->start( $this->preview()['token'], true );
		$jobs   = new JobRepository();

		$this->assertTrue( $this->service()->control( $job_id, 'pause' ) );
		$state = ( new Runner() )->run_batch( $job_id );
		$this->assertSame( 'paused', $state['status'] );
		$this->assertSame( 0, $state['processed'], 'A paused job does no work.' );

		$this->assertTrue( $this->service()->control( $job_id, 'resume' ) );
		( new Runner() )->run_batch( $job_id, 5 );
		$this->assertSame( 5, $jobs->counts( $job_id )['done'] );

		$this->assertTrue( $this->service()->control( $job_id, 'cancel' ) );
		$counts = $jobs->counts( $job_id );
		$this->assertSame( 5, $counts['done'] );
		$this->assertSame( 7, $counts['skipped'] );
		$this->assertSame( 'cancelled', $jobs->get( $job_id )->status );
		$this->assertSame( array(), $this->fx->broken_references() );
	}

	public function test_losing_the_licence_pauses_a_running_job_safely(): void {
		$job_id = $this->service()->start( $this->preview()['token'], true );
		( new Runner() )->run_batch( $job_id, 4 );

		remove_all_filters( 'reelas_image_renamer_pro_active' );
		$state = ( new Runner() )->run_batch( $job_id );

		$this->assertSame( 'paused', $state['status'] );
		$this->assertSame( 4, $state['counts']['done'] );
		$this->assertSame( array(), $this->fx->broken_references() );
	}

	public function test_bulk_undo_restores_every_file_and_reference(): void {
		$before = array_map( array( $this, 'stem' ), $this->fx->attachments );

		$job_id = $this->service()->start( $this->preview()['token'], true );
		$this->run_all( $job_id );
		$this->assertNotSame( $before, array_map( array( $this, 'stem' ), $this->fx->attachments ) );

		$undo_id = $this->service()->start_undo( $job_id );
		$this->assertIsInt( $undo_id );
		$this->run_all( $undo_id );

		$this->assertSame( $before, array_map( array( $this, 'stem' ), $this->fx->attachments ), 'Every file name must be back.' );
		$this->assertSame( array(), $this->fx->broken_references() );
		$this->assertSame( 12, ( new JobRepository() )->counts( $undo_id )['done'] );
		$this->assertCount( 0, ( new LogRepository() )->by_batch( 'job-' . $job_id ), 'Nothing is left to undo.' );
	}

	public function test_a_bulk_rename_creates_redirects_and_a_bulk_undo_removes_them(): void {
		global $wpdb;
		$job_id = $this->service()->start( $this->preview()['token'], true );
		$this->run_all( $job_id );

		$table = Installer::redirects_table();
		$this->assertSame( 12, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB

		$old = rtrim( (string) wp_parse_url( (string) wp_upload_dir()['baseurl'], PHP_URL_PATH ), '/' ) . wp_upload_dir()['subdir'] . '/IMG_0001.jpg';
		$this->assertStringEndsWith( '/bulk-0001.jpg', (string) ( new RedirectRepository() )->resolve( $old ) );

		$this->run_all( (int) $this->service()->start_undo( $job_id ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_a_failed_item_is_reported_and_does_not_stop_the_job(): void {
		$preview = $this->preview();
		$job_id  = $this->service()->start( $preview['token'], true );

		// Make one image impossible to rename: its file is gone.
		wp_delete_file( (string) get_attached_file( $this->fx->attachments[3] ) );

		$this->run_all( $job_id );

		$counts = ( new JobRepository() )->counts( $job_id );
		$this->assertSame( 11, $counts['done'] );
		$this->assertSame( 1, $counts['failed'] );
		$failed = ( new JobRepository() )->items( $job_id, 'failed' );
		$this->assertNotSame( '', $failed[0]->message );
	}

	public function test_the_scheduler_queues_a_tick_with_action_scheduler_and_falls_back_to_wp_cron(): void {
		$scheduler = new Scheduler();
		$job_id    = $this->service()->start( $this->preview()['token'], true );

		$this->assertTrue( $scheduler->uses_action_scheduler(), 'Action Scheduler is bundled with the Pro build.' );
		$this->assertTrue( as_has_scheduled_action( Scheduler::HOOK, array( $job_id ), Scheduler::GROUP ) );

		add_filter( 'reelas_image_renamer_use_action_scheduler', '__return_false' );
		$this->assertFalse( $scheduler->uses_action_scheduler() );
		$scheduler->schedule( $job_id + 1 );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK, array( $job_id + 1 ) ) );
		remove_filter( 'reelas_image_renamer_use_action_scheduler', '__return_false' );
	}

	public function test_a_background_tick_runs_a_batch_and_queues_the_next(): void {
		$job_id = $this->service()->start( $this->preview()['token'], true );

		( new Scheduler() )->handle_tick( $job_id );

		$counts = ( new JobRepository() )->counts( $job_id );
		$this->assertSame( 12, $counts['done'] + $counts['pending'] + $counts['processing'] + $counts['failed'] );
		$this->assertGreaterThan( 0, $counts['done'] );
	}

	public function test_the_usage_index_counts_places_per_image(): void {
		$id    = $this->fx->attachments[0];
		$index = new UsageIndex();

		$counts = $index->count(
			array(
				'IMG_0001' => array( $id ),
				'IMG_0002' => array( $this->fx->attachments[1] ),
			)
		);

		$this->assertSame( 3, $counts[ $id ], 'Used in a post, in that post\'s page-builder data and in the gallery option.' );
		$this->assertSame( 2, $counts[ $this->fx->attachments[1] ], 'Used in the post and in the gallery option.' );
		$this->assertSame( 'photo', $index->stem_of( 'photo-300x200' ) );
		$this->assertSame( 'photo', $index->stem_of( 'photo-scaled' ) );
		$this->assertSame( 'photo', $index->stem_of( 'photo@2x' ) );
		$this->assertSame( 'photo', $index->stem_of( 'photo.jpg' ) );
	}

	public function test_scope_and_filters_limit_what_is_planned(): void {
		$this->fx->create( 3, 'clean-' );

		$all = $this->preview(
			array(
				'scope'   => 'all',
				'pattern' => '',
			)
		);
		$bad = $this->preview(
			array(
				'scope'   => 'needs_cleaning',
				'pattern' => '',
			)
		);

		$this->assertGreaterThanOrEqual( 12, $bad['preview']['counts']['ready'] );
		$this->assertLessThan( count( $all['preview']['rows'] ), count( $bad['preview']['rows'] ) + 1, 'Clean names are left out when only unclean names are wanted.' );

		$search = $this->preview(
			array(
				'search'  => 'IMG_0001',
				'pattern' => 'x-{original}',
			)
		);
		$this->assertCount( 1, $search['preview']['rows'] );
	}
}
