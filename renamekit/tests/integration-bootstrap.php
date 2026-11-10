<?php
/**
 * PHPUnit bootstrap for integration tests running inside WordPress (wp-env tests-cli).
 *
 * @package RenameKit
 */

$renamekit_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $renamekit_tests_dir ) {
	$renamekit_tests_dir = '/wordpress-phpunit';
}

// Composer-installed polyfills (required by the WordPress test suite).
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

require_once $renamekit_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/renamekit.php';
	}
);

require $renamekit_tests_dir . '/includes/bootstrap.php';
