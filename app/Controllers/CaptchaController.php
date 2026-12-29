<?php
/**
 * Captcha AJAX + asset controller. Proxies challenge refreshes and answer
 * checks to the CaptchaPress API (the API key never reaches the browser),
 * registers frontend assets, exposes a public render() helper.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Controllers;

use CaptchaPress\Models\ApiClient;
use CaptchaPress\Models\RateLimiter;
use CaptchaPress\Models\Settings;
use CaptchaPress\Models\Validator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CaptchaController {

	const AJAX_REFRESH    = 'captchapress_refresh';
	const AJAX_VERIFY     = 'captchapress_verify';
	const AJAX_SESSION    = 'captchapress_session';
	const HANDLE_JS       = 'captchapress-frontend';
	const HANDLE_CSS      = 'captchapress-frontend';
	const REST_NAMESPACE  = 'captchapress/v1';
	const REST_ROUTE      = '/refresh';
	const REST_ROUTE_VERIFY = '/verify';
	const REST_ROUTE_SESSION = '/session';

	public function register() {
		// Nonce renewal for pages served from a full-page cache (see session()).
		add_action( 'wp_ajax_' . self::AJAX_SESSION, array( $this, 'ajax_session' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_SESSION, array( $this, 'ajax_session' ) );
		// Keep LiteSpeed Cache's JS optimizer (combine / defer / delay) away from
		// the captcha bundle and its inline config. The script must run as soon
		// as the page is interactive -- a delayed bundle misses the visitor's
		// first click on "I am not a robot". These filters are no-ops when
		// LiteSpeed Cache is not installed.
		add_filter( 'litespeed_optimize_js_excludes', array( $this, 'litespeed_js_excludes' ) );
		add_filter( 'litespeed_optm_js_defer_exc', array( $this, 'litespeed_js_excludes' ) );
		add_filter( 'litespeed_optm_gm_js_exc', array( $this, 'litespeed_js_excludes' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'login_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'wp_ajax_' . self::AJAX_REFRESH, array( $this, 'ajax_refresh' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_REFRESH, array( $this, 'ajax_refresh' ) );
		// Interactive answer check (used by the shapes Confirm button). Like
		// refresh, it has a REST primary and an admin-ajax fallback.
		add_action( 'wp_ajax_' . self::AJAX_VERIFY, array( $this, 'ajax_verify' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_VERIFY, array( $this, 'ajax_verify' ) );
		// REST is the primary refresh path; admin-ajax remains as a fallback.
		// Some security/restriction plugins call wp_die() in admin_init, which
		// kills admin-ajax responses for logged-out users (login forms). REST
		// doesn't fire admin_init, so it survives that class of breakage.
		add_action( 'rest_api_init', array( $this, 'register_rest_route' ) );
	}

	public function register_rest_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE_VERIFY,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_verify' ),
				'permission_callback' => array( $this, 'rest_permission' ),
				'args'                => array(
					'token'      => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => array( Validator::class, 'sanitize_token' ),
					),
					'answer'     => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_scalar( $value ) || is_array( $value );
						},
						'sanitize_callback' => array( Validator::class, 'sanitize_answer' ),
					),
					'trajectory' => array(
						'type'              => 'string',
						'default'           => '[]',
						'sanitize_callback' => array( Validator::class, 'sanitize_trajectory' ),
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_refresh' ),
				// The endpoint is anonymous by design (logged-out users refresh
				// captchas on login/comment forms), but it is NOT open: the
				// caller must present a valid wp_rest nonce, which is only minted
				// on a page that actually rendered a captcha. This forces a bot
				// to first load a real challenge page instead of hitting a naked
				// endpoint, and -- together with the per-IP rate limit applied in
				// rest_refresh() -- stops the endpoint being farmed as an
				// answer + token oracle.
				'permission_callback' => array( $this, 'rest_permission' ),
				'args'                => array(
					'style' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE_SESSION,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_session' ),
				// Deliberately nonce-free: its whole job is to hand a fresh nonce
				// to a page whose embedded nonce went stale in a page cache. It
				// returns no challenge and no token, and is rate limited per IP.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Fresh nonces for a page whose embedded ones may be stale.
	 *
	 * A page cache (LiteSpeed Cache keeps pages for a week by default) can serve
	 * HTML whose wp_rest / refresh nonces expired long ago; the refresh and
	 * verify endpoints would then reject every request from that page. The
	 * front-end script calls this once, on a nonce failure, and retries.
	 *
	 * This does not weaken the endpoints' gate in practice: for logged-out
	 * visitors a nonce is the same for everyone for up to 24 hours, so it only
	 * ever proved "this client loaded some page"; the per-IP rate limits are the
	 * real defense, and this endpoint has its own.
	 *
	 * @return array{restNonce:string,ajaxNonce:string}|\WP_Error
	 */
	private static function session_payload() {
		self::send_nocache_headers();
		if ( ! RateLimiter::check( 'session', self::refresh_rate_max(), self::refresh_rate_window() ) ) {
			return new \WP_Error(
				'captchapress_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'karina-captcha' ),
				array( 'status' => 429 )
			);
		}
		return array(
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			'ajaxNonce' => wp_create_nonce( 'captchapress_refresh' ),
		);
	}

	/**
	 * admin-ajax transport for session_payload(). Preferred by the client
	 * because admin-ajax resolves the logged-in user from the auth cookie, so
	 * the nonces it mints are valid for that user.
	 */
	public function ajax_session() {
		$payload = self::session_payload();
		if ( is_wp_error( $payload ) ) {
			wp_send_json_error( array( 'message' => $payload->get_error_message() ), 429 );
		}
		wp_send_json_success( $payload );
	}

	/**
	 * REST transport for session_payload() (fallback when admin-ajax is
	 * blocked). Nonces minted here are for the anonymous user -- exactly the
	 * visitors a page cache serves.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_session() {
		$payload = self::session_payload();
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		return self::nocache_response( array( 'success' => true, 'data' => $payload ) );
	}

	/**
	 * Mark the current response as uncacheable -- for browsers, proxies/CDNs and
	 * page-cache plugins alike. Challenge/nonce responses are per-visitor and
	 * single-use; a cached copy would hand the same token to everyone.
	 */
	public static function send_nocache_headers() {
		if ( ! headers_sent() ) {
			nocache_headers();
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared constant read by page-cache plugins; the name is theirs.
		}
		// LiteSpeed Cache API (no-op when the plugin is absent).
		do_action( 'litespeed_control_set_nocache', 'Karina Captcha dynamic response' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
	}

	/**
	 * Wrap a REST payload in a response carrying explicit no-store headers.
	 *
	 * @param array $payload
	 * @return \WP_REST_Response
	 */
	private static function nocache_response( array $payload ) {
		$response = rest_ensure_response( $payload );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $response;
	}

	/**
	 * LiteSpeed Cache JS optimizer exclusions. LiteSpeed matches these strings
	 * against script URLs and inline script content.
	 *
	 * @param mixed $excludes Existing exclusion list (array or newline string).
	 * @return mixed
	 */
	public function litespeed_js_excludes( $excludes ) {
		$ours = array( dirname( CAPTCHAPRESS_BASENAME ) . '/assets/js/captchapress.js', 'CaptchaPressData' );
		if ( is_array( $excludes ) ) {
			return array_values( array_unique( array_merge( $excludes, $ours ) ) );
		}
		if ( is_string( $excludes ) ) {
			return trim( $excludes . "\n" . implode( "\n", $ours ) );
		}
		return $ours;
	}

	/**
	 * REST permission gate. Requires the same wp_rest nonce the frontend bundle
	 * already sends (X-WP-Nonce). The admin-ajax fallback verifies its own
	 * nonce via check_ajax_referer(); this brings the REST transport to parity
	 * so neither path is reachable without a session-bound token.
	 *
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public function rest_permission( \WP_REST_Request $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error(
				'captchapress_bad_nonce',
				__( 'Error: Invalid or expired session. Reload the page and try again.', 'karina-captcha' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Max challenge refreshes allowed per client IP per window, and the window
	 * length in seconds. Refreshing is a deliberate user action (clicking the
	 * reload icon), so the default cap is generous for humans yet far below what
	 * a farming bot needs. Both are filter-tunable for sites behind shared NAT.
	 */
	private static function refresh_rate_max() {
		return (int) apply_filters( 'captchapress_refresh_rate_max', (int) Settings::get( 'refresh_rate_max', 20 ) );
	}

	private static function refresh_rate_window() {
		return (int) apply_filters( 'captchapress_refresh_rate_window', (int) Settings::get( 'refresh_rate_window', 60 ) );
	}

	public function register_assets() {
		wp_register_style(
			self::HANDLE_CSS,
			CAPTCHAPRESS_URL . 'assets/css/captcha.css',
			array(),
			CAPTCHAPRESS_VERSION,
		);
		wp_register_script(
			self::HANDLE_JS,
			CAPTCHAPRESS_URL . 'assets/js/captchapress.js',
			array(),
			CAPTCHAPRESS_VERSION,
			true
		);
		wp_localize_script(
			self::HANDLE_JS,
			'CaptchaPressData',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'refreshAct'    => self::AJAX_REFRESH,
				'verifyAct'     => self::AJAX_VERIFY,
				'restUrl'       => rest_url( self::REST_NAMESPACE . self::REST_ROUTE ),
				'restVerifyUrl' => rest_url( self::REST_NAMESPACE . self::REST_ROUTE_VERIFY ),
				'restNonce'     => wp_create_nonce( 'wp_rest' ),
				'sessionAct'    => self::AJAX_SESSION,
				'restSessionUrl' => rest_url( self::REST_NAMESPACE . self::REST_ROUTE_SESSION ),
				'ttl'           => (int) Settings::get( 'token_lifetime', 120 ),
				// wpDiscuz AJAX actions whose completion should reload the captcha.
				'wpdiscuzActions' => array_values( (array) apply_filters( 'captchapress_wpdiscuz_ajax_actions', array( 'wpdAddComment' ) ) ),
				'i18n'          => array(
					'invalid'      => __( 'Error: The security code is incorrect.', 'karina-captcha' ),
					'required'     => __( 'Please complete the security check before submitting.', 'karina-captcha' ),
					'expired'      => __( 'The security check expired. Please solve the new challenge.', 'karina-captcha' ),
					'retry'        => __( 'The security code was not correct. Please solve the new challenge and submit again.', 'karina-captcha' ),
					'reload'       => __( 'Reload captcha', 'karina-captcha' ),
					'verify'       => __( 'Verify', 'karina-captcha' ),
					// translators: %s: color name.
					'shapes'       => __( 'Select all %s shapes', 'karina-captcha' ),
					'text'         => __( 'Type the characters you see', 'karina-captcha' ),
					'refreshError' => __( 'Could not refresh. Click the icon to try again.', 'karina-captcha' ),
					'shapesError'  => __( 'That selection was not correct. Here is a new challenge — please try again.', 'karina-captcha' ),
					'shapesEmpty'  => __( 'Please select at least one shape first.', 'karina-captcha' ),
					'loading'      => __( 'Loading the security check…', 'karina-captcha' ),
					'bypass'       => __( 'The security check is unavailable right now. You can submit the form.', 'karina-captcha' ),
				),
			)
		);
	}

	/**
	 * Fetch a challenge from the API for a refresh request. Shared by both
	 * transports. The local per-IP limit runs FIRST, so a bot hammering this
	 * endpoint is refused here and never reaches (or costs anything on) the API.
	 *
	 * @param string $style Requested style ('' = the default style).
	 * @return array{token:string,style:string,public:array,html:string}|\WP_Error
	 */
	private static function fetch_challenge( $style ) {
		if ( ! RateLimiter::check( 'refresh', self::refresh_rate_max(), self::refresh_rate_window() ) ) {
			return new \WP_Error(
				'captchapress_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'karina-captcha' ),
				array( 'status' => 429 )
			);
		}

		$style     = '' !== (string) $style ? Settings::sanitize_style( $style ) : Settings::get( 'style' );
		$challenge = ApiClient::challenge( $style, RateLimiter::client_ip() );
		if ( is_wp_error( $challenge ) ) {
			return $challenge;
		}

		return array(
			'token'  => $challenge['token'],
			'style'  => $challenge['style'],
			'public' => $challenge['public'],
			'html'   => $challenge['html'],
			'ttl'    => $challenge['expires_in'],
		);
	}

	/**
	 * The `data` of a failed refresh. `bypass` tells the widget that the API is
	 * down and this site fails open: it lets the visitor submit without a
	 * challenge (the server accepts token-less submissions while the API is down,
	 * see Validator).
	 *
	 * @param \WP_Error $error Failure.
	 * @return array{message:string,code:string,bypass:bool}
	 */
	private static function failure_payload( \WP_Error $error ) {
		$data = $error->get_error_data();

		return array(
			'message' => $error->get_error_message(),
			'code'    => $error->get_error_code(),
			'bypass'  => ! empty( $data['service'] ) && Settings::fails_open(),
		);
	}

	public function ajax_refresh() {
		self::send_nocache_headers();
		check_ajax_referer( 'captchapress_refresh', 'nonce' );

		$style = isset( $_POST['style'] ) ? sanitize_key( wp_unslash( $_POST['style'] ) ) : '';
		$data  = self::fetch_challenge( $style );
		if ( is_wp_error( $data ) ) {
			$status = (int) ( isset( $data->get_error_data()['status'] ) ? $data->get_error_data()['status'] : 200 );
			wp_send_json_error( self::failure_payload( $data ), $status );
		}
		wp_send_json_success( $data );
	}

	/**
	 * REST equivalent of ajax_refresh(). Same `{ success, data }` envelope, so
	 * the script doesn't need to know which transport carried the response.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function rest_refresh( \WP_REST_Request $request ) {
		self::send_nocache_headers();

		$data = self::fetch_challenge( (string) $request->get_param( 'style' ) );
		if ( is_wp_error( $data ) ) {
			$response = self::nocache_response( array( 'success' => false, 'data' => self::failure_payload( $data ) ) );
			$error    = $data->get_error_data();
			if ( ! empty( $error['status'] ) ) {
				$response->set_status( (int) $error['status'] );
			}
			return $response;
		}

		return self::nocache_response( array( 'success' => true, 'data' => $data ) );
	}

	/**
	 * Interactive answer check (admin-ajax transport). Used by the shapes
	 * Confirm button and comment pre-validation to tell the visitor whether
	 * their answer is right, WITHOUT spending the token -- the host form's own
	 * submit is still the authoritative, spending check.
	 */
	public function ajax_verify() {
		self::send_nocache_headers();
		check_ajax_referer( 'captchapress_refresh', 'nonce' );

		if ( ! RateLimiter::check( 'verify', self::refresh_rate_max(), self::refresh_rate_window() ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Too many requests. Please wait a moment and try again.', 'karina-captcha' ) ),
				429
			);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above via check_ajax_referer.
		$data = self::run_answer_check(
			isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '',
			isset( $_POST['answer'] ) ? Validator::sanitize_answer( sanitize_text_field( wp_unslash( $_POST['answer'] ) ) ) : '',
			isset( $_POST['trajectory'] ) ? Validator::sanitize_trajectory( sanitize_text_field( wp_unslash( $_POST['trajectory'] ) ) ) : '[]'
		);
		// phpcs:enable
		wp_send_json_success( $data );
	}

	/**
	 * REST equivalent of ajax_verify(). Same `{ success, data:{ correct } }`
	 * envelope as the admin-ajax path.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_verify( \WP_REST_Request $request ) {
		self::send_nocache_headers();
		if ( ! RateLimiter::check( 'verify', self::refresh_rate_max(), self::refresh_rate_window() ) ) {
			return new \WP_Error(
				'captchapress_rate_limited',
				__( 'Too many requests. Please wait a moment and try again.', 'karina-captcha' ),
				array( 'status' => 429 )
			);
		}

		// Sanitized by the route's sanitize_callbacks.
		$data = self::run_answer_check(
			(string) $request->get_param( 'token' ),
			(string) $request->get_param( 'answer' ),
			(string) $request->get_param( 'trajectory' )
		);

		return self::nocache_response(
			array(
				'success' => true,
				'data'    => $data,
			)
		);
	}

	/**
	 * Shared, non-spending answer check for the verify endpoints. The API burns
	 * the token on a wrong answer, so the same challenge can't be probed again;
	 * a correct answer leaves it for the host form's spending verify on submit.
	 *
	 * @param string $token      Token.
	 * @param string $answer     Answer field value.
	 * @param string $trajectory JSON trajectory.
	 * @return array{correct:bool,reason?:string,message?:string}
	 */
	private static function run_answer_check( $token, $answer, $trajectory ) {
		$result = Validator::peek(
			array(
				'captchapress_token'      => $token,
				'captchapress_answer'     => $answer,
				'captchapress_trajectory' => $trajectory,
				'captchapress_hp'         => '', // This endpoint isn't the honeypot surface.
			)
		);

		if ( ! is_wp_error( $result ) ) {
			return array( 'correct' => true );
		}

		$code = $result->get_error_code();
		if ( 'captchapress_rate_limited' === $code ) {
			return array(
				'correct' => false,
				'reason'  => 'rate_limited',
				'message' => $result->get_error_message(),
			);
		}

		// 'expired' covers a token that timed out, was already used or never
		// existed -- so the widget can say "expired" rather than "wrong". It
		// reveals nothing about the answer.
		$stale = in_array( $code, array( 'captchapress_expired_token', 'captchapress_missing_token', 'captchapress_unavailable' ), true );
		return array(
			'correct' => false,
			'reason'  => $stale ? 'expired' : 'incorrect',
		);
	}

	/**
	 * Render a captcha widget. Outputs HTML.
	 *
	 * The widget is rendered EMPTY: the browser fetches its challenge (through
	 * this site, from the API) when the visitor starts using the form. Page
	 * views therefore never call the API, pages stay fast, and a page served
	 * from a full-page cache never carries a stale or shared challenge.
	 *
	 * @param array $atts Supported keys:
	 *   - style   (string) Explicit style slug; wins over everything else.
	 *   - context (string) Integration key of the hosting form (wp_login,
	 *                      wp_comment, contact_form_7, wpforms ...). Used to look
	 *                      up the per-form style when no explicit style is given.
	 *   - form_id (int)    Host-plugin form id, passed to the
	 *                      captchapress_form_style filter.
	 *   - error   (string) Error notice to show beneath the widget on load
	 *                      (used after a failed no-JS comment submission).
	 * @return string
	 */
	public function render( $atts = array() ) {
		$context = isset( $atts['context'] ) ? (string) $atts['context'] : '';
		$form_id = isset( $atts['form_id'] ) ? $atts['form_id'] : 0;
		$error   = isset( $atts['error'] ) ? (string) $atts['error'] : '';
		$style   = isset( $atts['style'] ) && '' !== $atts['style']
			? Settings::sanitize_style( $atts['style'] )
			: Settings::style_for( $context, $form_id );

		// Read by wrapper.php (data-* attributes + the inline error slot).
		$token      = '';
		$ajax_nonce = wp_create_nonce( 'captchapress_refresh' );
		$captchapress_meta    = array(
			'context'     => $context,
			'issued'      => time(),
			'ttl'         => (int) Settings::get( 'token_lifetime', 120 ),
			'lazy'        => true,
			'prevalidate' => self::prevalidates( $context ),
			'error'       => $error,
		);

		wp_enqueue_style( self::HANDLE_CSS );
		wp_enqueue_script( self::HANDLE_JS );

		ob_start();
		$view = CAPTCHAPRESS_DIR . 'app/Views/captcha/wrapper.php';
		if ( is_readable( $view ) ) {
			include $view;
		}
		return ob_get_clean();
	}

	/**
	 * Whether the form hosting this widget gets client-side pre-validation: on
	 * submit the answer is checked against the non-consuming verify endpoint
	 * first, and a wrong/empty/expired answer is reported inline beneath the
	 * captcha (with a fresh challenge) instead of a full-page error.
	 *
	 * Enabled for comment forms, whose server-side failure path is a page
	 * reload; other integrations already show errors inline natively.
	 *
	 * @param string $context Integration key.
	 * @return bool
	 */
	private static function prevalidates( $context ) {
		/**
		 * Filter the integration contexts that use client-side pre-validation.
		 *
		 * @param string[] $contexts Default: wp_comment, wpdiscuz.
		 */
		$contexts = (array) apply_filters( 'captchapress_prevalidate_contexts', array( 'wp_comment', 'wpdiscuz' ) );
		return '' !== $context && in_array( $context, $contexts, true );
	}

	/**
	 * Verify the captcha of the current form submission, spending its token.
	 * For custom form handlers.
	 *
	 * @param array|null $request Submitted fields (unslashed). Leave out to read
	 *                            the captcha fields of the current POST request.
	 * @return true|\WP_Error
	 */
	public static function verify_request( $request = null ) {
		return Validator::verify( is_array( $request ) ? $request : Validator::posted_fields() );
	}
}
