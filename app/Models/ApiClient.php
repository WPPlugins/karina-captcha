<?php
/**
 * HTTP client for the CaptchaPress API (karinaco.net).
 *
 * API contract (JSON in, JSON out, `Authorization: Bearer <api key>`):
 *
 *   POST {endpoint}/challenge  { style, lang, ttl, remote_ip }
 *        -> { success, data:{ token, style, public, html, expires_in }, quota }
 *        Free. The answer stays on the API; this site only gets the drawing.
 *
 *   POST {endpoint}/verify     { token, answer, trajectory, mode: verify|check }
 *        -> { success, data:{ valid, error, tokens_charged, ... }, quota }
 *        1 token per validated challenge. `check` does not spend the token
 *        (a wrong check burns it); `verify` spends it.
 *
 * Failures are `{ success:false, error:{ code, message } }` with 401 / 403 /
 * 422 / 429 / 5xx.
 *
 * Every failure is returned as a WP_Error whose data carries `service`:
 *   - true:  the API cannot serve this site right now (unreachable, 5xx, bad
 *            key, no package, tokens used up). Recorded, shown to admins, and
 *            subject to the fail-open / fail-closed setting.
 *   - false: this one request was refused (a visitor going too fast, a
 *            malformed answer). Never a reason to let a submission through.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Models;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ApiClient {

	/** Last service failure {code, message, time}, autoloaded so reading it is free. */
	const STATUS_OPTION = 'captchapress_api_status';

	/** A failure younger than this counts as "the service is down" (fail-open window). */
	const DOWN_SECONDS = 600;

	/**
	 * Fetch a fresh challenge.
	 *
	 * @param string $style     Style slug.
	 * @param string $remote_ip Visitor IP, for the API's per-visitor limit ('' to omit).
	 * @return array{token:string,style:string,public:array,html:string,expires_in:int,quota:array}|\WP_Error
	 */
	public static function challenge( $style, $remote_ip = '' ) {
		$body = array(
			'style' => Settings::sanitize_style( $style ),
			'lang'  => self::lang(),
			'ttl'   => (int) Settings::get( 'token_lifetime', 120 ),
		);
		if ( '' !== $remote_ip && false !== filter_var( $remote_ip, FILTER_VALIDATE_IP ) ) {
			$body['remote_ip'] = $remote_ip;
		}

		$json = self::post( '/challenge', $body );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		$data = isset( $json['data'] ) && is_array( $json['data'] ) ? $json['data'] : array();
		if ( empty( $data['token'] ) || ! is_string( $data['token'] ) || ! isset( $data['html'] ) || ! is_string( $data['html'] ) ) {
			return self::service_failure( 'bad_response', __( 'The API returned an unexpected response.', 'karina-captcha' ) );
		}

		return array(
			'token'      => Validator::sanitize_token( $data['token'] ),
			'style'      => Settings::sanitize_style( isset( $data['style'] ) ? $data['style'] : $style ),
			'public'     => isset( $data['public'] ) && is_array( $data['public'] ) ? $data['public'] : array(),
			'html'       => self::sanitize_challenge_html( $data['html'] ),
			'expires_in' => isset( $data['expires_in'] ) ? (int) $data['expires_in'] : (int) Settings::get( 'token_lifetime', 120 ),
			'quota'      => isset( $json['quota'] ) && is_array( $json['quota'] ) ? $json['quota'] : array(),
		);
	}

	/**
	 * Judge an answer. Validator sanitizes every argument before this call.
	 *
	 * @param string $token      Challenge token.
	 * @param string $answer     Answer field value (JSON for drag/shapes, text otherwise).
	 * @param string $trajectory JSON array of {x,y,t} points.
	 * @param string $mode       'verify' (spends the token) or 'check' (does not).
	 * @return array{valid:bool,error:string|null}|\WP_Error
	 */
	public static function verify( $token, $answer, $trajectory, $mode = 'verify' ) {
		$json = self::post(
			'/verify',
			array(
				'token'      => $token,
				'answer'     => $answer,
				'trajectory' => $trajectory,
				'mode'       => 'check' === $mode ? 'check' : 'verify',
			)
		);
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		$data = isset( $json['data'] ) && is_array( $json['data'] ) ? $json['data'] : array();
		if ( ! array_key_exists( 'valid', $data ) ) {
			return self::service_failure( 'bad_response', __( 'The API returned an unexpected response.', 'karina-captcha' ) );
		}

		return array(
			'valid' => true === $data['valid'],
			'error' => isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : null,
		);
	}

	/**
	 * Whether the API failed recently (within DOWN_SECONDS).
	 *
	 * @return bool
	 */
	public static function is_down() {
		$status = self::status();
		return null !== $status && ( time() - $status['time'] ) < self::DOWN_SECONDS;
	}

	/**
	 * The last recorded service failure, or null.
	 *
	 * @return array{code:string,message:string,time:int}|null
	 */
	public static function status() {
		$status = get_option( self::STATUS_OPTION );
		if ( ! is_array( $status ) || empty( $status['code'] ) ) {
			return null;
		}
		return array(
			'code'    => (string) $status['code'],
			'message' => isset( $status['message'] ) ? (string) $status['message'] : '',
			'time'    => isset( $status['time'] ) ? (int) $status['time'] : 0,
		);
	}

	/**
	 * Forget the recorded failure (after a successful call or a key change).
	 */
	public static function clear_status() {
		if ( false !== get_option( self::STATUS_OPTION ) ) {
			delete_option( self::STATUS_OPTION );
		}
	}

	/**
	 * Language of the rendered challenge: Persian for fa_* sites, else English.
	 *
	 * @return string 'fa' or 'en'.
	 */
	public static function lang() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$lang   = 0 === strpos( (string) $locale, 'fa' ) ? 'fa' : 'en';

		/**
		 * Filter the language the API renders challenges in ('fa' or 'en').
		 *
		 * @param string $lang   Detected language.
		 * @param string $locale Current WordPress locale.
		 */
		$lang = (string) apply_filters( 'captchapress_api_lang', $lang, $locale );
		return in_array( $lang, array( 'fa', 'en' ), true ) ? $lang : 'en';
	}

	/**
	 * Filter challenge markup from the API down to the elements and attributes
	 * the four challenge styles use. The markup is injected into the page by the
	 * front-end script, so nothing executable from a remote source (scripts,
	 * event handlers, javascript: URLs, foreign tags) can ever reach a visitor,
	 * even from a compromised or mistyped API address.
	 *
	 * @param string $html Challenge markup.
	 * @return string
	 */
	public static function sanitize_challenge_html( $html ) {
		$common = array(
			'class'        => true,
			'id'           => true,
			'role'         => true,
			'dir'          => true,
			'title'        => true,
			'aria-hidden'  => true,
			'aria-label'   => true,
			'aria-pressed' => true,
			'data-*'       => true,
		);
		$svg    = array(
			'class'               => true,
			'id'                  => true,
			'x'                   => true,
			'y'                   => true,
			'cx'                  => true,
			'cy'                  => true,
			'r'                   => true,
			'rx'                  => true,
			'ry'                  => true,
			'x1'                  => true,
			'y1'                  => true,
			'x2'                  => true,
			'y2'                  => true,
			'd'                   => true,
			'points'              => true,
			'width'               => true,
			'height'              => true,
			'fill'                => true,
			'fill-rule'           => true,
			'opacity'             => true,
			'stroke'              => true,
			'stroke-width'        => true,
			'stroke-linejoin'     => true,
			'stroke-linecap'      => true,
			'transform'           => true,
			'offset'              => true,
			'stop-color'          => true,
			'stop-opacity'        => true,
			'gradientunits'       => true,
			'patternunits'        => true,
			'aria-hidden'         => true,
			'focusable'           => true,
		);
		$allowed = array(
			'div'            => $common + array( 'style' => true ),
			'span'           => $common + array( 'style' => true ),
			'i'              => $common,
			'p'              => $common,
			'button'         => $common + array( 'type' => true, 'disabled' => true ),
			'input'          => $common + array(
				'type'           => true,
				'maxlength'      => true,
				'autocomplete'   => true,
				'autocapitalize' => true,
				'spellcheck'     => true,
				'placeholder'    => true,
				'inputmode'      => true,
			),
			'svg'            => $svg + array( 'viewbox' => true, 'xmlns' => true, 'preserveaspectratio' => true, 'role' => true, 'aria-label' => true ),
			'g'              => $svg,
			'defs'           => $svg,
			'lineargradient' => $svg,
			'radialgradient' => $svg,
			'stop'           => $svg,
			'pattern'        => $svg,
			'rect'           => $svg,
			'circle'         => $svg,
			'ellipse'        => $svg,
			'line'           => $svg,
			'polyline'       => $svg,
			'polygon'        => $svg,
			'path'           => $svg,
		);

		// The slider marker is positioned with an inline `left`, which WordPress
		// only added to its safe-CSS list in later versions.
		$allow_left = static function ( $props ) {
			$props[] = 'left';
			return $props;
		};
		add_filter( 'safe_style_css', $allow_left );
		$clean = wp_kses( (string) $html, $allowed, array() );
		remove_filter( 'safe_style_css', $allow_left );

		return $clean;
	}

	// ------------------------------------------------------------- internals

	/**
	 * POST a JSON body and classify the outcome.
	 *
	 * @param string $path API path (/challenge or /verify).
	 * @param array  $body Request body.
	 * @return array|\WP_Error Decoded success envelope.
	 */
	private static function post( $path, array $body ) {
		$key = Settings::api_key();
		if ( '' === $key ) {
			return self::service_failure( 'not_configured', __( 'No API key is saved.', 'karina-captcha' ) );
		}

		$response = self::request( Settings::api_endpoint() . $path, $key, (int) Settings::get( 'api_timeout', 5 ), $body );
		if ( is_wp_error( $response ) ) {
			return self::service_failure( 'unreachable', $response->get_error_message() );
		}

		list( $status, $json, $code, $message ) = $response;

		if ( 200 === $status && is_array( $json ) && ! empty( $json['success'] ) ) {
			self::clear_status();
			return $json;
		}

		// Refusals of this one request: never a service outage.
		if ( 'rate_limited' === $code ) {
			return new \WP_Error(
				'captchapress_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'karina-captcha' ),
				array( 'service' => false, 'status' => 429 )
			);
		}
		if ( 422 === $status ) {
			return new \WP_Error(
				'captchapress_rejected',
				__( 'Error: The security code is incorrect.', 'karina-captcha' ),
				array( 'service' => false, 'status' => 422 )
			);
		}

		if ( '' === $message ) {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'The API answered with HTTP %d.', 'karina-captcha' ), $status );
		}

		return self::service_failure( $code, $message );
	}

	/**
	 * Check a key and address (typed on the settings page, maybe not saved
	 * yet) by fetching a challenge, which costs no token. Records nothing.
	 *
	 * @param string $key      API key.
	 * @param string $endpoint API base URL.
	 * @return array{unlimited:bool,remaining:int|null}|\WP_Error Quota on success.
	 */
	public static function test( $key, $endpoint ) {
		$response = self::request(
			untrailingslashit( $endpoint ) . '/challenge',
			$key,
			10,
			array(
				'style' => Settings::STYLE_SLIDER,
				'lang'  => self::lang(),
				'ttl'   => 30,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		list( $status, $json, $code, $message ) = $response;

		if ( 200 === $status && is_array( $json ) && ! empty( $json['success'] ) ) {
			$quota = isset( $json['quota'] ) && is_array( $json['quota'] ) ? $json['quota'] : array();
			return array(
				'unlimited' => ! empty( $quota['unlimited'] ),
				'remaining' => isset( $quota['remaining'] ) ? (int) $quota['remaining'] : null,
			);
		}

		return new \WP_Error( 'captchapress_test_failed', '' !== $message ? $message : $code, array( 'api_code' => $code ) );
	}

	/**
	 * One JSON POST.
	 *
	 * @param string $url     Full URL.
	 * @param string $key     API key.
	 * @param int    $timeout Seconds.
	 * @param array  $body    Request body.
	 * @return array|\WP_Error [ HTTP status, decoded JSON, error code, error message ], or a transport error.
	 */
	private static function request( $url, $key, $timeout, array $body ) {
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => max( 1, min( 30, (int) $timeout ) ),
				'redirection' => 0,
				'httpversion' => '1.1',
				'user-agent'  => 'KarinaCaptcha/' . CAPTCHAPRESS_VERSION . '; ' . home_url( '/' ),
				'headers'     => array(
					'Authorization' => 'Bearer ' . $key,
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
				),
				'body'        => wp_json_encode( $body ),
				'data_format' => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$json    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$code    = isset( $json['error']['code'] ) && is_string( $json['error']['code'] ) ? sanitize_key( $json['error']['code'] ) : 'http_' . $status;
		$message = isset( $json['error']['message'] ) && is_string( $json['error']['message'] ) ? sanitize_text_field( $json['error']['message'] ) : '';

		return array( $status, $json, $code, $message );
	}

	/**
	 * Record a service failure and return it as a WP_Error.
	 *
	 * @param string $code    Failure code (API error code, unreachable, http_502 ...).
	 * @param string $message Detail for administrators.
	 * @return \WP_Error
	 */
	private static function service_failure( $code, $message ) {
		$previous = self::status();

		// One write per minute at most, so an outage does not mean a DB write per request.
		if ( null === $previous || $previous['code'] !== $code || ( time() - $previous['time'] ) >= 60 ) {
			update_option(
				self::STATUS_OPTION,
				array(
					'code'    => $code,
					'message' => $message,
					'time'    => time(),
				),
				true
			);
		}

		return new \WP_Error(
			'captchapress_unavailable',
			__( 'The security check is temporarily unavailable. Please try again in a few minutes.', 'karina-captcha' ),
			array(
				'service'  => true,
				'api_code' => $code,
				'detail'   => $message,
			)
		);
	}
}
