<?php
/**
 * Shortcode controller: [karina_captcha style="slider|puzzle|shapes|text"].
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Controllers;

use CaptchaPress\Models\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ShortcodeController {

	const TAG = 'karina_captcha';

	/** Tag of CaptchaPress 1.x, still rendered so existing pages keep working. */
	const LEGACY_TAG = 'captchapress';

	public function register() {
		// Registered even without an API key, so the tag never shows up as
		// literal text in a page; it renders nothing until the key is saved.
		add_shortcode( self::TAG, array( $this, 'render' ) );
		add_shortcode( self::LEGACY_TAG, array( $this, 'render' ) );
	}

	public function render( $atts ) {
		if ( ! Settings::is_configured() ) {
			return '';
		}
		$atts = shortcode_atts(
			array(
				'style' => '',
			),
			(array) $atts,
			self::TAG
		);
		$captcha = new CaptchaController();
		return $captcha->render( array( 'style' => $atts['style'] ) );
	}
}
