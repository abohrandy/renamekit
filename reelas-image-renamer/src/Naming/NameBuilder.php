<?php
/**
 * Combines sanitizer, camera-prefix stripping and name patterns.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Naming;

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
	 * @param array<string,string> $context  Raw token values keyed by token name (site, post_title, date, or any extra).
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

		// Every context entry becomes a token, so extensions can add their own (the free plugin supplies
		// site, post_title and date). {original} is always the cleaned original name.
		$tokens = array();
		foreach ( $context as $key => $value ) {
			$tokens[ strtolower( (string) $key ) ] = $this->sanitizer->clean_base( (string) $value );
		}
		$tokens['original'] = $original;

		$rendered = $this->renderer->render( $pattern, $tokens );
		$slug     = $this->sanitizer->clean_base( $rendered );
		if ( '' === $slug ) {
			return $clean_name;
		}

		return $this->sanitizer->sanitize( '' === $ext ? $slug : $slug . '.' . $ext, array(), $max );
	}
}
