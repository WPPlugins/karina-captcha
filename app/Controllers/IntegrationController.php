<?php
/**
 * Form integration controller. Hooks the captcha into:
 *   - WordPress core: login, registration, lost-password, comments
 *   - WooCommerce: login, register, checkout, lost-password
 *   - Contact Form 7
 *   - Gravity Forms
 *   - WPForms (Lite and Pro)
 *   - Digits
 *   - wpDiscuz (comment & reply forms)
 *
 * Every rendered widget is tagged with the integration ("context") it belongs
 * to, so each form can serve its own captcha style (Settings::style_for()).
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Controllers;

use CaptchaPress\Models\RateLimiter;
use CaptchaPress\Models\Settings;
use CaptchaPress\Models\Validator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class IntegrationController {

	/**
	 * Set when the captcha fails during Gravity Forms validation, so the
	 * gform_validation_message filter knows to emit our error text.
	 *
	 * @var bool
	 */
	private $gf_failed = false;

	/**
	 * Render hook => integration key. render_field() is shared by all of these
	 * hooks (a single callable lets WordPress de-duplicate it when two
	 * integrations attach to the same hook), so it uses the hook currently
	 * firing to work out which form -- and therefore which style -- it serves.
	 *
	 * @var array<string,string>
	 */
	private static $hook_contexts = array(
		'login_form'                             => 'wp_login',
		'register_form'                          => 'wp_register',
		'lostpassword_form'                      => 'wp_lost_password',
		'comment_form'                           => 'wp_comment',
		'woocommerce_login_form'                 => 'wc_login',
		'woocommerce_register_form'              => 'wc_register',
		'woocommerce_review_order_before_submit' => 'wc_checkout',
		'woocommerce_lostpassword_form'          => 'wc_lost_password',
	);

	/**
	 * Hooks the Digits integration renders through (set in digits_register()).
	 *
	 * @var array<string,bool>
	 */
	private $digits_hooks = array();

	/**
	 * Set once the comment-form captcha has been rendered on this request, so
	 * the comment_form fallback never renders a second widget.
	 *
	 * @var bool
	 */
	private $comment_rendered = false;

	/**
	 * Comment data restored after a failed no-JS submission (see
	 * comment_error_bootstrap()). Null when there is nothing to restore.
	 *
	 * @var array|null
	 */
	private $comment_restore = null;

	/**
	 * Whether the wpDiscuz integration is wired up on this request.
	 *
	 * @var bool
	 */
	private $wpdiscuz_on = false;

	/**
	 * Result of the wpDiscuz captcha check for this request (null = not run).
	 * Several hooks guard the same submission; the check runs once.
	 *
	 * @var true|\WP_Error|null
	 */
	private $wpdiscuz_result = null;

	/** Query arg carrying the restore key after a failed comment submission. */
	const COMMENT_ERROR_ARG = 'captchapress_error';

	/** Transient prefix for restore data (covered by uninstall.php's cleanup). */
	const COMMENT_RESTORE_PREFIX = 'captchapress_cerr_';

	public function register() {
		$s = Settings::all();

		// Master gate (runs on every request). Validates any POST that carries
		// our captcha token and blocks the request before it reaches the
		// hosting form's handler if validation fails. Per-integration hooks
		// below still run for forms that have a native error-display channel
		// (WP login, register, lost-password, comments, WC, CF7, GF) so users
		// see the captcha error inline rather than via wp_die. Validator memoises
		// each token's result within a request, so both layers can call verify()
		// safely.
		add_action( 'init', array( $this, 'global_gate' ), 1 );

		// --- WordPress core ---
		if ( ! empty( $s['wp_login'] ) ) {
			add_action( 'login_form', array( $this, 'render_field' ) );
			// Priority 50 runs AFTER wp_authenticate_username_password (20)
			// and wp_authenticate_email_password (20). Those callbacks
			// unconditionally overwrite $user via get_user_by(), so a captcha
			// error returned at priority 1 was being silently discarded when
			// credentials happened to be valid (the user got logged in
			// despite a wrong captcha). Returning the captcha error at
			// priority 50 guarantees it wins over any credential result.
			add_filter( 'authenticate', array( $this, 'verify_wp_login' ), 50, 3 );
		}
		if ( ! empty( $s['wp_register'] ) ) {
			add_action( 'register_form', array( $this, 'render_field' ) );
			add_filter( 'registration_errors', array( $this, 'verify_wp_register' ), 10, 3 );
		}
		if ( ! empty( $s['wp_lost_password'] ) ) {
			add_action( 'lostpassword_form', array( $this, 'render_field' ) );
			add_action( 'lostpassword_post', array( $this, 'verify_wp_lostpassword' ) );
		}
		if ( ! empty( $s['wp_comment'] ) ) {
			// Render directly above the submit button. comment_form_submit_field
			// is the last markup comment_form() builds before the button, so the
			// widget lands between the fields and "Post Comment" on every theme
			// that uses comment_form(). The old comment_form action (which fires
			// AFTER the button) stays as a fallback for hand-built comment forms
			// that call do_action( 'comment_form' ) but never build a submit field.
			add_filter( 'comment_form_submit_field', array( $this, 'comment_submit_field' ), 10, 2 );
			add_action( 'comment_form', array( $this, 'comment_form_fallback' ) );
			add_action( 'comment_form_after', array( $this, 'comment_form_reset' ) );
			add_filter( 'preprocess_comment', array( $this, 'verify_wp_comment' ) );
			// No-JS failure fallback: restore the visitor's comment + show the
			// error inline after the redirect back to the post.
			add_action( 'template_redirect', array( $this, 'comment_error_bootstrap' ), 1 );
		}

		// --- wpDiscuz (AJAX comment & reply forms) ---
		// Wired on `init` so wpDiscuz's classes are loaded and we only attach
		// when it is actually active (same pattern as Digits below).
		if ( ! empty( $s['wpdiscuz'] ) ) {
			add_action( 'init', array( $this, 'wpdiscuz_register' ), 20 );
		}

		// --- WooCommerce ---
		if ( ! empty( $s['wc_login'] ) ) {
			add_action( 'woocommerce_login_form', array( $this, 'render_field' ) );
			add_filter( 'woocommerce_process_login_errors', array( $this, 'verify_wc_login' ), 10, 3 );
		}
		if ( ! empty( $s['wc_register'] ) ) {
			add_action( 'woocommerce_register_form', array( $this, 'render_field' ) );
			add_filter( 'woocommerce_process_registration_errors', array( $this, 'verify_wc_register' ), 10, 4 );
		}
		if ( ! empty( $s['wc_checkout'] ) ) {
			add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_field' ) );
			add_action( 'woocommerce_checkout_process', array( $this, 'verify_wc_checkout' ) );
		}
		if ( ! empty( $s['wc_lost_password'] ) ) {
			add_action( 'woocommerce_lostpassword_form', array( $this, 'render_field' ) );
			add_action( 'lostpassword_post', array( $this, 'verify_wp_lostpassword' ) );
		}

		// --- Contact Form 7 ---
		if ( ! empty( $s['contact_form_7'] ) ) {
			add_filter( 'wpcf7_form_elements', array( $this, 'cf7_inject' ) );
			add_filter( 'wpcf7_validate', array( $this, 'cf7_validate' ), 20, 2 );
		}

		// --- Gravity Forms ---
		if ( ! empty( $s['gravity_forms'] ) ) {
			add_filter( 'gform_submit_button', array( $this, 'gf_inject' ), 10, 2 );
			add_filter( 'gform_validation', array( $this, 'gf_validate' ) );
		}

		// --- WPForms (Lite + Pro) ---
		// wpforms_display_submit_before fires inside the form, right before the
		// submit button (on the last page of multi-page forms). wpforms_process
		// is WPForms' documented custom-validation hook; an entry in
		// process->errors[form_id] stops the submission and is shown inline,
		// for both AJAX and regular (page reload) submissions.
		if ( ! empty( $s['wpforms'] ) ) {
			add_action( 'wpforms_display_submit_before', array( $this, 'wpforms_inject' ), 10, 1 );
			add_action( 'wpforms_process', array( $this, 'wpforms_validate' ), 10, 3 );
		}

		// --- Digits (mobile OTP login / registration) ---
		// Digits loads its own code on plugins_loaded; defer our wiring to `init`
		// so its functions/constants exist and we only attach when it is active.
		if ( ! empty( $s['digits'] ) ) {
			add_action( 'init', array( $this, 'digits_register' ), 20 );
		}
	}

	/**
	 * Wire CaptchaPress into the Digits plugin, if Digits is actually active.
	 *
	 * Digits drives its mobile-OTP login/registration through admin-ajax. The
	 * security-critical step is the one that triggers the OTP SMS (a bot hitting
	 * it repeatedly = SMS flooding / cost), so that is exactly where we gate.
	 *
	 * Hook and action names are verified against Digits 7.9.x and exposed through
	 * filters (captchapress_digits_render_hooks / _ajax_actions / _is_active /
	 * _error_response / _rate_max / _rate_window) so they can be adjusted if a
	 * future Digits version renames them.
	 */
	public function digits_register() {
		if ( ! self::digits_is_active() ) {
			return;
		}

		// 1) Render the captcha widget inside the Digits forms. Digits fires the
		// standard WordPress login_form / register_form actions inside its own
		// login and registration markup (includes/forms.php), so the widget lands
		// inside the <form> and its hidden fields get serialized into the submit.
		// We reuse the same render_field callback as the WP-core integration, so
		// if both are enabled WordPress de-duplicates it (no double render).
		$render_hooks = apply_filters(
			'captchapress_digits_render_hooks',
			array( 'login_form', 'register_form' )
		);
		foreach ( (array) $render_hooks as $hook ) {
			$this->digits_hooks[ (string) $hook ] = true;
			add_action( $hook, array( $this, 'render_field' ) );
		}

		// 2) Gate the OTP-send AJAX. In Digits, the step that triggers the SMS for
		// login, registration AND forgot-password is the `digits_check_mob` action
		// (includes/login.php); `digits_login_user` is the password-login path.
		// Digits submits via jQuery serializeArray(), so our captcha fields arrive
		// in $_POST. We hook these actions at priority 1 -- ahead of Digits' own
		// priority-10 handler -- and fail CLOSED, so a failed captcha stops the SMS
		// from ever being sent.
		$ajax_actions = apply_filters(
			'captchapress_digits_ajax_actions',
			array( 'digits_check_mob', 'digits_login_user' )
		);
		foreach ( (array) $ajax_actions as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, 'digits_ajax_guard' ), 1 );
			add_action( 'wp_ajax_nopriv_' . $action, array( $this, 'digits_ajax_guard' ), 1 );
		}

		// 3) Digits commonly renders its form inside an AJAX-loaded modal that can
		// open on ANY page. A wp_enqueue_script fired during that modal AJAX would
		// never reach the already-rendered page, so when the Digits integration is
		// on we enqueue the captcha assets up front. The JS MutationObserver then
		// initializes the widget whenever the modal injects it.
		add_action( 'wp_enqueue_scripts', array( $this, 'digits_enqueue_assets' ), 20 );
		add_action( 'login_enqueue_scripts', array( $this, 'digits_enqueue_assets' ), 20 );
	}

	/**
	 * Ensure the captcha CSS/JS (and its localized data) are present on the page
	 * before a Digits modal can inject the widget markup. The handles are
	 * registered by CaptchaController on wp_enqueue_scripts (priority 10); we
	 * enqueue at 20 so registration has already happened.
	 */
	public function digits_enqueue_assets() {
		wp_enqueue_style( CaptchaController::HANDLE_CSS );
		wp_enqueue_script( CaptchaController::HANDLE_JS );
	}

	/**
	 * "Is Digits installed and active" check, using functions Digits defines at
	 * load time (verified against Digits 7.9.x). Filterable so a site can force
	 * the answer if a future version renames these.
	 *
	 * @return bool
	 */
	private static function digits_is_active() {
		$active = function_exists( 'digits_check_mob' )
			|| function_exists( 'digit_get_login_fields' )
			|| function_exists( 'digits_version' );
		return (bool) apply_filters( 'captchapress_digits_is_active', $active );
	}

	/**
	 * Captcha gate that runs on Digits' submit AJAX, before Digits processes it.
	 *
	 * Only acts on a step that actually carries our captcha fields. Two important
	 * design choices:
	 *
	 *  - We validate with the NON-consuming peek() rather than verify(). Digits'
	 *    OTP-verification round-trip can resend the same form (and thus the same
	 *    token); consuming the single-use token on the first step would then make
	 *    that second step fail and break the login. peek() still demands a valid,
	 *    unexpired, human-solved challenge.
	 *  - To compensate for not consuming the token, we rate-limit OTP sends per
	 *    IP. That is the real anti-abuse win here anyway: it stops a bot (or a
	 *    replayed solved token) from flooding a victim with SMS / burning credits.
	 *
	 * On failure we emit an error in several shapes Digits' frontend has used
	 * across versions, then exit (wp_send_json -> wp_die) so Digits' own handler
	 * never runs and no SMS is sent.
	 */
	public function digits_ajax_guard() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- presence detection; Digits supplies its own nonce, we only check the captcha.
		$has_captcha = ! empty( $_POST['captchapress_token'] ) || ! empty( $_POST['captchapress_guard'] );
		if ( ! $has_captcha ) {
			return; // Not the captcha-bearing step -> let Digits proceed.
		}

		// Per-IP throttle on OTP sends (anti SMS-flooding). Reuses the refresh
		// rate settings by default; override with the dedicated filters.
		$max = (int) apply_filters( 'captchapress_digits_rate_max', (int) Settings::get( 'refresh_rate_max', 20 ) );
		$win = (int) apply_filters( 'captchapress_digits_rate_window', (int) Settings::get( 'refresh_rate_window', 60 ) );

		if ( ! RateLimiter::check( 'digits_otp', $max, $win ) ) {
			$check = new \WP_Error( 'captchapress_rate_limited', __( 'Too many requests. Please wait a moment and try again.', 'karina-captcha' ) );
		} else {
			$check = Validator::peek( Validator::posted_fields() ); // Non-consuming.
		}
		// phpcs:enable
		if ( ! is_wp_error( $check ) ) {
			return; // Passed -> hand control to Digits' own handler.
		}

		$message = $check->get_error_message();
		if ( '' === $message ) {
			$message = __( 'Error: The security code is incorrect.', 'karina-captcha' );
		}

		// Digits' form JS handles an error as { success:false, data:{ message } }
		// -- it reads res.data.message (includes/.../login.js). That is exactly the
		// shape wp_send_json_error() produces, so the message surfaces inline in
		// the Digits form. wp_send_json_error() calls wp_die(), so Digits' own
		// priority-10 handler never runs and no SMS is sent.
		$response = apply_filters(
			'captchapress_digits_error_response',
			array( 'success' => false, 'data' => array( 'message' => $message ) ),
			$message
		);
		wp_send_json( $response );
	}

	public function render_field() {
		$captcha = new CaptchaController();
		$html    = $captcha->render( array( 'context' => $this->current_context() ) );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() returns trusted HTML, escaped inside the wrapper.php template.
	}

	/**
	 * Work out which integration the currently-firing render hook belongs to.
	 *
	 * login_form / register_form are shared by wp-login.php and Digits (Digits
	 * fires them inside its own forms, usually in a front-end modal). On
	 * wp-login.php they belong to the WordPress core form when that integration
	 * is on; anywhere else -- or when only Digits is on -- they belong to Digits.
	 *
	 * @return string Integration key, or '' when unknown (=> default style).
	 */
	private function current_context() {
		$hook = (string) current_filter();
		$core = isset( self::$hook_contexts[ $hook ] ) ? self::$hook_contexts[ $hook ] : '';

		if ( isset( $this->digits_hooks[ $hook ] ) ) {
			$on_wp_login = isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'];
			$core_on     = '' !== $core && ! empty( Settings::get( $core ) );
			if ( ! $on_wp_login || ! $core_on ) {
				return 'digits';
			}
		}

		return $core;
	}

	private function check_post() {
		return Validator::verify( Validator::posted_fields() );
	}

	/**
	 * The error a native form channel shows. Keeps the validator's message, so
	 * a fail-closed outage reads "temporarily unavailable", not "incorrect".
	 *
	 * @param \WP_Error|null $check Failed check.
	 * @return \WP_Error
	 */
	private static function captcha_error( $check = null ) {
		$message = is_wp_error( $check ) ? $check->get_error_message() : '';
		return new \WP_Error( 'captchapress', '' !== $message ? $message : __( 'Error: The security code is incorrect.', 'karina-captcha' ) );
	}

	/**
	 * Universal POST gate. Runs on every request via `init` priority 1. If the
	 * incoming POST carries our captcha token and we do NOT have a dedicated
	 * integration hook that will surface the error nicely, validate now and
	 * block with wp_die on failure.
	 *
	 * Validator memoises each token's result within a request, so per-integration hooks
	 * downstream still see the cached validation result and can format the
	 * error in their native channel (WP_Error for login, errors->add for
	 * register, $result->invalidate for CF7, etc).
	 */
	public function global_gate() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return;
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- detecting captcha presence in POST; the hosting form supplies its own nonce.
		$has_token = ! empty( $_POST['captchapress_token'] );
		// The guard field is rendered by every captcha widget (wrapper.php). Its
		// presence means a captcha WAS on the submitted form, so a missing or
		// blanked token is tampering, not a captcha-less form -> fail closed.
		$has_guard = ! empty( $_POST['captchapress_guard'] );
		// phpcs:enable

		/**
		 * Let a site declare the current POST as captcha-required even without
		 * the guard field -- e.g. a hand-built shortcode form whose markup an
		 * attacker might strip. Return true to force fail-closed enforcement.
		 * This is the robust way to protect a custom form when you can't also
		 * call CaptchaController::verify_request() in your own handler.
		 *
		 * @param bool $require Default false (gate stays fail-open for unknown forms).
		 */
		$require = (bool) apply_filters( 'captchapress_require_captcha', false );

		// No captcha marker and no declared requirement: this POST isn't one we
		// protect (a search box, another plugin's form...). Leave it alone --
		// requiring a token on every POST site-wide would break unrelated forms.
		if ( ! $has_token && ! $has_guard && ! $require ) {
			return;
		}

		// If a dedicated per-integration hook owns this request, defer to it so
		// the error shows inline in the form's native channel (and so a missing
		// token is enforced there) rather than via a bare wp_die.
		if ( $this->request_owned_by_integration() ) {
			return;
		}

		// We are the sole gate for this request. A present token must validate;
		// an absent/blanked token on a guarded or declared-required form fails
		// closed -- unless the API is down and the site fails open (Validator).
		$result = Validator::verify( Validator::posted_fields() );
		if ( ! is_wp_error( $result ) ) {
			return;
		}

		wp_die(
			esc_html( $result->get_error_message() ),
			esc_html__( 'Security Check Failed', 'karina-captcha' ),
			array( 'response' => 403, 'back_link' => true )
		);
	}

	/**
	 * Whether a dedicated per-integration hook will validate the captcha for the
	 * current POST. When true, the global gate defers so the error surfaces in
	 * the form's native channel. Mirrors exactly the set of forms we attach
	 * native validators to in register().
	 *
	 * @return bool
	 */
	private function request_owned_by_integration() {
		$s       = Settings::all();
		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';

		// phpcs:disable WordPress.Security.NonceVerification -- reading request shape only; host form owns its nonce.
		$action = isset( $_REQUEST['wp-submit'] ) || isset( $_POST['wp-submit'] )
			? ( isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login' )
			: ( isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '' );

		// wp-login.php handles login / register / lostpassword / retrievepassword.
		if ( 'wp-login.php' === $pagenow ) {
			if ( ( '' === $action || 'login' === $action ) && ! empty( $s['wp_login'] ) ) { return true; }
			if ( 'register' === $action && ! empty( $s['wp_register'] ) ) { return true; }
			if ( ( 'lostpassword' === $action || 'retrievepassword' === $action ) && ! empty( $s['wp_lost_password'] ) ) { return true; }
		}
		if ( 'wp-comments-post.php' === $pagenow && ! empty( $s['wp_comment'] ) ) {
			return true;
		}
		// wpDiscuz: its guard answers in wpDiscuz's JSON error format.
		if ( ! empty( $s['wpdiscuz'] ) && self::is_wpdiscuz_request() ) {
			return true;
		}

		// Gravity Forms: a non-AJAX submit carries gform_submit = form id. Its
		// gform_validation hook (gf_validate) surfaces the error inline, so defer
		// to it instead of killing the request with wp_die.
		if ( isset( $_POST['gform_submit'] ) && ! empty( $s['gravity_forms'] ) ) {
			return true;
		}
		// Contact Form 7: usually submits over REST/AJAX (already skipped above),
		// but cover any non-AJAX path too. Its form carries the _wpcf7 form id.
		if ( isset( $_POST['_wpcf7'] ) && ! empty( $s['contact_form_7'] ) ) {
			return true;
		}
		// WPForms: a non-AJAX submit posts wpforms[id]. Its wpforms_process hook
		// (wpforms_validate) shows the error inside the form, so defer to it.
		if ( isset( $_POST['wpforms']['id'] ) && ! empty( $s['wpforms'] ) ) {
			return true;
		}

		// WooCommerce form processors run on front-end pages, not a dedicated URL.
		// Each WC form embeds a recognisable nonce field, so we can detect them.
		if ( isset( $_POST['woocommerce-login-nonce'] ) && ! empty( $s['wc_login'] ) ) { return true; }
		if ( isset( $_POST['woocommerce-register-nonce'] ) && ! empty( $s['wc_register'] ) ) { return true; }
		if ( isset( $_POST['woocommerce-lost-password-nonce'] ) && ! empty( $s['wc_lost_password'] ) ) { return true; }
		if ( isset( $_POST['woocommerce-process-checkout-nonce'] ) && ! empty( $s['wc_checkout'] ) ) { return true; }
		// phpcs:enable

		return false;
	}

	/**
	 * Called via the 'authenticate' filter at priority 50.
	 *
	 * Priority 50 runs AFTER wp_authenticate_username_password / _email_password
	 * (priority 20) and wp_authenticate_application_password (30). Those core
	 * callbacks unconditionally overwrite $user via get_user_by(), so a captcha
	 * WP_Error returned earlier was being silently discarded when the
	 * credentials happened to be valid. Returning the captcha error here
	 * guarantees it wins over any credential check result.
	 *
	 * We bail out for XML-RPC, REST, application-password auth and any
	 * programmatic wp_signon() call that doesn't carry login form fields.
	 *
	 * @param null|\WP_User|\WP_Error $user
	 * @param string                  $username
	 * @param string                  $password
	 * @return null|\WP_User|\WP_Error
	 */
	public function verify_wp_login( $user, $username = '', $password = '' ) {
		if ( ! self::is_login_form_submission() ) {
			return $user;
		}
		$check = $this->check_post();
		if ( is_wp_error( $check ) ) {
			return self::captcha_error( $check );
		}
		return $user;
	}

	private static function is_login_form_submission() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- detecting form shape; host form enforces its own nonce.
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( isset( $_POST['log'] ) || isset( $_POST['user_login'] ) || isset( $_POST['username'] ) ) {
			return true;
		}
		// phpcs:enable
		return false;
	}

	public function verify_wp_register( $errors, $sanitized_user_login, $user_email ) {
		$check = $this->check_post();
		if ( is_wp_error( $check ) ) {
			$errors->add( 'captchapress', __( 'Error: The security code is incorrect.', 'karina-captcha' ) );
		}
		return $errors;
	}

	public function verify_wp_lostpassword( $errors = null ) {
		$check = $this->check_post();
		if ( is_wp_error( $check ) ) {
			if ( is_wp_error( $errors ) ) {
				$errors->add( 'captchapress', __( 'Error: The security code is incorrect.', 'karina-captcha' ) );
				return;
			}
			wp_die( esc_html__( 'Error: The security code is incorrect.', 'karina-captcha' ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * WordPress comment form
	 * ------------------------------------------------------------------- */

	/**
	 * comment_form_submit_field filter: put the captcha directly above the
	 * submit button.
	 *
	 * @param string $submit_field Submit button markup (wrapped in <p class="form-submit">).
	 * @param array  $args         comment_form() arguments.
	 * @return string
	 */
	public function comment_submit_field( $submit_field, $args = array() ) {
		if ( $this->comment_rendered || self::wpdiscuz_owns_comments() ) {
			return $submit_field;
		}
		$this->comment_rendered = true;
		return $this->comment_widget_html() . $submit_field;
	}

	/**
	 * comment_form action fallback, for custom comment forms that never run
	 * the comment_form_submit_field filter.
	 */
	public function comment_form_fallback() {
		// wpDiscuz fires do_action( 'comment_form' ) inside its own forms (and
		// in its AJAX-built edit form); those get the wpDiscuz integration's
		// widget, never the core one.
		if ( $this->comment_rendered || self::wpdiscuz_owns_comments() || wp_doing_ajax() ) {
			return;
		}
		$this->comment_rendered = true;
		echo $this->comment_widget_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() returns trusted HTML
	}

	/**
	 * comment_form_after: re-arm for the next comment_form() on the page.
	 */
	public function comment_form_reset() {
		$this->comment_rendered = false;
	}

	/**
	 * @return string Captcha markup for the comment form, wrapped in a block
	 *                container so it sits on its own row above the button.
	 */
	private function comment_widget_html() {
		$atts = array( 'context' => 'wp_comment' );
		if ( is_array( $this->comment_restore ) ) {
			$atts['error'] = __( 'Error: The security code is incorrect.', 'karina-captcha' ) . ' '
				. __( 'Your comment has been kept below -- please solve the new challenge and submit again.', 'karina-captcha' );
		}
		return '<div class="captchapress-comment">' . ( new CaptchaController() )->render( $atts ) . '</div>';
	}

	/**
	 * preprocess_comment: server-side check for guest comments.
	 *
	 * The front-end script pre-validates comment forms over AJAX, so visitors
	 * normally see a wrong answer inline before anything is posted. This is the
	 * authoritative check (and the no-JS path).
	 *
	 * @param array $commentdata
	 * @return array
	 */
	public function verify_wp_comment( $commentdata ) {
		if ( is_user_logged_in() ) {
			return $commentdata;
		}

		// Pingbacks / trackbacks arrive via XML-RPC / wp-trackback.php, never
		// through a form. (wp-comments-post.php forces comment_type=comment, so
		// a form submission can't claim to be one.)
		$type = isset( $commentdata['comment_type'] ) ? (string) $commentdata['comment_type'] : '';
		if ( 'pingback' === $type || 'trackback' === $type ) {
			return $commentdata;
		}

		// wpDiscuz posts through its own AJAX action and has a dedicated
		// integration (with its own JSON error channel). Its forms never contain
		// the core comment widget, so don't apply the core check to them.
		if ( self::is_wpdiscuz_request() ) {
			if ( $this->wpdiscuz_on ) {
				$this->wpdiscuz_guard(); // Exits with a JSON error on failure.
			}
			return $commentdata;
		}

		/**
		 * Filter whether a guest comment must pass the captcha. Return false for
		 * a comment path that cannot carry the widget (e.g. a custom importer).
		 *
		 * @param bool  $enforce     Default true.
		 * @param array $commentdata Comment being saved.
		 */
		if ( ! apply_filters( 'captchapress_enforce_comment_captcha', true, $commentdata ) ) {
			return $commentdata;
		}

		$check = $this->check_post();
		if ( ! is_wp_error( $check ) ) {
			return $commentdata;
		}

		$this->comment_failure( $commentdata );
		return $commentdata; // Not reached: comment_failure() always exits.
	}

	/**
	 * Failed captcha on a comment: send the visitor back to the form instead
	 * of the bare wp_die() white page.
	 *
	 *  - XHR submissions (themes with AJAX comments) keep the legacy plain-text
	 *    403 body their scripts already display.
	 *  - Regular submissions are redirected back to the post's comment form
	 *    (#respond) with the comment, name, email and website preserved and a
	 *    clear notice beneath a fresh captcha.
	 *  - If the post URL can't be resolved, a styled error page with a back
	 *    link (form data intact in the browser history) is the last resort.
	 *
	 * @param array $commentdata
	 */
	private function comment_failure( array $commentdata ) {
		$message = __( 'Error: The security code is incorrect.', 'karina-captcha' );

		$is_xhr = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			&& 'xmlhttprequest' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) );

		$post_id = isset( $commentdata['comment_post_ID'] ) ? (int) $commentdata['comment_post_ID'] : 0;
		$url     = $post_id ? get_permalink( $post_id ) : '';

		// Only a submission that actually carried the widget (i.e. came from
		// the real form) gets the restore-and-redirect treatment. A bot posting
		// straight to wp-comments-post.php without our fields must not be able
		// to make the site store a transient per attempt.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check only.
		$from_form = ! empty( $_POST['captchapress_guard'] ) || ! empty( $_POST['captchapress_token'] );

		if ( ! $is_xhr && $url && $from_form ) {
			$key = wp_generate_password( 20, false, false );
			set_transient(
				self::COMMENT_RESTORE_PREFIX . $key,
				array(
					'post'    => $post_id,
					'content' => isset( $commentdata['comment_content'] ) ? (string) $commentdata['comment_content'] : '',
					'author'  => isset( $commentdata['comment_author'] ) ? (string) $commentdata['comment_author'] : '',
					'email'   => isset( $commentdata['comment_author_email'] ) ? (string) $commentdata['comment_author_email'] : '',
					'url'     => isset( $commentdata['comment_author_url'] ) ? (string) $commentdata['comment_author_url'] : '',
				),
				10 * MINUTE_IN_SECONDS
			);

			$args   = array( self::COMMENT_ERROR_ARG => $key );
			$parent = isset( $commentdata['comment_parent'] ) ? (int) $commentdata['comment_parent'] : 0;
			if ( $parent > 0 ) {
				$args['replytocom'] = $parent;
			}

			/**
			 * Filter the anchor the visitor is sent back to after a failed
			 * comment captcha. Default '#respond' (WordPress's comment form id).
			 *
			 * @param string $anchor
			 * @param int    $post_id
			 */
			$anchor = (string) apply_filters( 'captchapress_comment_error_anchor', '#respond', $post_id );

			/**
			 * Filter the redirect URL used after a failed comment captcha.
			 * Return '' to show the error page instead.
			 *
			 * @param string $location    Redirect URL.
			 * @param array  $commentdata Submitted comment.
			 */
			$location = (string) apply_filters( 'captchapress_comment_error_redirect', add_query_arg( $args, $url ) . $anchor, $commentdata );

			if ( '' !== $location ) {
				CaptchaController::send_nocache_headers();
				wp_safe_redirect( $location, 303 );
				exit;
			}
		}

		if ( $is_xhr ) {
			wp_die( esc_html( $message ), esc_html__( 'Security Check Failed', 'karina-captcha' ), array( 'response' => 403 ) );
		}

		wp_die(
			'<h1>' . esc_html__( 'Security Check Failed', 'karina-captcha' ) . '</h1>'
			. '<p>' . esc_html( $message ) . '</p>'
			. '<p>' . esc_html__( 'Go back, solve the new challenge and submit your comment again. Your text is still in the form.', 'karina-captcha' ) . '</p>',
			esc_html__( 'Security Check Failed', 'karina-captcha' ),
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}

	/**
	 * template_redirect: when the visitor lands back on a post after a failed
	 * no-JS comment submission, restore what they typed and flag the captcha
	 * to show the error notice. The page is marked uncacheable so neither the
	 * restored (personal) data nor the notice ever enters the page cache.
	 */
	public function comment_error_bootstrap() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only lookup of a random one-time key.
		if ( ! isset( $_GET[ self::COMMENT_ERROR_ARG ] ) ) {
			return;
		}
		$key = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET[ self::COMMENT_ERROR_ARG ] ) ) );
		// phpcs:enable

		CaptchaController::send_nocache_headers();

		if ( 20 !== strlen( $key ) ) {
			return;
		}
		$data = get_transient( self::COMMENT_RESTORE_PREFIX . $key );
		if ( ! is_array( $data ) ) {
			return;
		}
		delete_transient( self::COMMENT_RESTORE_PREFIX . $key ); // One-time.

		if ( ! empty( $data['post'] ) && (int) $data['post'] !== (int) get_queried_object_id() ) {
			return;
		}

		$this->comment_restore = $data;
		add_filter( 'wp_get_current_commenter', array( $this, 'restore_commenter' ) );
		add_filter( 'comment_form_field_comment', array( $this, 'restore_comment_field' ) );
	}

	/**
	 * Prefill name / email / website after a failed submission.
	 *
	 * @param array $commenter
	 * @return array
	 */
	public function restore_commenter( $commenter ) {
		if ( ! is_array( $this->comment_restore ) ) {
			return $commenter;
		}
		$commenter = is_array( $commenter ) ? $commenter : array();
		$map       = array(
			'comment_author'       => 'author',
			'comment_author_email' => 'email',
			'comment_author_url'   => 'url',
		);
		foreach ( $map as $field => $key ) {
			if ( '' !== (string) $this->comment_restore[ $key ] ) {
				$commenter[ $field ] = (string) $this->comment_restore[ $key ];
			}
		}
		return $commenter;
	}

	/**
	 * Prefill the comment textarea after a failed submission.
	 *
	 * @param string $field Comment textarea markup.
	 * @return string
	 */
	public function restore_comment_field( $field ) {
		if ( ! is_array( $this->comment_restore ) || '' === (string) $this->comment_restore['content'] ) {
			return $field;
		}
		$content = esc_textarea( (string) $this->comment_restore['content'] );
		$out     = preg_replace_callback(
			'#(<textarea\b[^>]*>)(.*?)(</textarea>)#is',
			static function ( $m ) use ( $content ) {
				return $m[1] . $content . $m[3];
			},
			(string) $field,
			1
		);
		return is_string( $out ) ? $out : $field;
	}

	/* ---------------------------------------------------------------------
	 * wpDiscuz
	 * ------------------------------------------------------------------- */

	/**
	 * Wire CaptchaPress into wpDiscuz's comment and reply forms, if wpDiscuz
	 * is active.
	 *
	 * Rendering: wpDiscuz fires `wpdiscuz_submit_button_before` inside every
	 * form it builds (main form and the reply-form template it clones for each
	 * "Reply" click). The front-end script detects cloned widgets (same token)
	 * and fetches each its own challenge.
	 *
	 * Validation: wpDiscuz posts comments and replies over AJAX
	 * (action `wpdAddComment`), either through admin-ajax or its own
	 * lightweight router (utils/ajax/wpdiscuz-ajax.php, which calls the
	 * handler directly, skipping wp_ajax_* hooks). We guard it at three points,
	 * all sharing one cached result: the admin-ajax action at priority 1,
	 * wpDiscuz's `wpdiscuz_before_wp_new_comment` hook, and preprocess_comment
	 * (inside wp_new_comment) as the backstop. On failure the request ends with
	 * wpDiscuz's JSON error shape, which wpDiscuz shows in its message area;
	 * the front-end script then shows the error under the captcha and loads a
	 * fresh challenge. Verified against wpDiscuz 7.7.0.
	 *
	 * Hook/action names are filterable in case a future wpDiscuz renames them.
	 */
	public function wpdiscuz_register() {
		if ( ! self::wpdiscuz_is_active() ) {
			return;
		}
		$this->wpdiscuz_on = true;

		$render_hooks = apply_filters( 'captchapress_wpdiscuz_render_hooks', array( 'wpdiscuz_submit_button_before' ) );
		foreach ( (array) $render_hooks as $hook ) {
			add_action( (string) $hook, array( $this, 'wpdiscuz_render' ), 10, 3 );
		}

		$ajax_actions = apply_filters( 'captchapress_wpdiscuz_ajax_actions', array( 'wpdAddComment' ) );
		foreach ( (array) $ajax_actions as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, 'wpdiscuz_guard' ), 1 );
			add_action( 'wp_ajax_nopriv_' . $action, array( $this, 'wpdiscuz_guard' ), 1 );
		}

		// wpdiscuz_before_wp_new_comment fires in wpDiscuz's addComment() after
		// its own field validation, right before the comment is saved.
		$validate_hooks = apply_filters( 'captchapress_wpdiscuz_validate_hooks', array( 'wpdiscuz_before_wp_new_comment', 'wpdiscuz_before_comment_post' ) );
		foreach ( (array) $validate_hooks as $hook ) {
			add_action( (string) $hook, array( $this, 'wpdiscuz_guard' ), 1, 0 );
		}

		// Only the wpDiscuz path is handled by the hook above when the core
		// comment integration is off; make sure preprocess_comment still runs
		// our backstop for wpDiscuz requests.
		if ( ! has_filter( 'preprocess_comment', array( $this, 'verify_wp_comment' ) ) ) {
			add_filter( 'preprocess_comment', array( $this, 'wpdiscuz_preprocess_comment' ) );
		}

		// wpDiscuz can build or move its forms with JavaScript (reply forms,
		// lazy-loaded comment threads), so load the captcha assets up front on
		// pages that can show comments.
		add_action( 'wp_enqueue_scripts', array( $this, 'wpdiscuz_enqueue_assets' ), 20 );
	}

	/**
	 * @return bool
	 */
	private static function wpdiscuz_is_active() {
		return (bool) apply_filters( 'captchapress_wpdiscuz_is_active', \CaptchaPress\Core\Activator::wpdiscuz_present() );
	}

	/**
	 * Whether wpDiscuz has replaced the comment template on the current page
	 * (wpDiscuz 7.x sets wpDiscuz()->isWpdiscuzLoaded for such posts).
	 *
	 * @return bool
	 */
	private static function wpdiscuz_owns_comments() {
		$owns = false;
		if ( function_exists( 'wpDiscuz' ) ) {
			$wpdiscuz = wpDiscuz();
			$owns     = is_object( $wpdiscuz ) && ! empty( $wpdiscuz->isWpdiscuzLoaded );
		}
		return (bool) apply_filters( 'captchapress_wpdiscuz_owns_comments', $owns );
	}

	/**
	 * Whether wpDiscuz's captcha is skipped for logged-in users (mirrors the
	 * core comment integration, which never challenges logged-in users).
	 *
	 * @return bool
	 */
	private static function wpdiscuz_skips_current_user() {
		return is_user_logged_in() && (bool) apply_filters( 'captchapress_wpdiscuz_skip_logged_in', true );
	}

	/**
	 * Whether the current request is a wpDiscuz comment/reply submission.
	 *
	 * @return bool
	 */
	private static function is_wpdiscuz_request() {
		// The core comment endpoint is never a wpDiscuz request, whatever the
		// POST claims -- otherwise a bot could add action=wpdAddComment to a
		// wp-comments-post.php submission to dodge the core check.
		if ( isset( $GLOBALS['pagenow'] ) && 'wp-comments-post.php' === $GLOBALS['pagenow'] ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- request routing only.
		$action  = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$has_uid = isset( $_POST['wpdiscuz_unique_id'] );
		// phpcs:enable
		$actions = array_map( 'strtolower', (array) apply_filters( 'captchapress_wpdiscuz_ajax_actions', array( 'wpdAddComment' ) ) );
		// wpDiscuz may route through admin-ajax or its own lightweight AJAX
		// handler; either way the action name (or its form id field) identifies it.
		return ( '' !== $action && in_array( $action, $actions, true ) ) || ( $has_uid && wp_doing_ajax() );
	}

	/**
	 * Render the widget inside a wpDiscuz form, above its submit button.
	 *
	 * @param mixed  $current_user wpDiscuz current user (unused).
	 * @param string $unique_id    wpDiscuz form unique id (unused).
	 * @param bool   $is_main_form Main form or reply form (unused).
	 */
	public function wpdiscuz_render( $current_user = null, $unique_id = '', $is_main_form = true ) {
		if ( self::wpdiscuz_skips_current_user() ) {
			return;
		}
		$html = ( new CaptchaController() )->render( array( 'context' => 'wpdiscuz' ) );
		echo '<div class="captchapress-wpdiscuz">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() returns trusted HTML, escaped inside the wrapper.php template.
	}

	public function wpdiscuz_enqueue_assets() {
		if ( is_singular() && comments_open() ) {
			wp_enqueue_style( CaptchaController::HANDLE_CSS );
			wp_enqueue_script( CaptchaController::HANDLE_JS );
		}
	}

	/**
	 * preprocess_comment backstop for wpDiscuz when the core comment
	 * integration (which already covers this) is off.
	 *
	 * @param array $commentdata
	 * @return array
	 */
	public function wpdiscuz_preprocess_comment( $commentdata ) {
		if ( self::is_wpdiscuz_request() ) {
			$this->wpdiscuz_guard();
		}
		return $commentdata;
	}

	/**
	 * Validate the captcha on a wpDiscuz submission. Fails closed: a guest
	 * submission without a valid, solved token is refused. On failure, ends the
	 * request with `{ success: false, data: "<message>" }` -- the shape
	 * wpDiscuz's own validators use -- so wpDiscuz displays the message and
	 * never saves the comment.
	 */
	public function wpdiscuz_guard() {
		if ( ! self::is_wpdiscuz_request() || self::wpdiscuz_skips_current_user() ) {
			return;
		}
		if ( null === $this->wpdiscuz_result ) {
			$this->wpdiscuz_result = $this->check_post();
		}
		if ( ! is_wp_error( $this->wpdiscuz_result ) ) {
			return;
		}

		$message = __( 'Error: The security code is incorrect.', 'karina-captcha' );

		/**
		 * Filter the JSON body returned to wpDiscuz when the captcha fails.
		 *
		 * wpDiscuz (7.x) treats a string `data` as a phrase key to look up in
		 * its own translations; an object with `error` is displayed as-is and
		 * `errorCode` is passed to its wpdiscuz_comment_post_error event.
		 *
		 * @param array  $response wp_send_json() payload.
		 * @param string $message  Error message.
		 */
		$response = apply_filters(
			'captchapress_wpdiscuz_error_response',
			array(
				'success' => false,
				'data'    => array(
					'errorCode' => 'captchapress_invalid',
					'error'     => $message,
				),
			),
			$message
		);
		CaptchaController::send_nocache_headers();
		wp_send_json( $response );
	}

	public function verify_wc_login( $validation_error, $username = '', $password = '' ) {
		// WC's My Account login uses wp_signon() under the hood, so our
		// 'authenticate' filter already runs. This filter (woocommerce_process_login_errors)
		// is the last gate WC checks - if a credentials error already exists,
		// we replace it with the captcha error when our check fails so the
		// user sees one consistent message.
		$check = $this->check_post();
		if ( is_wp_error( $check ) ) {
			return self::captcha_error( $check );
		}
		return $validation_error;
	}

	public function verify_wc_register( $validation_error, $username = '', $password = '', $email = '' ) {
		$check = $this->check_post();
		if ( is_wp_error( $check ) ) {
			return self::captcha_error( $check );
		}
		return $validation_error;
	}

	public function verify_wc_checkout() {
		$check = $this->check_post();
		if ( is_wp_error( $check ) && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'Error: The security code is incorrect.', 'karina-captcha' ), 'error' );
		}
	}

	public function cf7_inject( $form ) {
		$form_id = 0;
		if ( class_exists( 'WPCF7_ContactForm' ) && method_exists( 'WPCF7_ContactForm', 'get_current' ) ) {
			$current = \WPCF7_ContactForm::get_current();
			if ( is_object( $current ) && method_exists( $current, 'id' ) ) {
				$form_id = (int) $current->id();
			}
		}
		$captcha = ( new CaptchaController() )->render(
			array(
				'context' => 'contact_form_7',
				'form_id' => $form_id,
			)
		);

		// Find the submit control regardless of attribute order or element type.
		// CF7 5.x renders `<input class="..." type="submit" ...>` (class BEFORE
		// type), so a literal '<input type="submit"' match misses it and the
		// captcha ends up appended AFTER the button. A theme may also use a
		// <button type="submit">.
		if ( ! preg_match( '/<(?:input|button)\b[^>]*\btype\s*=\s*["\']submit["\']/i', $form, $m, PREG_OFFSET_CAPTURE ) ) {
			return $form . $captcha; // No submit found -> append as a last resort.
		}
		$pos = (int) $m[0][1];

		// If the submit sits inside a <p> wrapper (CF7's default layout), inject
		// before that <p> so we don't nest the widget's block markup in a <p>.
		if ( preg_match_all( '/<p\b[^>]*>/i', substr( $form, 0, $pos ), $pm, PREG_OFFSET_CAPTURE ) ) {
			$last    = end( $pm[0] );
			$p_start = (int) $last[1];
			if ( false === strpos( substr( $form, $p_start, $pos - $p_start ), '</p>' ) ) {
				$pos = $p_start;
			}
		}

		return substr( $form, 0, $pos ) . $captcha . substr( $form, $pos );
	}

	public function cf7_validate( $result, $tags ) {
		$check = $this->check_post();
		if ( is_wp_error( $check ) && is_object( $result ) && method_exists( $result, 'invalidate' ) ) {
			$result->invalidate( '', __( 'Error: The security code is incorrect.', 'karina-captcha' ) );
		}
		return $result;
	}

	public function gf_inject( $button, $form ) {
		$captcha = ( new CaptchaController() )->render(
			array(
				'context' => 'gravity_forms',
				'form_id' => ( is_array( $form ) && isset( $form['id'] ) ) ? (int) $form['id'] : 0,
			)
		);
		return $captcha . $button;
	}

	public function gf_validate( $validation_result ) {
		$check = $this->check_post();
		if ( is_wp_error( $check ) ) {
			// Mark the submission invalid so Gravity Forms re-renders the form in
			// place (no page kill), and register the message filter so our reason
			// shows in GF's own validation banner above the form.
			$validation_result['is_valid'] = false;
			$this->gf_failed               = true;
			add_filter( 'gform_validation_message', array( $this, 'gf_validation_message' ), 10, 2 );
		}
		return $validation_result;
	}

	/**
	 * Supplies the captcha failure text to Gravity Forms' validation banner.
	 * Markup carries both the GF 2.5+ and legacy classes so it picks up GF's
	 * native error styling across versions.
	 *
	 * @param string $message Existing validation message HTML.
	 * @param array  $form    GF form array (unused).
	 * @return string
	 */
	public function gf_validation_message( $message, $form = array() ) {
		if ( empty( $this->gf_failed ) ) {
			return $message;
		}
		return '<div class="gform_validation_errors validation_error">'
			. esc_html__( 'Error: The security code is incorrect.', 'karina-captcha' )
			. '</div>';
	}

	/**
	 * Render the captcha inside a WPForms form, just before the submit button.
	 * Wrapped in a full-width block so it sits above the button whatever layout
	 * the WPForms theme gives the submit container.
	 *
	 * @param array $form_data WPForms form data.
	 */
	public function wpforms_inject( $form_data = array() ) {
		$captcha = ( new CaptchaController() )->render(
			array(
				'context' => 'wpforms',
				'form_id' => self::wpforms_form_id( $form_data ),
			)
		);
		echo '<div class="captchapress-wpforms">' . $captcha . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() returns trusted HTML
	}

	/**
	 * WPForms validation (wpforms_process). On failure we register a form-level
	 * error; WPForms then refuses the entry and shows the message next to the
	 * submit button (AJAX and non-AJAX submissions alike). After an AJAX failure
	 * the frontend script swaps in a fresh challenge, since the token was spent.
	 *
	 * @param array $fields    Processed fields.
	 * @param array $entry     Raw entry.
	 * @param array $form_data WPForms form data.
	 */
	public function wpforms_validate( $fields = array(), $entry = array(), $form_data = array() ) {
		$check = $this->check_post();
		if ( ! is_wp_error( $check ) ) {
			return;
		}

		$process = self::wpforms_process_handler();
		if ( ! is_object( $process ) ) {
			// Can't reach WPForms' error channel (unexpected version) -- still
			// refuse the submission rather than let it through.
			wp_die(
				esc_html__( 'Error: The security code is incorrect.', 'karina-captcha' ),
				esc_html__( 'Security Check Failed', 'karina-captcha' ),
				array( 'response' => 403, 'back_link' => true )
			);
		}

		$form_id = self::wpforms_form_id( $form_data );
		if ( ! isset( $process->errors ) || ! is_array( $process->errors ) ) {
			$process->errors = array();
		}
		$process->errors[ $form_id ]['footer'] = esc_html__( 'Error: The security code is incorrect.', 'karina-captcha' );
	}

	/**
	 * @param mixed $form_data WPForms form data array.
	 * @return int
	 */
	private static function wpforms_form_id( $form_data ) {
		return ( is_array( $form_data ) && isset( $form_data['id'] ) ) ? absint( $form_data['id'] ) : 0;
	}

	/**
	 * WPForms' form-processing object across versions: wpforms()->get() (1.8+),
	 * wpforms()->obj() (1.7.x) or the legacy public ->process property.
	 *
	 * @return object|null
	 */
	private static function wpforms_process_handler() {
		if ( ! function_exists( 'wpforms' ) ) {
			return null;
		}
		$wpforms = wpforms();
		if ( ! is_object( $wpforms ) ) {
			return null;
		}
		if ( method_exists( $wpforms, 'get' ) ) {
			$process = $wpforms->get( 'process' );
			if ( is_object( $process ) ) {
				return $process;
			}
		}
		if ( method_exists( $wpforms, 'obj' ) ) {
			$process = $wpforms->obj( 'process' );
			if ( is_object( $process ) ) {
				return $process;
			}
		}
		if ( property_exists( $wpforms, 'process' ) && is_object( $wpforms->process ) ) {
			return $wpforms->process;
		}
		return null;
	}
}
