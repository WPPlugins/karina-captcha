<?php
/**
 * Fired when the plugin is uninstalled: removes every option and transient the
 * plugin created, on every site of a multisite network.
 *
 * @package CaptchaPress
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete this plugin's data from the current site.
 */
function captchapress_uninstall_site() {
	global $wpdb;

	delete_option( 'captchapress_settings' );
	delete_option( 'captchapress_version' );
	delete_option( 'captchapress_api_status' );

	// Rate-limit counters and comment-restore data are transients with a shared prefix.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_captchapress\\_%' OR option_name LIKE '\\_transient\\_timeout\\_captchapress\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off cleanup of this plugin's own transients; no API deletes by prefix.
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $captchapress_site_id ) {
		switch_to_blog( $captchapress_site_id );
		captchapress_uninstall_site();
		restore_current_blog();
	}
} else {
	captchapress_uninstall_site();
}
