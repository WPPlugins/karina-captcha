<?php
/**
 * Style tab: widget appearance (color mode, robot icon, brand link) and the
 * optional bundled web font with where it loads.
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

$captchapress_fonts          = Settings::available_fonts();
$captchapress_current_font   = isset( $settings['font'] ) ? $settings['font'] : '';
$captchapress_current_family = Settings::font_family( $captchapress_current_font );
$captchapress_robot_icons    = Settings::available_robot_icons();
$captchapress_current_icon   = isset( $settings['robot_icon'] ) ? $settings['robot_icon'] : 'robot.png';
$captchapress_color_modes    = Settings::available_color_modes();
$captchapress_current_mode   = isset( $settings['color_mode'] ) ? $settings['color_mode'] : 'light';
?>
<input type="hidden" name="captchapress[_section]" value="<?php echo esc_attr( Settings::SECTION_STYLE ); ?>" />

<section class="cp-card">
	<div class="cp-card__head">
		<span class="cp-card__icon"><?php echo $captchapress_icon( 'style' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
		<div>
			<h3 class="cp-card__title"><?php esc_html_e( 'Widget appearance', 'karina-captcha' ); ?></h3>
			<p class="cp-card__desc"><?php esc_html_e( 'Colors, icon and branding of the captcha box.', 'karina-captcha' ); ?></p>
		</div>
	</div>

	<div class="cp-row">
		<div class="cp-row__text">
			<h4 class="cp-row__title" id="captchapress_color_mode_title"><?php esc_html_e( 'Color mode', 'karina-captcha' ); ?></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Light or dark appearance for the captcha widget. "Auto" follows each visitor\'s device setting.', 'karina-captcha' ); ?></p>
		</div>
		<div class="cp-segment" role="radiogroup" aria-labelledby="captchapress_color_mode_title">
			<?php foreach ( $captchapress_color_modes as $captchapress_value => $captchapress_label ) : ?>
				<label class="cp-segment__item">
					<input type="radio" name="captchapress[color_mode]" value="<?php echo esc_attr( $captchapress_value ); ?>" <?php checked( $captchapress_current_mode, $captchapress_value ); ?> />
					<span><?php echo esc_html( $captchapress_label ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
	</div>

	<div class="cp-row cp-row--stacked">
		<div class="cp-row__text">
			<h4 class="cp-row__title" id="captchapress_robot_title"><?php esc_html_e( 'Robot icon', 'karina-captcha' ); ?></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Click an icon to use it inside the "I am not a robot" box.', 'karina-captcha' ); ?></p>
		</div>
		<div class="cp-robots" role="radiogroup" aria-labelledby="captchapress_robot_title">
			<?php foreach ( $captchapress_robot_icons as $captchapress_file => $captchapress_label ) : ?>
				<label class="cp-robot" title="<?php echo esc_attr( $captchapress_label ); ?>">
					<input type="radio" name="captchapress[robot_icon]" value="<?php echo esc_attr( $captchapress_file ); ?>" <?php checked( $captchapress_current_icon, $captchapress_file ); ?> />
					<img src="<?php echo esc_url( Settings::robot_icon_url( $captchapress_file ) ); ?>" alt="<?php echo esc_attr( $captchapress_label ); ?>" width="44" height="44" loading="lazy" />
				</label>
			<?php endforeach; ?>
		</div>
	</div>

	<div class="cp-row">
		<div class="cp-row__text">
			<h4 class="cp-row__title"><label for="captchapress_brand_link"><?php esc_html_e( 'Link the Karina Captcha label to the product page', 'karina-captcha' ); ?></label></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Off by default: the small "Karina Captcha" label on the captcha is plain text. When checked, it links to karinaco.net.', 'karina-captcha' ); ?></p>
		</div>
		<span class="cp-switch">
			<input type="checkbox" role="switch" name="captchapress[brand_link]" id="captchapress_brand_link" value="1" <?php checked( ! empty( $settings['brand_link'] ) ); ?> />
			<span class="cp-switch__track" aria-hidden="true"></span>
		</span>
	</div>
</section>

<section class="cp-card">
	<div class="cp-card__head">
		<span class="cp-card__icon"><span class="cp-card__glyph" aria-hidden="true">Aa</span></span>
		<div>
			<h3 class="cp-card__title"><?php esc_html_e( 'Font', 'karina-captcha' ); ?></h3>
			<p class="cp-card__desc"><?php esc_html_e( 'Choose a bundled web font to apply across your site. Select "None" to keep your theme font.', 'karina-captcha' ); ?></p>
		</div>
	</div>

	<div class="cp-row cp-row--stacked">
		<div class="cp-row__text">
			<h4 class="cp-row__title"><label for="captchapress_font"><?php esc_html_e( 'Font', 'karina-captcha' ); ?></label></h4>
		</div>
		<div class="cp-font">
			<select class="cp-select" name="captchapress[font]" id="captchapress_font">
				<?php foreach ( $captchapress_fonts as $captchapress_value => $captchapress_label ) : ?>
					<option value="<?php echo esc_attr( $captchapress_value ); ?>"
						data-family="<?php echo esc_attr( Settings::font_family( $captchapress_value ) ); ?>"
						<?php selected( $captchapress_current_font, $captchapress_value ); ?>>
						<?php echo esc_html( $captchapress_label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<div id="captchapress_font_preview" class="cp-font__preview"
				<?php echo $captchapress_current_family ? 'style="font-family:\'' . esc_attr( $captchapress_current_family ) . '\',sans-serif;"' : ''; ?>>
				<span dir="rtl"><?php echo esc_html_x( 'Hello World - Karina Captcha 1234567890', 'font preview sample (right-to-left)', 'karina-captcha' ); ?></span>
				<span dir="ltr"><?php echo esc_html_x( 'The quick brown fox 1234567890', 'font preview sample (left-to-right)', 'karina-captcha' ); ?></span>
			</div>
		</div>
	</div>

	<div class="cp-row">
		<div class="cp-row__text">
			<h4 class="cp-row__title"><label for="captchapress_font_frontend"><?php esc_html_e( 'Front-end pages', 'karina-captcha' ); ?></label></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Load and apply the selected font on your site\'s pages.', 'karina-captcha' ); ?></p>
		</div>
		<span class="cp-switch">
			<input type="checkbox" role="switch" name="captchapress[font_frontend]" id="captchapress_font_frontend" value="1" <?php checked( ! empty( $settings['font_frontend'] ) ); ?> />
			<span class="cp-switch__track" aria-hidden="true"></span>
		</span>
	</div>

	<div class="cp-row">
		<div class="cp-row__text">
			<h4 class="cp-row__title"><label for="captchapress_font_login"><?php esc_html_e( 'Login pages (wp-login.php)', 'karina-captcha' ); ?></label></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Load and apply the selected font on the login, registration and password pages.', 'karina-captcha' ); ?></p>
		</div>
		<span class="cp-switch">
			<input type="checkbox" role="switch" name="captchapress[font_login]" id="captchapress_font_login" value="1" <?php checked( ! empty( $settings['font_login'] ) ); ?> />
			<span class="cp-switch__track" aria-hidden="true"></span>
		</span>
	</div>
</section>
