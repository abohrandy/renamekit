<?php
/**
 * Runs the AI suggestion flow against a real companion API over HTTP. Run through WP-CLI:
 *
 *   RENAMEKIT_E2E_API=http://host.docker.internal:8799 wp eval-file /tmp/ai-flow.php
 *
 * Prints one line of JSON with what happened. Uses throw-away images and removes them afterwards.
 *
 * @package RenameKit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RenameKit\Premium\Ai\ApiClient;
use RenameKit\Premium\Ai\Settings as AiSettings;
use RenameKit\Premium\Ai\SuggestionService;
use RenameKit\Premium\Db\Installer;
use RenameKit\Rename\RenameService;

$renamekit_api = (string) getenv( 'RENAMEKIT_E2E_API' );
$renamekit_key = (string) getenv( 'RENAMEKIT_E2E_LICENSE' );

add_filter( 'renamekit_pro_active', '__return_true' );
add_filter(
	'renamekit_api_url',
	static function () use ( $renamekit_api ) {
		return $renamekit_api;
	}
);
add_filter(
	'renamekit_license_key',
	static function () use ( $renamekit_key ) {
		return $renamekit_key;
	}
);

Installer::install();
delete_option( AiSettings::OPTION );

$renamekit_out = array();
$renamekit_ids = array();

// Three throw-away images with real files, larger than 1024 px so the downscaling is exercised.
$renamekit_dir = wp_upload_dir()['path'];
for ( $renamekit_n = 1; $renamekit_n <= 3; $renamekit_n++ ) {
	$renamekit_img = imagecreatetruecolor( 1600, 1000 );
	imagefill( $renamekit_img, 0, 0, imagecolorallocate( $renamekit_img, 20 * $renamekit_n, 120, 200 ) );
	$renamekit_path = $renamekit_dir . '/E2E_AI_' . $renamekit_n . '.jpg';
	imagejpeg( $renamekit_img, $renamekit_path, 85 );
	imagedestroy( $renamekit_img );

	$renamekit_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'E2E_AI_' . $renamekit_n,
			'post_status'    => 'inherit',
		),
		$renamekit_path
	);
	wp_update_attachment_metadata( $renamekit_id, wp_generate_attachment_metadata( $renamekit_id, $renamekit_path ) );
	$renamekit_ids[] = (int) $renamekit_id;
}

$renamekit_service = new SuggestionService();

// 1. Before the owner agrees, the service is not contacted at all.
$renamekit_before         = $renamekit_service->request( $renamekit_ids[0] );
$renamekit_out['refused'] = is_wp_error( $renamekit_before ) ? $renamekit_before->get_error_code() : 'sent';

// 2. After agreeing: balance, then three suggestions.
AiSettings::grant_consent( 0 );
$renamekit_start                 = ( new ApiClient() )->credits();
$renamekit_out['balance_before'] = is_array( $renamekit_start ) ? (int) $renamekit_start['balance'] : $renamekit_start->get_error_message();

$renamekit_made = array();
foreach ( $renamekit_ids as $renamekit_id ) {
	$renamekit_result = $renamekit_service->request( $renamekit_id );
	$renamekit_made[] = is_wp_error( $renamekit_result ) ? $renamekit_result->get_error_message() : $renamekit_result;
}
$renamekit_out['made']          = array_map(
	static function ( $r ) {
		return is_array( $r ) ? array(
			'status'     => $r['status'],
			'candidates' => count( $r['candidates'] ),
			'alt'        => '' !== $r['alt'],
		) : $r;
	},
	$renamekit_made
);
$renamekit_after                = ( new ApiClient() )->credits();
$renamekit_out['balance_after'] = is_array( $renamekit_after ) ? (int) $renamekit_after['balance'] : $renamekit_after->get_error_message();

// 3. Asking again for a waiting suggestion costs nothing.
$renamekit_again                 = $renamekit_service->request( $renamekit_ids[0] );
$renamekit_recheck               = ( new ApiClient() )->credits();
$renamekit_out['again_existing'] = is_array( $renamekit_again ) && ! empty( $renamekit_again['existing'] );
$renamekit_out['balance_again']  = is_array( $renamekit_recheck ) ? (int) $renamekit_recheck['balance'] : -1;

// 4. Nothing has changed yet; then one is approved and the file really moves.
$renamekit_out['unchanged_before_approval'] = 'E2E_AI_1' === ( new RenameService() )->current_stem( $renamekit_ids[0] ) && '' === (string) get_post_meta( $renamekit_ids[0], '_wp_attachment_image_alt', true );

if ( is_array( $renamekit_made[0] ) ) {
	$renamekit_approved           = $renamekit_service->approve(
		(int) $renamekit_made[0]['id'],
		array(
			'filename' => 0,
			'alt'      => $renamekit_made[0]['alt'],
		)
	);
	$renamekit_out['approved']    = is_array( $renamekit_approved );
	$renamekit_out['new_stem']    = ( new RenameService() )->current_stem( $renamekit_ids[0] );
	$renamekit_out['file_exists'] = file_exists( (string) get_attached_file( $renamekit_ids[0] ) );
	$renamekit_out['alt_set']     = '' !== (string) get_post_meta( $renamekit_ids[0], '_wp_attachment_image_alt', true );
}

// 5. Withdrawing consent stops everything again.
AiSettings::revoke_consent();
$renamekit_stopped        = $renamekit_service->request( $renamekit_ids[1] );
$renamekit_out['stopped'] = is_wp_error( $renamekit_stopped ) ? $renamekit_stopped->get_error_code() : 'sent';

// Clean up.
global $wpdb;
foreach ( $renamekit_ids as $renamekit_id ) {
	wp_delete_attachment( $renamekit_id, true );
}
$wpdb->query( "DELETE FROM {$wpdb->prefix}renamekit_suggestions" ); // phpcs:ignore WordPress.DB
$wpdb->query( "DELETE FROM {$wpdb->prefix}renamekit_log WHERE attachment_id NOT IN (SELECT ID FROM {$wpdb->posts})" ); // phpcs:ignore WordPress.DB
delete_option( AiSettings::OPTION );

echo wp_json_encode( $renamekit_out ) . "\n";
