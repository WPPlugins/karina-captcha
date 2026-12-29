<?php
/**
 * Admin settings page controller.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Controllers;

use CaptchaPress\Models\ApiClient;
use CaptchaPress\Models\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminController {

	const MENU_SLUG  = 'karina-captcha';
	const NONCE_NAME = 'captchapress_settings_nonce';
	const NONCE_ACT  = 'captchapress_save_settings';

	/** admin-ajax action of the "Test connection" button. */
	const AJAX_TEST = 'captchapress_test_api';

	/**
	 * Whether settings were saved in this request (shows the toast).
	 *
	 * @var bool
	 */
	private static $saved = false;

	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'wp_ajax_' . self::AJAX_TEST, array( $this, 'ajax_test' ) );
		add_filter( 'plugin_action_links_' . CAPTCHAPRESS_BASENAME, array( $this, 'action_links' ) );
	}

	public function register_menu() {
		add_options_page(
			__( 'Karina Captcha Settings', 'karina-captcha' ),
			__( 'Karina Captcha', 'karina-captcha' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	public function enqueue( $hook ) {
		if ( 'settings_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		// Version with the file's mtime so a CSS/JS update busts the browser cache
		// immediately (a static version string would serve a stale stylesheet and
		// leave the new markup unstyled).
		$css_path = CAPTCHAPRESS_DIR . 'assets/css/admin.css';
		$js_path  = CAPTCHAPRESS_DIR . 'assets/js/admin.js';
		$css_ver  = file_exists( $css_path ) ? CAPTCHAPRESS_VERSION . '.' . filemtime( $css_path ) : CAPTCHAPRESS_VERSION;
		$js_ver   = file_exists( $js_path ) ? CAPTCHAPRESS_VERSION . '.' . filemtime( $js_path ) : CAPTCHAPRESS_VERSION;

		// Settings-screen typeface: Yekan Bakh when its folder ships with this
		// copy (karinaco.net builds), otherwise the bundled Vazirmatn (the
		// admin.css font stack lists both; Vazirmatn is enqueued below).
		$deps = array();
		if ( file_exists( CAPTCHAPRESS_DIR . 'assets/fonts/yekanbakh/yekanbakh.css' ) ) {
			wp_enqueue_style( 'captchapress-admin-font', CAPTCHAPRESS_URL . 'assets/fonts/yekanbakh/yekanbakh.css', array(), CAPTCHAPRESS_VERSION );
			$deps[] = 'captchapress-admin-font';
		}

		wp_enqueue_style(
			'captchapress-admin',
			CAPTCHAPRESS_URL . 'assets/css/admin.css',
			$deps,
			$css_ver
		);
		wp_enqueue_script(
			'captchapress-admin',
			CAPTCHAPRESS_URL . 'assets/js/admin.js',
			array(),
			$js_ver,
			true
		);
		wp_localize_script(
			'captchapress-admin',
			'CaptchaPressAdmin',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'action'     => self::AJAX_TEST,
				'nonce'      => wp_create_nonce( self::AJAX_TEST ),
				'configured' => Settings::is_configured(),
				'i18n'       => array(
					'testing' => __( 'Testing…', 'karina-captcha' ),
					'failed'  => __( 'The test could not be completed. Check your connection and try again.', 'karina-captcha' ),
					'show'    => __( 'Show API key', 'karina-captcha' ),
					'hide'    => __( 'Hide API key', 'karina-captcha' ),
				),
			)
		);

		// Load every bundled font stylesheet so the Style tab's live preview can
		// switch between them. These only register @font-face rules; the actual
		// woff2 files are fetched lazily by the browser when a family is rendered.
		foreach ( Settings::available_fonts() as $slug => $label ) {
			if ( '' === $slug ) {
				continue;
			}
			wp_enqueue_style(
				'captchapress-font-' . $slug,
				CAPTCHAPRESS_URL . 'assets/fonts/persian-fonts/' . $slug . '/style.css',
				array(),
				CAPTCHAPRESS_VERSION
			);
		}
	}

	public function action_links( $links ) {
		$url   = admin_url( 'options-general.php?page=' . self::MENU_SLUG );
		$links = array_merge(
			array( '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'karina-captcha' ) . '</a>' ),
			$links
		);
		$links = array_merge(
			array( '<a href="' . esc_url( add_query_arg( 'tab', 'help', $url ) ) . '">' . esc_html__( 'Docs', 'karina-captcha' ) . '</a>' ),
			$links
		);
		return $links;
	}

	public function maybe_save() {
		if ( ! isset( $_POST['captchapress_submit'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'karina-captcha' ) );
		}
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACT ) ) {
			wp_die( esc_html__( 'Security check failed.', 'karina-captcha' ) );
		}

		$raw = isset( $_POST['captchapress'] ) && is_array( $_POST['captchapress'] )
			? map_deep( wp_unslash( $_POST['captchapress'] ), 'sanitize_text_field' ) // Each key is then validated in Settings::sanitize().
			: array();

		$before = array( Settings::api_key(), Settings::api_endpoint() );
		Settings::save( $raw );

		// A new key or address: the last recorded error belongs to the old one.
		if ( array( Settings::api_key(), Settings::api_endpoint() ) !== $before ) {
			ApiClient::clear_status();
		}

		// Confirmed by the toast on the settings screen (render()); validation
		// problems still arrive as regular settings errors from sanitize().
		self::$saved = true;
	}

	/**
	 * "Test connection": fetch a (free) challenge with the key and address
	 * currently typed in the form, saved or not -- or, with `saved=1`, with the
	 * saved ones (the overview's "Tokens left" figure).
	 */
	public function ajax_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'karina-captcha' ) ), 403 );
		}
		check_ajax_referer( self::AJAX_TEST, 'nonce' );

		if ( ! empty( $_POST['saved'] ) ) {
			$key      = Settings::api_key();
			$endpoint = Settings::api_endpoint();
		} else {
			$key      = isset( $_POST['key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['key'] ) ) ) : '';
			$endpoint = isset( $_POST['endpoint'] ) ? Settings::sanitize_endpoint( sanitize_text_field( wp_unslash( $_POST['endpoint'] ) ) ) : '';
		}

		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Enter your API key first.', 'karina-captcha' ) ) );
		}
		if ( '' === $endpoint ) {
			wp_send_json_error( array( 'message' => __( 'The API address must be a valid http:// or https:// URL.', 'karina-captcha' ) ) );
		}

		$result = ApiClient::test( $key, $endpoint );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$code = isset( $data['api_code'] ) ? (string) $data['api_code'] : 'unreachable';
			wp_send_json_error(
				array(
					'message' => self::status_message(
						array(
							'code'    => $code,
							'message' => $result->get_error_message(),
						)
					),
				)
			);
		}

		if ( $result['unlimited'] ) {
			$tokens  = __( 'Unlimited', 'karina-captcha' );
			$message = __( 'Connected. Your plan is unlimited.', 'karina-captcha' );
		} else {
			$tokens  = number_format_i18n( (int) $result['remaining'] );
			$message = sprintf(
				/* translators: %s: number of tokens left. */
				__( 'Connected. Tokens left: %s', 'karina-captcha' ),
				$tokens
			);
		}
		wp_send_json_success(
			array(
				'message' => $message,
				'tokens'  => $tokens,
			)
		);
	}

	/**
	 * Admin notices: no API key yet, or the API failed recently. Shown on the
	 * Dashboard and Plugins screens (the settings page shows its own status).
	 */
	public function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}

		$settings_url = admin_url( 'options-general.php?page=' . self::MENU_SLUG );

		if ( ! Settings::is_configured() ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Karina Captcha is active, but it does not protect any form until you add your API key.', 'karina-captcha' ),
				esc_url( $settings_url ),
				esc_html__( 'Add API key', 'karina-captcha' )
			);
			return;
		}

		$status = ApiClient::status();
		if ( null === $status || ( time() - $status['time'] ) > DAY_IN_SECONDS ) {
			return;
		}

		$link = 'quota_exhausted' === $status['code'] || 'no_subscription' === $status['code']
			? array( Settings::PRICING_URL, __( 'Buy tokens', 'karina-captcha' ) )
			: array( $settings_url, __( 'Karina Captcha settings', 'karina-captcha' ) );

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s"%s>%s</a></p></div>',
			esc_html__( 'Karina Captcha:', 'karina-captcha' ),
			esc_html( self::status_message( $status ) ),
			esc_url( $link[0] ),
			Settings::PRICING_URL === $link[0] ? ' target="_blank" rel="noopener noreferrer"' : '',
			esc_html( $link[1] )
		);
	}

	/**
	 * A recorded API failure in words an administrator can act on.
	 *
	 * @param array $status {code, message}.
	 * @return string
	 */
	public static function status_message( array $status ) {
		$code = isset( $status['code'] ) ? (string) $status['code'] : '';

		switch ( $code ) {
			case 'missing_token':
			case 'invalid_token':
				return __( 'The API key was rejected. Check it on the settings page.', 'karina-captcha' );
			case 'no_subscription':
				return __( 'Your karinaco.net account has no active token package.', 'karina-captcha' );
			case 'quota_exhausted':
				return __( 'Your karinaco.net tokens are used up.', 'karina-captcha' );
			case 'ip_blocked':
				return __( 'Your API key does not allow requests from this server\'s IP address.', 'karina-captcha' );
			case 'not_configured':
				return __( 'No API key is saved.', 'karina-captcha' );
		}

		$detail = isset( $status['message'] ) ? (string) $status['message'] : '';
		return sprintf(
			/* translators: %s: technical details of the failure. */
			__( 'The Karina Captcha service could not be reached (%s).', 'karina-captcha' ),
			'' !== $detail ? $detail : $code
		);
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = Settings::all();
		$tabs     = array(
			'general'      => __( 'General', 'karina-captcha' ),
			'style'        => __( 'Style', 'karina-captcha' ),
			'integrations' => __( 'Integrations', 'karina-captcha' ),
			'shortcode'    => __( 'Shortcode', 'karina-captcha' ),
			'help'         => __( 'Help', 'karina-captcha' ),
		);
		$current  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch.
		if ( ! isset( $tabs[ $current ] ) ) {
			$current = 'general';
		}

		$captchapress_saved = self::$saved;
		include CAPTCHAPRESS_DIR . 'app/Views/admin/settings-page.php';
	}
}
