<?php
/**
 * Runs the AI suggestion flow against a real companion API over HTTP. Run through WP-CLI:
 *
 *   REELAS_IMAGE_RENAMER_E2E_API=http://host.docker.internal:8799 wp eval-file /tmp/ai-flow.php
 *
 * Prints one line of JSON with what happened. Uses throw-away images and removes them afterwards.
 *
 * @package ReelasImageRenamer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ReelasImageRenamer\Premium\Ai\ApiClient;
use ReelasImageRenamer\Premium\Ai\Settings as AiSettings;
use ReelasImageRenamer\Premium\Ai\SuggestionService;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Rename\RenameService;

$reelas_image_renamer_api = (string) getenv( 'REELAS_IMAGE_RENAMER_E2E_API' );
$reelas_image_renamer_key = (string) getenv( 'REELAS_IMAGE_RENAMER_E2E_LICENSE' );

add_filter( 'reelas_image_renamer_pro_active', '__return_true' );
add_filter(
	'reelas_image_renamer_api_url',
	static function () use ( $reelas_image_renamer_api ) {
		return $reelas_image_renamer_api;
	}
);
add_filter(
	'reelas_image_renamer_license_key',
	static function () use ( $reelas_image_renamer_key ) {
		return $reelas_image_renamer_key;
	}
);

Installer::install();
delete_option( AiSettings::OPTION );

$reelas_image_renamer_out = array();
$reelas_image_renamer_ids = array();

// Three throw-away images with real files, larger than 1024 px so the downscaling is exercised.
$reelas_image_renamer_dir = wp_upload_dir()['path'];
for ( $reelas_image_renamer_n = 1; $reelas_image_renamer_n <= 3; $reelas_image_renamer_n++ ) {
	$reelas_image_renamer_img = imagecreatetruecolor( 1600, 1000 );
	imagefill( $reelas_image_renamer_img, 0, 0, imagecolorallocate( $reelas_image_renamer_img, 20 * $reelas_image_renamer_n, 120, 200 ) );
	$reelas_image_renamer_path = $reelas_image_renamer_dir . '/E2E_AI_' . $reelas_image_renamer_n . '.jpg';
	imagejpeg( $reelas_image_renamer_img, $reelas_image_renamer_path, 85 );
	imagedestroy( $reelas_image_renamer_img );

	$reelas_image_renamer_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'E2E_AI_' . $reelas_image_renamer_n,
			'post_status'    => 'inherit',
		),
		$reelas_image_renamer_path
	);
	wp_update_attachment_metadata( $reelas_image_renamer_id, wp_generate_attachment_metadata( $reelas_image_renamer_id, $reelas_image_renamer_path ) );
	$reelas_image_renamer_ids[] = (int) $reelas_image_renamer_id;
}

$reelas_image_renamer_service = new SuggestionService();

// 1. Before the owner agrees, the service is not contacted at all.
$reelas_image_renamer_before         = $reelas_image_renamer_service->request( $reelas_image_renamer_ids[0] );
$reelas_image_renamer_out['refused'] = is_wp_error( $reelas_image_renamer_before ) ? $reelas_image_renamer_before->get_error_code() : 'sent';

// 2. After agreeing: balance, then three suggestions.
AiSettings::grant_consent( 0 );
$reelas_image_renamer_start                 = ( new ApiClient() )->credits();
$reelas_image_renamer_out['balance_before'] = is_array( $reelas_image_renamer_start ) ? (int) $reelas_image_renamer_start['balance'] : $reelas_image_renamer_start->get_error_message();

$reelas_image_renamer_made = array();
foreach ( $reelas_image_renamer_ids as $reelas_image_renamer_id ) {
	$reelas_image_renamer_result = $reelas_image_renamer_service->request( $reelas_image_renamer_id );
	$reelas_image_renamer_made[] = is_wp_error( $reelas_image_renamer_result ) ? $reelas_image_renamer_result->get_error_message() : $reelas_image_renamer_result;
}
$reelas_image_renamer_out['made']          = array_map(
	static function ( $r ) {
		return is_array( $r ) ? array(
			'status'     => $r['status'],
			'candidates' => count( $r['candidates'] ),
			'alt'        => '' !== $r['alt'],
		) : $r;
	},
	$reelas_image_renamer_made
);
$reelas_image_renamer_after                = ( new ApiClient() )->credits();
$reelas_image_renamer_out['balance_after'] = is_array( $reelas_image_renamer_after ) ? (int) $reelas_image_renamer_after['balance'] : $reelas_image_renamer_after->get_error_message();

// 3. Asking again for a waiting suggestion costs nothing.
$reelas_image_renamer_again                 = $reelas_image_renamer_service->request( $reelas_image_renamer_ids[0] );
$reelas_image_renamer_recheck               = ( new ApiClient() )->credits();
$reelas_image_renamer_out['again_existing'] = is_array( $reelas_image_renamer_again ) && ! empty( $reelas_image_renamer_again['existing'] );
$reelas_image_renamer_out['balance_again']  = is_array( $reelas_image_renamer_recheck ) ? (int) $reelas_image_renamer_recheck['balance'] : -1;

// 4. Nothing has changed yet; then one is approved and the file really moves.
$reelas_image_renamer_out['unchanged_before_approval'] = 'E2E_AI_1' === ( new RenameService() )->current_stem( $reelas_image_renamer_ids[0] ) && '' === (string) get_post_meta( $reelas_image_renamer_ids[0], '_wp_attachment_image_alt', true );

if ( is_array( $reelas_image_renamer_made[0] ) ) {
	$reelas_image_renamer_approved           = $reelas_image_renamer_service->approve(
		(int) $reelas_image_renamer_made[0]['id'],
		array(
			'filename' => 0,
			'alt'      => $reelas_image_renamer_made[0]['alt'],
		)
	);
	$reelas_image_renamer_out['approved']    = is_array( $reelas_image_renamer_approved );
	$reelas_image_renamer_out['new_stem']    = ( new RenameService() )->current_stem( $reelas_image_renamer_ids[0] );
	$reelas_image_renamer_out['file_exists'] = file_exists( (string) get_attached_file( $reelas_image_renamer_ids[0] ) );
	$reelas_image_renamer_out['alt_set']     = '' !== (string) get_post_meta( $reelas_image_renamer_ids[0], '_wp_attachment_image_alt', true );
}

// 5. Withdrawing consent stops everything again.
AiSettings::revoke_consent();
$reelas_image_renamer_stopped        = $reelas_image_renamer_service->request( $reelas_image_renamer_ids[1] );
$reelas_image_renamer_out['stopped'] = is_wp_error( $reelas_image_renamer_stopped ) ? $reelas_image_renamer_stopped->get_error_code() : 'sent';

// Clean up.
global $wpdb;
foreach ( $reelas_image_renamer_ids as $reelas_image_renamer_id ) {
	wp_delete_attachment( $reelas_image_renamer_id, true );
}
$wpdb->query( "DELETE FROM {$wpdb->prefix}reelas_image_renamer_suggestions" ); // phpcs:ignore WordPress.DB
$wpdb->query( "DELETE FROM {$wpdb->prefix}reelas_image_renamer_log WHERE attachment_id NOT IN (SELECT ID FROM {$wpdb->posts})" ); // phpcs:ignore WordPress.DB
delete_option( AiSettings::OPTION );

echo wp_json_encode( $reelas_image_renamer_out ) . "\n";
