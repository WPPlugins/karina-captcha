<?php
/**
 * Lightweight per-IP, fixed-window rate limiter backed by transients.
 *
 * Purpose: stop the captcha refresh endpoints from acting as a free, unlimited
 * source of (challenge, token) pairs. Because a challenge's answer is, by
 * necessity, present in the rendered HTML (the human has to see it), an
 * un-throttled refresh endpoint lets a headless bot farm solvable challenges in
 * a tight loop. Capping the call rate per client closes that loop.
 *
 * Storage: transients are the right fit -- per-site, shared across requests,
 * and self-expiring (a stalled counter never lingers past its window). With a
 * persistent object cache the counter lives in memory; otherwise in wp_options.
 *
 * @package CaptchaPress
 */

namespace CaptchaPress\Models;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RateLimiter {

	const PREFIX = 'captchapress_rl_';

	/**
	 * Register one hit against a bucket and report whether the caller is still
	 * within the allowed rate. Fixed window: the counter resets only when the
	 * window that the first hit opened actually elapses, so a steady stream of
	 * requests can't keep pushing the reset forward to dodge the cap.
	 *
	 * @param string $bucket Logical bucket name (e.g. 'refresh').
	 * @param int    $max    Max hits allowed per window. <= 0 disables limiting.
	 * @param int    $window Window length in seconds. <= 0 disables limiting.
	 * @return bool True if the call is allowed, false if the cap is exceeded.
	 */
	public static function check( $bucket, $max, $window ) {
		$max    = (int) $max;
		$window = (int) $window;
		if ( $max <= 0 || $window <= 0 ) {
			return true; // Limiter disabled.
		}

		$key = self::PREFIX . $bucket . '_' . md5( self::client_ip() );
		$now = time();
		$rec = get_transient( $key );

		// No active window (missing/garbled record or the window has elapsed):
		// open a fresh one. Note we do NOT rewrite the record on the
		// over-limit branch, so a client that keeps hammering after being
		// blocked doesn't extend its own block past the original window.
		if ( ! is_array( $rec ) || ! isset( $rec['c'], $rec['r'] ) || (int) $rec['r'] <= $now ) {
			set_transient( $key, array( 'c' => 1, 'r' => $now + $window ), $window );
			return true;
		}

		if ( (int) $rec['c'] >= $max ) {
			return false;
		}

		$rec['c'] = (int) $rec['c'] + 1;
		// Preserve the window's original expiry: TTL = seconds remaining.
		set_transient( $key, $rec, max( 1, (int) $rec['r'] - $now ) );
		return true;
	}

	/**
	 * Best-effort client IP for keying the limiter.
	 *
	 * Defaults to REMOTE_ADDR, which a client cannot spoof over a direct
	 * connection. We deliberately do NOT trust X-Forwarded-For / X-Real-IP by
	 * default: an attacker can rewrite those headers per request and evade the
	 * limiter entirely. Sites behind a trusted reverse proxy / CDN can return
	 * the real visitor IP via the 'captchapress_client_ip' filter.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		// Keep only characters valid in IPv4 / IPv6 literals.
		$ip = preg_replace( '/[^0-9a-fA-F:.]/', '', $ip );

		/**
		 * Filter the client IP used for rate limiting. Return the real visitor
		 * IP here if the site sits behind a trusted proxy or CDN (only do this
		 * if the upstream is trusted -- otherwise the header is attacker-controlled).
		 *
		 * @param string $ip Detected IP (REMOTE_ADDR).
		 */
		return (string) apply_filters( 'captchapress_client_ip', $ip );
	}
}
