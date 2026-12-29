<?php
/**
 * Settings model - wraps the Options API.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Models;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	const OPTION_KEY = 'captchapress_settings';

	const STYLE_SLIDER = 'slider';
	const STYLE_PUZZLE = 'puzzle';
	const STYLE_SHAPES = 'shapes';
	const STYLE_TEXT   = 'text';

	/** Base URL of the CaptchaPress API (the client appends /challenge and /verify). */
	const DEFAULT_ENDPOINT = 'https://karinaco.net/api/v1/captcha';

	/** Where a site owner gets an API key. */
	const SIGNUP_URL = 'https://karinaco.net/register';

	/** Where a site owner buys more tokens. */
	const PRICING_URL = 'https://karinaco.net/pricing';

	/** Accept submissions while the API cannot be reached (see Validator). */
	const FAIL_OPEN = 'open';

	/** Reject submissions while the API cannot be reached. */
	const FAIL_CLOSED = 'closed';

	public static function defaults() {
		return array(
			// CaptchaPress API connection (karinaco.net). Challenges are issued
			// and answers judged there; this site never holds a solution.
			'api_key'            => '',
			'api_endpoint'       => self::DEFAULT_ENDPOINT,
			'api_timeout'        => 5,
			'fail_mode'          => self::FAIL_OPEN,

			'style'              => self::STYLE_SLIDER,
			'token_lifetime'     => 120,

			// Per-IP throttle on the challenge refresh endpoints (REST + AJAX).
			// Refreshing is a deliberate reload click, so this cap is generous
			// for humans but well below a farming bot's needs. Tunable via the
			// 'captchapress_refresh_rate_max' / '_window' filters for shared NAT.
			// Checked BEFORE the API is called, so a bot hammering the endpoint
			// costs nothing.
			'refresh_rate_max'    => 20,
			'refresh_rate_window' => 60,

			'font'               => '',
			'font_frontend'      => 1,
			'font_login'         => 1,
			'robot_icon'         => 'robot.png',
			'color_mode'         => 'light',
			// 1 = the "CaptchaPress" label on the widget links to karinaco.net (opt-in).
			'brand_link'          => 0,

			'gravity_forms'      => 0,
			'contact_form_7'     => 0,
			'wpforms'            => 0,
			'digits'             => 0,
			'wpdiscuz'           => 0,

			'wp_login'           => 0,
			'wp_register'        => 0,
			'wp_lost_password'   => 0,
			'wp_comment'         => 0,

			'wc_login'           => 0,
			'wc_register'        => 0,
			'wc_checkout'        => 0,
			'wc_lost_password'   => 0,

			// Per-form captcha style overrides, keyed by integration key (see
			// integration_keys()). An empty / missing entry means "use the
			// default style" from the General tab.
			'form_styles'        => array(),
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	public static function get( $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	const SECTION_GENERAL      = 'general';
	const SECTION_STYLE        = 'style';
	const SECTION_INTEGRATIONS = 'integrations';

	public static function save( array $raw ) {
		$clean    = self::sanitize( $raw );
		$existing = self::all();
		// Merge so untouched keys (other tabs) keep their existing values.
		update_option( self::OPTION_KEY, array_merge( $existing, $clean ) );
		return $clean;
	}

	public static function general_keys() {
		return array( 'api_key', 'api_endpoint', 'api_timeout', 'fail_mode', 'style', 'token_lifetime', 'refresh_rate_max', 'refresh_rate_window' );
	}

	/**
	 * The saved API key (a karinaco.net API token).
	 *
	 * @return string
	 */
	public static function api_key() {
		return trim( (string) self::get( 'api_key', '' ) );
	}

	/**
	 * Whether an API key is saved. Without one the plugin protects nothing
	 * (see Plugin::boot()), so a fresh install never blocks a form.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::api_key();
	}

	/**
	 * Base URL of the API, without a trailing slash.
	 *
	 * @return string
	 */
	public static function api_endpoint() {
		$url = self::sanitize_endpoint( self::get( 'api_endpoint', self::DEFAULT_ENDPOINT ) );
		return untrailingslashit( '' !== $url ? $url : self::DEFAULT_ENDPOINT );
	}

	/**
	 * Whether submissions are accepted while the API is unavailable.
	 *
	 * @return bool
	 */
	public static function fails_open() {
		return self::FAIL_CLOSED !== self::get( 'fail_mode', self::FAIL_OPEN );
	}

	/**
	 * An http(s) URL, or '' for anything else.
	 *
	 * @param mixed $value Submitted URL.
	 * @return string
	 */
	public static function sanitize_endpoint( $value ) {
		$url = esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) );
		return ( '' !== $url && wp_http_validate_url( $url ) ) ? $url : '';
	}

	public static function style_keys() {
		return array( 'font', 'font_frontend', 'font_login', 'robot_icon', 'color_mode', 'brand_link' );
	}

	public static function integration_keys() {
		return array(
			'gravity_forms', 'contact_form_7', 'wpforms', 'digits', 'wpdiscuz',
			'wp_login', 'wp_register', 'wp_lost_password', 'wp_comment',
			'wc_login', 'wc_register', 'wc_checkout', 'wc_lost_password',
		);
	}

	/**
	 * Sanitize submitted settings, scoped to the tab they came from.
	 *
	 * Without scoping, a save on the General tab would zero every integration
	 * checkbox (because they aren't in $raw), and a save on the Integrations tab
	 * would reset 'style' back to the default. We use the hidden _section field
	 * as the scope marker and only emit keys for that section.
	 *
	 * @param array $raw Raw POST payload (already unslashed).
	 * @return array     Sanitized partial set, ready to merge into existing.
	 */
	public static function sanitize( array $raw ) {
		$defaults = self::defaults();
		$section  = isset( $raw['_section'] ) ? sanitize_key( $raw['_section'] ) : self::SECTION_GENERAL;
		$out      = array();

		if ( self::SECTION_GENERAL === $section ) {
			if ( isset( $raw['api_key'] ) ) {
				// API tokens are printable ASCII without spaces (kc_...).
				$out['api_key'] = substr( (string) preg_replace( '/[^\x21-\x7E]/', '', (string) $raw['api_key'] ), 0, 200 );
			}
			if ( isset( $raw['api_endpoint'] ) ) {
				$endpoint = self::sanitize_endpoint( $raw['api_endpoint'] );
				if ( '' !== $endpoint ) {
					$out['api_endpoint'] = untrailingslashit( $endpoint );
				} else {
					add_settings_error(
						'captchapress',
						'captchapress_endpoint',
						__( 'The API address must be a valid http:// or https:// URL. The previous value was kept.', 'karina-captcha' )
					);
				}
			}
			if ( isset( $raw['api_timeout'] ) ) {
				$out['api_timeout'] = max( 1, min( 30, absint( $raw['api_timeout'] ) ) );
			}
			if ( isset( $raw['fail_mode'] ) ) {
				$out['fail_mode'] = self::FAIL_CLOSED === $raw['fail_mode'] ? self::FAIL_CLOSED : self::FAIL_OPEN;
			}
			if ( isset( $raw['style'] ) ) {
				$out['style'] = self::sanitize_style( $raw['style'] );
			}
			if ( isset( $raw['token_lifetime'] ) ) {
				$out['token_lifetime'] = max( 30, min( 1800, absint( $raw['token_lifetime'] ) ) );
			}
			// Rate limit: 0 in either field disables the limiter (see RateLimiter).
			if ( isset( $raw['refresh_rate_max'] ) ) {
				$out['refresh_rate_max'] = max( 0, min( 1000, absint( $raw['refresh_rate_max'] ) ) );
			}
			if ( isset( $raw['refresh_rate_window'] ) ) {
				$out['refresh_rate_window'] = max( 0, min( 3600, absint( $raw['refresh_rate_window'] ) ) );
			}
		} elseif ( self::SECTION_STYLE === $section ) {
			if ( isset( $raw['font'] ) ) {
				$out['font'] = self::sanitize_font( $raw['font'] );
			}
			// Checkboxes: absent in $raw means unchecked, so emit them explicitly.
			$out['font_frontend'] = ! empty( $raw['font_frontend'] ) ? 1 : 0;
			$out['font_login']    = ! empty( $raw['font_login'] ) ? 1 : 0;
			$out['brand_link']    = ! empty( $raw['brand_link'] ) ? 1 : 0;
			if ( isset( $raw['robot_icon'] ) ) {
				$out['robot_icon'] = self::sanitize_robot_icon( $raw['robot_icon'] );
			}
			if ( isset( $raw['color_mode'] ) ) {
				$out['color_mode'] = self::sanitize_color_mode( $raw['color_mode'] );
			}
		} elseif ( self::SECTION_INTEGRATIONS === $section ) {
			foreach ( self::integration_keys() as $flag ) {
				$out[ $flag ] = ! empty( $raw[ $flag ] ) ? 1 : 0;
			}
			$out['form_styles'] = self::sanitize_form_styles(
				isset( $raw['form_styles'] ) ? $raw['form_styles'] : array()
			);
		}

		return $out;
	}

	public static function sanitize_style( $value ) {
		$valid = self::available_styles();
		return ( is_string( $value ) && isset( $valid[ $value ] ) ) ? $value : self::STYLE_SLIDER;
	}

	/**
	 * Sanitize the per-form style map. Only known integration keys survive, and
	 * each value must be a known style slug or '' (= use the default style).
	 *
	 * @param mixed $raw Submitted map: integration key => style slug.
	 * @return array<string,string>
	 */
	public static function sanitize_form_styles( $raw ) {
		$raw   = is_array( $raw ) ? $raw : array();
		$valid = self::available_styles();
		$out   = array();
		foreach ( self::integration_keys() as $key ) {
			$value       = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? sanitize_key( $raw[ $key ] ) : '';
			$out[ $key ] = isset( $valid[ $value ] ) ? $value : '';
		}
		return $out;
	}

	/**
	 * The style explicitly chosen for one form/integration, or '' when that form
	 * follows the default style.
	 *
	 * @param string $context Integration key (e.g. 'wp_login', 'wp_comment').
	 * @return string
	 */
	public static function form_style( $context ) {
		$map   = self::get( 'form_styles', array() );
		$valid = self::available_styles();
		if ( is_array( $map ) && isset( $map[ $context ] ) && is_string( $map[ $context ] ) && isset( $valid[ $map[ $context ] ] ) ) {
			return $map[ $context ];
		}
		return '';
	}

	/**
	 * Resolve the captcha style to serve for a given form.
	 *
	 * Order: the per-form override from the Integrations tab, then the default
	 * style from the General tab. The result is filterable so a developer can go
	 * finer-grained than the admin UI -- e.g. a different style for one specific
	 * Contact Form 7 / Gravity Forms / WPForms form id:
	 *
	 *     add_filter( 'captchapress_form_style', function ( $style, $context, $form_id ) {
	 *         if ( 'contact_form_7' === $context && 123 === (int) $form_id ) {
	 *             return 'text';
	 *         }
	 *         return $style;
	 *     }, 10, 3 );
	 *
	 * @param string     $context Integration key, or '' for "no specific form".
	 * @param int|string $form_id Host-plugin form id when known (CF7 / GF / WPForms), else 0.
	 * @return string A valid style slug.
	 */
	public static function style_for( $context, $form_id = 0 ) {
		$style = '' !== (string) $context ? self::form_style( $context ) : '';
		if ( '' === $style ) {
			$style = self::sanitize_style( self::get( 'style' ) );
		}

		/**
		 * Filter the captcha style served on a specific form.
		 *
		 * @param string     $style   Resolved style slug (slider|puzzle|shapes|text).
		 * @param string     $context Integration key (wp_login, wp_comment, contact_form_7, wpforms ...).
		 * @param int|string $form_id Host-plugin form id when known, else 0.
		 */
		return self::sanitize_style( apply_filters( 'captchapress_form_style', $style, (string) $context, $form_id ) );
	}

	public static function available_styles() {
		return array(
			self::STYLE_SLIDER => __( 'Drag-and-Drop Range Slider', 'karina-captcha' ),
			self::STYLE_PUZZLE => __( 'Puzzle Piece Slider', 'karina-captcha' ),
			self::STYLE_SHAPES => __( 'Color-Matching Geometric Shapes', 'karina-captcha' ),
			self::STYLE_TEXT   => __( 'Classic Text / Numeric Captcha', 'karina-captcha' ),
		);
	}

	public static function sanitize_font( $value ) {
		$value = sanitize_key( $value );
		$valid = self::available_fonts();
		return isset( $valid[ $value ] ) ? $value : '';
	}

	/**
	 * Bundled Persian web fonts, keyed by folder slug under
	 * assets/fonts/persian-fonts/. The empty slug is the "no override" option.
	 *
	 * @return array slug => human-readable label.
	 */
	public static function available_fonts() {
		return array(
			''          => __( 'None (use theme default)', 'karina-captcha' ),
			'vazirmatn' => 'Vazirmatn',
			'parastoo'  => 'Parastoo',
		);
	}

	/**
	 * Map a font slug to the CSS font-family declared in its style.css.
	 * Used to build the inline rule that applies the font to the page.
	 *
	 * @param string $slug Font folder slug.
	 * @return string      CSS font-family name, or '' for an unknown slug.
	 */
	public static function font_family( $slug ) {
		$map = array(
			'vazirmatn' => 'Vazirmatn',
			'parastoo'  => 'Parastoo',
		);
		return isset( $map[ $slug ] ) ? $map[ $slug ] : '';
	}

	/**
	 * Predefined robot icons shipped in assets/img/robots/, discovered at
	 * runtime so dropping a new PNG into that folder makes it selectable without
	 * code changes. Keyed by file name, ordered by their trailing number
	 * (robot.png first, then robot-2.png, robot-3.png ...).
	 *
	 * @return array<string,string> file name => human-readable label.
	 */
	public static function available_robot_icons() {
		$dir   = CAPTCHAPRESS_DIR . 'assets/img/robots/';
		$files = glob( $dir . '*.png' );
		if ( ! is_array( $files ) ) {
			return array( 'robot.png' => sprintf( /* translators: %d: icon number */ __( 'Robot %d', 'karina-captcha' ), 1 ) );
		}

		$rows = array();
		foreach ( $files as $path ) {
			$base = basename( $path );
			if ( 'robot.png' === $base ) {
				$num = 1;
			} elseif ( preg_match( '/^robot-(\d+)\.png$/', $base, $m ) ) {
				$num = (int) $m[1];
			} else {
				continue; // Ignore anything not matching the robot naming scheme.
			}
			$rows[] = array( 'base' => $base, 'num' => $num );
		}

		usort(
			$rows,
			static function ( $a, $b ) {
				return $a['num'] - $b['num'];
			}
		);

		$icons = array();
		foreach ( $rows as $row ) {
			/* translators: %d: robot icon number */
			$icons[ $row['base'] ] = sprintf( __( 'Robot %d', 'karina-captcha' ), $row['num'] );
		}
		return $icons;
	}

	/**
	 * Validate a submitted robot-icon file name against the available set.
	 *
	 * @param string $value
	 * @return string A known icon file name, or the default 'robot.png'.
	 */
	public static function sanitize_robot_icon( $value ) {
		$value = is_string( $value ) ? basename( $value ) : '';
		$icons = self::available_robot_icons();
		return isset( $icons[ $value ] ) ? $value : 'robot.png';
	}

	/**
	 * Public URL for a robot-icon file. Falls back to the default if the stored
	 * value is unknown (e.g. the file was removed after selection).
	 *
	 * @param string $file
	 * @return string
	 */
	public static function robot_icon_url( $file ) {
		$icons = self::available_robot_icons();
		$file  = ( is_string( $file ) && isset( $icons[ $file ] ) ) ? $file : 'robot.png';
		return CAPTCHAPRESS_URL . 'assets/img/robots/' . $file;
	}

	/**
	 * Available widget color modes.
	 *
	 * @return array<string,string> slug => label.
	 */
	public static function available_color_modes() {
		return array(
			'light' => __( 'Light', 'karina-captcha' ),
			'dark'  => __( 'Dark', 'karina-captcha' ),
			'auto'  => __( 'Auto (follow device)', 'karina-captcha' ),
		);
	}

	/**
	 * @param string $value
	 * @return string A known color mode, or the default 'light'.
	 */
	public static function sanitize_color_mode( $value ) {
		$modes = self::available_color_modes();
		return isset( $modes[ $value ] ) ? $value : 'light';
	}
}
