<?php
/**
 * Settings page (Upload rules tab).
 *
 * @package RenameKit
 */

namespace RenameKit\Admin;

use RenameKit\Settings\Settings;

/**
 * Registers the Media > RenameKit settings screen.
 */
final class SettingsPage {

	const SLUG = 'renamekit';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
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
	 * Output the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = Settings::get();
		$name = Settings::OPTION;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RenameKit', 'renamekit' ); ?></h1>
			<h2 class="nav-tab-wrapper">
				<span class="nav-tab nav-tab-active"><?php esc_html_e( 'Upload rules', 'renamekit' ); ?></span>
			</h2>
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
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
