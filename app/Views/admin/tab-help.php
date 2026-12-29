<?php
/**
 * Help / documentation tab.
 *
 * @package CaptchaPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="cp-card cp-prose">
	<h2><?php esc_html_e( 'Getting started', 'karina-captcha' ); ?></h2>
	<ol>
		<li><?php esc_html_e( 'Sign up at karinaco.net, create an API key and paste it on the General tab. Until a key is saved, no form is protected.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Choose a captcha style on the General tab.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Toggle the integrations you want under the Integrations tab.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Optionally pick a different captcha style for each form on the Integrations tab (for example Puzzle on the login form and Slider on comments).', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'For custom HTML forms, drop the [karina_captcha] shortcode anywhere inside your <form> tag.', 'karina-captcha' ); ?></li>
	</ol>

	<h2><?php esc_html_e( 'Captcha styles', 'karina-captcha' ); ?></h2>
	<dl>
		<dt><strong><?php esc_html_e( 'Drag-and-Drop Slider', 'karina-captcha' ); ?></strong></dt>
		<dd><?php esc_html_e( 'Visitor drags a handle along a track to a randomly placed target.', 'karina-captcha' ); ?></dd>

		<dt><strong><?php esc_html_e( 'Puzzle Piece Slider', 'karina-captcha' ); ?></strong></dt>
		<dd><?php esc_html_e( 'Visitor slides a missing puzzle piece into its randomly placed slot.', 'karina-captcha' ); ?></dd>

		<dt><strong><?php esc_html_e( 'Color-Matching Shapes', 'karina-captcha' ); ?></strong></dt>
		<dd><?php esc_html_e( 'Visitor clicks every shape matching the requested color.', 'karina-captcha' ); ?></dd>

		<dt><strong><?php esc_html_e( 'Classic Text Captcha', 'karina-captcha' ); ?></strong></dt>
		<dd><?php esc_html_e( 'Visitor types the distorted alphanumeric characters shown.', 'karina-captcha' ); ?></dd>
	</dl>

	<h2><?php esc_html_e( 'Security model', 'karina-captcha' ); ?></h2>
	<ul>
		<li><?php esc_html_e( 'Challenges are created and answers are checked by the Karina Captcha service on karinaco.net. The solution never reaches your site or the visitor\'s browser as data.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Each challenge has a single-use token (default 2 minute lifetime) that belongs to your API key only.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Mouse trajectory is recorded and validated: bots that snap directly to the target are rejected.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'A CSS-hidden honeypot field traps blind form fillers before any token is spent.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Your API key stays on your server: the visitor\'s browser talks only to your site.', 'karina-captcha' ); ?></li>
	</ul>

	<h2><?php esc_html_e( 'Tokens', 'karina-captcha' ); ?></h2>
	<ul>
		<li><?php esc_html_e( 'Showing a challenge is free. Each checked challenge costs 1 token, whether the answer is right or wrong; checking it again before the form is submitted is free.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Empty answers, filled honeypots and unknown or expired challenges are rejected without spending a token.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'If the service is unreachable or your tokens run out, the General tab decides whether forms accept submissions meanwhile.', 'karina-captcha' ); ?></li>
	</ul>

	<h2><?php esc_html_e( 'Comment forms and page caching', 'karina-captcha' ); ?></h2>
	<ul>
		<li><?php esc_html_e( 'On the comment form the captcha appears directly above the submit button. The answer is checked before the comment is posted; a wrong, empty or expired answer is shown beneath the captcha together with a new challenge.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'Each visitor\'s browser loads its own challenge when they start using the form, so cached pages (LiteSpeed Cache, WP Rocket ...) never serve an expired captcha, and page views never call the service.', 'karina-captcha' ); ?></li>
		<li><?php esc_html_e( 'wpDiscuz: turn on the wpDiscuz integration to protect its comment and reply forms.', 'karina-captcha' ); ?></li>
	</ul>

	<h2><?php esc_html_e( 'Per-form captcha style', 'karina-captcha' ); ?></h2>
	<p><?php esc_html_e( 'Every form on the Integrations tab has its own style menu. Developers can go further — for example a different style for one specific Contact Form 7, Gravity Forms or WPForms form — with the captchapress_form_style filter:', 'karina-captcha' ); ?></p>
	<pre><code>add_filter( 'captchapress_form_style', function ( $style, $context, $form_id ) {
    // $context: wp_login, wp_register, wp_lost_password, wp_comment,
    //           wc_login, wc_register, wc_checkout, wc_lost_password,
    //           contact_form_7, gravity_forms, wpforms, digits, wpdiscuz
    if ( 'wpforms' === $context &amp;&amp; 42 === (int) $form_id ) {
        return 'text'; // slider | puzzle | shapes | text
    }
    return $style;
}, 10, 3 );</code></pre>

	<h2><?php esc_html_e( 'Programmatic verification', 'karina-captcha' ); ?></h2>
	<p><?php esc_html_e( 'In your own form handler, verify the captcha with:', 'karina-captcha' ); ?></p>
	<pre><code>$result = \CaptchaPress\Controllers\CaptchaController::verify_request();
if ( is_wp_error( $result ) ) {
    wp_die( esc_html( $result->get_error_message() ) );
}</code></pre>
</section>
