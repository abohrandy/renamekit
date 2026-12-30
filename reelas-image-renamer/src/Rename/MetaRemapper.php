<?php
/**
 * Applies a path map to attachment metadata arrays.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Rename;

/**
 * Rewrites the "file" and "original_image" entries anywhere in a metadata array
 * (including sizes and WordPress 6.5+ format "sources"). Pure PHP.
 */
final class MetaRemapper {

	/**
	 * Remap file names.
	 *
	 * @param array<mixed,mixed>   $meta Attachment metadata or backup-sizes array.
	 * @param array<string,string> $map  Old uploads-relative path => new path.
	 * @param string               $dir  Uploads-relative folder of the main file ('' for the root).
	 * @return array<mixed,mixed>
	 */
	public function remap( array $meta, array $map, string $dir ): array {
		$out = array();
		foreach ( $meta as $key => $value ) {
			if ( is_array( $value ) ) {
				$out[ $key ] = $this->remap( $value, $map, $dir );
			} elseif ( is_string( $value ) && ( 'file' === $key || 'original_image' === $key ) ) {
				$out[ $key ] = $this->map_path( $value, $map, $dir );
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Map one stored value, which is either a full relative path or a bare file name.
	 *
	 * @param string               $value Stored value.
	 * @param array<string,string> $map   Path map.
	 * @param string               $dir   Folder of the main file.
	 * @return string
	 */
	private function map_path( string $value, array $map, string $dir ): string {
		if ( false !== strpos( $value, '/' ) ) {
			return $map[ $value ] ?? $value;
		}

		$full = '' === $dir ? $value : $dir . '/' . $value;
		if ( isset( $map[ $full ] ) ) {
			return basename( $map[ $full ] );
		}
		return $value;
	}
}
