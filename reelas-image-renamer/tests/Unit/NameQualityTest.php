<?php
namespace ReelasImageRenamer\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReelasImageRenamer\Naming\NameQuality;

final class NameQualityTest extends TestCase {

	/**
	 * @dataProvider cases
	 */
	public function test_issue( string $filename, ?string $expected ): void {
		$this->assertSame( $expected, ( new NameQuality() )->issue( $filename ) );
	}

	public function cases(): array {
		return array(
			'clean name'             => array( 'golden-sunset.jpg', null ),
			'clean with digits'      => array( 'product-12-front.png', null ),
			'camera IMG'             => array( 'IMG_9402.jpg', NameQuality::CAMERA ),
			'camera dash'            => array( 'img-9402.jpg', NameQuality::CAMERA ),
			'camera DSC'             => array( 'DSC01234.JPG', NameQuality::CAMERA ),
			'camera DSCN'            => array( 'DSCN0042.jpg', NameQuality::CAMERA ),
			'pixel phone'            => array( 'PXL_20260101_123456789.jpg', NameQuality::CAMERA ),
			'date time name'         => array( '20260101_123456.jpg', NameQuality::CAMERA ),
			'camera scaled'          => array( 'IMG_9402-scaled.jpg', NameQuality::CAMERA ),
			'spaces'                 => array( 'My Photo.jpg', NameQuality::SYMBOLS ),
			'brackets'               => array( 'photo (1).jpg', NameQuality::SYMBOLS ),
			'accent'                 => array( 'café.jpg', NameQuality::SYMBOLS ),
			'capitals only'          => array( 'Sunset.jpg', NameQuality::UPPER ),
			'very long'              => array( str_repeat( 'a', 90 ) . '.jpg', NameQuality::LONG ),
			'a word starting with p' => array( 'portrait-of-anna.jpg', null ),
			'p followed by digits'   => array( 'p123.jpg', NameQuality::CAMERA ),
		);
	}
}
