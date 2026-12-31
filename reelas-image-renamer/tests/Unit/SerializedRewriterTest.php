<?php
namespace ReelasImageRenamer\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReelasImageRenamer\Rename\SerializedRewriter;

final class SerializedRewriterTest extends TestCase {

	public function upper( string $s ): string {
		return str_replace( 'old', 'a-much-longer-new-é', $s );
	}

	public function test_matches_native_serialize_of_the_modified_structure(): void {
		$original = array(
			'url'     => 'https://x.test/old.jpg',
			'n'       => 5,
			'f'       => 1.5,
			'b'       => true,
			'null'    => null,
			'nested'  => array( 'deep' => array( 'old', 'keep' ) ),
			'old-key' => 'value',
			'utf'     => 'café old',
		);
		$expected = array(
			'url'     => 'https://x.test/a-much-longer-new-é.jpg',
			'n'       => 5,
			'f'       => 1.5,
			'b'       => true,
			'null'    => null,
			'nested'  => array( 'deep' => array( 'a-much-longer-new-é', 'keep' ) ),
			'old-key' => 'value', // Keys are never rewritten.
			'utf'     => 'café a-much-longer-new-é',
		);

		$out = ( new SerializedRewriter() )->rewrite( serialize( $original ), array( $this, 'upper' ) );

		$this->assertSame( serialize( $expected ), $out );
		$this->assertSame( $expected, unserialize( $out ) );
	}

	public function test_objects_survive_and_keep_their_class(): void {
		$obj        = new \stdClass();
		$obj->photo = 'old.jpg';
		$obj->id    = 7;
		$out        = ( new SerializedRewriter() )->rewrite( serialize( array( 'node' => $obj ) ), array( $this, 'upper' ) );

		$this->assertNotNull( $out );
		$back = unserialize( $out );
		$this->assertInstanceOf( \stdClass::class, $back['node'] );
		$this->assertSame( 'a-much-longer-new-é.jpg', $back['node']->photo );
	}

	public function test_unknown_class_and_protected_properties_are_preserved(): void {
		$raw = 'O:11:"Unknown\\Cls":2:{s:5:"plain";s:7:"old.jpg";s:7:"' . "\0*\0" . 'prot";s:3:"old";}';
		$out = ( new SerializedRewriter() )->rewrite( $raw, array( $this, 'upper' ) );

		$this->assertNotNull( $out );
		$this->assertStringContainsString( "\0*\0" . 'prot', $out );
		$this->assertStringContainsString( 's:24:"a-much-longer-new-é.jpg";', $out );
		$this->assertStringStartsWith( 'O:11:"Unknown\\Cls":2:{', $out );
	}

	public function test_identity_transform_is_byte_identical(): void {
		$raw = serialize(
			array(
				'a' => array( 1, 2, array( 'x' => 'y' ) ),
				's' => "multi\nline \" quote ;} tricky",
				'u' => 'ünïcödé',
			)
		);
		$this->assertSame(
			$raw,
			( new SerializedRewriter() )->rewrite(
				$raw,
				static function ( string $s ): string {
					return $s;
				}
			)
		);
	}

	public function test_back_references_are_kept(): void {
		$o    = new \stdClass();
		$o->a = 'old';
		$raw  = serialize( array( $o, $o ) );
		$out  = ( new SerializedRewriter() )->rewrite( $raw, array( $this, 'upper' ) );
		$this->assertNotNull( $out );
		$back = unserialize( $out );
		$this->assertSame( $back[0], $back[1] );
	}

	/**
	 * @dataProvider invalid
	 */
	public function test_invalid_or_unsupported_input_returns_null( string $raw ): void {
		$this->assertNull( ( new SerializedRewriter() )->rewrite( $raw, array( $this, 'upper' ) ) );
	}

	public function invalid(): array {
		return array(
			'truncated'     => array( 'a:1:{s:1:"a";s:3:"old' ),
			'wrong length'  => array( 'a:1:{s:1:"a";s:99:"old";}' ),
			'trailing junk' => array( serialize( array( 'a' ) ) . 'x' ),
			'custom object' => array( 'C:3:"Foo":3:{abc}' ),
			'plain text'    => array( 'just some text' ),
		);
	}
}
