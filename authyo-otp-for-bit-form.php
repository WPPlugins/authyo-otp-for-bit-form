<?php
/**
 * Plugin Name: Authyo OTP for Bit Form
 * Plugin URI:  https://authyo.io/
 * Description: Secure your Bit Form forms with Authyo OTP Verification via Email, SMS, WhatsApp, or Voice.
 * Version:     1.0.0
 * Author:      Authyo
 * Text Domain: authyo-otp-for-bit-form
 * Domain Path: /languages
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: bit-form
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define Constants.
define( 'AUTHYO_BF_VERSION', '1.0.0' );
define( 'AUTHYO_BF_FILE', __FILE__ );
define( 'AUTHYO_BF_PATH', plugin_dir_path( __FILE__ ) );
define( 'AUTHYO_BF_URL', plugin_dir_url( __FILE__ ) );
// Durable country-list store and its weekly WP-Cron refresh event. Repeated
// as literals in uninstall.php, which runs without this file loaded.
define( 'AUTHYO_BF_COUNTRIES_OPTION', 'authyo_bf_countries' );
define( 'AUTHYO_BF_COUNTRIES_CRON', 'authyo_bf_refresh_countries_event' );

/**
 * Whether Bit Form is active on this site.
 *
 * BITFORMS_VERSION is defined unconditionally near the top of Bit Form's main
 * file (bitforms.php), before any of its classes are loaded, so checking for
 * it (rather than a class) works even if our plugin loads before Bit Form does on
 * a given `plugins_loaded` pass.
 *
 * @return bool
 */
function authyo_bf_is_bit_form_active() {
	if ( defined( 'BITFORMS_VERSION' ) ) {
		return true;
	}

	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active( 'bit-form/bitforms.php' ) ) {
		return true;
	}

	// Network-activated on multisite (is_plugin_active() only knows about the
	// current site's own list).
	return is_multisite() && is_plugin_active_for_network( 'bit-form/bitforms.php' );
}

/**
 * Admin notice shown when Bit Form is missing or inactive.
 */
function authyo_bf_missing_dependency_notice() {
	if ( ! current_user_can( 'activate_plugins' ) || ! authyo_bf_is_notice_screen() ) {
		return;
	}
	?>
	<div class="notice notice-error is-dismissible">
		<p>
			<?php
			esc_html_e(
				'Authyo OTP for Bit Form requires the Bit Form plugin to be installed and active.',
				'authyo-otp-for-bit-form'
			);
			?>
		</p>
	</div>
	<?php
}

/**
 * Boot the plugin once all plugins are loaded, so we can reliably detect
 * whether Bit Form is active.
 *
 * The security/API/helpers classes are loaded unconditionally (they are
 * inert without Bit Form present and the encryption filter/migration below need
 * them available regardless); only the admin and frontend integration
 * classes require Bit Form to actually be active.
 */
function authyo_bf_bootstrap() {
	require_once AUTHYO_BF_PATH . 'includes/class-authyo-bf-security.php';
	require_once AUTHYO_BF_PATH . 'includes/class-authyo-bf-api.php';
	require_once AUTHYO_BF_PATH . 'includes/helpers.php';

	// Country list: fetched ONLY on three explicit triggers (see the
	// "COUNTRY LIST STORAGE" section of helpers.php) — when credentials are
	// saved, when an administrator clicks Refresh, and by the weekly cron
	// event. Never from a visitor's page load, and never as a side effect of
	// opening an admin screen. Registered here, before the Bit Form-active check,
	// so the cron handler always exists for a scheduled event.
	add_action( 'update_option_' . AUTHYO_BF_SETTINGS_OPTION, 'authyo_bf_on_settings_saved' );
	add_action( 'add_option_' . AUTHYO_BF_SETTINGS_OPTION, 'authyo_bf_on_settings_saved' );
	add_action( AUTHYO_BF_COUNTRIES_CRON, 'authyo_bf_cron_refresh_countries' );
	add_action( 'admin_init', 'authyo_bf_admin_ensure_country_cron' );

	if ( ! authyo_bf_is_bit_form_active() ) {
		add_action( 'admin_notices', 'authyo_bf_missing_dependency_notice' );
		return;
	}

	require_once AUTHYO_BF_PATH . 'includes/class-authyo-bf-admin.php';
	require_once AUTHYO_BF_PATH . 'includes/class-authyo-bf-tour.php';
	require_once AUTHYO_BF_PATH . 'includes/class-authyo-bf-frontend.php';
	require_once AUTHYO_BF_PATH . 'includes/class-authyo-bf-submission-gate.php';

	new Authyo_BF_Admin();
	new Authyo_BF_Tour();
	new Authyo_BF_Frontend();
	new Authyo_BF_Submission_Gate();
}
add_action( 'plugins_loaded', 'authyo_bf_bootstrap' );

/**
 * Encrypt client_id/client_secret before saving to the database.
 *
 * Runs on the pre_update_option_{option} filter. The value reaching this
 * filter has already been unslashed by options.php / update_option(), so it
 * is used as-is — a credential is never passed through a lossy sanitizer
 * here (see Authyo_BF_Admin::sanitize() for the one that is applied).
 *
 * @param mixed $value The settings array about to be saved.
 * @return mixed The same array with the credentials encrypted.
 */
function authyo_bf_encrypt_on_save( $value ) {
	if ( ! is_array( $value ) || ! class_exists( 'Authyo_BF_Security' ) ) {
		return $value;
	}
	// A value that already carries a ciphertext marker (current or legacy) is
	// left alone: encrypting it again would wrap the ciphertext in a second
	// layer that could never be read back.
	if ( isset( $value['client_id'] ) && ! empty( $value['client_id'] ) && ! Authyo_BF_Security::has_marker( $value['client_id'] ) ) {
		$value['client_id'] = Authyo_BF_Security::encrypt( trim( (string) $value['client_id'] ) );
	}
	if ( isset( $value['client_secret'] ) && ! empty( $value['client_secret'] ) && ! Authyo_BF_Security::has_marker( $value['client_secret'] ) ) {
		$value['client_secret'] = Authyo_BF_Security::encrypt( trim( (string) $value['client_secret'] ) );
	}
	return $value;
}
add_filter( 'pre_update_option_authyo_bf_settings', 'authyo_bf_encrypt_on_save' );

/**
 * Migrate any credential still stored in plain text, once.
 *
 * Installs that saved credentials before the activation hook guaranteed the
 * option row existed bypassed the encryption filter above and kept their
 * API keys in the clear. Skipped for admin-ajax requests (Heartbeat, editor
 * autosave) — a one-time migration has no business there and it will run on
 * the next real admin screen load instead.
 *
 * @return void
 */
function authyo_bf_secure_stored_credentials() {
	if ( wp_doing_ajax() || ! class_exists( 'Authyo_BF_Security' ) ) {
		return;
	}

	Authyo_BF_Security::maybe_secure_stored_credentials();

	// The migration may have rewritten the option after helpers.php cached it
	// earlier in this request; drop the stale copy.
	if ( function_exists( 'authyo_bf_flush_settings_cache' ) ) {
		authyo_bf_flush_settings_cache();
	}
}
add_action( 'admin_init', 'authyo_bf_secure_stored_credentials' );

/**
 * Activation hook — hard-checks the Bit Form dependency and refuses
 * to activate without it.
 */
function authyo_bf_activation_check() {
	if ( ! authyo_bf_is_bit_form_active() ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die(
			wp_kses_post(
				sprintf(
					/* translators: %s: link to the Bit Form plugin on WordPress.org */
					__( 'Authyo OTP for Bit Form requires the Bit Form plugin. Please install and activate it first. You can find it %s.', 'authyo-otp-for-bit-form' ),
					'<a href="' . esc_url( admin_url( 'plugin-install.php?s=bit-form&tab=search&type=term' ) ) . '">' . esc_html__( 'here', 'authyo-otp-for-bit-form' ) . '</a>'
				)
			),
			esc_html__( 'Plugin dependency check', 'authyo-otp-for-bit-form' ),
			array( 'back_link' => true )
		);
	}

	// Ensure the settings option exists in the DB so that the
	// pre_update_option_authyo_bf_settings encryption filter fires on the
	// very first save. Without this, update_option() falls through to
	// add_option() which does not fire that filter, storing credentials
	// unencrypted.
	if ( false === get_option( 'authyo_bf_settings' ) ) {
		add_option( 'authyo_bf_settings', array() );
	}
}
register_activation_hook( __FILE__, 'authyo_bf_activation_check' );

/**
 * Deactivation — remove the weekly country-list refresh event so no cron
 * job is left behind for an inactive plugin. (Scheduling itself happens
 * lazily on credential save — and is re-asserted, without any fetch, on
 * admin_init — once credentials exist, so there is nothing to schedule at
 * activation time; see helpers.php.) The hook name is the literal value of
 * AUTHYO_BF_COUNTRIES_CRON.
 *
 * Cron events are per-site, so a network-wide deactivation on multisite
 * has to visit every site; a single-site (de)activation only touches the
 * current one.
 *
 * Uninstall cleanup lives in uninstall.php, which WordPress runs on its own
 * when the plugin is deleted — no register_uninstall_hook() is needed (or
 * used) alongside it.
 *
 * @param bool $network_wide Whether the plugin is being deactivated for the
 *                           whole network.
 */
function authyo_bf_deactivate( $network_wide = false ) {
	if ( $network_wide && is_multisite() ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $authyo_bf_site_id ) {
			switch_to_blog( $authyo_bf_site_id );
			wp_clear_scheduled_hook( 'authyo_bf_refresh_countries_event' );
			restore_current_blog();
		}
		return;
	}

	wp_clear_scheduled_hook( 'authyo_bf_refresh_countries_event' );
}
register_deactivation_hook( __FILE__, 'authyo_bf_deactivate' );

/**
 * Suggest privacy policy text for site administrators.
 * Appears under Settings -> Privacy Policy in the WP privacy policy editor.
 */
add_action(
	'admin_init',
	function () {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		// Each sentence is its own translatable string; the only markup is
		// assembled around the translated text, never inside it.
		$content  = '<strong>' . esc_html__( 'Authyo OTP for Bit Form', 'authyo-otp-for-bit-form' ) . '</strong><br>';
		$content .= esc_html__( 'This site uses the Authyo OTP plugin to protect Bit Form forms with one-time password (OTP) verification. During the OTP process, the following data is temporarily processed by the Authyo service (app.authyo.io):', 'authyo-otp-for-bit-form' ) . '<br>';
		$content .= '&bull; ' . esc_html__( 'Email address (for email OTP)', 'authyo-otp-for-bit-form' ) . '<br>';
		$content .= '&bull; ' . esc_html__( 'Phone number (for SMS, WhatsApp, or Voice Call OTP)', 'authyo-otp-for-bit-form' ) . '<br><br>';
		$content .= esc_html__( 'In addition, this site itself temporarily processes the following data locally (it is not sent to Authyo):', 'authyo-otp-for-bit-form' ) . '<br>';
		$content .= '&bull; ' . esc_html__( 'Your IP address, in hashed (non-reversible) form and for at most 30 minutes, to limit repeated OTP requests', 'authyo-otp-for-bit-form' ) . '<br>';
		$content .= '&bull; ' . esc_html__( 'A first-party cookie named authyo_bf_vid, set when you request an OTP. It holds a random value with no personal data, is HttpOnly and expires after 30 minutes. A hash of it links your completed verification to your form submission', 'authyo-otp-for-bit-form' ) . '<br>';
		$content .= '&bull; ' . esc_html__( 'A hashed (non-reversible) fingerprint of the verified email address or phone number, for at most 30 minutes, so the value you submit can be confirmed as the one that was verified', 'authyo-otp-for-bit-form' ) . '<br>';
		$content .= '&bull; ' . esc_html__( 'For each administrator, which step of the plugin\'s setup tour was last reached (stored in the administrator\'s own user profile data; it contains no personal information)', 'authyo-otp-for-bit-form' ) . '<br><br>';
		$content .= sprintf(
			/* translators: %s: link to the Authyo privacy policy */
			esc_html__( 'Authyo is a product of Konceptwise Digital Media Pvt. Ltd. For details, see the %s.', 'authyo-otp-for-bit-form' ),
			'<a href="' . esc_url( 'https://authyo.io/privacy-policy/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Authyo Privacy Policy', 'authyo-otp-for-bit-form' ) . '</a>'
		);

		wp_add_privacy_policy_content(
			__( 'Authyo OTP for Bit Form', 'authyo-otp-for-bit-form' ),
			wp_kses_post( wpautop( $content ) )
		);
	}
);

