<?php
/**
 * Builds the fixture on a running site and prints its ids as JSON. Run through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/reelas-image-renamer/tests/e2e/setup.php --user=admin
 *
 * @package ReelasImageRenamer
 */

use ReelasImageRenamer\Log\Installer;
use ReelasImageRenamer\Tests\Fixture\FixtureBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

Installer::install();

$reelas_image_renamer_fixture = new FixtureBuilder();
$reelas_image_renamer_fixture->destroy_all();
$reelas_image_renamer_fixture->post_ids = array();
$reelas_image_renamer_fixture->build();

$reelas_image_renamer_pages = array();
foreach ( $reelas_image_renamer_fixture->html_posts as $reelas_image_renamer_post_id ) {
	// Custom post types registered only during this run cannot be routed later.
	if ( 'post' === get_post_type( $reelas_image_renamer_post_id ) ) {
		$reelas_image_renamer_pages[] = get_permalink( $reelas_image_renamer_post_id );
	}
}

echo wp_json_encode(
	array(
		'hero'     => $reelas_image_renamer_fixture->hero,
		'decoy'    => $reelas_image_renamer_fixture->decoy,
		'pages'    => $reelas_image_renamer_pages,
		'post_ids' => $reelas_image_renamer_fixture->post_ids,
	)
) . "\n";
