<?php
/**
 * Writes or removes the standard WordPress rewrite rules in .htaccess on the development site.
 *
 * `wp rewrite flush --hard` does nothing from the command line because WordPress cannot detect Apache there,
 * so the end-to-end run writes the rules itself. Usage:
 *
 *   wp eval-file wp-content/plugins/reelas-image-renamer/tests/e2e/htaccess.php on|off
 *
 * @package ReelasImageRenamer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$reelas_image_renamer_args = isset( $args ) && is_array( $args ) ? $args : array();
$reelas_image_renamer_file = ABSPATH . '.htaccess';

if ( 'off' === ( $reelas_image_renamer_args[0] ?? '' ) ) {
	if ( file_exists( $reelas_image_renamer_file ) ) {
		wp_delete_file( $reelas_image_renamer_file );
	}
	echo "htaccess removed\n";
	return;
}

$reelas_image_renamer_rules = <<<'RULES'
# BEGIN WordPress
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteBase /
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
</IfModule>
# END WordPress

RULES;

file_put_contents( $reelas_image_renamer_file, $reelas_image_renamer_rules ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development site only.
echo "htaccess written\n";
