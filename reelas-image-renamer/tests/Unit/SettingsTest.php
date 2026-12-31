<?php
namespace ReelasImageRenamer\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReelasImageRenamer\Settings\Settings;

final class SettingsTest extends TestCase {

	public function test_form_post_unchecked_boxes_become_false(): void {
		$out = Settings::sanitize( array( 'pattern' => '{site}' ) );
		$this->assertFalse( $out['clean_on_upload'] );
		$this->assertFalse( $out['strip_prefixes'] );
	}

	public function test_stored_missing_booleans_keep_defaults(): void {
		$out = Settings::sanitize( array(), true );
		$this->assertTrue( $out['clean_on_upload'] );
		$this->assertTrue( $out['strip_prefixes'] );
	}

	public function test_prefix_parsing(): void {
		$out = Settings::sanitize( array( 'prefixes' => "IMG_, dsc_\nPXL_  <b>x</b> IMG_" ) );
		$this->assertSame( array( 'IMG_', 'dsc_', 'PXL_', 'bxb' ), $out['prefixes'] );
	}

	public function test_pattern_is_sanitized_and_capped(): void {
		$out = Settings::sanitize( array( 'pattern' => '<script>{site}</script>' . str_repeat( 'a', 200 ) ) );
		$this->assertStringNotContainsString( '<', $out['pattern'] );
		$this->assertLessThanOrEqual( 100, strlen( $out['pattern'] ) );
	}

	public function test_numeric_bounds(): void {
		$out = Settings::sanitize(
			array(
				'max_length'     => 5,
				'retention_days' => 9999,
			)
		);
		$this->assertSame( 20, $out['max_length'] );
		$this->assertSame( 365, $out['retention_days'] );
	}
}
