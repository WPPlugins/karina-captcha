<?php
/**
 * Integrations tab. One card per form family; one row per form with an on/off
 * switch and a style picker, so each form can serve its own captcha style
 * (e.g. Puzzle on the login form, Slider on comments). "Default" follows the
 * General tab.
 *
 * @var array    $settings
 * @var callable $captchapress_icon  Icon helper from settings-page.php.
 *
 * @package CaptchaPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CaptchaPress\Models\Settings;

$captchapress_styles        = Settings::available_styles();
$captchapress_default_style = Settings::sanitize_style( isset( $settings['style'] ) ? $settings['style'] : '' );
$captchapress_form_styles   = isset( $settings['form_styles'] ) && is_array( $settings['form_styles'] ) ? $settings['form_styles'] : array();

$captchapress_groups = array(
	array(
		'icon'  => 'shield',
		'title' => __( 'WordPress core forms', 'karina-captcha' ),
		'desc'  => __( 'Login, registration, password and comment forms.', 'karina-captcha' ),
		'items' => array(
			'wp_login'         => __( 'Login form', 'karina-captcha' ),
			'wp_register'      => __( 'Registration form', 'karina-captcha' ),
			'wp_lost_password' => __( 'Lost password form', 'karina-captcha' ),
			'wp_comment'       => __( 'Comment form', 'karina-captcha' ),
		),
	),
	array(
		'icon'  => 'integrations',
		'title' => __( 'Third-party form plugins', 'karina-captcha' ),
		'desc'  => __( 'Forms built with other plugins.', 'karina-captcha' ),
		'items' => array(
			'gravity_forms'  => __( 'Gravity Forms', 'karina-captcha' ),
			'contact_form_7' => __( 'Contact Form 7', 'karina-captcha' ),
			'wpforms'        => __( 'WPForms', 'karina-captcha' ),
			'digits'         => __( 'Digits (Mobile OTP login & registration)', 'karina-captcha' ),
			'wpdiscuz'       => __( 'wpDiscuz (comment & reply forms)', 'karina-captcha' ),
		),
	),
	array(
		'icon'  => 'bolt',
		'title' => __( 'WooCommerce', 'karina-captcha' ),
		'desc'  => __( 'Store account and checkout forms.', 'karina-captcha' ),
		'items' => array(
			'wc_login'         => __( 'My Account login', 'karina-captcha' ),
			'wc_register'      => __( 'My Account registration', 'karina-captcha' ),
			'wc_checkout'      => __( 'Checkout', 'karina-captcha' ),
			'wc_lost_password' => __( 'Lost password', 'karina-captcha' ),
		),
	),
);
?>
<input type="hidden" name="captchapress[_section]" value="<?php echo esc_attr( Settings::SECTION_INTEGRATIONS ); ?>" />

<p class="cp-intro"><?php esc_html_e( 'Turn the captcha on for each form you want to protect. Use the style menu next to a form to give it its own captcha style; "Default" uses the style chosen on the General tab.', 'karina-captcha' ); ?></p>

<?php foreach ( $captchapress_groups as $captchapress_group ) : ?>
	<section class="cp-card">
		<div class="cp-card__head">
			<span class="cp-card__icon"><?php echo $captchapress_icon( $captchapress_group['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
			<div>
				<h3 class="cp-card__title"><?php echo esc_html( $captchapress_group['title'] ); ?></h3>
				<p class="cp-card__desc"><?php echo esc_html( $captchapress_group['desc'] ); ?></p>
			</div>
		</div>

		<?php foreach ( $captchapress_group['items'] as $captchapress_key => $captchapress_label ) : ?>
			<?php
			$captchapress_enabled  = ! empty( $settings[ $captchapress_key ] );
			$captchapress_selected = isset( $captchapress_form_styles[ $captchapress_key ] ) ? (string) $captchapress_form_styles[ $captchapress_key ] : '';
			$captchapress_switch   = 'captchapress_int_' . $captchapress_key;
			$captchapress_select   = 'captchapress_style_' . $captchapress_key;
			?>
			<div class="cp-row cp-row--form<?php echo $captchapress_enabled ? ' is-on' : ''; ?>" data-cp-form-row>
				<div class="cp-row__text">
					<h4 class="cp-row__title"><label for="<?php echo esc_attr( $captchapress_switch ); ?>"><?php echo esc_html( $captchapress_label ); ?></label></h4>
				</div>
				<div class="cp-row__controls">
					<label class="screen-reader-text" for="<?php echo esc_attr( $captchapress_select ); ?>">
						<?php
						/* translators: %s: form name, e.g. "Login form". */
						echo esc_html( sprintf( __( 'Captcha style for: %s', 'karina-captcha' ), $captchapress_label ) );
						?>
					</label>
					<select class="cp-select cp-select--sm" id="<?php echo esc_attr( $captchapress_select ); ?>"
						name="captchapress[form_styles][<?php echo esc_attr( $captchapress_key ); ?>]">
						<option value="" <?php selected( $captchapress_selected, '' ); ?>>
							<?php
							/* translators: %s: name of the default captcha style. */
							echo esc_html( sprintf( __( 'Default (%s)', 'karina-captcha' ), $captchapress_styles[ $captchapress_default_style ] ) );
							?>
						</option>
						<?php foreach ( $captchapress_styles as $captchapress_value => $captchapress_style_label ) : ?>
							<option value="<?php echo esc_attr( $captchapress_value ); ?>" <?php selected( $captchapress_selected, $captchapress_value ); ?>>
								<?php echo esc_html( $captchapress_style_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<span class="cp-switch">
						<input type="checkbox" role="switch" id="<?php echo esc_attr( $captchapress_switch ); ?>"
							name="captchapress[<?php echo esc_attr( $captchapress_key ); ?>]" value="1" <?php checked( $captchapress_enabled ); ?> />
						<span class="cp-switch__track" aria-hidden="true"></span>
					</span>
				</div>
			</div>
		<?php endforeach; ?>
	</section>
<?php endforeach; ?>
