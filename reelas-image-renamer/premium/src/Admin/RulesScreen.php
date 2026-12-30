<?php
/**
 * Name rules per post type (Pro).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Admin;

use ReelasImageRenamer\Premium\Bulk\Tokens;
use ReelasImageRenamer\Premium\Rules\PostTypeRules;

/**
 * Media > Reelas Image Renamer > Name rules.
 */
final class RulesScreen {

	const TAB = 'rules';

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'reelas_image_renamer_render_tab_' . self::TAB, array( $this, 'render' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
	}

	/**
	 * Register the option with the Settings API (it handles the nonce and capability on save).
	 */
	public function register_setting(): void {
		register_setting(
			'reelas_image_renamer_pro_rules',
			PostTypeRules::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array( 'post_type_rules' => array() ),
			)
		);
	}

	/**
	 * Sanitize submitted rules.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		return PostTypeRules::sanitize( is_array( $input ) ? $input : array() );
	}

	/**
	 * Output the tab.
	 */
	public function render(): void {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		$rules = PostTypeRules::rules();
		?>
		<h2><?php esc_html_e( 'Name rules per post type', 'reelas-image-renamer' ); ?></h2>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: list of tokens */
					__( 'New uploads attached to a post of a given type get the pattern you set here. Types without a rule use the pattern on the Upload rules tab. Tokens: %s.', 'reelas-image-renamer' ),
					'{' . implode( '}, {', Tokens::names() ) . '}'
				)
			);
			?>
		</p>
		<form method="post" action="options.php">
			<?php settings_fields( 'reelas_image_renamer_pro_rules' ); ?>
			<table class="form-table" role="presentation">
				<?php foreach ( $types as $type ) : ?>
					<tr>
						<th scope="row"><label for="reelas-image-renamer-rule-<?php echo esc_attr( $type->name ); ?>"><?php echo esc_html( $type->labels->singular_name ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="reelas-image-renamer-rule-<?php echo esc_attr( $type->name ); ?>" name="<?php echo esc_attr( PostTypeRules::OPTION ); ?>[post_type_rules][<?php echo esc_attr( $type->name ); ?>]" value="<?php echo esc_attr( $rules[ $type->name ] ?? '' ); ?>" placeholder="{post_title}-{original}" />
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}
}
