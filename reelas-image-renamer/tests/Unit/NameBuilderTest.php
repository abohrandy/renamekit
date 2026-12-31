<?php
namespace ReelasImageRenamer\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReelasImageRenamer\Naming\NameBuilder;
use ReelasImageRenamer\Naming\PatternRenderer;
use ReelasImageRenamer\Settings\Settings;

final class NameBuilderTest extends TestCase {

	private function settings( array $over = array() ): array {
		return array_merge( Settings::defaults(), $over );
	}

	public function test_no_pattern_strips_prefix(): void {
		$b = new NameBuilder();
		$this->assertSame( 'beach-day.jpg', $b->build( 'IMG_Beach Day.JPG', $this->settings() ) );
	}

	public function test_prefix_stripping_can_be_disabled(): void {
		$b = new NameBuilder();
		$this->assertSame( 'img-9402.jpg', $b->build( 'IMG_9402.jpg', $this->settings( array( 'strip_prefixes' => false ) ) ) );
	}

	public function test_pattern_tokens(): void {
		$b   = new NameBuilder();
		$out = $b->build(
			'PXL_20260101.JPG',
			$this->settings( array( 'pattern' => '{site}-{post_title}-{date}' ) ),
			array(
				'site'       => 'Reelas Tech',
				'post_title' => 'Summer Sale!',
				'date'       => '2026-11-09',
			)
		);
		$this->assertSame( 'reelas-tech-summer-sale-2026-11-09.jpg', $out );
	}

	public function test_original_token(): void {
		$b = new NameBuilder();
		$this->assertSame( 'shop-20260101.jpg', $b->build( 'PXL_20260101.JPG', $this->settings( array( 'pattern' => 'shop-{original}' ) ) ) );
	}

	public function test_unknown_tokens_never_printed_raw(): void {
		$b   = new NameBuilder();
		$out = $b->build( 'a.jpg', $this->settings( array( 'pattern' => 'x-{bogus}-{site}-{ {nope' ) ), array( 'site' => 'S' ) );
		$this->assertSame( 'x-s-nope.jpg', $out );
		$this->assertStringNotContainsString( 'bogus', $out );
		$this->assertStringNotContainsString( '{', $out );
	}

	public function test_empty_render_falls_back_to_cleaned_name(): void {
		$b = new NameBuilder();
		$this->assertSame( 'photo.jpg', $b->build( 'Photo.JPG', $this->settings( array( 'pattern' => '{post_title}' ) ), array( 'post_title' => '' ) ) );
	}

	public function test_pattern_without_extension(): void {
		$b = new NameBuilder();
		$this->assertSame( 'a-b', $b->build( 'noext', $this->settings( array( 'pattern' => 'a.b' ) ) ) );
	}

	public function test_renderer_directly(): void {
		$r = new PatternRenderer();
		$this->assertSame( 'a--b', $r->render( 'a-{UNKNOWN}-b', array() ) );
		$this->assertSame( 'hi-b', $r->render( '{Site}-b', array( 'site' => 'hi' ) ) );
	}
}
