<?php
namespace ReelasImageRenamer\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReelasImageRenamer\Rename\MetaRemapper;

final class MetaRemapperTest extends TestCase {

	public function test_remaps_main_original_sizes_and_sources(): void {
		$meta = array(
			'width'          => 2560,
			'file'           => '2026/11/sunset-scaled.jpg',
			'original_image' => 'sunset.jpg',
			'sizes'          => array(
				'thumbnail' => array(
					'file'    => 'sunset-150x150.jpg',
					'width'   => 150,
					'sources' => array( 'image/webp' => array( 'file' => 'sunset-150x150.jpg.webp' ) ),
				),
				'other'     => array( 'file' => 'unrelated.jpg' ),
			),
		);
		$map  = array(
			'2026/11/sunset-scaled.jpg'       => '2026/11/golden-scaled.jpg',
			'2026/11/sunset.jpg'              => '2026/11/golden.jpg',
			'2026/11/sunset-150x150.jpg'      => '2026/11/golden-150x150.jpg',
			'2026/11/sunset-150x150.jpg.webp' => '2026/11/golden-150x150.jpg.webp',
		);

		$out = ( new MetaRemapper() )->remap( $meta, $map, '2026/11' );

		$this->assertSame( '2026/11/golden-scaled.jpg', $out['file'] );
		$this->assertSame( 'golden.jpg', $out['original_image'] );
		$this->assertSame( 'golden-150x150.jpg', $out['sizes']['thumbnail']['file'] );
		$this->assertSame( 'golden-150x150.jpg.webp', $out['sizes']['thumbnail']['sources']['image/webp']['file'] );
		$this->assertSame( 'unrelated.jpg', $out['sizes']['other']['file'] );
		$this->assertSame( 2560, $out['width'] );
	}

	public function test_flat_uploads_folder(): void {
		$out = ( new MetaRemapper() )->remap(
			array(
				'file'  => 'logo.png',
				'sizes' => array( 'thumbnail' => array( 'file' => 'logo-150x150.png' ) ),
			),
			array(
				'logo.png'         => 'brand.png',
				'logo-150x150.png' => 'brand-150x150.png',
			),
			''
		);
		$this->assertSame( 'brand.png', $out['file'] );
		$this->assertSame( 'brand-150x150.png', $out['sizes']['thumbnail']['file'] );
	}

	public function test_reverse_map_restores_original(): void {
		$meta = array(
			'file'  => '2026/11/a.jpg',
			'sizes' => array( 'm' => array( 'file' => 'a-300x200.jpg' ) ),
		);
		$map  = array(
			'2026/11/a.jpg'         => '2026/11/b.jpg',
			'2026/11/a-300x200.jpg' => '2026/11/b-300x200.jpg',
		);
		$r    = new MetaRemapper();

		$this->assertSame( $meta, $r->remap( $r->remap( $meta, $map, '2026/11' ), array_flip( $map ), '2026/11' ) );
	}
}
