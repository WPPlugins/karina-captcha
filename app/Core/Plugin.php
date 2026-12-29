<?php
/**
 * Main plugin bootstrap.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Core;

use CaptchaPress\Controllers\AdminController;
use CaptchaPress\Controllers\CaptchaController;
use CaptchaPress\Controllers\ShortcodeController;
use CaptchaPress\Controllers\IntegrationController;
use CaptchaPress\Controllers\StyleController;
use CaptchaPress\Models\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	/**
	 * @var Plugin|null
	 */
	private static $instance = null;

	private $booted = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		Activator::maybe_upgrade();

		( new AdminController() )->register();
		( new ShortcodeController() )->register();

		// Without an API key there is nothing to fetch challenges from, so the
		// plugin protects nothing (rather than locking every protected form)
		// until the key is saved. The settings page says so.
		if ( ! Settings::is_configured() ) {
			return;
		}

		( new CaptchaController() )->register();
		( new IntegrationController() )->register();
		( new StyleController() )->register();
	}
}
