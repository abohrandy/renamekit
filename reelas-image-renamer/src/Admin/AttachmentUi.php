<?php
/**
 * Rename field on the attachment edit screen and in the media modal (FR-3).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Admin;

use ReelasImageRenamer\Rename\RenameService;

/**
 * Adds a "File name" box to attachments and runs the rename when the attachment is saved.
 */
final class AttachmentUi {

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_field' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( $this, 'save_field' ), 10, 2 );
		add_action( 'add_meta_boxes_attachment', array( $this, 'add_meta_box' ) );
		add_action( 'edit_attachment', array( $this, 'save_meta_box' ) );
	}

	/**
	 * Add the field to the media modal.
	 *
	 * @param array<string,mixed> $fields Form fields.
	 * @param \WP_Post            $post   Attachment.
	 * @return array<string,mixed>
	 */
	public function add_field( $fields, $post ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}

		$ext = (string) pathinfo( (string) get_post_meta( $post->ID, '_wp_attached_file', true ), PATHINFO_EXTENSION );

		$fields['reelas_image_renamer_name'] = array(
			'label'        => __( 'File name', 'reelas-image-renamer' ),
			'input'        => 'text',
			'value'        => ( new RenameService() )->current_stem( $post->ID ),
			// The edit screen has its own "Rename file" box, and two boxes can reverse each other.
			'show_in_edit' => false,
			'helps'        => sprintf(
				/* translators: %s: file extension */
				__( 'Renames the file and updates the places that use it. The .%s ending stays. You can undo this.', 'reelas-image-renamer' ),
				$ext
			),
		);

		return $fields;
	}

	/**
	 * Run the rename from the media modal save.
	 *
	 * @param array<string,mixed> $post       Post data.
	 * @param array<string,mixed> $attachment Submitted attachment fields.
	 * @return array<string,mixed>
	 */
	public function save_field( $post, $attachment ) {
		if ( ! isset( $attachment['reelas_image_renamer_name'] ) ) {
			return $post;
		}

		$error = $this->rename_if_changed( (int) $post['ID'], sanitize_text_field( wp_unslash( (string) $attachment['reelas_image_renamer_name'] ) ) );
		if ( null !== $error ) {
			$post['errors']['reelas_image_renamer_name']['errors'][] = $error;
		}

		return $post;
	}

	/**
	 * Add the box to the attachment edit screen.
	 */
	public function add_meta_box(): void {
		add_meta_box( 'reelas-image-renamer-rename', __( 'Rename file', 'reelas-image-renamer' ), array( $this, 'render_meta_box' ), 'attachment', 'side', 'default' );
	}

	/**
	 * Output the attachment edit screen box.
	 *
	 * @param \WP_Post $post Attachment.
	 */
	public function render_meta_box( $post ): void {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$ext = (string) pathinfo( (string) get_post_meta( $post->ID, '_wp_attached_file', true ), PATHINFO_EXTENSION );
		wp_nonce_field( 'reelas_image_renamer_rename_' . $post->ID, 'reelas_image_renamer_nonce' );
		?>
		<p>
			<label for="reelas-image-renamer-name"><?php esc_html_e( 'File name', 'reelas-image-renamer' ); ?></label>
			<input type="text" class="widefat" id="reelas-image-renamer-name" name="reelas_image_renamer_name" value="<?php echo esc_attr( ( new RenameService() )->current_stem( $post->ID ) ); ?>" autocomplete="off" />
		</p>
		<p class="description">
			<?php
			printf(
				/* translators: %s: file extension */
				esc_html__( 'Change the name and click Update. Links in your content are updated for you. The .%s ending stays. You can undo this under Media > Reelas Image Renamer.', 'reelas-image-renamer' ),
				esc_html( $ext )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Run the rename from the attachment edit screen save.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function save_meta_box( $post_id ): void {
		$post_id = (int) $post_id;

		if ( ! isset( $_POST['reelas_image_renamer_nonce'], $_POST['reelas_image_renamer_name'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['reelas_image_renamer_nonce'] ) ), 'reelas_image_renamer_rename_' . $post_id ) ) {
			return;
		}

		$error = $this->rename_if_changed( $post_id, sanitize_text_field( wp_unslash( $_POST['reelas_image_renamer_name'] ) ) );
		if ( null !== $error ) {
			Notices::add( 'error', $error );
		}
	}

	/**
	 * Rename when the requested name differs from the current one.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $wanted Requested name.
	 * @return string|null Error message, or null on success or when nothing changed.
	 */
	private function rename_if_changed( int $id, string $wanted ): ?string {
		$wanted = trim( $wanted );
		if ( ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'upload_files' ) ) {
			return null;
		}

		$service = new RenameService();
		if ( '' === $wanted || $wanted === $service->current_stem( $id ) ) {
			return null;
		}

		$result = $service->rename( $id, $wanted );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}

		Notices::add( 'success', Notices::success_message( $result ) );
		foreach ( (array) $result['warnings'] as $warning ) {
			Notices::add( 'warning', (string) $warning );
		}
		return null;
	}
}
