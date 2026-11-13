<?php
/**
 * Scale run for FR-6, driven by scripts/scale.mjs through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/renamekit/tests/e2e/scale.php <mode> [args] --user=admin
 *
 * Modes: setup <count>, start, run <seconds> <job>, status <job>, verify <job>, cleanup.
 * Every mode prints one line of JSON.
 *
 * @package RenameKit
 */

use RenameKit\Log\Installer as LogInstaller;
use RenameKit\Log\LogRepository;
use RenameKit\Premium\Bulk\BulkService;
use RenameKit\Premium\Bulk\JobRepository;
use RenameKit\Premium\Bulk\Runner;
use RenameKit\Premium\Db\Installer;
use RenameKit\Rename\RenameService;
use RenameKit\Tests\Fixture\BulkFixture;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$renamekit_args = isset( $args ) && is_array( $args ) ? $args : array();
$renamekit_mode = (string) ( $renamekit_args[0] ?? '' );
$renamekit_t0   = microtime( true );

/**
 * Print one JSON line and stop.
 *
 * @param array<string,mixed> $data Result.
 */
function renamekit_scale_out( array $data ): void {
	$data['peak_mb'] = round( memory_get_peak_usage( true ) / 1048576, 1 );
	echo wp_json_encode( $data ) . "\n";
}

/**
 * Rebuild the fixture object from the saved state.
 *
 * @return BulkFixture
 */
function renamekit_scale_fixture(): BulkFixture {
	$state = (array) get_option( 'renamekit_scale_state', array() );
	$fx    = new BulkFixture();

	$fx->attachments = array_map( 'intval', (array) ( $state['attachments'] ?? array() ) );
	$fx->posts       = array_map( 'intval', (array) ( $state['posts'] ?? array() ) );
	return $fx;
}

LogInstaller::install();
Installer::install();

if ( 'setup' === $renamekit_mode ) {
	$renamekit_fx = ( new BulkFixture() )->create( (int) ( $renamekit_args[1] ?? 2000 ) );
	update_option(
		'renamekit_scale_state',
		array(
			'attachments' => $renamekit_fx->attachments,
			'posts'       => $renamekit_fx->posts,
		),
		false
	);
	renamekit_scale_out(
		array(
			'images'  => count( $renamekit_fx->attachments ),
			'posts'   => count( $renamekit_fx->posts ),
			'seconds' => round( microtime( true ) - $renamekit_t0, 1 ),
		)
	);
} elseif ( 'start' === $renamekit_mode ) {
	$renamekit_service = new BulkService();
	$renamekit_preview = $renamekit_service->preview(
		array(
			'scope'          => 'needs_cleaning',
			'pattern'        => 'bulk-{original}',
			'strip_prefixes' => true,
		)
	);
	$renamekit_seconds = round( microtime( true ) - $renamekit_t0, 1 );
	if ( is_wp_error( $renamekit_preview ) ) {
		renamekit_scale_out( array( 'error' => $renamekit_preview->get_error_message() ) );
		exit( 1 );
	}

	$renamekit_job = $renamekit_service->start( $renamekit_preview['token'], true );
	renamekit_scale_out(
		array(
			'job'             => is_wp_error( $renamekit_job ) ? 0 : (int) $renamekit_job,
			'rows'            => count( $renamekit_preview['preview']['rows'] ),
			'preview_seconds' => $renamekit_seconds,
		)
	);
} elseif ( 'run' === $renamekit_mode ) {
	// A killed worker's leftovers (stuck items and locks) are taken over quickly so the scale run does not
	// wait minutes between kills. Real sites keep the longer defaults.
	foreach ( array( 'renamekit_bulk_stale_after', 'renamekit_bulk_lock_ttl', 'renamekit_attachment_lock_ttl' ) as $renamekit_filter ) {
		add_filter(
			$renamekit_filter,
			static function () {
				return 8;
			}
		);
	}

	$renamekit_limit  = (int) ( $renamekit_args[1] ?? 60 );
	$renamekit_job_id = (int) ( $renamekit_args[2] ?? 0 );
	$renamekit_runner = new Runner();
	$renamekit_state  = array( 'status' => 'running' );

	// Tells the driver script that WordPress has loaded and work is starting, so it can time a kill.
	echo wp_json_encode( array( 'working' => true ) ) . "\n";
	flush();

	while ( 'running' === $renamekit_state['status'] && ( microtime( true ) - $renamekit_t0 ) < $renamekit_limit ) {
		$renamekit_state = $renamekit_runner->run_batch( $renamekit_job_id );
		if ( 0 === $renamekit_state['processed'] ) {
			usleep( 500000 );
		}
	}
	renamekit_scale_out(
		array(
			'status'  => $renamekit_state['status'],
			'counts'  => $renamekit_state['counts'],
			'seconds' => round( microtime( true ) - $renamekit_t0, 1 ),
		)
	);
} elseif ( 'status' === $renamekit_mode ) {
	$renamekit_counts = ( new JobRepository() )->counts( (int) ( $renamekit_args[1] ?? 0 ) );
	renamekit_scale_out( array( 'counts' => $renamekit_counts ) );
} elseif ( 'verify' === $renamekit_mode ) {
	global $wpdb;

	$renamekit_job_id = (int) ( $renamekit_args[1] ?? 0 );
	$renamekit_fx     = renamekit_scale_fixture();
	$renamekit_svc    = new RenameService();

	$renamekit_stems = array();
	$renamekit_bad   = 0;
	foreach ( $renamekit_fx->attachments as $renamekit_id ) {
		$renamekit_stem = $renamekit_svc->current_stem( $renamekit_id );
		if ( 1 !== preg_match( '/^bulk-\d{4}$/', $renamekit_stem ) ) {
			++$renamekit_bad;
		}
		$renamekit_stems[] = $renamekit_stem;
	}

	$renamekit_broken = $renamekit_fx->broken_references();
	$renamekit_log    = count( ( new LogRepository() )->by_batch( 'job-' . $renamekit_job_id ) );
	$renamekit_files  = 0;
	foreach ( $renamekit_fx->attachments as $renamekit_id ) {
		if ( is_file( (string) get_attached_file( $renamekit_id ) ) ) {
			++$renamekit_files;
		}
	}
	$renamekit_redirects = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::redirects_table() ); // phpcs:ignore WordPress.DB

	renamekit_scale_out(
		array(
			'images'          => count( $renamekit_fx->attachments ),
			'wrong_names'     => $renamekit_bad,
			'duplicate_names' => count( $renamekit_stems ) - count( array_unique( $renamekit_stems ) ),
			'files_present'   => $renamekit_files,
			'broken_refs'     => count( $renamekit_broken ),
			'log_rows'        => $renamekit_log,
			'redirects'       => $renamekit_redirects,
			'counts'          => ( new JobRepository() )->counts( $renamekit_job_id ),
		)
	);
} elseif ( 'cleanup' === $renamekit_mode ) {
	global $wpdb;

	renamekit_scale_fixture()->destroy();
	delete_option( 'renamekit_scale_state' );
	// Development site only: the scale run owns these tables.
	foreach ( array( Installer::redirects_table(), Installer::jobs_table(), Installer::items_table(), LogInstaller::table() ) as $renamekit_table ) {
		$wpdb->query( 'TRUNCATE TABLE ' . $renamekit_table ); // phpcs:ignore WordPress.DB
	}
	renamekit_scale_out( array( 'cleaned' => true ) );
} else {
	echo "Unknown mode.\n";
	exit( 1 );
}
