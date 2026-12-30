<?php
/**
 * Missing alt-text report with inline editing (FR-5).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Admin;

/**
 * Lists images without alt text, with filters, and saves edits through admin-ajax.
 */
final class AltTextReport {

	const NONCE_ACTION = 'reelas_image_renamer_alt';
	const PER_PAGE     = 20;
	const MONTHS_CACHE = 'reelas_image_renamer_months';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'wp_ajax_reelas_image_renamer_save_alt', array( $this, 'handle_ajax' ) );

		// The month filter is cached; a new or deleted image can change it.
		add_action( 'add_attachment', array( $this, 'forget_months' ) );
		add_action( 'delete_attachment', array( $this, 'forget_months' ) );
	}

	/**
	 * Load the inline-edit script on the report screen only, with its translated messages.
	 */
	public function enqueue(): void {
		wp_enqueue_script( 'reelas-image-renamer-alt', plugins_url( 'assets/js/alt-report.js', REELAS_IMAGE_RENAMER_FILE ), array(), REELAS_IMAGE_RENAMER_VERSION, true );
		wp_localize_script(
			'reelas-image-renamer-alt',
			'reelasImageRenamerAlt',
			array(
				'networkError' => __( 'Network error. Please try again.', 'reelas-image-renamer' ),
			)
		);
	}

	/**
	 * Drop the cached month list.
	 */
	public function forget_months(): void {
		delete_transient( self::MONTHS_CACHE );
	}

	/**
	 * Save one edit. Modes: save, decorative, undecorate.
	 */
	public function handle_ajax(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id < 1 || ! current_user_can( 'edit_post', $id ) || ! wp_attachment_is_image( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this image.', 'reelas-image-renamer' ) ), 403 );
		}

		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'save';

		if ( 'decorative' === $mode ) {
			update_post_meta( $id, '_reelas_image_renamer_decorative', '1' );
			update_post_meta( $id, '_wp_attachment_image_alt', '' );
			wp_send_json_success(
				array(
					'message' => __( 'Marked as decorative.', 'reelas-image-renamer' ),
					'remove'  => true,
				)
			);
		}

		if ( 'undecorate' === $mode ) {
			delete_post_meta( $id, '_reelas_image_renamer_decorative' );
			wp_send_json_success(
				array(
					'message' => __( 'Back in the missing list.', 'reelas-image-renamer' ),
					'remove'  => true,
				)
			);
		}

		$alt = isset( $_POST['alt'] ) ? sanitize_text_field( wp_unslash( $_POST['alt'] ) ) : '';
		if ( '' === trim( $alt ) ) {
			wp_send_json_error( array( 'message' => __( 'Type some alt text first.', 'reelas-image-renamer' ) ), 400 );
		}

		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		delete_post_meta( $id, '_reelas_image_renamer_decorative' );
		wp_send_json_success(
			array(
				'message' => __( 'Saved.', 'reelas-image-renamer' ),
				'remove'  => true,
			)
		);
	}

	/**
	 * Output the report.
	 */
	public function render(): void {
		// Read-only filters in the query string; nothing is changed by this request.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$month  = isset( $_GET['m'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_GET['m'] ) ) ) : '';
		$show   = isset( $_GET['show'] ) && 'decorative' === sanitize_key( wp_unslash( $_GET['show'] ) ) ? 'decorative' : 'missing';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => self::PER_PAGE,
			'paged'          => $paged,
			'orderby'        => 'date',
			'order'          => 'DESC',
			's'              => $search,
		);
		if ( 6 === strlen( (string) $month ) ) {
			$args['year']     = (int) substr( (string) $month, 0, 4 );
			$args['monthnum'] = (int) substr( (string) $month, 4, 2 );
		}

		// The report is the whole point of this screen; the meta query is paged and filtered above.
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		if ( 'decorative' === $show ) {
			$args['meta_query'] = array(
				array(
					'key'   => '_reelas_image_renamer_decorative',
					'value' => '1',
				),
			);
		} else {
			$args['meta_query'] = array(
				'relation' => 'AND',
				array(
					'relation' => 'OR',
					array(
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_wp_attachment_image_alt',
						'value'   => '',
						'compare' => '=',
					),
				),
				array(
					'key'     => '_reelas_image_renamer_decorative',
					'compare' => 'NOT EXISTS',
				),
			);
		}//end if
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query

		$query = new \WP_Query( $args );
		?>
		<h2><?php esc_html_e( 'Images that need alt text', 'reelas-image-renamer' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Alt text describes an image for people who cannot see it and for search engines. Mark purely decorative images so they are not listed.', 'reelas-image-renamer' ); ?></p>

		<form method="get" class="reelas-image-renamer-filters">
			<input type="hidden" name="page" value="reelas-image-renamer" />
			<input type="hidden" name="tab" value="alt" />
			<label class="screen-reader-text" for="reelas-image-renamer-filter-show"><?php esc_html_e( 'Show', 'reelas-image-renamer' ); ?></label>
			<select id="reelas-image-renamer-filter-show" name="show">
				<option value="missing" <?php selected( $show, 'missing' ); ?>><?php esc_html_e( 'Missing alt text', 'reelas-image-renamer' ); ?></option>
				<option value="decorative" <?php selected( $show, 'decorative' ); ?>><?php esc_html_e( 'Marked decorative', 'reelas-image-renamer' ); ?></option>
			</select>
			<label class="screen-reader-text" for="reelas-image-renamer-filter-month"><?php esc_html_e( 'Uploaded in', 'reelas-image-renamer' ); ?></label>
			<select id="reelas-image-renamer-filter-month" name="m">
				<option value=""><?php esc_html_e( 'All dates', 'reelas-image-renamer' ); ?></option>
				<?php foreach ( $this->months() as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (string) $month, (string) $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="reelas-image-renamer-filter-search"><?php esc_html_e( 'Search file names', 'reelas-image-renamer' ); ?></label>
			<input type="search" id="reelas-image-renamer-filter-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search file names', 'reelas-image-renamer' ); ?>" />
			<?php submit_button( __( 'Filter', 'reelas-image-renamer' ), 'secondary', '', false ); ?>
		</form>

		<?php if ( ! $query->have_posts() ) : ?>
			<p><strong><?php echo 'decorative' === $show ? esc_html__( 'No images are marked decorative.', 'reelas-image-renamer' ) : esc_html__( 'Every image here has alt text. Nice work.', 'reelas-image-renamer' ); ?></strong></p>
			<?php
			return;
		endif;
		?>

		<p id="reelas-image-renamer-count" tabindex="-1">
			<?php
			printf(
				/* translators: %d: number of images */
				esc_html( _n( '%d image', '%d images', (int) $query->found_posts, 'reelas-image-renamer' ) ),
				(int) $query->found_posts
			);
			?>
		</p>

		<table class="widefat striped reelas-image-renamer-alt-table reelas-image-renamer-responsive" data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Image', 'reelas-image-renamer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'File', 'reelas-image-renamer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Alt text', 'reelas-image-renamer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'reelas-image-renamer' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $query->posts as $attachment ) :
					$id   = (int) $attachment->ID;
					$alt  = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
					$file = wp_basename( (string) get_attached_file( $id ) );
					?>
					<tr data-id="<?php echo esc_attr( (string) $id ); ?>">
						<td><?php echo wp_get_attachment_image( $id, array( 60, 60 ) ); ?></td>
						<th scope="row" data-label="<?php esc_attr_e( 'File', 'reelas-image-renamer' ); ?>">
							<a href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>"><?php echo esc_html( $file ); ?></a>
						</th>
						<td data-label="<?php esc_attr_e( 'Alt text', 'reelas-image-renamer' ); ?>">
							<label class="screen-reader-text" for="reelas-image-renamer-alt-<?php echo esc_attr( (string) $id ); ?>">
								<?php
								/* translators: %s: file name */
								echo esc_html( sprintf( __( 'Alt text for %s', 'reelas-image-renamer' ), $file ) );
								?>
							</label>
							<input type="text" class="large-text" id="reelas-image-renamer-alt-<?php echo esc_attr( (string) $id ); ?>" value="<?php echo esc_attr( $alt ); ?>" <?php disabled( 'decorative' === $show ); ?> />
						</td>
						<td data-label="<?php esc_attr_e( 'Actions', 'reelas-image-renamer' ); ?>">
							<?php if ( 'decorative' === $show ) : ?>
								<button type="button" class="button" data-reelas-image-renamer-action="undecorate" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: file name */ __( 'Move %s back to the missing list', 'reelas-image-renamer' ), $file ) ); ?>"><?php esc_html_e( 'Needs alt text', 'reelas-image-renamer' ); ?></button>
							<?php else : ?>
								<button type="button" class="button button-primary" data-reelas-image-renamer-action="save" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: file name */ __( 'Save alt text for %s', 'reelas-image-renamer' ), $file ) ); ?>"><?php esc_html_e( 'Save', 'reelas-image-renamer' ); ?></button>
								<button type="button" class="button" data-reelas-image-renamer-action="decorative" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: file name */ __( 'Mark %s as decorative', 'reelas-image-renamer' ), $file ) ); ?>"><?php esc_html_e( 'Decorative', 'reelas-image-renamer' ); ?></button>
							<?php endif; ?>
							<span class="reelas-image-renamer-status" role="status" aria-live="polite"></span>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => $paged,
				'total'     => (int) $query->max_num_pages,
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
			)
		);
		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
	}

	/**
	 * Months that have images, newest first.
	 *
	 * @return array<string,string> YYYYMM => label.
	 */
	private function months(): array {
		global $wpdb;

		// Scanning every attachment on each visit is slow on big libraries, so the list is cached.
		$cached = get_transient( self::MONTHS_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// Static query without user input; result is a short list for a filter dropdown.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_col( "SELECT DISTINCT DATE_FORMAT( post_date, '%Y%m' ) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%' ORDER BY post_date DESC LIMIT 36" );

		$months = array();
		foreach ( (array) $rows as $ym ) {
			// post_date is already in the site's time zone, so build and format the label in UTC. Formatting in the
			// site zone would move 1 December 00:00 back to 30 November for sites west of UTC.
			$stamp                  = gmmktime( 0, 0, 0, (int) substr( (string) $ym, 4, 2 ), 1, (int) substr( (string) $ym, 0, 4 ) );
			$months[ (string) $ym ] = wp_date( 'F Y', $stamp, new \DateTimeZone( 'UTC' ) );
		}

		set_transient( self::MONTHS_CACHE, $months, 12 * HOUR_IN_SECONDS );
		return $months;
	}
}
