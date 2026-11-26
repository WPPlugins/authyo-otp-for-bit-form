<?php
/**
 * Uninstall handler for Authyo OTP for Bit Form.
 *
 * Runs when the plugin is deleted from the Plugins screen (WordPress core
 * invokes this file directly with WP_UNINSTALL_PLUGIN defined).
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete every option, transient and scheduled event owned by this plugin.
 *
 * The plugin creates no custom tables and stores nothing outside the
 * options table. Every option it writes is listed below by name (see
 * includes/helpers.php, class-authyo-bf-security.php and
 * class-authyo-bf-submission-gate.php for where each is set); transients
 * all carry the authyo_bf_ prefix, so one LIKE sweep removes them along
 * with their timeout rows.
 */
function authyo_bf_uninstall_cleanup() {
	global $wpdb;

	// Weekly country-list refresh event (literal of AUTHYO_BF_COUNTRIES_CRON;
	// the plugin's own files are not loaded while this file runs).
	wp_clear_scheduled_hook( 'authyo_bf_refresh_countries_event' );

	delete_option( 'authyo_bf_settings' );        // Credentials + settings (helpers.php / admin).
	delete_option( 'authyo_bf_form_settings' );   // Per-form on/off map (Forms tab).
	delete_option( 'authyo_bf_wallet_low' );      // Wallet-low admin notice flag.
	delete_option( 'authyo_bf_countries' );       // Durable country list (AUTHYO_BF_COUNTRIES_OPTION).
	delete_option( 'authyo_bf_salt_fp' );         // Legacy option from pre-release builds; no longer written.
	delete_option( 'authyo_bf_salt_mismatch' );   // Authyo_BF_Security::SALT_MISMATCH_OPTION.
	delete_option( 'authyo_bf_creds_secured' );   // Authyo_BF_Security::MIGRATION_OPTION.
	delete_option( 'authyo_bf_compat_mismatch' ); // Authyo_BF_Submission_Gate::COMPAT_MISMATCH_OPTION.

	// Setup-tour progress, stored per administrator in user meta (Authyo_BF_Tour::META_KEY).
	delete_metadata( 'user', 0, 'authyo_bf_tour', '', true );

	// Transients (rate-limit buckets, verified/mask records, wallet-low email
	// throttle) — there is no core API to delete transients by prefix, hence
	// the direct query. Runs once, at uninstall only.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_authyo_bf_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_authyo_bf_' ) . '%'
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

if ( is_multisite() ) {
	// 'number' => 0 lifts get_sites()' default cap of 100 sites.
	$authyo_bf_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $authyo_bf_site_ids as $authyo_bf_site_id ) {
		switch_to_blog( $authyo_bf_site_id );
		authyo_bf_uninstall_cleanup();
		restore_current_blog();
	}
} else {
	authyo_bf_uninstall_cleanup();
}
