<?php
/**
 * Settings page shell: side navigation, top bar with the Save button, the
 * status hero, the current tab's cards, the service status strip and the
 * "saved" toast.
 *
 * @var array  $settings Saved settings (Settings::all()).
 * @var array  $tabs     slug => label.
 * @var string $current  Current tab slug.
 * @var bool   $captchapress_saved Whether settings were saved in this request.
 *
 * @package CaptchaPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CaptchaPress\Controllers\AdminController;
use CaptchaPress\Models\ApiClient;
use CaptchaPress\Models\Settings;

/**
 * Inline stroke icon (static, trusted markup).
 *
 * @param string $name Icon name.
 * @param string $cls  Extra class.
 * @return string
 */
$captchapress_icon = static function ( $name, $cls = '' ) {
	$paths = array(
		'general'      => '<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2" fill="currentColor"/><circle cx="15" cy="12" r="2" fill="currentColor"/><circle cx="8" cy="18" r="2" fill="currentColor"/>',
		'style'        => '<path d="M12 3a9 9 0 0 0 0 18c1 0 1.6-.7 1.6-1.6 0-.5-.2-.8-.4-1.1-.3-.3-.4-.7-.4-1.1 0-.9.7-1.6 1.6-1.6H16a5 5 0 0 0 5-5C21 6.6 17 3 12 3Z"/><circle cx="7.5" cy="11.5" r="1"/><circle cx="10.5" cy="7.5" r="1"/><circle cx="15.5" cy="8.5" r="1"/>',
		'integrations' => '<path d="M9 2v6M15 2v6M7 8h10v4a5 5 0 0 1-10 0V8ZM12 17v5"/>',
		'shortcode'    => '<path d="m8 7-5 5 5 5M16 7l5 5-5 5"/>',
		'help'         => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.6 2.6 0 1 1 4.3 2c-1 .8-1.8 1.2-1.8 2.5M12 17h.01"/>',
		'shield'       => '<path d="M12 3 4.5 6v5.5c0 4.6 3.2 8 7.5 9.5 4.3-1.5 7.5-4.9 7.5-9.5V6L12 3Z"/><path d="m9 12 2 2 4-4"/>',
		'bolt'         => '<path d="m13 2-9 12h7l-1 8 9-12h-7l1-8Z"/>',
		'save'         => '<path d="M5 21h14a2 2 0 0 0 2-2V7l-4-4H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2Z"/><path d="M7 3v6h9V3M8 21v-7h8v7"/>',
		'check'        => '<path d="m5 12 4 4L19 6"/>',
		'cloud'        => '<path d="M17.5 19H6a4 4 0 0 1-.5-8A6.5 6.5 0 0 1 18 9.5a4.8 4.8 0 0 1-.5 9.5Z"/><path d="m9 14 2 2 4-4"/>',
		'alert'        => '<path d="M12 3 2 20h20L12 3Z"/><path d="M12 10v4M12 17h.01"/>',
		'chevron'      => '<path d="m15 18-6-6 6-6"/>',
	);
	$body = isset( $paths[ $name ] ) ? $paths[ $name ] : '';
	return '<svg class="cp-icon ' . esc_attr( $cls ) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $body . '</svg>';
};

$captchapress_page_url = admin_url( 'options-general.php?page=' . AdminController::MENU_SLUG );
$captchapress_tab_url  = static function ( $slug ) use ( $captchapress_page_url ) {
	return add_query_arg( 'tab', $slug, $captchapress_page_url );
};

$captchapress_headings = array(
	'general'      => __( 'Connect to karinaco.net and choose how challenges behave.', 'karina-captcha' ),
	'style'        => __( 'Choose how the captcha looks on your site.', 'karina-captcha' ),
	'integrations' => __( 'Turn the captcha on for the forms you want to protect.', 'karina-captcha' ),
	'shortcode'    => __( 'Add the captcha to your own forms.', 'karina-captcha' ),
	'help'         => __( 'How Karina Captcha works, and answers to common questions.', 'karina-captcha' ),
);

// Service state, shared by the hero, the side bar and the status strip.
$captchapress_configured = Settings::is_configured();
$captchapress_status     = ApiClient::status();
if ( null !== $captchapress_status && ( time() - (int) $captchapress_status['time'] ) > DAY_IN_SECONDS ) {
	$captchapress_status = null;
}
if ( ! $captchapress_configured ) {
	$captchapress_state = 'off';
} elseif ( null !== $captchapress_status ) {
	$captchapress_state = 'error';
} else {
	$captchapress_state = 'ok';
}

$captchapress_protected = 0;
foreach ( Settings::integration_keys() as $captchapress_key ) {
	if ( ! empty( $settings[ $captchapress_key ] ) ) {
		++$captchapress_protected;
	}
}
$captchapress_style_short = array(
	Settings::STYLE_SLIDER => _x( 'Slider', 'short captcha style name', 'karina-captcha' ),
	Settings::STYLE_PUZZLE => _x( 'Puzzle', 'short captcha style name', 'karina-captcha' ),
	Settings::STYLE_SHAPES => _x( 'Shapes', 'short captcha style name', 'karina-captcha' ),
	Settings::STYLE_TEXT   => _x( 'Text', 'short captcha style name', 'karina-captcha' ),
);
$captchapress_default_style = Settings::sanitize_style( isset( $settings['style'] ) ? $settings['style'] : '' );

$captchapress_is_form  = ! in_array( $current, array( 'help', 'shortcode' ), true );
$captchapress_main_tag = $captchapress_is_form ? 'form' : 'div';
$captchapress_version  = defined( 'CAPTCHAPRESS_VERSION' ) ? CAPTCHAPRESS_VERSION : '';
?>
<div class="wrap captchapress-wrap">
	<h1 class="screen-reader-text"><?php esc_html_e( 'Karina Captcha Settings', 'karina-captcha' ); ?></h1>
	<?php
	// WordPress moves admin notices (including "Settings saved" errors from
	// Settings::sanitize()) to this marker: above the app, never inside it.
	?>
	<hr class="wp-header-end" />

	<div class="cp-app" data-state="<?php echo esc_attr( $captchapress_state ); ?>">

		<aside class="cp-side">
			<div class="cp-side__brand">
				<span class="cp-side__logo"><?php echo $captchapress_icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
				<span>
					<strong class="cp-side__name">Karina Captcha</strong>
					<span class="cp-side__vendor"><?php esc_html_e( 'Karina', 'karina-captcha' ); ?></span>
				</span>
			</div>

			<nav class="cp-nav" aria-label="<?php esc_attr_e( 'Karina Captcha sections', 'karina-captcha' ); ?>">
				<?php foreach ( $tabs as $captchapress_slug => $captchapress_label ) : ?>
					<a class="cp-nav__item<?php echo $current === $captchapress_slug ? ' is-active' : ''; ?>"
						href="<?php echo esc_url( $captchapress_tab_url( $captchapress_slug ) ); ?>"
						<?php echo $current === $captchapress_slug ? 'aria-current="page"' : ''; ?>>
						<?php echo $captchapress_icon( $captchapress_slug ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
						<span><?php echo esc_html( $captchapress_label ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="cp-side__help">
				<span class="cp-side__help-icon"><?php echo $captchapress_icon( 'help' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
				<strong><?php esc_html_e( 'Need help?', 'karina-captcha' ); ?></strong>
				<p><?php esc_html_e( 'Read the guide and the answers to common questions.', 'karina-captcha' ); ?></p>
				<a href="<?php echo esc_url( $captchapress_tab_url( 'help' ) ); ?>">
					<?php esc_html_e( 'Help center', 'karina-captcha' ); ?>
					<?php echo $captchapress_icon( 'chevron', 'cp-flip' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
				</a>
			</div>

			<div class="cp-side__foot">
				<?php if ( '' !== $captchapress_version ) : ?>
					<span>
						<?php
						/* translators: %s: plugin version number. */
						echo esc_html( sprintf( __( 'Version %s', 'karina-captcha' ), $captchapress_version ) );
						?>
					</span>
				<?php endif; ?>
				<span class="cp-side__state">
					<i class="cp-dot" aria-hidden="true"></i>
					<?php
					if ( 'ok' === $captchapress_state ) {
						esc_html_e( 'All good', 'karina-captcha' );
					} elseif ( 'error' === $captchapress_state ) {
						esc_html_e( 'Needs attention', 'karina-captcha' );
					} else {
						esc_html_e( 'Not connected', 'karina-captcha' );
					}
					?>
				</span>
			</div>
		</aside>

		<<?php echo esc_html( $captchapress_main_tag ); ?> class="cp-main"<?php echo $captchapress_is_form ? ' method="post" action=""' : ''; ?>>
			<?php
			if ( $captchapress_is_form ) {
				wp_nonce_field( AdminController::NONCE_ACT, AdminController::NONCE_NAME );
			}
			?>
			<header class="cp-topbar">
				<div>
					<h2 class="cp-topbar__title"><?php echo esc_html( $tabs[ $current ] ); ?></h2>
					<p class="cp-topbar__sub"><?php echo esc_html( $captchapress_headings[ $current ] ); ?></p>
				</div>
				<?php if ( $captchapress_is_form ) : ?>
					<button type="submit" name="captchapress_submit" value="1" class="cp-btn cp-btn--primary">
						<?php echo $captchapress_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
						<?php esc_html_e( 'Save Changes', 'karina-captcha' ); ?>
					</button>
				<?php endif; ?>
			</header>

			<section class="cp-hero" aria-label="<?php esc_attr_e( 'Overview', 'karina-captcha' ); ?>">
				<span class="cp-hero__glow cp-hero__glow--a" aria-hidden="true"></span>
				<span class="cp-hero__glow cp-hero__glow--b" aria-hidden="true"></span>
				<div class="cp-hero__inner">
					<div class="cp-hero__text">
						<span class="cp-hero__badge">
							<span class="cp-hero__badge-icon"><?php echo $captchapress_icon( 'bolt' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
							<?php esc_html_e( 'Protection status', 'karina-captcha' ); ?>
						</span>
						<h2 class="cp-hero__title"><?php esc_html_e( 'Smart protection for your forms', 'karina-captcha' ); ?></h2>
						<p class="cp-hero__desc">
							<?php
							if ( 'off' === $captchapress_state ) {
								esc_html_e( 'Add your karinaco.net API key on the General tab to start protecting your forms.', 'karina-captcha' );
							} elseif ( 0 === $captchapress_protected ) {
								esc_html_e( 'Connected. Turn on the forms you want to protect on the Integrations tab.', 'karina-captcha' );
							} else {
								esc_html_e( 'Karina Captcha is active: every protected form is checked by the karinaco.net service.', 'karina-captcha' );
							}
							?>
						</p>
					</div>
					<div class="cp-hero__stats">
						<div class="cp-stat">
							<strong class="cp-stat__value" id="captchapress_stat_tokens"<?php echo $captchapress_configured ? ' data-load="1"' : ''; ?>>&ndash;</strong>
							<span class="cp-stat__label"><?php esc_html_e( 'Tokens left', 'karina-captcha' ); ?></span>
						</div>
						<div class="cp-stat">
							<strong class="cp-stat__value"><?php echo esc_html( number_format_i18n( $captchapress_protected ) ); ?></strong>
							<span class="cp-stat__label"><?php esc_html_e( 'Protected forms', 'karina-captcha' ); ?></span>
						</div>
						<div class="cp-stat">
							<strong class="cp-stat__value"><?php echo esc_html( $captchapress_style_short[ $captchapress_default_style ] ); ?></strong>
							<span class="cp-stat__label"><?php esc_html_e( 'Default style', 'karina-captcha' ); ?></span>
						</div>
					</div>
				</div>
			</section>

			<div class="cp-content">
				<?php
				switch ( $current ) {
					case 'help':
						include __DIR__ . '/tab-help.php';
						break;
					case 'shortcode':
						include __DIR__ . '/tab-shortcode.php';
						break;
					case 'integrations':
						include __DIR__ . '/tab-integrations.php';
						break;
					case 'style':
						include __DIR__ . '/tab-style.php';
						break;
					default:
						include __DIR__ . '/tab-general.php';
				}
				?>
			</div>

			<div class="cp-strip cp-strip--<?php echo esc_attr( $captchapress_state ); ?>">
				<span class="cp-strip__icon"><?php echo $captchapress_icon( 'ok' === $captchapress_state ? 'cloud' : 'alert' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
				<div class="cp-strip__text">
					<?php if ( 'ok' === $captchapress_state ) : ?>
						<strong><?php esc_html_e( 'Karina Captcha service is active', 'karina-captcha' ); ?></strong>
						<span><?php esc_html_e( 'No errors from the service in the last 24 hours.', 'karina-captcha' ); ?></span>
					<?php elseif ( 'error' === $captchapress_state ) : ?>
						<strong><?php esc_html_e( 'The service reported a problem', 'karina-captcha' ); ?></strong>
						<span>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: time since the failure (e.g. "5 mins"), 2: error details. */
									__( 'Last API error, %1$s ago: %2$s', 'karina-captcha' ),
									human_time_diff( (int) $captchapress_status['time'] ),
									AdminController::status_message( $captchapress_status )
								)
							);
							?>
						</span>
					<?php else : ?>
						<strong><?php esc_html_e( 'Not connected yet', 'karina-captcha' ); ?></strong>
						<span><?php esc_html_e( 'Until an API key is saved, Karina Captcha does not protect any form.', 'karina-captcha' ); ?></span>
					<?php endif; ?>
				</div>
				<span class="cp-strip__badge">
					<?php
					if ( 'ok' === $captchapress_state ) {
						esc_html_e( 'Working normally', 'karina-captcha' );
					} elseif ( 'error' === $captchapress_state ) {
						esc_html_e( 'Needs attention', 'karina-captcha' );
					} else {
						esc_html_e( 'Inactive', 'karina-captcha' );
					}
					?>
				</span>
			</div>
		</<?php echo esc_html( $captchapress_main_tag ); ?>>

		<?php if ( ! empty( $captchapress_saved ) ) : ?>
			<div class="cp-toast" role="status">
				<span class="cp-toast__icon"><?php echo $captchapress_icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
				<?php esc_html_e( 'Settings saved.', 'karina-captcha' ); ?>
			</div>
		<?php endif; ?>
	</div>
</div>
