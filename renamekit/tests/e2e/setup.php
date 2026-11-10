<?php
/**
 * Builds the fixture on a running site and prints its ids as JSON. Run through WP-CLI:
 *
 *   wp eval-file wp-content/plugins/renamekit/tests/e2e/setup.php --user=admin
 *
 * @package RenameKit
 */

use RenameKit\Log\Installer;
use RenameKit\Tests\Fixture\FixtureBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

Installer::install();

$renamekit_fixture = new FixtureBuilder();
$renamekit_fixture->destroy_all();
$renamekit_fixture->post_ids = array();
$renamekit_fixture->build();

$renamekit_pages = array();
foreach ( $renamekit_fixture->html_posts as $renamekit_post_id ) {
	// Custom post types registered only during this run cannot be routed later.
	if ( 'post' === get_post_type( $renamekit_post_id ) ) {
		$renamekit_pages[] = get_permalink( $renamekit_post_id );
	}
}

echo wp_json_encode(
	array(
		'hero'     => $renamekit_fixture->hero,
		'decoy'    => $renamekit_fixture->decoy,
		'pages'    => $renamekit_pages,
		'post_ids' => $renamekit_fixture->post_ids,
	)
) . "\n";
