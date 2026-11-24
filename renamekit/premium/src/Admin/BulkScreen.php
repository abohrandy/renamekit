<?php
/**
 * Bulk rename screen: form, dry-run preview, progress and undo.
 *
 * @package RenameKit
 */

namespace RenameKit\Premium\Admin;

use RenameKit\Admin\Notices;
use RenameKit\Premium\Bulk\BulkService;
use RenameKit\Premium\Bulk\JobRepository;
use RenameKit\Premium\Bulk\PreviewStore;
use RenameKit\Premium\Bulk\Runner;
use RenameKit\Premium\Bulk\Tokens;
use RenameKit\Settings\Settings;
use WP_Error;

/**
 * Media > RenameKit > Bulk rename.
 */
final class BulkScreen {

	const PAGE = 'renamekit';
	const TAB  = 'bulk';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'renamekit_render_tab_' . self::TAB, array( $this, 'render' ) );
		add_action( 'admin_post_renamekit_bulk_preview', array( $this, 'handle_preview' ) );
		add_action( 'admin_post_renamekit_bulk_apply', array( $this, 'handle_apply' ) );
		add_action( 'admin_post_renamekit_bulk_control', array( $this, 'handle_control' ) );
		add_action( 'wp_ajax_renamekit_bulk_run', array( $this, 'handle_run' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Load the progress script on a job page only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue( $hook ): void {
		// Read-only navigation parameters.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$on_job = 'media_page_' . self::PAGE === $hook && isset( $_GET['tab'], $_GET['job'] ) && self::TAB === sanitize_key( wp_unslash( $_GET['tab'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $on_job ) {
			wp_enqueue_script( 'renamekit-bulk', plugins_url( 'premium/assets/js/bulk.js', RENAMEKIT_FILE ), array(), RENAMEKIT_VERSION, true );
			wp_localize_script(
				'renamekit-bulk',
				'renamekitBulk',
				array(
					'labels'     => array(
						'running'   => $this->status_label( 'running' ),
						'paused'    => $this->status_label( 'paused' ),
						'done'      => $this->status_label( 'done' ),
						'cancelled' => $this->status_label( 'cancelled' ),
					),
					// The same sentence the server prints, so the two can never drift apart.
					'summary'    => self::summary_template(),
					'failed'     => __( 'Something went wrong. Reload the page.', 'renamekit' ),
					'connection' => __( 'Connection problem. The job keeps running in the background. Reload to check.', 'renamekit' ),
					'finished'   => __( 'Finished. Updating this page in a moment.', 'renamekit' ),
				)
			);
		}
	}

	/**
	 * The progress sentence with placeholders, shared by the page and the script.
	 *
	 * @return string
	 */
	private static function summary_template(): string {
		return __( '{status}. {done} done, {waiting} waiting, {failed} failed.', 'renamekit' );
	}

	/**
	 * Address of this screen.
	 *
	 * @param array<string,string|int> $extra Extra query arguments.
	 * @return string
	 */
	private function url( array $extra = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => self::TAB,
				),
				$extra
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Send the user back to the screen after an action.
	 *
	 * @param array<string,string|int> $extra Extra query arguments.
	 */
	private function back( array $extra = array() ): void {
		wp_safe_redirect( $this->url( $extra ) );
		exit;
	}

	/**
	 * Stop unless the current user may manage RenameKit. Call after check_admin_referer().
	 */
	private function require_capability(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'renamekit' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Dry run: build the preview and show it.
	 */
	public function handle_preview(): void {
		check_admin_referer( 'renamekit_bulk_preview' );
		$this->require_capability();

		$args = array(
			'scope'          => isset( $_POST['scope'] ) && 'all' === sanitize_key( wp_unslash( $_POST['scope'] ) ) ? 'all' : 'needs_cleaning',
			'pattern'        => isset( $_POST['pattern'] ) ? substr( trim( (string) preg_replace( '/[^A-Za-z0-9{}_\-. ]/', '', sanitize_text_field( wp_unslash( $_POST['pattern'] ) ) ) ), 0, 100 ) : '',
			'strip_prefixes' => ! empty( $_POST['strip_prefixes'] ),
			'month'          => isset( $_POST['month'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['month'] ) ) ) : '',
			'search'         => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
		);

		$result = ( new BulkService() )->preview( $args );
		if ( $result instanceof WP_Error ) {
			Notices::add( 'error', $result->get_error_message() );
			$this->back();
		}

		$this->back( array( 'preview' => $result['token'] ) );
	}

	/**
	 * Start the job from a stored preview.
	 */
	public function handle_apply(): void {
		check_admin_referer( 'renamekit_bulk_apply' );
		$this->require_capability();

		$token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$backup = ! empty( $_POST['backup'] );

		$job_id = ( new BulkService() )->start( $token, $backup );
		if ( $job_id instanceof WP_Error ) {
			Notices::add( 'error', $job_id->get_error_message() );
			$this->back( 'no_backup' === $job_id->get_error_code() ? array( 'preview' => $token ) : array() );
		}

		Notices::add( 'success', __( 'Bulk rename started. It runs in the background, so you can leave this page.', 'renamekit' ) );
		$this->back( array( 'job' => (int) $job_id ) );
	}

	/**
	 * Pause, resume, cancel or undo a job.
	 */
	public function handle_control(): void {
		// The nonce is tied to the job, so the ID is read first (as an integer) and the nonce is checked right after.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$job_id = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0;
		check_admin_referer( 'renamekit_bulk_control_' . $job_id );
		$this->require_capability();

		$action = isset( $_POST['control'] ) ? sanitize_key( wp_unslash( $_POST['control'] ) ) : '';
		$bulk   = new BulkService();

		if ( 'undo' === $action ) {
			$undo = $bulk->start_undo( $job_id );
			if ( $undo instanceof WP_Error ) {
				Notices::add( 'error', $undo->get_error_message() );
				$this->back( array( 'job' => $job_id ) );
			}
			Notices::add( 'success', __( 'Undo started. It runs in the background.', 'renamekit' ) );
			$this->back( array( 'job' => (int) $undo ) );
		}

		if ( ! $bulk->control( $job_id, $action ) ) {
			Notices::add( 'warning', __( 'That is not possible for this job right now.', 'renamekit' ) );
		}
		$this->back( array( 'job' => $job_id ) );
	}

	/**
	 * Run one batch from the open progress page and report the state.
	 */
	public function handle_run(): void {
		check_ajax_referer( 'renamekit_bulk_run', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'renamekit' ) ), 403 );
		}

		$job_id = isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0;
		$state  = ( new Runner() )->run_batch( $job_id );
		$counts = (array) $state['counts'];
		$total  = array_sum( $counts );
		$final  = ( $counts['done'] ?? 0 ) + ( $counts['failed'] ?? 0 ) + ( $counts['skipped'] ?? 0 );

		wp_send_json_success(
			array(
				'status'  => $state['status'],
				'locked'  => $state['locked'],
				'counts'  => $counts,
				'percent' => $total > 0 ? (int) floor( 100 * $final / $total ) : 100,
			)
		);
	}

	/**
	 * Output the tab.
	 */
	public function render(): void {
		// Read-only navigation parameters.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$job_id = isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0;
		$token  = isset( $_GET['preview'] ) ? sanitize_text_field( wp_unslash( $_GET['preview'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $job_id > 0 ) {
			$this->render_job( $job_id );
		} elseif ( '' !== $token ) {
			$this->render_preview( $token );
		} else {
			$this->render_form();
			$this->render_recent();
		}
	}

	/**
	 * The "new bulk rename" form.
	 */
	private function render_form(): void {
		$settings = Settings::get();
		?>
		<h2><?php esc_html_e( 'Rename many images at once', 'renamekit' ); ?></h2>
		<p class="description"><?php esc_html_e( 'You always see a preview first. Nothing changes until you confirm it.', 'renamekit' ); ?></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="renamekit_bulk_preview" />
			<?php wp_nonce_field( 'renamekit_bulk_preview' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="renamekit-scope"><?php esc_html_e( 'Which images', 'renamekit' ); ?></label></th>
					<td>
						<select id="renamekit-scope" name="scope">
							<option value="needs_cleaning"><?php esc_html_e( 'Names that need cleaning', 'renamekit' ); ?></option>
							<option value="all"><?php esc_html_e( 'All images', 'renamekit' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="renamekit-search"><?php esc_html_e( 'File name contains', 'renamekit' ); ?></label></th>
					<td><input type="text" id="renamekit-search" class="regular-text" name="search" placeholder="<?php esc_attr_e( 'Optional', 'renamekit' ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="renamekit-pattern"><?php esc_html_e( 'Name pattern', 'renamekit' ); ?></label></th>
					<td>
						<input type="text" id="renamekit-pattern" class="regular-text" name="pattern" value="<?php echo esc_attr( (string) $settings['pattern'] ); ?>" placeholder="{post_title}-{original}" />
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: list of tokens */
									__( 'Tokens: %s. Leave empty to only clean the existing names.', 'renamekit' ),
									'{' . implode( '}, {', Tokens::names() ) . '}'
								)
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Camera prefixes', 'renamekit' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="strip_prefixes" value="1" <?php checked( $settings['strip_prefixes'] ); ?> />
							<?php esc_html_e( 'Remove prefixes such as IMG_ and DSC_', 'renamekit' ); ?>
						</label>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Preview changes', 'renamekit' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Recent bulk jobs.
	 */
	private function render_recent(): void {
		$jobs = ( new JobRepository() )->recent( 10 );
		if ( array() === $jobs ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Recent bulk jobs', 'renamekit' ); ?></h2>
		<table class="widefat striped renamekit-responsive">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Job', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Type', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Started (UTC)', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Images', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'renamekit' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $jobs as $job ) : ?>
					<tr>
						<td data-label="<?php esc_attr_e( 'Job', 'renamekit' ); ?>"><a href="<?php echo esc_url( $this->url( array( 'job' => (int) $job->id ) ) ); ?>">#<?php echo esc_html( (string) $job->id ); ?></a></td>
						<td data-label="<?php esc_attr_e( 'Type', 'renamekit' ); ?>"><?php echo esc_html( $this->type_label( (string) $job->type ) ); ?></td>
						<td data-label="<?php esc_attr_e( 'Started (UTC)', 'renamekit' ); ?>"><?php echo esc_html( $job->created_at ); ?></td>
						<td data-label="<?php esc_attr_e( 'Images', 'renamekit' ); ?>"><?php echo esc_html( (string) $job->total ); ?></td>
						<td data-label="<?php esc_attr_e( 'Status', 'renamekit' ); ?>"><?php echo esc_html( $this->status_label( (string) $job->status ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Show a stored dry run with the confirm button.
	 *
	 * @param string $token Preview token.
	 */
	private function render_preview( string $token ): void {
		$stored = ( new PreviewStore() )->load( $token );
		if ( null === $stored ) {
			echo '<p><strong>' . esc_html__( 'This preview has expired. Please make a new one.', 'renamekit' ) . '</strong></p>';
			echo '<p><a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Start over', 'renamekit' ) . '</a></p>';
			return;
		}

		$preview = $stored['preview'];
		$counts  = (array) $preview['counts'];
		$rows    = (array) $preview['rows'];
		$ready   = (int) ( $counts['ready'] ?? 0 );
		?>
		<h2><?php esc_html_e( 'Preview: nothing has been changed yet', 'renamekit' ); ?></h2>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: images that will be renamed, 2: images that already have a good name, 3: names that got a number */
					__( '%1$d images will be renamed. %2$d already have the right name. %3$d need a number added to stay unique.', 'renamekit' ),
					$ready,
					(int) ( $counts['unchanged'] ?? 0 ),
					(int) ( $counts['adjusted'] ?? 0 )
				)
			);
			?>
		</p>
		<?php if ( ! empty( $preview['truncated'] ) ) : ?>
			<p class="notice notice-warning inline"><?php esc_html_e( 'There are more images than one run can cover. Run this first, then preview again for the rest.', 'renamekit' ); ?></p>
		<?php endif; ?>

		<table class="widefat striped renamekit-responsive">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Current name', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'New name', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Used in (estimate)', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Notes', 'renamekit' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( array_slice( $rows, 0, 200 ) as $row ) : ?>
					<tr>
						<td data-label="<?php esc_attr_e( 'Current name', 'renamekit' ); ?>"><code><?php echo esc_html( $row['old_name'] ); ?></code></td>
						<td data-label="<?php esc_attr_e( 'New name', 'renamekit' ); ?>">
							<?php if ( 'ready' === $row['status'] ) : ?>
								<code><?php echo esc_html( $row['new_name'] ); ?></code>
							<?php else : ?>
								<?php esc_html_e( 'Unchanged', 'renamekit' ); ?>
							<?php endif; ?>
						</td>
						<td data-label="<?php esc_attr_e( 'Used in (estimate)', 'renamekit' ); ?>">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: approximate number of places */
									_n( 'About %d place', 'About %d places', (int) $row['uses'], 'renamekit' ),
									(int) $row['uses']
								)
							);
							?>
						</td>
						<td data-label="<?php esc_attr_e( 'Notes', 'renamekit' ); ?>"><?php echo esc_html( $row['note'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( count( $rows ) > 200 ) : ?>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of rows not shown */
						__( '%d more images are not shown here but are included.', 'renamekit' ),
						count( $rows ) - 200
					)
				);
				?>
			</p>
		<?php endif; ?>

		<?php if ( $ready > 0 ) : ?>
			<form method="post" class="renamekit-confirm" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="renamekit_bulk_apply" />
				<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>" />
				<?php wp_nonce_field( 'renamekit_bulk_apply' ); ?>
				<p>
					<label>
						<input type="checkbox" name="backup" value="1" />
						<strong><?php esc_html_e( 'I have a recent backup of this site.', 'renamekit' ); ?></strong>
						<?php esc_html_e( 'Every rename can be undone, but a backup is your safety net.', 'renamekit' ); ?>
					</label>
				</p>
				<?php
				submit_button(
					sprintf(
						/* translators: %d: number of images */
						_n( 'Rename %d image', 'Rename %d images', $ready, 'renamekit' ),
						$ready
					),
					'primary',
					'submit',
					false
				);
				?>
				<a class="button" href="<?php echo esc_url( $this->url() ); ?>"><?php esc_html_e( 'Cancel', 'renamekit' ); ?></a>
			</form>
		<?php else : ?>
			<p><a class="button" href="<?php echo esc_url( $this->url() ); ?>"><?php esc_html_e( 'Back', 'renamekit' ); ?></a></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Job page with live progress.
	 *
	 * @param int $job_id Job ID.
	 */
	private function render_job( int $job_id ): void {
		$jobs = new JobRepository();
		$job  = $jobs->get( $job_id );
		if ( null === $job ) {
			echo '<p><strong>' . esc_html__( 'That job was not found.', 'renamekit' ) . '</strong></p>';
			echo '<p><a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Back', 'renamekit' ) . '</a></p>';
			return;
		}

		$counts = $jobs->counts( $job_id );
		$total  = max( 1, array_sum( $counts ) );
		$final  = $counts['done'] + $counts['failed'] + $counts['skipped'];
		$status = (string) $job->status;
		?>
		<h2>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: job number, 2: "Rename" or "Undo" */
					__( 'Bulk job #%1$d (%2$s)', 'renamekit' ),
					$job_id,
					strtolower( $this->type_label( (string) $job->type ) )
				)
			);
			?>
		</h2>

		<div id="renamekit-progress" data-job="<?php echo esc_attr( (string) $job_id ); ?>" data-status="<?php echo esc_attr( $status ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'renamekit_bulk_run' ) ); ?>" data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
			<?php $percent = (int) floor( 100 * $final / $total ); ?>
			<div class="renamekit-progress-track" role="progressbar" aria-label="<?php esc_attr_e( 'Bulk job progress', 'renamekit' ); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $percent ); ?>">
				<div id="renamekit-bar" class="renamekit-progress-bar" style="transform:scaleX(<?php echo esc_attr( number_format( $percent / 100, 2, '.', '' ) ); ?>)"></div>
			</div>
			<p id="renamekit-summary" role="status" aria-live="polite">
				<?php echo esc_html( $this->summary( $counts, $status ) ); ?>
			</p>
		</div>

		<?php $note = $jobs->note_of( $job ); ?>
		<?php if ( 'paused' === $status && '' !== $note ) : ?>
			<p class="notice notice-warning inline"><?php echo esc_html( $note ); ?></p>
		<?php endif; ?>

		<?php if ( 'suggest' === $job->type ) : ?>
			<p>
				<a href="
				<?php
				echo esc_url(
					add_query_arg(
						array(
							'page' => self::PAGE,
							'tab'  => 'ai',
						),
						admin_url( 'upload.php' )
					)
				);
				?>
							"><?php esc_html_e( 'Review the suggestions', 'renamekit' ); ?></a>
			</p>
		<?php endif; ?>

		<form method="post" class="renamekit-actions" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="renamekit_bulk_control" />
			<input type="hidden" name="job" value="<?php echo esc_attr( (string) $job_id ); ?>" />
			<?php wp_nonce_field( 'renamekit_bulk_control_' . $job_id ); ?>
			<?php if ( 'running' === $status ) : ?>
				<button class="button" name="control" value="pause"><?php esc_html_e( 'Pause', 'renamekit' ); ?></button>
			<?php elseif ( 'paused' === $status ) : ?>
				<button class="button button-primary" name="control" value="resume"><?php esc_html_e( 'Resume', 'renamekit' ); ?></button>
			<?php endif; ?>
			<?php if ( in_array( $status, array( 'running', 'paused' ), true ) ) : ?>
				<button class="button" name="control" value="cancel"><?php esc_html_e( 'Cancel the rest', 'renamekit' ); ?></button>
			<?php endif; ?>
			<?php if ( 'rename' === $job->type && 'running' !== $status && $counts['done'] > 0 ) : ?>
				<button class="button" name="control" value="undo"><?php esc_html_e( 'Undo this bulk rename', 'renamekit' ); ?></button>
			<?php endif; ?>
			<a class="button" href="<?php echo esc_url( $this->url() ); ?>"><?php esc_html_e( 'Back', 'renamekit' ); ?></a>
		</form>

		<?php
		$failed = $jobs->items( $job_id, 'failed', 50 );
		if ( array() !== $failed ) :
			?>
			<h3><?php esc_html_e( 'Images that could not be renamed', 'renamekit' ); ?></h3>
			<table class="widefat striped renamekit-responsive">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Media item', 'renamekit' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Reason', 'renamekit' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $failed as $item ) : ?>
						<tr>
							<td data-label="<?php esc_attr_e( 'Media item', 'renamekit' ); ?>">#<?php echo esc_html( (string) $item->ref_id ); ?></td>
							<td data-label="<?php esc_attr_e( 'Reason', 'renamekit' ); ?>"><?php echo esc_html( $item->message ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * One-line progress text.
	 *
	 * @param array<string,int> $counts Item counts.
	 * @param string            $status Job status.
	 * @return string
	 */
	private function summary( array $counts, string $status ): string {
		return str_replace(
			array( '{status}', '{done}', '{waiting}', '{failed}' ),
			array(
				$this->status_label( $status ),
				(string) $counts['done'],
				(string) ( $counts['pending'] + $counts['processing'] ),
				(string) $counts['failed'],
			),
			self::summary_template()
		);
	}

	/**
	 * Human label for a job type.
	 *
	 * @param string $type rename, undo or suggest.
	 * @return string
	 */
	private function type_label( string $type ): string {
		if ( 'undo' === $type ) {
			return __( 'Undo', 'renamekit' );
		}
		if ( 'suggest' === $type ) {
			return __( 'AI suggestions', 'renamekit' );
		}
		return __( 'Rename', 'renamekit' );
	}

	/**
	 * Human label for a job status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private function status_label( string $status ): string {
		$labels = array(
			'running'   => __( 'Running', 'renamekit' ),
			'paused'    => __( 'Paused', 'renamekit' ),
			'done'      => __( 'Finished', 'renamekit' ),
			'cancelled' => __( 'Cancelled', 'renamekit' ),
		);
		return $labels[ $status ] ?? $status;
	}
}
