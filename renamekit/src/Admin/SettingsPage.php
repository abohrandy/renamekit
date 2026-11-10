<?php
/**
 * Media > RenameKit screen: Upload rules, Alt text and Log tabs.
 *
 * @package RenameKit
 */

namespace RenameKit\Admin;

use RenameKit\Log\LogRepository;
use RenameKit\Rename\RenameService;
use RenameKit\Settings\Settings;

/**
 * Registers the settings screen and the undo action.
 */
final class SettingsPage {

	const SLUG = 'renamekit';

	/**
	 * Alt-text report.
	 *
	 * @var AltTextReport
	 */
	private $alt_report;

	/**
	 * Create the page.
	 *
	 * @param AltTextReport|null $alt_report Alt-text report.
	 */
	public function __construct( ?AltTextReport $alt_report = null ) {
		$this->alt_report = $alt_report ?? new AltTextReport();
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_post_renamekit_undo', array( $this, 'handle_undo' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		$this->alt_report->register();
	}

	/**
	 * Add submenu under Media.
	 */
	public function add_menu(): void {
		add_submenu_page(
			'upload.php',
			__( 'RenameKit', 'renamekit' ),
			__( 'RenameKit', 'renamekit' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Register the option with the Settings API (handles nonce and capability on save).
	 */
	public function register_setting(): void {
		register_setting(
			'renamekit',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		return Settings::sanitize( is_array( $input ) ? $input : array() );
	}

	/**
	 * Load assets only on the alt-text tab.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ): void {
		if ( 'media_page_' . self::SLUG === $hook && 'alt' === $this->current_tab() ) {
			$this->alt_report->enqueue();
		}
	}

	/**
	 * Undo a rename from the log screen.
	 */
	public function handle_undo(): void {
		$log_id = isset( $_POST['log_id'] ) ? absint( wp_unslash( $_POST['log_id'] ) ) : 0;
		check_admin_referer( 'renamekit_undo_' . $log_id );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'renamekit' ), '', array( 'response' => 403 ) );
		}

		$result = ( new RenameService() )->undo( $log_id );
		if ( is_wp_error( $result ) ) {
			Notices::add( 'error', $result->get_error_message() );
		} else {
			Notices::add(
				'success',
				sprintf(
					/* translators: 1: number of files, 2: number of places updated */
					__( 'Rename undone. %1$d files were restored and %2$d places were updated back.', 'renamekit' ),
					(int) $result['files'],
					(int) $result['replacements']
				)
			);
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => 'log',
				),
				admin_url( 'upload.php' )
			)
		);
		exit;
	}

	/**
	 * Which tab is open.
	 *
	 * @return string upload, alt or log.
	 */
	private function current_tab(): string {
		// Read-only navigation parameter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'upload';
		return in_array( $tab, array( 'upload', 'alt', 'log' ), true ) ? $tab : 'upload';
	}

	/**
	 * Output the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab  = $this->current_tab();
		$tabs = array(
			'upload' => __( 'Upload rules', 'renamekit' ),
			'alt'    => __( 'Alt text', 'renamekit' ),
			'log'    => __( 'Log', 'renamekit' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RenameKit', 'renamekit' ); ?></h1>
			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a class="nav-tab <?php echo $slug === $tab ? 'nav-tab-active' : ''; ?>" href="
					<?php
					echo esc_url(
						add_query_arg(
							array(
								'page' => self::SLUG,
								'tab'  => $slug,
							),
							admin_url( 'upload.php' )
						)
					);
					?>
										"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</h2>
			<?php
			if ( 'alt' === $tab ) {
				$this->alt_report->render();
			} elseif ( 'log' === $tab ) {
				$this->render_log();
			} else {
				$this->render_upload_rules();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Upload rules tab.
	 */
	private function render_upload_rules(): void {
		$s    = Settings::get();
		$name = Settings::OPTION;
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'renamekit' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Clean file names on upload', 'renamekit' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[clean_on_upload]" value="1" <?php checked( $s['clean_on_upload'] ); ?> />
							<?php esc_html_e( 'Lowercase, transliterate to ASCII, use hyphens and limit the length.', 'renamekit' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Strip camera prefixes', 'renamekit' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[strip_prefixes]" value="1" <?php checked( $s['strip_prefixes'] ); ?> />
							<?php esc_html_e( 'Remove prefixes such as IMG_ from the start of names.', 'renamekit' ); ?>
						</label>
						<p>
							<label for="renamekit-prefixes"><?php esc_html_e( 'Prefixes (comma separated)', 'renamekit' ); ?></label><br />
							<input type="text" id="renamekit-prefixes" class="regular-text" name="<?php echo esc_attr( $name ); ?>[prefixes]" value="<?php echo esc_attr( implode( ', ', $s['prefixes'] ) ); ?>" />
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="renamekit-pattern"><?php esc_html_e( 'Name pattern (optional)', 'renamekit' ); ?></label></th>
					<td>
						<input type="text" id="renamekit-pattern" class="regular-text" name="<?php echo esc_attr( $name ); ?>[pattern]" value="<?php echo esc_attr( $s['pattern'] ); ?>" placeholder="{site}-{post_title}-{original}" />
						<p class="description"><?php esc_html_e( 'Tokens: {site}, {post_title}, {date}, {original}. Leave empty to keep the cleaned original name. Unknown tokens are ignored.', 'renamekit' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="renamekit-max"><?php esc_html_e( 'Maximum length', 'renamekit' ); ?></label></th>
					<td><input type="number" id="renamekit-max" min="20" max="150" name="<?php echo esc_attr( $name ); ?>[max_length]" value="<?php echo esc_attr( (string) $s['max_length'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="renamekit-retention"><?php esc_html_e( 'Keep the undo log for', 'renamekit' ); ?></label></th>
					<td>
						<input type="number" id="renamekit-retention" min="1" max="365" name="<?php echo esc_attr( $name ); ?>[retention_days]" value="<?php echo esc_attr( (string) $s['retention_days'] ); ?>" />
						<?php esc_html_e( 'days', 'renamekit' ); ?>
						<p class="description"><?php esc_html_e( 'After this time a rename can no longer be undone from the log.', 'renamekit' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'When the plugin is deleted', 'renamekit' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete_data_on_uninstall]" value="1" <?php checked( $s['delete_data_on_uninstall'] ); ?> />
							<?php esc_html_e( 'Also delete the settings and the rename log.', 'renamekit' ); ?>
						</label>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Log tab with an Undo button per row.
	 */
	private function render_log(): void {
		$rows = ( new LogRepository() )->recent( 50 );
		?>
		<h2><?php esc_html_e( 'Rename log', 'renamekit' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Every rename is recorded here. Undo puts the files and the links back. Edits you made to your content afterwards are kept.', 'renamekit' ); ?></p>
		<?php if ( array() === $rows ) : ?>
			<p><strong><?php esc_html_e( 'No renames yet.', 'renamekit' ); ?></strong></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Date (UTC)', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Media item', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Old name', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'New name', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Places updated', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'renamekit' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Undo', 'renamekit' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td>
							<?php $link = get_edit_post_link( (int) $row->attachment_id ); ?>
							<?php if ( $link ) : ?>
								<a href="<?php echo esc_url( $link ); ?>">#<?php echo esc_html( (string) $row->attachment_id ); ?></a>
							<?php else : ?>
								#<?php echo esc_html( (string) $row->attachment_id ); ?>
							<?php endif; ?>
						</td>
						<td><code><?php echo esc_html( $row->old_name ); ?></code></td>
						<td><code><?php echo esc_html( $row->new_name ); ?></code></td>
						<td><?php echo esc_html( (string) $row->refs_changed ); ?></td>
						<td><?php echo 'done' === $row->status ? esc_html__( 'Renamed', 'renamekit' ) : esc_html__( 'Undone', 'renamekit' ); ?></td>
						<td>
							<?php if ( 'done' === $row->status ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="renamekit_undo" />
									<input type="hidden" name="log_id" value="<?php echo esc_attr( (string) $row->id ); ?>" />
									<?php wp_nonce_field( 'renamekit_undo_' . (int) $row->id ); ?>
									<button type="submit" class="button"><?php esc_html_e( 'Undo', 'renamekit' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
