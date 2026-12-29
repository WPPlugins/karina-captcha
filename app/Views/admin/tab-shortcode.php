<?php
/**
 * Shortcode reference tab.
 *
 * @package CaptchaPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="cp-card cp-prose">
	<h2><?php esc_html_e( 'Shortcode reference', 'karina-captcha' ); ?></h2>

	<p><?php esc_html_e( 'Drop the captcha into any page, post or widget area with the following shortcode:', 'karina-captcha' ); ?></p>
	<p><code>[karina_captcha]</code></p>

	<p><?php esc_html_e( 'You can override the active style per-instance with the style attribute:', 'karina-captcha' ); ?></p>
	<ul>
		<li><code>[karina_captcha style="slider"]</code></li>
		<li><code>[karina_captcha style="puzzle"]</code></li>
		<li><code>[karina_captcha style="shapes"]</code></li>
		<li><code>[karina_captcha style="text"]</code></li>
	</ul>

	<p><?php esc_html_e( 'For backwards compatibility, the older tag [captchapress] also works.', 'karina-captcha' ); ?></p>

	<h3><?php esc_html_e( 'Placing the captcha in a custom form', 'karina-captcha' ); ?></h3>
	<p>
		<?php esc_html_e( 'Place the shortcode anywhere inside your <form> markup. The plugin renders the interactive widget plus hidden fields (token, answer, trajectory, honeypot and a guard marker). On submit, validate the request server-side as follows:', 'karina-captcha' ); ?>
	</p>
	<pre><code>$ok = \CaptchaPress\Controllers\CaptchaController::verify_request();
if ( is_wp_error( $ok ) ) {
    // reject submission
}</code></pre>

	<h3><?php esc_html_e( 'How custom forms are protected', 'karina-captcha' ); ?></h3>
	<p>
		<?php esc_html_e( 'The widget emits a hidden guard field. If a submission carries that guard but a missing, blank or invalid token, the plugin blocks it automatically (HTTP 403) — so a bot cannot bypass the captcha simply by clearing the token field.', 'karina-captcha' ); ?>
	</p>
	<p>
		<strong><?php esc_html_e( 'Important:', 'karina-captcha' ); ?></strong>
		<?php esc_html_e( 'a bot that strips the entire widget markup (including the guard) from its POST is indistinguishable from a legitimate submission to a form that never had a captcha, so the automatic gate cannot catch that case on its own. For custom forms, always do ONE of the following:', 'karina-captcha' ); ?>
	</p>
	<ol>
		<li><?php esc_html_e( 'Call verify_request() in your own form handler (shown above) — the most reliable option; or', 'karina-captcha' ); ?></li>
		<li>
			<?php esc_html_e( 'Force the global gate to require a valid captcha for your form\'s submission by returning true from the captchapress_require_captcha filter for that request:', 'karina-captcha' ); ?>
			<pre><code>add_filter( 'captchapress_require_captcha', function ( $require ) {
    // Inspect $_POST / $_SERVER to detect YOUR form's submit, then:
    if ( isset( $_POST['my_custom_form_action'] ) ) {
        return true; // now a token-less POST to this form is blocked
    }
    return $require;
} );</code></pre>
		</li>
	</ol>
</section>
