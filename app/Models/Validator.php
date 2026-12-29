<?php
/**
 * Captcha validation for form submissions.
 *
 * The answer is judged by the CaptchaPress API (see ApiClient): this site never
 * holds a challenge's solution. What stays local is everything that can be
 * decided for free, before a token is spent:
 *
 *   - the honeypot,
 *   - a missing token or an empty answer,
 *   - one API call per token per request (several integration hooks may check
 *     the same POST; the first result is reused).
 *
 * When the API itself is unavailable (unreachable, bad key, no tokens left),
 * the "When the service is unavailable" setting decides: fail open (accept,
 * so nobody is locked out of wp-login.php) or fail closed (reject).
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Models;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Validator {

	/**
	 * Per-request results, keyed by token: "mode|token" => true|WP_Error.
	 *
	 * @var array<string,true|\WP_Error>
	 */
	private static $memo = array();

	/** Longest trajectory field read, in characters (the widget sends far less). */
	const MAX_TRAJECTORY_INPUT = 200000;

	/** Trajectory points kept at most (the newest ones). */
	const MAX_TRAJECTORY_POINTS = 1500;

	/** Longest trajectory JSON the API accepts, in characters. */
	const MAX_TRAJECTORY_JSON = 65000;

	/**
	 * The captcha fields of the current POST request, unslashed and sanitized.
	 * Only these four fields are read; the rest of the form is left alone.
	 *
	 * @return array{captchapress_token:string,captchapress_answer:string,captchapress_trajectory:string,captchapress_hp:string}
	 */
	public static function posted_fields() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the hosting form owns and checks its nonce; this layer only checks the captcha solution.
		return array(
			'captchapress_token'      => isset( $_POST['captchapress_token'] ) ? self::sanitize_token( sanitize_text_field( wp_unslash( $_POST['captchapress_token'] ) ) ) : '',
			'captchapress_answer'     => isset( $_POST['captchapress_answer'] ) ? self::sanitize_answer( sanitize_text_field( wp_unslash( $_POST['captchapress_answer'] ) ) ) : '',
			'captchapress_trajectory' => isset( $_POST['captchapress_trajectory'] ) ? self::sanitize_trajectory( sanitize_text_field( wp_unslash( $_POST['captchapress_trajectory'] ) ) ) : '[]',
			// Honeypot: only whether it was filled matters, never what with.
			'captchapress_hp'         => empty( $_POST['captchapress_hp'] ) ? '' : '1',
		);
		// phpcs:enable
	}

	/**
	 * Verify a submission, spending its token.
	 *
	 * @param array $input Submitted fields: captchapress_token, captchapress_answer,
	 *                     captchapress_trajectory, captchapress_hp.
	 * @return true|\WP_Error
	 */
	public static function verify( array $input ) {
		return self::run( $input, 'verify' );
	}

	/**
	 * Check a submission WITHOUT spending its token (a wrong answer burns it,
	 * so this is no brute-force oracle). Used by the interactive Confirm button,
	 * comment pre-validation and the Digits OTP step.
	 *
	 * @param array $input Same shape as verify().
	 * @return true|\WP_Error
	 */
	public static function peek( array $input ) {
		return self::run( $input, 'check' );
	}

	/**
	 * Tokens are alphanumeric; anything else is stripped.
	 *
	 * @param mixed $token Raw token.
	 * @return string
	 */
	public static function sanitize_token( $token ) {
		return substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', is_scalar( $token ) ? (string) $token : '' ), 0, 64 );
	}

	/**
	 * Reduce an answer to one of the three shapes the widget produces, rebuilt
	 * from validated values; anything else becomes ''.
	 *
	 *   - slider / puzzle: {"pct":42.7}, a number from 0 to 100,
	 *   - shapes: [1,4,6], at most 20 non-negative integers,
	 *   - text: up to 32 ASCII letters and digits.
	 *
	 * @param mixed $answer Raw answer: a string, or already-decoded JSON (REST).
	 * @return string
	 */
	public static function sanitize_answer( $answer ) {
		if ( is_scalar( $answer ) ) {
			$answer = trim( (string) $answer );
			if ( preg_match( '/^[A-Za-z0-9]{1,32}$/', $answer ) ) {
				return $answer;
			}
			$answer = strlen( $answer ) <= 2000 ? json_decode( $answer, true, 3 ) : null;
		}
		if ( ! is_array( $answer ) || array() === $answer ) {
			return '';
		}

		if ( isset( $answer['pct'] ) ) {
			$pct = is_numeric( $answer['pct'] ) ? (float) $answer['pct'] : -1;
			return $pct >= 0 && $pct <= 100 ? (string) wp_json_encode( array( 'pct' => round( $pct, 2 ) ) ) : '';
		}

		if ( count( $answer ) > 20 ) {
			return '';
		}
		$ids = array();
		foreach ( $answer as $id ) {
			if ( ! is_numeric( $id ) ) {
				return '';
			}
			$ids[] = absint( $id );
		}
		return (string) wp_json_encode( $ids );
	}

	/**
	 * Rebuild a trajectory from its numeric x / y / t values only. One malformed
	 * point voids the whole recording ('[]'), as it does on the API.
	 *
	 * @param mixed $trajectory JSON string, or already-decoded JSON (REST).
	 * @return string JSON array of {x,y,t} points.
	 */
	public static function sanitize_trajectory( $trajectory ) {
		if ( is_string( $trajectory ) ) {
			$trajectory = strlen( $trajectory ) <= self::MAX_TRAJECTORY_INPUT ? json_decode( $trajectory, true, 4 ) : null;
		}
		if ( ! is_array( $trajectory ) ) {
			return '[]';
		}

		$points = array();
		foreach ( array_slice( $trajectory, -self::MAX_TRAJECTORY_POINTS ) as $point ) {
			$clean = array();
			foreach ( array( 'x', 'y', 't' ) as $axis ) {
				if ( ! is_array( $point ) || ! isset( $point[ $axis ] ) || ! is_numeric( $point[ $axis ] ) || abs( (float) $point[ $axis ] ) > 1e9 ) {
					return '[]';
				}
				$number         = round( (float) $point[ $axis ], 3 );
				$clean[ $axis ] = floor( $number ) === $number ? (int) $number : $number;
			}
			$points[] = $clean;
		}

		// Drop the oldest points until the payload fits the API's limit.
		$json = (string) wp_json_encode( $points );
		while ( strlen( $json ) > self::MAX_TRAJECTORY_JSON ) {
			$points = array_slice( $points, (int) ceil( count( $points ) / 4 ) );
			$json   = (string) wp_json_encode( $points );
		}
		return '' !== $json ? $json : '[]';
	}

	/**
	 * @param array  $input Submitted fields.
	 * @param string $mode  'verify' or 'check'.
	 * @return true|\WP_Error
	 */
	private static function run( array $input, $mode ) {
		if ( ! empty( $input['captchapress_hp'] ) ) {
			return self::error( 'captchapress_honeypot' );
		}

		$token = self::sanitize_token( isset( $input['captchapress_token'] ) ? $input['captchapress_token'] : '' );
		if ( '' === $token ) {
			// No challenge could be loaded while the API was down: the widget let
			// the visitor through, and so does the server (fail-open only).
			if ( Settings::fails_open() && ApiClient::is_down() ) {
				return true;
			}
			return self::error( 'captchapress_missing_token' );
		}

		// A verify already decided this token in this request; a check after a
		// verify must not resurrect it, and a verify after a passing check must
		// still spend it.
		if ( isset( self::$memo[ 'verify|' . $token ] ) ) {
			return self::$memo[ 'verify|' . $token ];
		}
		if ( isset( self::$memo[ $mode . '|' . $token ] ) ) {
			return self::$memo[ $mode . '|' . $token ];
		}

		$answer = self::sanitize_answer( isset( $input['captchapress_answer'] ) ? $input['captchapress_answer'] : '' );
		if ( '' === $answer ) {
			// Empty or malformed, nothing to judge: refuse locally, without spending an API token.
			return self::error( 'captchapress_empty_answer' );
		}

		$trajectory = self::sanitize_trajectory( isset( $input['captchapress_trajectory'] ) ? $input['captchapress_trajectory'] : '[]' );
		$result     = ApiClient::verify( $token, $answer, $trajectory, $mode );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( ! empty( $data['service'] ) ) {
				$outcome = Settings::fails_open() ? true : $result;
			} else {
				$outcome = $result; // A refused request (rate limit, malformed answer).
			}
		} elseif ( $result['valid'] ) {
			$outcome = true;
		} else {
			$outcome = self::error( 'expired' === $result['error'] ? 'captchapress_expired_token' : 'captchapress_incorrect' );
		}

		self::$memo[ $mode . '|' . $token ] = $outcome;
		return $outcome;
	}

	/**
	 * One opaque message whatever tripped, so a prober learns nothing.
	 *
	 * @param string $code Error code (for developers and logs).
	 * @return \WP_Error
	 */
	private static function error( $code ) {
		return new \WP_Error( $code, __( 'Error: The security code is incorrect.', 'karina-captcha' ) );
	}
}
