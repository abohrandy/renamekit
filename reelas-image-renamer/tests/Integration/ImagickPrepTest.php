<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Premium\Ai\ImagePreparer;
use ReelasImageRenamer\Tests\Fixture\BulkFixture;
use WP_UnitTestCase;

/**
 * The image copy sent to the AI service must be made without errors with either image library.
 */
final class ImagickPrepTest extends WP_UnitTestCase {

	public function test_the_copy_is_made_with_imagick_when_it_is_available(): void {
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
		if ( ! class_exists( 'Imagick' ) || array() === ( new \Imagick() )->queryFormats( 'JPEG' ) || ! \WP_Image_Editor_Imagick::test( array( 'mime_type' => 'image/jpeg' ) ) ) {
			$this->markTestSkipped( 'Imagick with JPEG support is not available.' );
		}
		add_filter(
			'wp_image_editors',
			static function () {
				return array( 'WP_Image_Editor_Imagick' );
			}
		);

		$fx = new BulkFixture();
		$fx->destroy();
		$fx->create( 1 );
		$result = ( new ImagePreparer() )->prepare( $fx->attachments[0] );
		$fx->destroy();
		remove_all_filters( 'wp_image_editors' );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'image/jpeg', $result['mime'] );
	}
}
