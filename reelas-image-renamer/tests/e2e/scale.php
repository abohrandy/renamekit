<?php
/**
 * Scale run for FR-6, driven by scripts/scale.mjs through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/reelas-image-renamer/tests/e2e/scale.php <mode> [args] --user=admin
 *
 * Modes: setup <count>, start, run <seconds> <job>, status <job>, verify <job>, cleanup.
 * Every mode prints one line of JSON.
 *
 * @package ReelasImageRenamer
 */

use ReelasImageRenamer\Log\Installer as LogInstaller;
use ReelasImageRenamer\Log\LogRepository;
use ReelasImageRenamer\Premium\Bulk\BulkService;
use ReelasImageRenamer\Premium\Bulk\JobRepository;
use ReelasImageRenamer\Premium\Bulk\Runner;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Tests\Fixture\BulkFixture;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$reelas_image_renamer_args = isset( $args ) && is_array( $args ) ? $args : array();
$reelas_image_renamer_mode = (string) ( $reelas_image_renamer_args[0] ?? '' );
$reelas_image_renamer_t0   = microtime( true );

/**
 * Print one JSON line and stop.
 *
 * @param array<string,mixed> $data Result.
 */
function reelas_image_renamer_scale_out( array $data ): void {
	$data['peak_mb'] = round( memory_get_peak_usage( true ) / 1048576, 1 );
	echo wp_json_encode( $data ) . "\n";
}

/**
 * Rebuild the fixture object from the saved state.
 *
 * @return BulkFixture
 */
function reelas_image_renamer_scale_fixture(): BulkFixture {
	$state = (array) get_option( 'reelas_image_renamer_scale_state', array() );
	$fx    = new BulkFixture();

	$fx->attachments = array_map( 'intval', (array) ( $state['attachments'] ?? array() ) );
	$fx->posts       = array_map( 'intval', (array) ( $state['posts'] ?? array() ) );
	return $fx;
}

LogInstaller::install();
Installer::install();

if ( 'setup' === $reelas_image_renamer_mode ) {
	$reelas_image_renamer_fx = ( new BulkFixture() )->create( (int) ( $reelas_image_renamer_args[1] ?? 2000 ) );
	update_option(
		'reelas_image_renamer_scale_state',
		array(
			'attachments' => $reelas_image_renamer_fx->attachments,
			'posts'       => $reelas_image_renamer_fx->posts,
		),
		false
	);
	reelas_image_renamer_scale_out(
		array(
			'images'  => count( $reelas_image_renamer_fx->attachments ),
			'posts'   => count( $reelas_image_renamer_fx->posts ),
			'seconds' => round( microtime( true ) - $reelas_image_renamer_t0, 1 ),
		)
	);
} elseif ( 'start' === $reelas_image_renamer_mode ) {
	$reelas_image_renamer_service = new BulkService();
	$reelas_image_renamer_preview = $reelas_image_renamer_service->preview(
		array(
			'scope'          => 'needs_cleaning',
			'pattern'        => 'bulk-{original}',
			'strip_prefixes' => true,
		)
	);
	$reelas_image_renamer_seconds = round( microtime( true ) - $reelas_image_renamer_t0, 1 );
	if ( is_wp_error( $reelas_image_renamer_preview ) ) {
		reelas_image_renamer_scale_out( array( 'error' => $reelas_image_renamer_preview->get_error_message() ) );
		exit( 1 );
	}

	$reelas_image_renamer_job = $reelas_image_renamer_service->start( $reelas_image_renamer_preview['token'], true );
	reelas_image_renamer_scale_out(
		array(
			'job'             => is_wp_error( $reelas_image_renamer_job ) ? 0 : (int) $reelas_image_renamer_job,
			'rows'            => count( $reelas_image_renamer_preview['preview']['rows'] ),
			'preview_seconds' => $reelas_image_renamer_seconds,
		)
	);
} elseif ( 'run' === $reelas_image_renamer_mode ) {
	// A killed worker's leftovers (stuck items and locks) are taken over quickly so the scale run does not
	// wait minutes between kills. Real sites keep the longer defaults.
	foreach ( array( 'reelas_image_renamer_bulk_stale_after', 'reelas_image_renamer_bulk_lock_ttl', 'reelas_image_renamer_attachment_lock_ttl' ) as $reelas_image_renamer_filter ) {
		add_filter(
			$reelas_image_renamer_filter,
			static function () {
				return 8;
			}
		);
	}

	$reelas_image_renamer_limit  = (int) ( $reelas_image_renamer_args[1] ?? 60 );
	$reelas_image_renamer_job_id = (int) ( $reelas_image_renamer_args[2] ?? 0 );
	$reelas_image_renamer_runner = new Runner();
	$reelas_image_renamer_state  = array( 'status' => 'running' );

	// Tells the driver script that WordPress has loaded and work is starting, so it can time a kill.
	echo wp_json_encode( array( 'working' => true ) ) . "\n";
	flush();

	while ( 'running' === $reelas_image_renamer_state['status'] && ( microtime( true ) - $reelas_image_renamer_t0 ) < $reelas_image_renamer_limit ) {
		$reelas_image_renamer_state = $reelas_image_renamer_runner->run_batch( $reelas_image_renamer_job_id );
		if ( 0 === $reelas_image_renamer_state['processed'] ) {
			usleep( 500000 );
		}
	}
	reelas_image_renamer_scale_out(
		array(
			'status'  => $reelas_image_renamer_state['status'],
			'counts'  => $reelas_image_renamer_state['counts'],
			'seconds' => round( microtime( true ) - $reelas_image_renamer_t0, 1 ),
		)
	);
} elseif ( 'status' === $reelas_image_renamer_mode ) {
	$reelas_image_renamer_counts = ( new JobRepository() )->counts( (int) ( $reelas_image_renamer_args[1] ?? 0 ) );
	reelas_image_renamer_scale_out( array( 'counts' => $reelas_image_renamer_counts ) );
} elseif ( 'verify' === $reelas_image_renamer_mode ) {
	global $wpdb;

	$reelas_image_renamer_job_id = (int) ( $reelas_image_renamer_args[1] ?? 0 );
	$reelas_image_renamer_fx     = reelas_image_renamer_scale_fixture();
	$reelas_image_renamer_svc    = new RenameService();

	$reelas_image_renamer_stems = array();
	$reelas_image_renamer_bad   = 0;
	foreach ( $reelas_image_renamer_fx->attachments as $reelas_image_renamer_id ) {
		$reelas_image_renamer_stem = $reelas_image_renamer_svc->current_stem( $reelas_image_renamer_id );
		if ( 1 !== preg_match( '/^bulk-\d{4}$/', $reelas_image_renamer_stem ) ) {
			++$reelas_image_renamer_bad;
		}
		$reelas_image_renamer_stems[] = $reelas_image_renamer_stem;
	}

	$reelas_image_renamer_broken = $reelas_image_renamer_fx->broken_references();
	$reelas_image_renamer_log    = count( ( new LogRepository() )->by_batch( 'job-' . $reelas_image_renamer_job_id ) );
	$reelas_image_renamer_files  = 0;
	foreach ( $reelas_image_renamer_fx->attachments as $reelas_image_renamer_id ) {
		if ( is_file( (string) get_attached_file( $reelas_image_renamer_id ) ) ) {
			++$reelas_image_renamer_files;
		}
	}
	$reelas_image_renamer_redirects = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::redirects_table() ); // phpcs:ignore WordPress.DB

	reelas_image_renamer_scale_out(
		array(
			'images'          => count( $reelas_image_renamer_fx->attachments ),
			'wrong_names'     => $reelas_image_renamer_bad,
			'duplicate_names' => count( $reelas_image_renamer_stems ) - count( array_unique( $reelas_image_renamer_stems ) ),
			'files_present'   => $reelas_image_renamer_files,
			'broken_refs'     => count( $reelas_image_renamer_broken ),
			'log_rows'        => $reelas_image_renamer_log,
			'redirects'       => $reelas_image_renamer_redirects,
			'counts'          => ( new JobRepository() )->counts( $reelas_image_renamer_job_id ),
		)
	);
} elseif ( 'cleanup' === $reelas_image_renamer_mode ) {
	global $wpdb;

	reelas_image_renamer_scale_fixture()->destroy();
	delete_option( 'reelas_image_renamer_scale_state' );
	// Development site only: the scale run owns these tables.
	foreach ( array( Installer::redirects_table(), Installer::jobs_table(), Installer::items_table(), LogInstaller::table() ) as $reelas_image_renamer_table ) {
		$wpdb->query( 'TRUNCATE TABLE ' . $reelas_image_renamer_table ); // phpcs:ignore WordPress.DB
	}
	reelas_image_renamer_scale_out( array( 'cleaned' => true ) );
} else {
	echo "Unknown mode.\n";
	exit( 1 );
}
