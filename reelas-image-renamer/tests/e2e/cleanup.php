<?php
/**
 * Removes the fixture from a running site. Run through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/reelas-image-renamer/tests/e2e/cleanup.php HERO_ID DECOY_ID POST_IDS_COMMA_SEPARATED --user=admin
 *
 * @package ReelasImageRenamer
 */

use ReelasImageRenamer\Tests\Fixture\FixtureBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$reelas_image_renamer_args    = isset( $args ) && is_array( $args ) ? $args : array();
$reelas_image_renamer_fixture = new FixtureBuilder();

$reelas_image_renamer_fixture->hero     = (int) ( $reelas_image_renamer_args[0] ?? 0 );
$reelas_image_renamer_fixture->decoy    = (int) ( $reelas_image_renamer_args[1] ?? 0 );
$reelas_image_renamer_fixture->post_ids = array_filter( array_map( 'intval', explode( ',', (string) ( $reelas_image_renamer_args[2] ?? '' ) ) ) );
$reelas_image_renamer_fixture->destroy_all();

echo "Fixture removed.\n";
