<?php
/**
 * General tab: API connection, challenge and advanced settings. The three
 * panels are switched by admin.js; without JavaScript they are all shown.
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

$captchapress_styles    = Settings::available_styles();
$captchapress_api_key   = Settings::api_key();
$captchapress_endpoint  = Settings::api_endpoint();
$captchapress_fail_mode = Settings::fails_open() ? Settings::FAIL_OPEN : Settings::FAIL_CLOSED;
$captchapress_style_now = Settings::sanitize_style( isset( $settings['style'] ) ? $settings['style'] : '' );
$captchapress_panels    = array(
	'connection' => __( 'API connection', 'karina-captcha' ),
	'challenge'  => __( 'Challenge', 'karina-captcha' ),
	'advanced'   => __( 'Advanced', 'karina-captcha' ),
);
?>
<input type="hidden" name="captchapress[_section]" value="<?php echo esc_attr( Settings::SECTION_GENERAL ); ?>" />

<div class="cp-subtabs" role="tablist" aria-label="<?php esc_attr_e( 'General settings sections', 'karina-captcha' ); ?>" hidden>
	<?php foreach ( $captchapress_panels as $captchapress_panel => $captchapress_panel_label ) : ?>
		<button type="button" role="tab" class="cp-subtabs__tab" id="cp-tab-<?php echo esc_attr( $captchapress_panel ); ?>"
			aria-controls="cp-panel-<?php echo esc_attr( $captchapress_panel ); ?>" data-panel="<?php echo esc_attr( $captchapress_panel ); ?>">
			<?php echo esc_html( $captchapress_panel_label ); ?>
		</button>
	<?php endforeach; ?>
</div>

<section class="cp-card cp-panel" id="cp-panel-connection" role="tabpanel" aria-labelledby="cp-tab-connection">
	<div class="cp-card__head">
		<span class="cp-card__icon"><?php echo $captchapress_icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
		<div>
			<h3 class="cp-card__title"><?php esc_html_e( 'Secure connection to karinaco.net', 'karina-captcha' ); ?></h3>
			<p class="cp-card__desc"><?php esc_html_e( 'Challenges are created and answers are checked by the Karina Captcha service on karinaco.net, so your site never holds a solution. Showing a challenge is free; each checked challenge costs 1 token.', 'karina-captcha' ); ?></p>
		</div>
	</div>

	<div class="cp-fields">
		<div class="cp-field">
			<label class="cp-field__label" for="captchapress_api_key"><?php esc_html_e( 'API key', 'karina-captcha' ); ?></label>
			<div class="cp-input-wrap">
				<input type="password" class="cp-input cp-input--ltr" autocomplete="off" spellcheck="false" dir="ltr"
					name="captchapress[api_key]" id="captchapress_api_key"
					value="<?php echo esc_attr( $captchapress_api_key ); ?>" />
				<button type="button" class="cp-input-wrap__btn" data-cp-reveal="captchapress_api_key" aria-pressed="false"
					aria-label="<?php esc_attr_e( 'Show API key', 'karina-captcha' ); ?>" hidden>
					<svg class="cp-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg>
				</button>
			</div>
			<?php if ( '' === $captchapress_api_key ) : ?>
				<p class="cp-field__hint">
					<?php
					printf(
						/* translators: %s: "Sign up at karinaco.net" link. */
						esc_html__( 'No API key yet? %s, then create a key under API tokens. Until a key is saved, Karina Captcha does not protect any form.', 'karina-captcha' ),
						'<a href="' . esc_url( Settings::SIGNUP_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Sign up at karinaco.net', 'karina-captcha' ) . '</a>'
					);
					?>
				</p>
			<?php else : ?>
				<p class="cp-field__hint"><?php esc_html_e( 'The key stays on this server: visitors\' browsers never see it.', 'karina-captcha' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="cp-field">
			<label class="cp-field__label" for="captchapress_api_endpoint"><?php esc_html_e( 'API address', 'karina-captcha' ); ?></label>
			<input type="url" class="cp-input cp-input--ltr" dir="ltr" spellcheck="false"
				name="captchapress[api_endpoint]" id="captchapress_api_endpoint"
				value="<?php echo esc_attr( $captchapress_endpoint ); ?>" />
			<p class="cp-field__hint">
				<?php
				printf(
					/* translators: %s: default API address. */
					esc_html__( 'Leave as %s unless support asks you to change it.', 'karina-captcha' ),
					'<code>' . esc_html( Settings::DEFAULT_ENDPOINT ) . '</code>'
				);
				?>
			</p>
		</div>
	</div>

	<div class="cp-card__actions">
		<button type="button" class="cp-btn cp-btn--outline" id="captchapress_test_api"><?php esc_html_e( 'Test connection', 'karina-captcha' ); ?></button>
		<span class="cp-api-test" id="captchapress_test_result" role="status" aria-live="polite"></span>
	</div>

	<div class="cp-row cp-row--stacked">
		<div class="cp-row__text">
			<h4 class="cp-row__title" id="captchapress_fail_mode_title"><?php esc_html_e( 'When the service is unavailable', 'karina-captcha' ); ?></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Applies when the service cannot be reached, the API key is rejected or your tokens are used up. Accepting keeps you (and your customers) from being locked out of the login form; rejecting keeps bots out at the cost of blocking everyone.', 'karina-captcha' ); ?></p>
		</div>
		<div class="cp-choices cp-choices--2" role="radiogroup" aria-labelledby="captchapress_fail_mode_title">
			<label class="cp-choice">
				<input type="radio" name="captchapress[fail_mode]" value="<?php echo esc_attr( Settings::FAIL_OPEN ); ?>" <?php checked( $captchapress_fail_mode, Settings::FAIL_OPEN ); ?> />
				<span class="cp-choice__body"><?php esc_html_e( 'Accept submissions without a captcha (recommended)', 'karina-captcha' ); ?></span>
			</label>
			<label class="cp-choice">
				<input type="radio" name="captchapress[fail_mode]" value="<?php echo esc_attr( Settings::FAIL_CLOSED ); ?>" <?php checked( $captchapress_fail_mode, Settings::FAIL_CLOSED ); ?> />
				<span class="cp-choice__body"><?php esc_html_e( 'Reject submissions until the service is back', 'karina-captcha' ); ?></span>
			</label>
		</div>
	</div>
</section>

<section class="cp-card cp-panel" id="cp-panel-challenge" role="tabpanel" aria-labelledby="cp-tab-challenge">
	<div class="cp-card__head">
		<span class="cp-card__icon"><?php echo $captchapress_icon( 'bolt' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
		<div>
			<h3 class="cp-card__title"><?php esc_html_e( 'Challenge', 'karina-captcha' ); ?></h3>
			<p class="cp-card__desc"><?php esc_html_e( 'What visitors solve, and for how long it stays valid.', 'karina-captcha' ); ?></p>
		</div>
	</div>

	<div class="cp-row cp-row--stacked">
		<div class="cp-row__text">
			<h4 class="cp-row__title" id="captchapress_style_title"><?php esc_html_e( 'Active captcha style', 'karina-captcha' ); ?></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Choose the captcha variant served by default. You can give individual forms a different style on the Integrations tab.', 'karina-captcha' ); ?></p>
		</div>
		<div class="cp-choices cp-choices--4" role="radiogroup" aria-labelledby="captchapress_style_title">
			<?php foreach ( $captchapress_styles as $captchapress_value => $captchapress_label ) : ?>
				<label class="cp-choice">
					<input type="radio" name="captchapress[style]" value="<?php echo esc_attr( $captchapress_value ); ?>" <?php checked( $captchapress_style_now, $captchapress_value ); ?> />
					<span class="cp-choice__body"><?php echo esc_html( $captchapress_label ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
	</div>

	<div class="cp-row">
		<div class="cp-row__text">
			<h4 class="cp-row__title"><label for="captchapress_token_lifetime"><?php esc_html_e( 'Token lifetime', 'karina-captcha' ); ?></label></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'How long a single captcha challenge stays valid. Default: 120 seconds.', 'karina-captcha' ); ?></p>
		</div>
		<div class="cp-unit">
			<input type="number" class="cp-input cp-input--num" min="30" max="1800" step="10"
				name="captchapress[token_lifetime]" id="captchapress_token_lifetime"
				value="<?php echo esc_attr( (int) $settings['token_lifetime'] ); ?>" />
			<span class="cp-unit__label"><?php esc_html_e( 'seconds', 'karina-captcha' ); ?></span>
		</div>
	</div>
</section>

<section class="cp-card cp-panel" id="cp-panel-advanced" role="tabpanel" aria-labelledby="cp-tab-advanced">
	<div class="cp-card__head">
		<span class="cp-card__icon"><?php echo $captchapress_icon( 'general' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
		<div>
			<h3 class="cp-card__title"><?php esc_html_e( 'Advanced', 'karina-captcha' ); ?></h3>
			<p class="cp-card__desc"><?php esc_html_e( 'Fine-tune timeouts and abuse limits.', 'karina-captcha' ); ?></p>
		</div>
	</div>

	<div class="cp-row">
		<div class="cp-row__text">
			<h4 class="cp-row__title"><label for="captchapress_api_timeout"><?php esc_html_e( 'API timeout', 'karina-captcha' ); ?></label></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'How long to wait for the service before treating it as unavailable. Default: 5 seconds.', 'karina-captcha' ); ?></p>
		</div>
		<div class="cp-unit">
			<input type="number" class="cp-input cp-input--num" min="1" max="30" step="1"
				name="captchapress[api_timeout]" id="captchapress_api_timeout"
				value="<?php echo esc_attr( (int) $settings['api_timeout'] ); ?>" />
			<span class="cp-unit__label"><?php esc_html_e( 'seconds', 'karina-captcha' ); ?></span>
		</div>
	</div>

	<div class="cp-row">
		<div class="cp-row__text">
			<h4 class="cp-row__title"><?php esc_html_e( 'Refresh rate limit', 'karina-captcha' ); ?></h4>
			<p class="cp-row__desc"><?php esc_html_e( 'Maximum number of captcha challenge reloads allowed from a single IP address within the time window. This stops the refresh endpoint from being farmed by bots. Default: 20 requests per 60 seconds. Set either field to 0 to disable the limit (not recommended). Raise the limit for sites where many visitors share one IP (large offices, some mobile networks).', 'karina-captcha' ); ?></p>
		</div>
		<div class="cp-rate">
			<label class="cp-unit">
				<input type="number" class="cp-input cp-input--num" min="0" max="1000" step="1"
					name="captchapress[refresh_rate_max]" id="captchapress_refresh_rate_max"
					value="<?php echo esc_attr( (int) $settings['refresh_rate_max'] ); ?>" />
				<span class="cp-unit__label"><?php esc_html_e( 'requests', 'karina-captcha' ); ?></span>
			</label>
			<label class="cp-unit">
				<span class="cp-unit__label"><?php esc_html_e( 'per', 'karina-captcha' ); ?></span>
				<input type="number" class="cp-input cp-input--num" min="0" max="3600" step="1"
					name="captchapress[refresh_rate_window]" id="captchapress_refresh_rate_window"
					value="<?php echo esc_attr( (int) $settings['refresh_rate_window'] ); ?>" />
				<span class="cp-unit__label"><?php esc_html_e( 'seconds', 'karina-captcha' ); ?></span>
			</label>
		</div>
	</div>
</section>
