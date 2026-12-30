<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer;
use ReelasImageRenamer\Rename\RenameService;
use WP_UnitTestCase;

/**
 * Two different images can share a file stem in one folder (logo.jpg and logo.png). Renaming one must
 * move only the files that belong to it, never the other image's thumbnails or format copies.
 */
final class SiblingFormatTest extends WP_UnitTestCase {

	/** @var int[] */
	private $ids = array();

	/** @var string */
	private $dir = '';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Installer::install();
		$this->dir = (string) wp_upload_dir()['path'];
		$this->remove_files();
	}

	public function tear_down(): void {
		foreach ( $this->ids as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->remove_files();
		parent::tear_down();
	}

	/**
	 * Delete every file these tests can leave behind.
	 */
	private function remove_files(): void {
		foreach ( array( 'logo', 'emblem', 'solo', 'single' ) as $stem ) {
			foreach ( (array) glob( $this->dir . '/' . $stem . '*' ) as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}
	}

	/**
	 * Create a real image attachment with generated sizes.
	 *
	 * @param string $filename File name with extension (jpg or png).
	 * @return int Attachment ID.
	 */
	private function make_image( string $filename ): int {
		$path = $this->dir . '/' . $filename;
		$img  = imagecreatetruecolor( 800, 600 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 40, 120, 200 ) );
		$is_png = 'png' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$is_png ? imagepng( $img, $path ) : imagejpeg( $img, $path, 60 );
		imagedestroy( $img );

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $is_png ? 'image/png' : 'image/jpeg',
				'post_title'     => pathinfo( $filename, PATHINFO_FILENAME ),
				'post_status'    => 'inherit',
			),
			$path
		);
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
		$this->ids[] = (int) $id;

		return (int) $id;
	}

	/**
	 * Copy an existing file to a new name in the same folder.
	 *
	 * @param string $from Existing file name.
	 * @param string $to   New file name.
	 */
	private function copy_file( string $from, string $to ): void {
		$this->assertTrue( copy( $this->dir . '/' . $from, $this->dir . '/' . $to ), "Could not create {$to}" );
	}

	/**
	 * Content hashes of files, so "untouched" means byte for byte.
	 *
	 * @param string[] $names File names.
	 * @return array<string,string>
	 */
	private function hashes( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			$out[ $name ] = is_file( $this->dir . '/' . $name ) ? (string) md5_file( $this->dir . '/' . $name ) : 'missing';
		}
		return $out;
	}

	public function test_renaming_logo_jpg_does_not_move_logo_png_or_its_thumbnails(): void {
		$jpg = $this->make_image( 'logo.jpg' );
		$png = $this->make_image( 'logo.png' );

		$this->assertFileExists( $this->dir . '/logo-150x150.jpg', 'Fixture: the jpg thumbnail must exist.' );
		$this->assertFileExists( $this->dir . '/logo-150x150.png', 'Fixture: the png thumbnail must exist.' );

		$png_files  = array( 'logo.png', 'logo-150x150.png', 'logo-300x225.png' );
		$png_before = $this->hashes( $png_files );
		$png_meta   = get_post_meta( $png, '_wp_attachment_metadata', true );
		$png_attach = get_post_meta( $png, '_wp_attached_file', true );

		$service = new RenameService();
		$result  = $service->rename( $jpg, 'emblem' );
		$this->assertNotWPError( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		// The jpg and its own thumbnails moved.
		foreach ( array( 'emblem.jpg', 'emblem-150x150.jpg', 'emblem-300x225.jpg' ) as $file ) {
			$this->assertFileExists( $this->dir . '/' . $file, "{$file} should exist after the rename." );
		}
		foreach ( array( 'logo.jpg', 'logo-150x150.jpg', 'logo-300x225.jpg' ) as $file ) {
			$this->assertFileDoesNotExist( $this->dir . '/' . $file, "{$file} should have been moved." );
		}

		// The png image is exactly as it was.
		$this->assertSame( $png_before, $this->hashes( $png_files ), 'logo.png and its thumbnails must not change.' );
		$this->assertFileDoesNotExist( $this->dir . '/emblem.png' );
		$this->assertFileDoesNotExist( $this->dir . '/emblem-150x150.png' );
		$this->assertSame( $png_meta, get_post_meta( $png, '_wp_attachment_metadata', true ) );
		$this->assertSame( $png_attach, get_post_meta( $png, '_wp_attached_file', true ) );

		// Undo brings the jpg back and still leaves the png alone.
		$undo = $service->undo( $result['log_id'] );
		$this->assertNotWPError( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		foreach ( array( 'logo.jpg', 'logo-150x150.jpg', 'logo-300x225.jpg' ) as $file ) {
			$this->assertFileExists( $this->dir . '/' . $file, "{$file} should be back after undo." );
		}
		$this->assertSame( $png_before, $this->hashes( $png_files ), 'Undo must not touch the png image either.' );
	}

	public function test_a_format_copy_that_could_belong_to_either_image_is_left_in_place(): void {
		$jpg = $this->make_image( 'logo.jpg' );
		$this->make_image( 'logo.png' );

		// Copies named after the jpg itself are unambiguous: logo.jpg.webp can only be logo.jpg's.
		$this->copy_file( 'logo.jpg', 'logo.jpg.webp' );
		$this->copy_file( 'logo-150x150.jpg', 'logo-150x150.jpg.webp' );
		// Bare copies (logo.webp) could be made from logo.jpg or from logo.png, so they are not moved.
		$this->copy_file( 'logo.jpg', 'logo.webp' );
		$this->copy_file( 'logo-150x150.jpg', 'logo-150x150.webp' );
		$this->copy_file( 'logo.jpg', 'logo.avif' );

		$result = ( new RenameService() )->rename( $jpg, 'emblem' );
		$this->assertNotWPError( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		$this->assertFileExists( $this->dir . '/emblem.jpg.webp' );
		$this->assertFileExists( $this->dir . '/emblem-150x150.jpg.webp' );
		$this->assertFileDoesNotExist( $this->dir . '/logo.jpg.webp' );

		$this->assertFileExists( $this->dir . '/logo.webp', 'An ambiguous bare copy must stay where it is.' );
		$this->assertFileExists( $this->dir . '/logo-150x150.webp', 'An ambiguous bare thumbnail copy must stay where it is.' );
		$this->assertFileExists( $this->dir . '/logo.avif', 'An ambiguous bare copy must stay where it is.' );
		$this->assertFileDoesNotExist( $this->dir . '/emblem.webp' );
		$this->assertFileDoesNotExist( $this->dir . '/emblem-150x150.webp' );
		$this->assertFileDoesNotExist( $this->dir . '/emblem.avif' );
	}

	public function test_a_bare_format_copy_still_moves_when_only_one_image_can_own_it(): void {
		$id = $this->make_image( 'solo.jpg' );
		$this->copy_file( 'solo.jpg', 'solo.webp' );
		$this->copy_file( 'solo-150x150.jpg', 'solo-150x150.webp' );
		$this->copy_file( 'solo.jpg', 'solo.avif' );

		$result = ( new RenameService() )->rename( $id, 'single' );
		$this->assertNotWPError( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		foreach ( array( 'single.webp', 'single-150x150.webp', 'single.avif' ) as $file ) {
			$this->assertFileExists( $this->dir . '/' . $file, "{$file} should have moved with its image." );
		}
		foreach ( array( 'solo.webp', 'solo-150x150.webp', 'solo.avif' ) as $file ) {
			$this->assertFileDoesNotExist( $this->dir . '/' . $file, "{$file} should have moved." );
		}
	}
}
