<?php
/**
 * Plugin settings storage and sanitization.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Settings;

/**
 * Wraps the reelas_image_renamer_settings option.
 */
final class Settings {

	const OPTION = 'reelas_image_renamer_settings';

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'clean_on_upload'          => true,
			'strip_prefixes'           => true,
			'prefixes'                 => array( 'IMG_', 'DSC_', 'DSCN_', 'PXL_' ),
			'pattern'                  => '',
			'max_length'               => 80,
			'retention_days'           => 30,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * Current settings merged over defaults. Requires WordPress.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $stored ) ? $stored : array(), true );
	}

	/**
	 * Sanitize raw input. Pure PHP.
	 *
	 * @param array<string,mixed> $input    Raw input (form post or stored value).
	 * @param bool                $is_stored When true, missing booleans keep their default instead of becoming false.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input, bool $is_stored = false ): array {
		$defaults = self::defaults();
		$out      = $defaults;

		foreach ( array( 'clean_on_upload', 'strip_prefixes', 'delete_data_on_uninstall' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				$out[ $flag ] = ! empty( $input[ $flag ] ) && '0' !== $input[ $flag ];
			} elseif ( ! $is_stored ) {
				$out[ $flag ] = false;
				// Unchecked checkbox is absent from a form post.
			}
		}

		if ( isset( $input['prefixes'] ) ) {
			$out['prefixes'] = self::parse_prefixes( $input['prefixes'] );
		}

		if ( isset( $input['pattern'] ) ) {
			$pattern        = preg_replace( '/[^A-Za-z0-9{}_\-. ]/', '', (string) $input['pattern'] );
			$out['pattern'] = substr( trim( (string) $pattern ), 0, 100 );
		}

		if ( isset( $input['max_length'] ) ) {
			$out['max_length'] = min( 150, max( 20, (int) $input['max_length'] ) );
		}

		if ( isset( $input['retention_days'] ) ) {
			$out['retention_days'] = min( 365, max( 1, (int) $input['retention_days'] ) );
		}

		return $out;
	}

	/**
	 * Accept an array or a comma/newline separated string of prefixes.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function parse_prefixes( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		}
		$clean = array();
		foreach ( (array) $value as $item ) {
			$item = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $item );
			if ( '' !== $item ) {
				$clean[] = $item;
			}
		}
		return array_slice( array_values( array_unique( $clean ) ), 0, 20 );
	}
}
