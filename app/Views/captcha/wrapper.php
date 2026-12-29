<?php
/**
 * Captcha widget wrapper: prompt box, an empty stage, honeypot, hidden fields.
 *
 * The stage is filled by the front-end script with a challenge fetched from
 * the CaptchaPress API (through this site) when the visitor starts using the
 * form, so rendering a page never calls the API.
 *
 * @var string $style       Style slug (slider|puzzle|shapes|text).
 * @var string $token       Challenge token ('' until the browser fetches one).
 * @var string $ajax_nonce  Nonce for refresh AJAX.
 * @var array  $captchapress_meta     Widget metadata from CaptchaController::render():
 *                          context, issued, ttl, lazy, prevalidate, error.
 *
 * @package CaptchaPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$captchapress_wrapper_id = 'cp-' . wp_generate_password( 8, false, false );

// Style options: the chosen robot icon and the light/dark color mode. The
// theme class is applied to BOTH top-level boxes (the "I'm not a robot" prompt
// and the widget) because they are siblings, not nested.
$captchapress_color_mode  = \CaptchaPress\Models\Settings::get( 'color_mode', 'light' );
$captchapress_theme_class = 'captchapress-theme-' . preg_replace( '/[^a-z]/', '', (string) $captchapress_color_mode );
$captchapress_robot_url   = \CaptchaPress\Models\Settings::robot_icon_url( \CaptchaPress\Models\Settings::get( 'robot_icon', 'robot.png' ) );

// Trademark label ("CaptchaPress"), shown small in the corner of the captcha --
// under the robot icon in the "I am not a robot" box, or in the footer of the
// text captcha (which has no such box). The name is a trademark, so it is
// deliberately NOT translated; only its tooltip is.
// The label is a link only when the site owner opts in ("Link the CaptchaPress
// label", Style tab) -- no credit link on the public site by default.
$captchapress_brand_url = '';
if ( ! empty( \CaptchaPress\Models\Settings::get( 'brand_link', 0 ) ) ) {
	$captchapress_brand_url = (string) apply_filters( 'captchapress_brand_url', 'https://karinaco.net/' );
}
/**
 * Filter the brand label shown on the widget (default "CaptchaPress"),
 * e.g. for a white-label customer. An empty value falls back to the default.
 *
 * @param string $name Brand label.
 */
$captchapress_brand_name = trim( (string) apply_filters( 'captchapress_brand_name', 'Karina Captcha' ) );
if ( '' === $captchapress_brand_name ) {
	$captchapress_brand_name = 'Karina Captcha';
}
/**
 * Filter the brand tooltip (default "Protected by CaptchaPress").
 *
 * @param string $title Tooltip text.
 * @param string $name  Brand label after the captchapress_brand_name filter.
 */
$captchapress_brand_title = (string) apply_filters( 'captchapress_brand_title', __( 'Protected by Karina Captcha', 'karina-captcha' ), $captchapress_brand_name );
// Persian/Arabic labels need right-to-left layout and the page's own font.
$captchapress_brand_rtl   = (bool) preg_match( '/\p{Arabic}/u', $captchapress_brand_name );
$captchapress_brand_attrs = $captchapress_brand_rtl ? ' captchapress-brand--rtl" dir="rtl' : '" dir="ltr';
$captchapress_brand_inner = '<svg class="captchapress-brand__logo" viewBox="0 0 24 24" width="9" height="9" aria-hidden="true" focusable="false">'
	. '<path fill="currentColor" fill-rule="evenodd" d="M12 2 4 5v6c0 5 3.4 8.5 8 11 4.6-2.5 8-6 8-11V5l-8-3Zm-1.2 13.6-3.4-3.4 1.4-1.4 2 2 4.6-4.6 1.4 1.4-6 6Z"/>'
	. '</svg><span class="captchapress-brand__name">' . esc_html( $captchapress_brand_name ) . '</span>';
if ( '' !== $captchapress_brand_url ) {
	$captchapress_brand_html = '<a class="captchapress-brand' . $captchapress_brand_attrs . '" href="' . esc_url( $captchapress_brand_url ) . '" target="_blank" rel="noopener noreferrer nofollow" title="' . esc_attr( $captchapress_brand_title ) . '">' . $captchapress_brand_inner . '</a>';
} else {
	$captchapress_brand_html = '<span class="captchapress-brand' . $captchapress_brand_attrs . '" title="' . esc_attr( $captchapress_brand_title ) . '">' . $captchapress_brand_inner . '</span>';
}

$captchapress_meta = isset( $captchapress_meta ) && is_array( $captchapress_meta ) ? $captchapress_meta : array();
$captchapress_meta = array_merge(
	array(
		'context'     => '',
		'issued'      => time(),
		'ttl'         => 120,
		'lazy'        => false,
		'prevalidate' => false,
		'error'       => '',
	),
	$captchapress_meta
);

if ( 'text' !== $style ) {
    ?>
        <div class="captchapress-imnotrobot <?php echo esc_attr( $captchapress_theme_class ); ?>">
            <div class="inner-box">
                <div class="d-flex">
                    <div class="cp-checkbox"><div class="empty"></div></div>
                    <div class="cp-message"><?php esc_html_e( 'I am not a robot', 'karina-captcha' ); ?></div>
                </div>
                <div class="cp-side">
                    <div class="cp-icon" style="background-image:url('<?php echo esc_url( $captchapress_robot_url ); ?>');"></div>
                    <?php echo $captchapress_brand_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts. ?>
                </div>
            </div>
        </div>
    <?php
}
?>
<div class="captchapress-widget captchapress-widget-<?php echo esc_attr( $style ); ?> <?php echo esc_attr( $captchapress_theme_class ); ?>"
	id="<?php echo esc_attr( $captchapress_wrapper_id ); ?>"
	data-style="<?php echo esc_attr( $style ); ?>"
	data-token="<?php echo esc_attr( $token ); ?>"
	data-nonce="<?php echo esc_attr( $ajax_nonce ); ?>"
	data-public="{}"
	data-context="<?php echo esc_attr( $captchapress_meta['context'] ); ?>"
	data-issued="<?php echo esc_attr( (int) $captchapress_meta['issued'] ); ?>"
	data-ttl="<?php echo esc_attr( (int) $captchapress_meta['ttl'] ); ?>"
	<?php if ( ! empty( $captchapress_meta['lazy'] ) ) : ?>data-fresh="lazy"<?php endif; ?>
	<?php if ( ! empty( $captchapress_meta['prevalidate'] ) ) : ?>data-prevalidate="1"<?php endif; ?>>

	<div class="captchapress-stage">
		<?php /* Filled with the challenge the browser fetches on first use. */ ?>
		<div class="captchapress-loading" aria-hidden="true"><span class="captchapress-loading__dot"></span><span class="captchapress-loading__dot"></span><span class="captchapress-loading__dot"></span></div>
	</div>

	<div class="captchapress-footer">
		<div class="captchapress-status" aria-live="polite"></div>
		<?php if ( 'text' === $style ) : ?>
			<?php echo $captchapress_brand_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts. ?>
		<?php endif; ?>
		<button type="button" class="captchapress-reload"
			title="<?php esc_attr_e( 'Reload captcha', 'karina-captcha' ); ?>"
			aria-label="<?php esc_attr_e( 'Reload captcha', 'karina-captcha' ); ?>">
			<svg class="captchapress-reload-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
				<path fill="currentColor" d="M17.65 6.35A7.95 7.95 0 0 0 12 4a8 8 0 1 0 7.74 10h-2.08A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35Z"/>
			</svg>
		</button>
	</div>

	<input type="hidden" name="captchapress_token" class="captchapress-token-field" value="<?php echo esc_attr( $token ); ?>" />
	<input type="hidden" name="captchapress_answer" class="captchapress-answer-field" value="" />
	<input type="hidden" name="captchapress_trajectory" class="captchapress-trajectory-field" value="" />
	<?php /* Presence marker: tells the global gate a captcha widget was on this
	         form, so a POST that drops/blanks the token fails CLOSED instead of
	         slipping through unchecked (see IntegrationController::global_gate). */ ?>
	<input type="hidden" name="captchapress_guard" class="captchapress-guard-field" value="1" />

	<div class="captchapress-hp" aria-hidden="true">
		<label>
			<?php esc_html_e( 'Leave this field empty', 'karina-captcha' ); ?>
			<input type="text" name="captchapress_hp" value="" tabindex="-1" autocomplete="off" />
		</label>
	</div>
</div>
<?php
// Inline error slot, directly beneath the captcha. Filled by the front-end
// script (pre-submit validation) or, after a no-JS failed submission, by the
// server (the comment form fallback redirects back here with a notice).
?>
<div class="captchapress-error <?php echo esc_attr( $captchapress_theme_class ); ?>" role="alert" aria-live="assertive"<?php echo '' === (string) $captchapress_meta['error'] ? ' hidden' : ' data-server="1"'; ?>><?php echo esc_html( (string) $captchapress_meta['error'] ); ?></div>
