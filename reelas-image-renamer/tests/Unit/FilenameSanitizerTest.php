<?php
namespace ReelasImageRenamer\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReelasImageRenamer\Naming\FilenameSanitizer;

final class FilenameSanitizerTest extends TestCase {

	/** @var FilenameSanitizer */
	private $s;

	protected function setUp(): void {
		$this->s = new FilenameSanitizer();
	}

	public function test_prd_example(): void {
		$this->assertSame( 'my-photo-1-e.jpg', $this->s->sanitize( 'My Photo (1) é.JPG' ) );
	}

	/**
	 * @dataProvider cases
	 */
	public function test_cases( string $in, string $expected, array $prefixes = array() ): void {
		$this->assertSame( $expected, $this->s->sanitize( $in, $prefixes ) );
	}

	public function cases(): array {
		return array(
			'spaces and symbols'          => array( 'Hello   World!!!@#.png', 'hello-world.png' ),
			'underscores'                 => array( 'my_file_name.gif', 'my-file-name.gif' ),
			'repeats collapse'            => array( 'a---b___c.jpg', 'a-b-c.jpg' ),
			'uppercase ext'               => array( 'PHOTO.JPEG', 'photo.jpeg' ),
			'accents'                     => array( 'Crème Brûlée Ñandú.webp', 'creme-brulee-nandu.webp' ),
			'german and ligatures'        => array( 'Straße Æther Œuvre.png', 'strasse-aether-oeuvre.png' ),
			'decomposed accent'           => array( "cafe\u{0301}.jpg", 'cafe.jpg' ),
			'unmappable becomes file'     => array( '日本語.png', 'file.png' ),
			'no extension'                => array( 'README File', 'readme-file' ),
			'dot file'                    => array( '.hidden', 'hidden' ),
			'double extension keeps last' => array( 'archive.tar.GZ', 'archive-tar.gz' ),
			'path stripped'               => array( '../../etc/passwd.png', 'passwd.png' ),
			'windows path'                => array( 'C:\\fakepath\\Pic One.JPG', 'pic-one.jpg' ),
			'camera prefix'               => array( 'IMG_9402.jpg', '9402.jpg', array( 'IMG_', 'DSC_' ) ),
			'camera prefix lowercase'     => array( 'dsc_0001 beach.jpg', '0001-beach.jpg', array( 'IMG_', 'DSC_' ) ),
			'prefix only keeps name'      => array( 'IMG_.jpg', 'img.jpg', array( 'IMG_' ) ),
			'prefix not at start'         => array( 'my IMG_1.jpg', 'my-img-1.jpg', array( 'IMG_' ) ),
		);
	}

	public function test_length_cap_keeps_extension(): void {
		$name = $this->s->sanitize( str_repeat( 'abcdefghij ', 20 ) . '.jpg' );
		$this->assertLessThanOrEqual( 80, strlen( $name ) );
		$this->assertStringEndsWith( '.jpg', $name );
		$this->assertStringEndsNotWith( '-.jpg', $name );
	}

	public function test_length_cap_exact(): void {
		$name = $this->s->sanitize( str_repeat( 'a', 200 ) . '.png', array(), 80 );
		$this->assertSame( 80, strlen( $name ) );
	}

	public function test_invalid_utf8_does_not_crash(): void {
		$this->assertSame( 'caf.jpg', $this->s->sanitize( "caf\xE9.jpg" ) );
	}

	public function test_idempotent(): void {
		$once = $this->s->sanitize( 'My Photo (1) é.JPG' );
		$this->assertSame( $once, $this->s->sanitize( $once ) );
	}
}
