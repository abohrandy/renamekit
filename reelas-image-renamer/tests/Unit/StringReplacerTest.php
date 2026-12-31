<?php
namespace ReelasImageRenamer\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReelasImageRenamer\Rename\StringReplacer;

final class StringReplacerTest extends TestCase {

	private function replacer(): StringReplacer {
		return new StringReplacer(
			array(
				'2026/11/sunset-scaled.jpg'  => '2026/11/golden-hour-scaled.jpg',
				'2026/11/sunset.jpg'         => '2026/11/golden-hour.jpg',
				'2026/11/sunset-300x200.jpg' => '2026/11/golden-hour-300x200.jpg',
				'2026/11/sunset.jpg.webp'    => '2026/11/golden-hour.jpg.webp',
			),
			'/wp-content/uploads'
		);
	}

	private function run_replace( string $in ): string {
		return $this->replacer()->apply( $in )[0];
	}

	/**
	 * @dataProvider forms
	 */
	public function test_every_url_form_is_rewritten( string $in, string $expected ): void {
		$this->assertSame( $expected, $this->run_replace( $in ) );
	}

	public function forms(): array {
		return array(
			'absolute https'      => array( '<img src="https://example.com/wp-content/uploads/2026/11/sunset.jpg">', '<img src="https://example.com/wp-content/uploads/2026/11/golden-hour.jpg">' ),
			'absolute http'       => array( 'http://example.com/wp-content/uploads/2026/11/sunset.jpg', 'http://example.com/wp-content/uploads/2026/11/golden-hour.jpg' ),
			'protocol relative'   => array( '//example.com/wp-content/uploads/2026/11/sunset.jpg', '//example.com/wp-content/uploads/2026/11/golden-hour.jpg' ),
			'root relative'       => array( '/wp-content/uploads/2026/11/sunset.jpg', '/wp-content/uploads/2026/11/golden-hour.jpg' ),
			'json escaped'        => array( '{"url":"https:\/\/example.com\/wp-content\/uploads\/2026\/11\/sunset.jpg"}', '{"url":"https:\/\/example.com\/wp-content\/uploads\/2026\/11\/golden-hour.jpg"}' ),
			'url encoded'         => array( 'u=https%3A%2F%2Fexample.com%2Fwp-content%2Fuploads%2F2026%2F11%2Fsunset.jpg', 'u=https%3A%2F%2Fexample.com%2Fwp-content%2Fuploads%2F2026%2F11%2Fgolden-hour.jpg' ),
			'other host cdn'      => array( 'https://cdn.example.net/wp-content/uploads/2026/11/sunset.jpg', 'https://cdn.example.net/wp-content/uploads/2026/11/golden-hour.jpg' ),
			'plain relative path' => array( '2026/11/sunset.jpg', '2026/11/golden-hour.jpg' ),
			'size variant'        => array( 'x/2026/11/sunset-300x200.jpg 300w, x/2026/11/sunset-scaled.jpg 2560w', 'x/2026/11/golden-hour-300x200.jpg 300w, x/2026/11/golden-hour-scaled.jpg 2560w' ),
			'webp sidecar'        => array( '/wp-content/uploads/2026/11/sunset.jpg.webp', '/wp-content/uploads/2026/11/golden-hour.jpg.webp' ),
			'query string kept'   => array( '2026/11/sunset.jpg?ver=3', '2026/11/golden-hour.jpg?ver=3' ),
			'divi shortcode'      => array( '[et_pb_image src="https://e.com/wp-content/uploads/2026/11/sunset.jpg" alt=""]', '[et_pb_image src="https://e.com/wp-content/uploads/2026/11/golden-hour.jpg" alt=""]' ),
			'many in one string'  => array( '2026/11/sunset.jpg and 2026/11/sunset.jpg', '2026/11/golden-hour.jpg and 2026/11/golden-hour.jpg' ),
		);
	}

	/**
	 * @dataProvider untouched
	 */
	public function test_look_alikes_are_never_touched( string $in ): void {
		$this->assertSame( $in, $this->run_replace( $in ) );
	}

	public function untouched(): array {
		return array(
			'sibling attachment'  => array( 'https://e.com/wp-content/uploads/2026/11/sunset-2.jpg' ),
			'sibling size'        => array( '2026/11/sunset-2-300x200.jpg' ),
			'longer prefix'       => array( '2026/11/my-sunset.jpg' ),
			'glued to digits'     => array( '12026/11/sunset.jpg' ),
			'other month'         => array( '2026/10/sunset.jpg' ),
			'name continues'      => array( '2026/11/sunset.jpgx' ),
			'bare name no folder' => array( 'sunset.jpg' ),
			'unrelated text'      => array( 'A sunset over the sea.' ),
		);
	}

	public function test_serialized_data_gets_correct_lengths(): void {
		$value                        = serialize(
			array(
				'widget' => array(
					'url' => 'https://e.com/wp-content/uploads/2026/11/sunset.jpg',
					'id'  => 5,
				),
				'other'  => 'untouched',
			)
		);
		list( $out, $count, $unsafe ) = $this->replacer()->apply( $value );

		$this->assertFalse( $unsafe );
		$this->assertSame( 1, $count );
		$back = unserialize( $out );
		$this->assertSame( 'https://e.com/wp-content/uploads/2026/11/golden-hour.jpg', $back['widget']['url'] );
		$this->assertSame( 'untouched', $back['other'] );
	}

	public function test_json_inside_serialized_data_is_handled(): void {
		$json                = '{"image":{"url":"https:\/\/e.com\/wp-content\/uploads\/2026\/11\/sunset.jpg","id":5}}';
		$value               = serialize( array( 'builder' => $json ) );
		list( $out, $count ) = $this->replacer()->apply( $value );

		$this->assertSame( 1, $count );
		$back = unserialize( $out );
		$this->assertStringContainsString( '2026\/11\/golden-hour.jpg', $back['builder'] );
		$this->assertNotNull( json_decode( $back['builder'] ) );
	}

	public function test_unparseable_serialized_data_is_reported_and_left_alone(): void {
		$broken                       = 'a:1:{s:3:"url";s:99:"/wp-content/uploads/2026/11/sunset.jpg";}';
		list( $out, $count, $unsafe ) = $this->replacer()->apply( $broken );

		$this->assertTrue( $unsafe );
		$this->assertSame( 0, $count );
		$this->assertSame( $broken, $out );
	}

	public function test_names_with_spaces_match_their_encoded_form(): void {
		$r = new StringReplacer( array( '2026/11/My Photo.jpg' => '2026/11/my-photo.jpg' ), '/wp-content/uploads' );
		$this->assertSame( '/wp-content/uploads/2026/11/my-photo.jpg', $r->apply( '/wp-content/uploads/2026/11/My%20Photo.jpg' )[0] );
		$this->assertSame( '/wp-content/uploads/2026/11/my-photo.jpg', $r->apply( '/wp-content/uploads/2026/11/My Photo.jpg' )[0] );
	}

	public function test_flat_uploads_folder_needs_the_uploads_path(): void {
		$r = new StringReplacer( array( 'logo.png' => 'brand-logo.png' ), '/wp-content/uploads' );
		$this->assertSame( '/wp-content/uploads/brand-logo.png', $r->apply( '/wp-content/uploads/logo.png' )[0] );
		$this->assertSame( 'logo.png', $r->apply( 'logo.png' )[0] );
		$this->assertSame( '/themes/x/logo.png', $r->apply( '/themes/x/logo.png' )[0] );
	}

	public function test_multisite_uploads_path(): void {
		$r = new StringReplacer( array( 'logo.png' => 'brand-logo.png' ), '/wp-content/uploads/sites/3' );
		$this->assertSame( 'https://x.com/wp-content/uploads/sites/3/brand-logo.png', $r->apply( 'https://x.com/wp-content/uploads/sites/3/logo.png' )[0] );
	}

	public function test_empty_map_does_nothing(): void {
		$r = new StringReplacer( array(), '/wp-content/uploads' );
		$this->assertTrue( $r->is_empty() );
		$this->assertSame( 'abc', $r->apply( 'abc' )[0] );
	}
}
