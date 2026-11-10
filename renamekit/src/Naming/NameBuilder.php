<?php
/**
 * Combines sanitizer, camera-prefix stripping and name patterns.
 *
 * @package RenameKit
 */

namespace RenameKit\Naming;

/**
 * Builds the final upload file name from settings and context.
 */
final class NameBuilder {

	/**
	 * File name sanitizer.
	 *
	 * @var FilenameSanitizer
	 */
	private $sanitizer;

	/**
	 * Pattern renderer.
	 *
	 * @var PatternRenderer
	 */
	private $renderer;

	/**
	 * Create the builder.
	 *
	 * @param FilenameSanitizer|null $sanitizer Sanitizer.
	 * @param PatternRenderer|null   $renderer  Pattern renderer.
	 */
	public function __construct( ?FilenameSanitizer $sanitizer = null, ?PatternRenderer $renderer = null ) {
		$this->sanitizer = $sanitizer ?? new FilenameSanitizer();
		$this->renderer  = $renderer ?? new PatternRenderer();
	}

	/**
	 * Build a clean file name.
	 *
	 * @param string               $filename Original file name.
	 * @param array<string,mixed>  $settings Plugin settings (see Settings::defaults()).
	 * @param array<string,string> $context  Raw token values: site, post_title, date.
	 * @return string
	 */
	public function build( string $filename, array $settings, array $context = array() ): string {
		$prefixes = ! empty( $settings['strip_prefixes'] ) ? (array) ( $settings['prefixes'] ?? array() ) : array();
		$max      = (int) ( $settings['max_length'] ?? FilenameSanitizer::DEFAULT_MAX_LENGTH );
		$pattern  = trim( (string) ( $settings['pattern'] ?? '' ) );

		if ( '' === $pattern ) {
			return $this->sanitizer->sanitize( $filename, $prefixes, $max );
		}

		$clean_name = $this->sanitizer->sanitize( $filename, $prefixes, $max );
		$dot        = strrpos( $clean_name, '.' );
		$ext        = false === $dot ? '' : substr( $clean_name, $dot + 1 );
		$original   = false === $dot ? $clean_name : substr( $clean_name, 0, $dot );

		$tokens = array(
			'original' => $original,
		);
		foreach ( array( 'site', 'post_title', 'date' ) as $key ) {
			$tokens[ $key ] = $this->sanitizer->clean_base( (string) ( $context[ $key ] ?? '' ) );
		}

		$rendered = $this->renderer->render( $pattern, $tokens );
		$slug     = $this->sanitizer->clean_base( $rendered );
		if ( '' === $slug ) {
			return $clean_name;
		}

		return $this->sanitizer->sanitize( '' === $ext ? $slug : $slug . '.' . $ext, array(), $max );
	}
}
