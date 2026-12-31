<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Admin\MediaColumn;
use WP_UnitTestCase;

final class MediaColumnTest extends WP_UnitTestCase {

	private function cell( string $file ): string {
		$id = self::factory()->attachment->create_object(
			array(
				'post_title'     => 'x',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'file'           => $file,
			)
		);
		ob_start();
		( new MediaColumn() )->render( MediaColumn::COLUMN, $id );
		return (string) ob_get_clean();
	}

	public function test_the_column_is_added(): void {
		$columns = ( new MediaColumn() )->add_column( array( 'title' => 'File' ) );
		$this->assertArrayHasKey( MediaColumn::COLUMN, $columns );
	}

	public function test_a_clean_name_shows_good(): void {
		$this->assertSame( 'Good', $this->cell( '2026/11/golden-sunset.jpg' ) );
	}

	public function test_a_camera_name_is_flagged_with_a_rename_link_for_editors(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->cell( '2026/11/IMG_9402.jpg' );

		$this->assertStringContainsString( 'Camera name', $html );
		$this->assertStringContainsString( 'Rename', $html );
		$this->assertStringContainsString( 'action=edit', $html );
	}

	public function test_other_columns_are_left_alone(): void {
		ob_start();
		( new MediaColumn() )->render( 'title', 1 );
		$this->assertSame( '', ob_get_clean() );
	}
}
