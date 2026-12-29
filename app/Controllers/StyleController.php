<?php
/**
 * Front-end style controller. Loads the admin-selected bundled web font on the
 * public site and/or the wp-login pages, and applies it to the page via a small
 * inline rule.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Controllers;

use CaptchaPress\Models\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StyleController {

	const HANDLE_FONT = 'captchapress-font';

	const FONTS_BASE = 'assets/fonts/persian-fonts/';

	public function register() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend' ) );
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue_login' ) );
	}

	public function enqueue_frontend() {
		if ( ! empty( Settings::get( 'font_frontend' ) ) ) {
			$this->enqueue_font();
		}
	}

	public function enqueue_login() {
		if ( ! empty( Settings::get( 'font_login' ) ) ) {
			$this->enqueue_font();
		}
	}

	/**
	 * Enqueue the selected font's @font-face stylesheet and apply it to the page.
	 *
	 * The bundled style.css files use relative font URLs (e.g. fonts/woff2/...),
	 * so they must be loaded from their real on-disk location for those paths to
	 * resolve correctly -- which is exactly what we do here.
	 */
	private function enqueue_font() {
		$font = (string) Settings::get( 'font' );
		if ( '' === $font ) {
			return;
		}

		$fonts = Settings::available_fonts();
		if ( ! isset( $fonts[ $font ] ) ) {
			return;
		}

		wp_enqueue_style(
			self::HANDLE_FONT,
			CAPTCHAPRESS_URL . self::FONTS_BASE . $font . '/style.css',
			array(),
			CAPTCHAPRESS_VERSION
		);

		$family = Settings::font_family( $font );
		if ( '' === $family ) {
			return;
		}

		// Apply the font site-wide, including common form controls (which browsers
		// don't inherit body's font-family for). !important wins over the theme.
		$inline = sprintf(
			'body, button, input, select, textarea, .captchapress, .captchapress * { font-family: "%s", Tahoma, Arial, sans-serif !important; }',
			$family
		);
		wp_add_inline_style( self::HANDLE_FONT, $inline );
	}
}
