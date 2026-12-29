<?php
/**
 * PSR-4 style autoloader for the CaptchaPress namespace.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Autoloader {

	const PREFIX = 'CaptchaPress\\';

	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	public static function load( $class ) {
		if ( strpos( $class, self::PREFIX ) !== 0 ) {
			return;
		}

		$relative = substr( $class, strlen( self::PREFIX ) );
		$relative = str_replace( '\\', DIRECTORY_SEPARATOR, $relative );
		$file     = CAPTCHAPRESS_DIR . 'app' . DIRECTORY_SEPARATOR . $relative . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
