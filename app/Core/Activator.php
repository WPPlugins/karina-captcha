<?php
/**
 * Plugin activation handler.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Core;

use CaptchaPress\Models\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Activator {

	/**
	 * On first activation, seed the settings with sensible defaults AND turn on
	 * the integrations whose target plugin is already active, so the plugin
	 * protects the site's existing forms out of the box with zero configuration.
	 *
	 * Auto-detection only runs when there are no saved settings yet (a genuine
	 * first install). Re-activating later never clobbers the admin's own choices.
	 */
	public static function activate() {
		if ( false !== get_option( Settings::OPTION_KEY ) ) {
			return; // Settings already exist -> respect the admin's saved config.
		}

		$settings = array_merge( Settings::defaults(), self::detect_active_integrations() );
		add_option( Settings::OPTION_KEY, $settings );
	}

	/**
	 * Map currently-active form plugins to the integration flags that should
	 * default to ON. By activation time WordPress has already loaded every other
	 * active plugin, so class/function/constant fingerprints are reliable.
	 *
	 * WordPress-core forms (login, register, comments) are deliberately NOT
	 * auto-enabled: adding a captcha to wp-login.php is an intrusive, lock-out-
	 * risky default the admin should opt into. WooCommerce checkout is likewise
	 * left off by default (a checkout captcha can hurt conversions); the WC
	 * account/auth forms are the safe, high-value targets.
	 *
	 * @return array<string,int> Partial settings to merge over the defaults.
	 */
	public static function detect_active_integrations() {
		$flags = array();

		// Gravity Forms.
		if ( class_exists( 'GFForms' ) || class_exists( 'GFCommon' ) ) {
			$flags['gravity_forms'] = 1;
		}

		// Contact Form 7.
		if ( defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7' ) || function_exists( 'wpcf7_contact_form' ) ) {
			$flags['contact_form_7'] = 1;
		}

		// WPForms (Lite and Pro share these fingerprints).
		if ( defined( 'WPFORMS_VERSION' ) || function_exists( 'wpforms' ) ) {
			$flags['wpforms'] = 1;
		}

		// Digits (mobile OTP). Same fingerprints used by the runtime integration.
		if ( function_exists( 'digits_check_mob' ) || function_exists( 'digits_version' ) || function_exists( 'digit_get_login_fields' ) ) {
			$flags['digits'] = 1;
		}

		// wpDiscuz replaces the core comment form with its own AJAX forms.
		if ( self::wpdiscuz_present() ) {
			$flags['wpdiscuz'] = 1;
		}

		// WooCommerce -> protect the account/auth forms (not checkout by default).
		if ( class_exists( 'WooCommerce' ) || function_exists( 'WC' ) || defined( 'WC_VERSION' ) ) {
			$flags['wc_login']         = 1;
			$flags['wc_register']      = 1;
			$flags['wc_lost_password'] = 1;
		}

		/**
		 * Filter the auto-enabled integration flags chosen at first activation.
		 * Return an array of settings keys => 1/0 to override (e.g. add
		 * 'wc_checkout' => 1, or disable a detected one).
		 *
		 * @param array $flags Detected integration flags.
		 */
		return (array) apply_filters( 'captchapress_auto_integrations', $flags );
	}

	/**
	 * wpDiscuz fingerprints (class / accessor function defined at load time).
	 *
	 * @return bool
	 */
	public static function wpdiscuz_present() {
		return class_exists( 'WpdiscuzCore' ) || function_exists( 'wpDiscuz' ) || defined( 'WPDISCUZ_DS' );
	}

	/**
	 * One-time settings migration for sites updating in place (activation hooks
	 * do not run on a plugin update). Runs on every boot but returns after one
	 * cheap option read once the stored version is current.
	 */
	public static function maybe_upgrade() {
		$stored = (string) get_option( self::VERSION_OPTION, '' );
		if ( CAPTCHAPRESS_VERSION === $stored ) {
			return;
		}

		$saved = get_option( Settings::OPTION_KEY );
		if ( is_array( $saved ) && ! array_key_exists( 'wpdiscuz', $saved ) ) {
			// 1.1.1 adds a dedicated wpDiscuz integration. On a site that already
			// protected comments and runs wpDiscuz, switch it on so wpDiscuz
			// comments stay protected after the update.
			$saved['wpdiscuz'] = ( ! empty( $saved['wp_comment'] ) && self::wpdiscuz_present() ) ? 1 : 0;
			update_option( Settings::OPTION_KEY, $saved );
		}

		update_option( self::VERSION_OPTION, CAPTCHAPRESS_VERSION, false );
	}

	const VERSION_OPTION = 'captchapress_version';
}
