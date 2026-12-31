<?php
/**
 * AI suggestions and Credits screens (Pro).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Admin;

use ReelasImageRenamer\Admin\Notices;
use ReelasImageRenamer\Premium\Ai\ApiClient;
use ReelasImageRenamer\Premium\Ai\Settings;
use ReelasImageRenamer\Premium\Ai\SuggestionRepository;
use ReelasImageRenamer\Premium\Ai\SuggestionService;
use ReelasImageRenamer\Premium\Bulk\BulkService;
use ReelasImageRenamer\Premium\Bulk\PreviewStore;
use WP_Error;

/**
 * Media > Reelas Image Renamer > AI suggestions and Credits.
 */
final class AiScreen {

	const PAGE = 'reelas-image-renamer';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'reelas_image_renamer_render_tab_ai', array( $this, 'render_ai' ) );
		add_action( 'reelas_image_renamer_render_tab_credits', array( $this, 'render_credits' ) );
		add_action( 'admin_post_reelas_image_renamer_ai_consent', array( $this, 'handle_consent' ) );
		add_action( 'admin_post_reelas_image_renamer_ai_start', array( $this, 'handle_start' ) );
		add_action( 'admin_post_reelas_image_renamer_ai_decide', array( $this, 'handle_decide' ) );
		add_action( 'admin_post_reelas_image_renamer_ai_refresh', array( $this, 'handle_refresh' ) );
	}

	/**
	 * Address of one of these tabs.
	 *
	 * @param string                   $tab   ai or credits.
	 * @param array<string,string|int> $extra Extra arguments.
	 * @return string
	 */
	private function url( string $tab, array $extra = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => $tab,
				),
				$extra
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Redirect and stop.
	 *
	 * @param string                   $tab   Tab.
	 * @param array<string,string|int> $extra Extra arguments.
	 */
	private function back( string $tab, array $extra = array() ): void {
		wp_safe_redirect( $this->url( $tab, $extra ) );
		exit;
	}

	/**
	 * Stop unless the user may manage Reelas Image Renamer.
	 */
	private function require_capability(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'reelas-image-renamer' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Turn AI suggestions on or off, or change the automatic-apply switch.
	 */
	public function handle_consent(): void {
		check_admin_referer( 'reelas_image_renamer_ai_consent' );
		$this->require_capability();

		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';

		if ( 'agree' === $do ) {
			if ( empty( $_POST['agree'] ) ) {
				Notices::add( 'error', __( 'Please tick the box to confirm you agree. Nothing was sent.', 'reelas-image-renamer' ) );
			} else {
				Settings::grant_consent( get_current_user_id() );
				Notices::add( 'success', __( 'AI suggestions are on. Images are sent only when you ask for suggestions.', 'reelas-image-renamer' ) );
			}
		} elseif ( 'withdraw' === $do ) {
			Settings::revoke_consent();
			Notices::add( 'success', __( 'AI suggestions are off. Nothing will be sent. Suggestions you have not reviewed yet are kept.', 'reelas-image-renamer' ) );
		} elseif ( 'auto' === $do && Settings::has_consent() ) {
			Settings::update( array( 'auto_apply' => ! empty( $_POST['auto_apply'] ) ) );
			Notices::add( 'success', ! empty( $_POST['auto_apply'] ) ? __( 'Suggestions will now be applied automatically.', 'reelas-image-renamer' ) : __( 'Suggestions now wait for your review.', 'reelas-image-renamer' ) );
		}

		$this->back( 'ai' );
	}

	/**
	 * Start the background run after the owner confirmed the cost.
	 */
	public function handle_start(): void {
		check_admin_referer( 'reelas_image_renamer_ai_start' );
		$this->require_capability();

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$limit = isset( $_POST['max_credits'] ) ? max( 1, absint( wp_unslash( $_POST['max_credits'] ) ) ) : 1;

		$stored = ( new PreviewStore() )->load( $token );
		if ( null === $stored ) {
			Notices::add( 'error', __( 'That selection has expired. Please select the images again.', 'reelas-image-renamer' ) );
			$this->back( 'ai' );
		}

		$job = ( new BulkService() )->start_suggest( (array) ( $stored['preview']['ids'] ?? array() ), $limit );
		if ( $job instanceof WP_Error ) {
			Notices::add( 'error', $job->get_error_message() );
			$this->back( 'ai' );
		}

		( new PreviewStore() )->forget( $token );
		Notices::add( 'success', __( 'Started. Suggestions are collected in the background and wait for your review.', 'reelas-image-renamer' ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::PAGE,
					'tab'  => 'bulk',
					'job'  => (int) $job,
				),
				admin_url( 'upload.php' )
			)
		);
		exit;
	}

	/**
	 * Approve or reject the selected suggestions.
	 */
	public function handle_decide(): void {
		check_admin_referer( 'reelas_image_renamer_ai_decide' );
		$this->require_capability();

		$ids    = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		$action = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$names  = isset( $_POST['filename'] ) ? (array) wp_unslash( $_POST['filename'] ) : array();
		$custom = isset( $_POST['custom'] ) ? (array) wp_unslash( $_POST['custom'] ) : array();
		$alts   = isset( $_POST['alt'] ) ? (array) wp_unslash( $_POST['alt'] ) : array();

		if ( array() === $ids ) {
			Notices::add( 'warning', __( 'Select at least one suggestion first.', 'reelas-image-renamer' ) );
			$this->back( 'ai' );
		}

		$service  = new SuggestionService();
		$done     = 0;
		$problems = array();

		foreach ( $ids as $id ) {
			if ( 'reject' === $action ) {
				$done += $service->reject( $id ) ? 1 : 0;
				continue;
			}

			$pick     = isset( $names[ $id ] ) ? sanitize_text_field( (string) $names[ $id ] ) : 'keep';
			$filename = null;
			if ( 'custom' === $pick ) {
				$filename = isset( $custom[ $id ] ) ? sanitize_text_field( (string) $custom[ $id ] ) : null;
			} elseif ( ctype_digit( $pick ) ) {
				$filename = (int) $pick;
			}

			$result = $service->approve(
				$id,
				array(
					'filename' => $filename,
					'alt'      => isset( $alts[ $id ] ) ? (string) $alts[ $id ] : null,
				)
			);
			if ( $result instanceof WP_Error ) {
				$problems[] = '#' . $id . ': ' . $result->get_error_message();
			} else {
				++$done;
			}
		}//end foreach

		$label = 'reject' === $action ? __( 'rejected', 'reelas-image-renamer' ) : __( 'approved', 'reelas-image-renamer' );
		/* translators: 1: number of suggestions, 2: "approved" or "rejected" */
		Notices::add( 'success', sprintf( __( '%1$d suggestions %2$s.', 'reelas-image-renamer' ), $done, $label ) );
		foreach ( $problems as $problem ) {
			Notices::add( 'error', $problem );
		}
		$this->back( 'ai' );
	}

	/**
	 * Ask the service for the current balance. This is the only place the balance is fetched, so it is always on request.
	 */
	public function handle_refresh(): void {
		check_admin_referer( 'reelas_image_renamer_ai_refresh' );
		$this->require_capability();

		$result = ( new ApiClient() )->credits();
		if ( $result instanceof WP_Error ) {
			Notices::add( 'error', $result->get_error_message() );
		} else {
			Notices::add( 'success', __( 'Balance updated.', 'reelas-image-renamer' ) );
		}
		$this->back( 'credits' );
	}

	/**
	 * The AI suggestions tab.
	 */
	public function render_ai(): void {
		// Read-only navigation parameter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = isset( $_GET['suggest'] ) ? sanitize_text_field( wp_unslash( $_GET['suggest'] ) ) : '';
		?>
		<h2><?php esc_html_e( 'AI suggestions', 'reelas-image-renamer' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Get three file-name ideas and a short alt text for an image. Nothing changes until you approve it.', 'reelas-image-renamer' ); ?></p>
		<?php
		$this->render_consent();

		if ( Settings::has_consent() ) {
			if ( '' !== $token ) {
				$this->render_confirm( $token );
			}
			$this->render_queue();
		}
	}

	/**
	 * Consent and connection status.
	 */
	private function render_consent(): void {
		$settings = Settings::get();
		$on       = Settings::has_consent();
		?>
		<div class="card" style="max-width:none">
			<h3><?php esc_html_e( 'What is sent, and when', 'reelas-image-renamer' ); ?></h3>
			<?php if ( '' === Settings::api_url() ) : ?>
				<p><strong><?php esc_html_e( 'The suggestion service is not set up on this site yet.', 'reelas-image-renamer' ); ?></strong> <?php esc_html_e( 'It will be available once it is connected.', 'reelas-image-renamer' ); ?></p>
			<?php endif; ?>
			<p><?php esc_html_e( 'Suggestions are made by the Reelas Image Renamer suggestion service, run by Reelas Technology Limited. Only when you ask for a suggestion, Reelas Image Renamer sends:', 'reelas-image-renamer' ); ?></p>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'a smaller copy of the image (at most 1024 pixels on the long side, with camera and location data removed)', 'reelas-image-renamer' ); ?></li>
				<li><?php esc_html_e( 'your site language, and whether you want a file name, alt text or both', 'reelas-image-renamer' ); ?></li>
				<li><?php esc_html_e( 'once, to prove your licence: your licence key and a one-way fingerprint of your site address (not the address itself)', 'reelas-image-renamer' ); ?></li>
			</ul>
			<p><?php esc_html_e( 'It never sends your site address, file locations, user names or any post content. The image is used to answer the request and is not kept afterwards. Each suggestion uses one credit.', 'reelas-image-renamer' ); ?></p>
			<?php
			$links = array();
			/**
			 * Address of the privacy policy for the suggestion service.
			 *
			 * @param string $url Address, or '' when not set.
			 */
			$privacy_url = (string) apply_filters( 'reelas_image_renamer_privacy_url', '' );
			/**
			 * Address of the terms of service for the suggestion service.
			 *
			 * @param string $url Address, or '' when not set.
			 */
			$terms_url = (string) apply_filters( 'reelas_image_renamer_terms_url', '' );
			foreach ( array(
				array( $privacy_url, __( 'Privacy policy', 'reelas-image-renamer' ) ),
				array( $terms_url, __( 'Terms of service', 'reelas-image-renamer' ) ),
			) as $pair ) {
				list( $url, $label ) = $pair;
				if ( '' !== $url ) {
					$links[] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
				}
			}
			if ( array() !== $links ) {
				echo '<p>' . wp_kses_post( implode( ' &middot; ', $links ) ) . '</p>';
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="reelas_image_renamer_ai_consent" />
				<?php wp_nonce_field( 'reelas_image_renamer_ai_consent' ); ?>
				<?php if ( ! $on ) : ?>
					<input type="hidden" name="do" value="agree" />
					<p>
						<label>
							<input type="checkbox" name="agree" value="1" />
							<?php esc_html_e( 'I understand and agree that these images and details are sent to the Reelas Image Renamer suggestion service when I ask for suggestions.', 'reelas-image-renamer' ); ?>
						</label>
					</p>
					<?php submit_button( __( 'Turn on AI suggestions', 'reelas-image-renamer' ), 'primary', 'submit', false ); ?>
				<?php else : ?>
					<input type="hidden" name="do" value="withdraw" />
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: date */
								__( 'AI suggestions are on (since %s).', 'reelas-image-renamer' ),
								wp_date( get_option( 'date_format' ), (int) $settings['consent_at'] )
							)
						);
						?>
					</p>
					<?php submit_button( __( 'Turn off and stop sending images', 'reelas-image-renamer' ), 'secondary', 'submit', false ); ?>
				<?php endif; ?>
			</form>

			<?php if ( $on ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em">
					<input type="hidden" name="action" value="reelas_image_renamer_ai_consent" />
					<input type="hidden" name="do" value="auto" />
					<?php wp_nonce_field( 'reelas_image_renamer_ai_consent' ); ?>
					<p>
						<label>
							<input type="checkbox" name="auto_apply" value="1" <?php checked( ! empty( $settings['auto_apply'] ) ); ?> />
							<?php esc_html_e( 'Apply suggestions automatically, without my review (not recommended)', 'reelas-image-renamer' ); ?>
						</label>
					</p>
					<?php submit_button( __( 'Save', 'reelas-image-renamer' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Confirmation page for a selection from the Media Library.
	 *
	 * @param string $token Selection token.
	 */
	private function render_confirm( string $token ): void {
		$stored = ( new PreviewStore() )->load( $token );
		if ( null === $stored ) {
			echo '<p><strong>' . esc_html__( 'That selection has expired. Select the images again from the Media Library.', 'reelas-image-renamer' ) . '</strong></p>';
			return;
		}

		$ids     = array_values( array_filter( array_map( 'intval', (array) ( $stored['preview']['ids'] ?? array() ) ), 'wp_attachment_is_image' ) );
		$count   = count( $ids );
		$balance = Settings::balance();
		$default = null === $balance ? $count : min( $count, max( 0, $balance ) );
		?>
		<h3><?php esc_html_e( 'Confirm', 'reelas-image-renamer' ); ?></h3>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: number of images */
					_n( '%d image is selected. Each one uses 1 credit.', '%d images are selected. Each one uses 1 credit.', $count, 'reelas-image-renamer' ),
					$count
				)
			);
			echo ' ';
			echo esc_html(
				null === $balance
					? __( 'Your balance has not been checked yet. See the Credits tab.', 'reelas-image-renamer' )
					/* translators: %d: credits left */
					: sprintf( __( 'Credits left: %d.', 'reelas-image-renamer' ), $balance )
			);
			?>
		</p>
		<form method="post" class="reelas-image-renamer-confirm" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="reelas_image_renamer_ai_start" />
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>" />
			<?php wp_nonce_field( 'reelas_image_renamer_ai_start' ); ?>
			<p>
				<label for="reelas-image-renamer-max-credits"><?php esc_html_e( 'Spend at most this many credits on this run', 'reelas-image-renamer' ); ?></label><br />
				<input type="number" id="reelas-image-renamer-max-credits" name="max_credits" min="1" max="<?php echo esc_attr( (string) max( 1, $count ) ); ?>" value="<?php echo esc_attr( (string) max( 1, $default ) ); ?>" />
			</p>
			<?php submit_button( __( 'Get suggestions', 'reelas-image-renamer' ), 'primary', 'submit', false ); ?>
			<a class="button" href="<?php echo esc_url( $this->url( 'ai' ) ); ?>"><?php esc_html_e( 'Cancel', 'reelas-image-renamer' ); ?></a>
		</form>
		<?php
	}

	/**
	 * The review queue.
	 */
	private function render_queue(): void {
		$rows = ( new SuggestionRepository() )->pending( 50 );
		?>
		<h3><?php esc_html_e( 'Waiting for your review', 'reelas-image-renamer' ); ?></h3>
		<?php if ( array() === $rows ) : ?>
			<p><strong><?php esc_html_e( 'No suggestions are waiting. Select images in the Media Library list view and choose "Suggest with AI".', 'reelas-image-renamer' ); ?></strong></p>
			<?php
			return;
		endif;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="reelas_image_renamer_ai_decide" />
			<?php wp_nonce_field( 'reelas_image_renamer_ai_decide' ); ?>
			<table class="widefat striped reelas-image-renamer-responsive">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Select', 'reelas-image-renamer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Image', 'reelas-image-renamer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'File name', 'reelas-image-renamer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Alt text', 'reelas-image-renamer' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $rows as $row ) :
						$id         = (int) $row->id;
						$current    = wp_basename( (string) get_attached_file( (int) $row->attachment_id ) );
						$candidates = (array) json_decode( (string) $row->candidates, true );
						?>
						<tr>
							<td data-label="<?php esc_attr_e( 'Select', 'reelas-image-renamer' ); ?>">
								<label>
									<input type="checkbox" name="ids[]" value="<?php echo esc_attr( (string) $id ); ?>" />
									<span class="screen-reader-text">
										<?php
										/* translators: %s: file name */
										echo esc_html( sprintf( __( 'Select the suggestion for %s', 'reelas-image-renamer' ), $current ) );
										?>
									</span>
								</label>
							</td>
							<td><?php echo wp_get_attachment_image( (int) $row->attachment_id, array( 60, 60 ) ); ?></td>
							<td data-label="<?php esc_attr_e( 'File name', 'reelas-image-renamer' ); ?>">
								<fieldset>
									<legend class="screen-reader-text">
										<?php
										/* translators: %s: file name */
										echo esc_html( sprintf( __( 'File name for %s', 'reelas-image-renamer' ), $current ) );
										?>
									</legend>
									<p><code><?php echo esc_html( $current ); ?></code></p>
									<?php foreach ( $candidates as $index => $candidate ) : ?>
										<label style="display:block">
											<input type="radio" name="filename[<?php echo esc_attr( (string) $id ); ?>]" value="<?php echo esc_attr( (string) $index ); ?>" <?php checked( 0 === $index ); ?> />
											<code><?php echo esc_html( (string) $candidate ); ?></code>
										</label>
									<?php endforeach; ?>
									<label style="display:block">
										<input type="radio" name="filename[<?php echo esc_attr( (string) $id ); ?>]" value="keep" <?php checked( array() === $candidates ); ?> />
										<?php esc_html_e( 'Keep the current name', 'reelas-image-renamer' ); ?>
									</label>
									<label style="display:block">
										<input type="radio" name="filename[<?php echo esc_attr( (string) $id ); ?>]" value="custom" />
										<?php esc_html_e( 'My own name:', 'reelas-image-renamer' ); ?>
										<input type="text" name="custom[<?php echo esc_attr( (string) $id ); ?>]" value="" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: file name */ __( 'Your own name for %s', 'reelas-image-renamer' ), $current ) ); ?>" />
									</label>
								</fieldset>
							</td>
							<td data-label="<?php esc_attr_e( 'Alt text', 'reelas-image-renamer' ); ?>">
								<label class="screen-reader-text" for="reelas-image-renamer-ai-alt-<?php echo esc_attr( (string) $id ); ?>">
									<?php
									/* translators: %s: file name */
									echo esc_html( sprintf( __( 'Alt text for %s', 'reelas-image-renamer' ), $current ) );
									?>
								</label>
								<input type="text" class="large-text" id="reelas-image-renamer-ai-alt-<?php echo esc_attr( (string) $id ); ?>" name="alt[<?php echo esc_attr( (string) $id ); ?>]" value="<?php echo esc_attr( (string) $row->alt ); ?>" />
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="reelas-image-renamer-actions" style="margin-top:1em">
				<button type="submit" class="button button-primary" name="decision" value="approve"><?php esc_html_e( 'Approve selected', 'reelas-image-renamer' ); ?></button>
				<button type="submit" class="button" name="decision" value="reject"><?php esc_html_e( 'Reject selected', 'reelas-image-renamer' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * The Credits tab.
	 */
	public function render_credits(): void {
		$settings = Settings::get();
		$balance  = Settings::balance();
		$counts   = ( new SuggestionRepository() )->counts();
		$recent   = ( new SuggestionRepository() )->recent( 20 );
		?>
		<h2><?php esc_html_e( 'Credits', 'reelas-image-renamer' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Each AI suggestion uses one credit. Your plan gives you credits every month; unused monthly credits do not carry over. Bought credits never expire while your licence is active.', 'reelas-image-renamer' ); ?></p>

		<p>
			<strong>
				<?php
				echo esc_html(
					null === $balance
						? __( 'Balance not checked yet.', 'reelas-image-renamer' )
						/* translators: %d: credits left */
						: sprintf( _n( '%d credit left.', '%d credits left.', $balance, 'reelas-image-renamer' ), $balance )
				);
				?>
			</strong>
			<?php if ( $balance && ! empty( $settings['balance_at'] ) ) : ?>
				<span class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: date and time */
							__( 'Checked %s.', 'reelas-image-renamer' ),
							wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $settings['balance_at'] )
						)
					);
					?>
				</span>
			<?php endif; ?>
		</p>

		<?php if ( Settings::has_consent() ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="reelas_image_renamer_ai_refresh" />
				<?php wp_nonce_field( 'reelas_image_renamer_ai_refresh' ); ?>
				<?php submit_button( __( 'Check my balance', 'reelas-image-renamer' ), 'secondary', 'submit', false ); ?>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'Turn on AI suggestions first (AI suggestions tab). Nothing is contacted until you do.', 'reelas-image-renamer' ); ?></p>
		<?php endif; ?>

		<?php
		/**
		 * Address where more credits can be bought.
		 *
		 * @param string $url Address, or '' when not set.
		 */
		$topup = (string) apply_filters( 'reelas_image_renamer_topup_url', '' );
		if ( '' !== $topup ) :
			?>
			<p><a href="<?php echo esc_url( $topup ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Buy more credits', 'reelas-image-renamer' ); ?></a></p>
		<?php endif; ?>

		<h3><?php esc_html_e( 'This site', 'reelas-image-renamer' ); ?></h3>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: waiting, 2: approved, 3: rejected, 4: failed */
					__( '%1$d waiting for review, %2$d approved, %3$d rejected, %4$d failed.', 'reelas-image-renamer' ),
					$counts['pending'] + $counts['requesting'],
					$counts['approved'],
					$counts['rejected'],
					$counts['failed']
				)
			);
			?>
		</p>

		<?php if ( array() !== $recent ) : ?>
			<table class="widefat striped reelas-image-renamer-responsive">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'When (UTC)', 'reelas-image-renamer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'File', 'reelas-image-renamer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'reelas-image-renamer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Applied name', 'reelas-image-renamer' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $recent as $row ) : ?>
						<tr>
							<td data-label="<?php esc_attr_e( 'When (UTC)', 'reelas-image-renamer' ); ?>"><?php echo esc_html( $row->created_at ); ?></td>
							<td data-label="<?php esc_attr_e( 'File', 'reelas-image-renamer' ); ?>"><code><?php echo esc_html( wp_basename( (string) get_attached_file( (int) $row->attachment_id ) ) ); ?></code></td>
							<td data-label="<?php esc_attr_e( 'Status', 'reelas-image-renamer' ); ?>"><?php echo esc_html( $this->status_label( (string) $row->status ) ); ?></td>
							<td data-label="<?php esc_attr_e( 'Applied name', 'reelas-image-renamer' ); ?>"><?php echo '' === $row->chosen_name ? '&ndash;' : '<code>' . esc_html( $row->chosen_name ) . '</code>'; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * Label for a suggestion status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private function status_label( string $status ): string {
		$labels = array(
			'requesting' => __( 'Requested', 'reelas-image-renamer' ),
			'pending'    => __( 'Waiting for review', 'reelas-image-renamer' ),
			'approved'   => __( 'Approved', 'reelas-image-renamer' ),
			'rejected'   => __( 'Rejected', 'reelas-image-renamer' ),
			'failed'     => __( 'Failed', 'reelas-image-renamer' ),
		);
		return $labels[ $status ] ?? $status;
	}
}
