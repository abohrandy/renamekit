<?php
/**
 * Loads Pro-only libraries early, before plugins_loaded. Present only in the Pro build.
 *
 * @package ReelasImageRenamer
 */

defined( 'ABSPATH' ) || exit;

// Action Scheduler picks the newest copy when several plugins bundle it, so loading ours is safe.
$reelas_image_renamer_action_scheduler = dirname( __DIR__ ) . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
if ( is_readable( $reelas_image_renamer_action_scheduler ) ) {
	require_once $reelas_image_renamer_action_scheduler;
}
unset( $reelas_image_renamer_action_scheduler );
