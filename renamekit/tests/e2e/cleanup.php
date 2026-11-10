<?php
/**
 * Removes the fixture from a running site. Run through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/renamekit/tests/e2e/cleanup.php HERO_ID DECOY_ID POST_IDS_COMMA_SEPARATED --user=admin
 *
 * @package RenameKit
 */

use RenameKit\Tests\Fixture\FixtureBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$renamekit_args    = isset( $args ) && is_array( $args ) ? $args : array();
$renamekit_fixture = new FixtureBuilder();

$renamekit_fixture->hero     = (int) ( $renamekit_args[0] ?? 0 );
$renamekit_fixture->decoy    = (int) ( $renamekit_args[1] ?? 0 );
$renamekit_fixture->post_ids = array_filter( array_map( 'intval', explode( ',', (string) ( $renamekit_args[2] ?? '' ) ) ) );
$renamekit_fixture->destroy_all();

echo "Fixture removed.\n";
