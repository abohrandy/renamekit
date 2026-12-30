<?php
/**
 * Builds the fixture site used to prove FR-3, FR-4 and FR-12.
 *
 * One "hero" image (scaled, all sizes, retina copy, WebP sidecars, an unregistered
 * plugin thumbnail, backup sizes) is referenced from every place the PRD names, and a
 * look-alike "decoy" image and unrelated rows must never change.
 *
 * Page builders are reproduced by their stored data formats rather than by installing the
 * plugins, so paid builders (Divi, Bricks) can be covered without licences.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Tests\Fixture;

final class FixtureBuilder {

	const HERO_STEM  = 'IMG_9402';
	const DECOY_STEM = 'IMG_9402-copy';

	/** @var int */
	public $hero = 0;

	/** @var int */
	public $decoy = 0;

	/**
	 * Every stored place the fixture writes to. kind: post|meta|option. hero: true if it refers to the hero image.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public $refs = array();

	/**
	 * Posts whose rendered content should show images.
	 *
	 * @var int[]
	 */
	public $html_posts = array();

	/**
	 * Every post the fixture created.
	 *
	 * @var int[]
	 */
	public $post_ids = array();

	/**
	 * Options the fixture wrote.
	 *
	 * @var string[]
	 */
	const OPTIONS = array( 'widget_media_image', 'theme_mods_fixture', 'fixture_builder_blob', 'fixture_decoy_option' );

	/**
	 * Build the whole fixture.
	 *
	 * @return self
	 */
	public function build(): self {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';

		if ( ! post_type_exists( 'product' ) ) {
			register_post_type( 'product', array( 'public' => true ) );
		}

		$this->hero  = $this->create_image( self::HERO_STEM . '.jpg', 2700, 1500 );
		$this->decoy = $this->create_image( self::DECOY_STEM . '.jpg', 800, 600 );
		$this->add_hero_extras();
		$this->add_content();

		return $this;
	}

	/**
	 * Raw stored value of one reference, read straight from the database.
	 *
	 * @param array<string,mixed> $ref Reference descriptor.
	 * @return string
	 */
	public function raw( array $ref ): string {
		global $wpdb;

		switch ( $ref['kind'] ) {
			case 'post':
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT {$ref['col']} FROM {$wpdb->posts} WHERE ID = %d", $ref['a'] ) ); // phpcs:ignore WordPress.DB
			case 'meta':
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $ref['a'], $ref['b'] ) ); // phpcs:ignore WordPress.DB
			default:
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $ref['a'] ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Everything a rename and undo could change: raw rows, file hashes, attachment meta, GUID.
	 *
	 * @return array<string,mixed>
	 */
	public function snapshot(): array {
		$rows = array();
		foreach ( $this->refs as $name => $ref ) {
			$rows[ $name ] = $this->raw( $ref );
		}

		return array(
			'rows'  => $rows,
			'files' => $this->file_hashes(),
			'meta'  => $this->attachment_meta( $this->hero ),
			'guid'  => get_post( $this->hero )->guid,
		);
	}

	/**
	 * Hashes of all files in the current uploads folder.
	 *
	 * @return array<string,string>
	 */
	public function file_hashes(): array {
		$dir    = wp_upload_dir()['path'];
		$hashes = array();
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( is_file( $dir . '/' . $entry ) ) {
				$hashes[ $entry ] = md5_file( $dir . '/' . $entry );
			}
		}
		ksort( $hashes );
		return $hashes;
	}

	/**
	 * File-related meta of an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,mixed>
	 */
	public function attachment_meta( int $id ): array {
		return array(
			'_wp_attached_file'           => get_post_meta( $id, '_wp_attached_file', true ),
			'_wp_attachment_metadata'     => get_post_meta( $id, '_wp_attachment_metadata', true ),
			'_wp_attachment_backup_sizes' => get_post_meta( $id, '_wp_attachment_backup_sizes', true ),
		);
	}

	/**
	 * Delete attachments and every file the fixture or a rename left in the uploads folder.
	 */
	public function cleanup(): void {
		foreach ( array( $this->hero, $this->decoy ) as $id ) {
			if ( $id ) {
				wp_delete_attachment( $id, true );
			}
		}
		// Sidecar files are not in the attachment metadata, so remove every name the tests rename the hero to.
		$this->delete_files_matching( array( self::HERO_STEM . '*', 'golden-sunset*', 'sunset-final*', 'another-name*', 'IMG_9402*' ) );
	}

	/**
	 * Remove everything the fixture created from a real (non-test) site: posts, options, attachments, files.
	 */
	public function destroy_all(): void {
		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( (int) $post_id, true );
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		$this->cleanup();
	}

	/**
	 * Remove files whose names match shell patterns in the current uploads folder.
	 *
	 * @param string[] $patterns Patterns.
	 */
	public function delete_files_matching( array $patterns ): void {
		$dir = wp_upload_dir()['path'];
		foreach ( (array) scandir( $dir ) as $entry ) {
			foreach ( $patterns as $pattern ) {
				if ( fnmatch( $pattern, $entry ) && is_file( $dir . '/' . $entry ) ) {
					wp_delete_file( $dir . '/' . $entry );
				}
			}
		}
	}

	/**
	 * Create a real JPEG attachment with all generated sizes.
	 *
	 * @param string $filename File name.
	 * @param int    $width    Width.
	 * @param int    $height   Height.
	 * @return int
	 */
	private function create_image( string $filename, int $width, int $height ): int {
		$dir  = wp_upload_dir()['path'];
		$path = $dir . '/' . $filename;
		$img  = imagecreatetruecolor( $width, $height );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 200, 120, 40 ) );
		imagejpeg( $img, $path, 40 );
		imagedestroy( $img );

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => pathinfo( $filename, PATHINFO_FILENAME ),
				'post_status'    => 'inherit',
			),
			$path
		);
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );

		return (int) $id;
	}

	/**
	 * Retina copy, WebP sidecars, an unregistered plugin thumbnail and backup sizes.
	 */
	private function add_hero_extras(): void {
		$main = (string) get_attached_file( $this->hero );
		$dir  = dirname( $main );
		$stem = self::HERO_STEM;

		foreach ( array( "{$stem}@2x.jpg", "{$stem}.jpg.webp", "{$stem}-scaled.jpg.webp", "{$stem}-640x480.jpg", "{$stem}-640x480.jpg.webp" ) as $extra ) {
			copy( $main, $dir . '/' . $extra );
		}

		$meta = get_post_meta( $this->hero, '_wp_attachment_metadata', true );
		if ( is_array( $meta ) && ! empty( $meta['sizes']['medium'] ) ) {
			update_post_meta(
				$this->hero,
				'_wp_attachment_backup_sizes',
				array(
					'medium-orig' => array(
						'file'   => $meta['sizes']['medium']['file'],
						'width'  => $meta['sizes']['medium']['width'],
						'height' => $meta['sizes']['medium']['height'],
					),
				)
			);
		}
	}

	/**
	 * URL of an attachment size.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $size Size name or "full".
	 * @return string
	 */
	private function url( int $id, string $size = 'full' ): string {
		if ( 'full' === $size ) {
			return (string) wp_get_attachment_url( $id );
		}
		$src = wp_get_attachment_image_src( $id, $size );
		return is_array( $src ) ? (string) $src[0] : '';
	}

	/**
	 * Register a stored place for later checks.
	 *
	 * @param string              $name Key.
	 * @param array<string,mixed> $ref  Descriptor.
	 */
	private function track( string $name, array $ref ): void {
		$this->refs[ $name ] = $ref;
	}

	/**
	 * Insert a post and track its columns.
	 *
	 * @param string $name    Key prefix.
	 * @param array  $args    Post args (unslashed).
	 * @param bool   $hero    Whether it refers to the hero image.
	 * @param bool   $html    Whether to include it in rendered-content checks.
	 * @return int
	 */
	private function post( string $name, array $args, bool $hero, bool $html ): int {
		$args = array_merge(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
				'post_title'  => $name,
			),
			$args
		);
		foreach ( array( 'post_content', 'post_excerpt' ) as $col ) {
			if ( isset( $args[ $col ] ) ) {
				$args[ $col ] = wp_slash( $args[ $col ] );
			}
		}
		$id               = (int) wp_insert_post( $args );
		$this->post_ids[] = $id;

		$this->track(
			"{$name}.content",
			array(
				'kind' => 'post',
				'a'    => $id,
				'col'  => 'post_content',
				'hero' => $hero,
			)
		);
		if ( isset( $args['post_excerpt'] ) ) {
			$this->track(
				"{$name}.excerpt",
				array(
					'kind' => 'post',
					'a'    => $id,
					'col'  => 'post_excerpt',
					'hero' => $hero,
				)
			);
		}
		if ( $html ) {
			$this->html_posts[] = $id;
		}
		return $id;
	}

	/**
	 * Create all content that refers to the images.
	 */
	private function add_content(): void {
		$h       = $this->hero;
		$full    = $this->url( $h );
		$medium  = $this->url( $h, 'medium' );
		$large   = $this->url( $h, 'large' );
		$thumb   = $this->url( $h, 'thumbnail' );
		$srcset  = (string) wp_get_attachment_image_srcset( $h, 'medium' );
		$rootrel = (string) wp_parse_url( $full, PHP_URL_PATH );
		$proto   = (string) preg_replace( '#^https?:#', '', $full );
		$https   = (string) preg_replace( '#^http:#', 'https:', $full );
		$escaped = str_replace( '/', '\\/', $full );

		$this->post(
			'classic',
			array(
				'post_content' => '<p>Intro</p><img class="alignnone size-medium wp-image-' . $h . '" src="' . $medium . '" srcset="' . $srcset . '" sizes="(max-width: 300px) 100vw, 300px" alt="Sunset" />'
					. '<a href="' . $full . '"><img src="' . $rootrel . '" alt="root relative" /></a>'
					. '<img src="' . $proto . '" alt="protocol relative" /><img src="' . $https . '" alt="https" />',
				'post_excerpt' => 'Sunset ' . $thumb,
			),
			true,
			true
		);

		$this->post(
			'block',
			array(
				'post_content' => '<!-- wp:cover {"url":"' . $full . '","id":' . $h . ',"dimRatio":50} -->'
					. '<div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background"></span><img class="wp-block-cover__image-background wp-image-' . $h . '" alt="" src="' . $full . '" data-object-fit="cover"/><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->'
					. '<!-- wp:image {"id":' . $h . ',"sizeSlug":"large","linkDestination":"none"} --><figure class="wp-block-image size-large"><img src="' . $large . '" alt="" class="wp-image-' . $h . '"/></figure><!-- /wp:image -->'
					. '<!-- wp:group {"style":{"background":{"backgroundImage":{"url":"' . $escaped . '","id":' . $h . '}}}} --><div class="wp-block-group"></div><!-- /wp:group -->',
			),
			true,
			true
		);

		$this->post(
			'divi',
			array(
				'post_content' => '[et_pb_section background_image="' . $full . '" _builder_version="4.27"][et_pb_row][et_pb_column type="4_4"]'
					. '[et_pb_image src="' . $full . '" alt="" _builder_version="4.27"][/et_pb_image]'
					. '[et_pb_text _builder_version="4.27"]<img src="' . $medium . '" alt="" />[/et_pb_text]'
					. '[/et_pb_column][/et_pb_row][/et_pb_section]',
			),
			true,
			true
		);

		$product = $this->post(
			'product',
			array(
				'post_type'    => 'product',
				'post_content' => '<img class="wp-image-' . $h . '" src="' . $large . '" alt="" />',
			),
			true,
			true
		);
		update_post_meta( $product, '_thumbnail_id', $h );
		update_post_meta( $product, '_product_image_gallery', $h . ',' . $this->decoy );

		$elementor = $this->post( 'elementor', array(), false, false );
		$data      = array(
			array(
				'id'       => 'a1b2c3d',
				'elType'   => 'section',
				'settings' => array(
					'background_image' => array(
						'url'    => $full,
						'id'     => $h,
						'source' => 'library',
					),
				),
				'elements' => array(
					array(
						'id'         => 'e4f5a6b',
						'elType'     => 'widget',
						'widgetType' => 'image',
						'settings'   => array(
							'image'      => array(
								'url'    => $full,
								'id'     => $h,
								'size'   => '',
								'alt'    => '',
								'source' => 'library',
							),
							'image_size' => 'large',
						),
					),
				),
			),
		);
		// wp_json_encode() escapes slashes (\/), exactly as Elementor stores them.
		update_post_meta( $elementor, '_elementor_data', wp_slash( (string) wp_json_encode( $data ) ) );
		$this->track(
			'elementor.data',
			array(
				'kind' => 'meta',
				'a'    => $elementor,
				'b'    => '_elementor_data',
				'hero' => true,
			)
		);

		$bricks = $this->post( 'bricks', array(), false, false );
		update_post_meta(
			$bricks,
			'_bricks_page_content_2',
			array(
				array(
					'id'       => 'abcdef',
					'name'     => 'image',
					'settings' => array(
						'image' => array(
							'url'  => $full,
							'id'   => $h,
							'size' => 'full',
						),
					),
				),
			)
		);
		$this->track(
			'bricks.content',
			array(
				'kind' => 'meta',
				'a'    => $bricks,
				'b'    => '_bricks_page_content_2',
				'hero' => true,
			)
		);

		$beaver               = $this->post( 'beaver', array(), false, false );
		$settings             = new \stdClass();
		$settings->photo      = $h;
		$settings->photo_src  = $full;
		$settings->photo_data = (object) array(
			'url' => $full,
			'id'  => $h,
		);
		$node                 = new \stdClass();
		$node->node           = 'abc123';
		$node->type           = 'module';
		$node->settings       = $settings;
		update_post_meta( $beaver, '_fl_builder_data', array( 'abc123' => $node ) );
		$this->track(
			'beaver.data',
			array(
				'kind' => 'meta',
				'a'    => $beaver,
				'b'    => '_fl_builder_data',
				'hero' => true,
			)
		);

		update_option(
			'widget_media_image',
			array(
				2              => array(
					'attachment_id' => $h,
					'url'           => $full,
					'size'          => 'full',
					'title'         => '',
				),
				'_multiwidget' => 1,
			)
		);
		$this->track(
			'widget.option',
			array(
				'kind' => 'option',
				'a'    => 'widget_media_image',
				'hero' => true,
			)
		);

		update_option(
			'theme_mods_fixture',
			array(
				'header_image'     => $thumb,
				'background_image' => $full,
			)
		);
		$this->track(
			'theme_mods.option',
			array(
				'kind' => 'option',
				'a'    => 'theme_mods_fixture',
				'hero' => true,
			)
		);

		// JSON stored inside serialized data (double encoding).
		update_option( 'fixture_builder_blob', array( 'css' => (string) wp_json_encode( array( 'bg' => $full ) ) ) );
		$this->track(
			'blob.option',
			array(
				'kind' => 'option',
				'a'    => 'fixture_builder_blob',
				'hero' => true,
			)
		);

		// Rows that must never change.
		$d = $this->decoy;
		$this->post(
			'decoy_post',
			array(
				'post_content' => '<img src="' . $this->url( $d ) . '" alt="" /><img src="' . $this->url( $d, 'medium' ) . '" alt="" />'
					. '<p>Taken as IMG_9402 on holiday. See https://other.example/images/IMG_9402.jpg and 1999/01/IMG_9402.jpg</p>',
			),
			false,
			true
		);
		update_option( 'fixture_decoy_option', array( 'url' => $this->url( $d ) ) );
		$this->track(
			'decoy.option',
			array(
				'kind' => 'option',
				'a'    => 'fixture_decoy_option',
				'hero' => false,
			)
		);
	}
}
