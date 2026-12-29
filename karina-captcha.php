<?php
/**
 * Plugin Name:       Karina Captcha
 * Plugin URI:        https://karinaco.net/
 * Description:       Interactive captcha for WordPress forms as a service: 4 challenge styles, mouse-trajectory analysis, one-time tokens and honeypot protection, verified by the Karina Captcha API on karinaco.net. Integrates with Gravity Forms, Contact Form 7, WPForms, wpDiscuz, WooCommerce, Digits and WordPress core forms.
 * Version:           2.0.0
 * Requires at least: 5.0
 * Requires PHP:      7.4
 * Author:            Mohsen Hasanpour
 * Author URI:        https://mohsen-hasanpour.ir
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       karina-captcha
 * Domain Path:       /languages
 *
 * @package CaptchaPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CAPTCHAPRESS_VERSION', '2.0.0' );
define( 'CAPTCHAPRESS_FILE', __FILE__ );
define( 'CAPTCHAPRESS_DIR', plugin_dir_path( __FILE__ ) );
define( 'CAPTCHAPRESS_URL', plugin_dir_url( __FILE__ ) );
define( 'CAPTCHAPRESS_BASENAME', plugin_basename( __FILE__ ) );

require_once CAPTCHAPRESS_DIR . 'app/Core/Autoloader.php';
\CaptchaPress\Core\Autoloader::register();

register_activation_hook( __FILE__, array( '\\CaptchaPress\\Core\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\\CaptchaPress\\Core\\Deactivator', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\CaptchaPress\Core\Plugin::instance()->boot();
	}
);
