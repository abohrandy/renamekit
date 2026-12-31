<?php
/**
 * Detects media-offload setups where renaming local files is unsafe (FR-12).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Rename;

/**
 * Offloaded media lives somewhere other than the uploads folder, so a local rename
 * would leave the remote copy and its URLs behind.
 */
final class OffloadDetector {

	/**
	 * Known offload plugins by folder slug.
	 *
	 * @var array<string,string>
	 */
	const PLUGINS = array(
		'amazon-s3-and-cloudfront'     => 'WP Offload Media',
		'amazon-s3-and-cloudfront-pro' => 'WP Offload Media',
		'wp-stateless'                 => 'WP-Stateless',
		'cloudinary-image-management-and-manipulation-in-the-cloud-cdn' => 'Cloudinary',
		'ilab-media-tools'             => 'Media Cloud',
		'media-cloud'                  => 'Media Cloud',
		'bunnycdn'                     => 'Bunny CDN',
		'wp-cloudflare-images'         => 'Cloudflare Images',
	);

	/**
	 * Name of the offload plugin or setup in use, or null when media is local.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|null
	 */
	public function detect( int $attachment_id ): ?string {
		/**
		 * Lets integrations (or tests) declare that media is offloaded.
		 *
		 * @param string|null $name          Name of the offload plugin, or null.
		 * @param int         $attachment_id Attachment ID.
		 */
		$custom = apply_filters( 'reelas_image_renamer_offload_plugin_detected', null, $attachment_id );
		if ( is_string( $custom ) && '' !== $custom ) {
			return $custom;
		}

		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $plugin_file ) {
			$slug = (string) strtok( (string) $plugin_file, '/' );
			if ( isset( self::PLUGINS[ $slug ] ) ) {
				return self::PLUGINS[ $slug ];
			}
		}

		// Generic check: the file URL no longer points into the local uploads folder.
		$url     = wp_get_attachment_url( $attachment_id );
		$uploads = wp_upload_dir();
		if ( is_string( $url ) && '' !== $url && ! empty( $uploads['baseurl'] ) ) {
			$normalise = static function ( string $value ): string {
				return strtolower( preg_replace( '#^https?:#i', '', $value ) );
			};
			if ( 0 !== strpos( $normalise( $url ), $normalise( (string) $uploads['baseurl'] ) ) ) {
				return __( 'a media offload or CDN plugin', 'reelas-image-renamer' );
			}
		}

		return null;
	}
}
