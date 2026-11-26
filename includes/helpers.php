<?php
/**
 * Shared helper functions for Authyo OTP for Bit Form.
 *
 * Settings/credentials, session tokens, verification-state transients, rate
 * limiting, country list cache and the wallet-low notification.
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const AUTHYO_BF_SETTINGS_OPTION = 'authyo_bf_settings';

/**
 * Request-scoped settings cache.
 *
 * @var array|null Cached settings to avoid repeated DB queries + decryption per request.
 */
$GLOBALS['authyo_bf_cached_settings'] = null;

// =============================================================================
// SETTINGS
// =============================================================================

/**
 * Get plugin settings (cached per request).
 *
 * @return array
 */
function authyo_bf_get_settings() {
	if ( null !== $GLOBALS['authyo_bf_cached_settings'] ) {
		return $GLOBALS['authyo_bf_cached_settings'];
	}

	$defaults = array(
		'client_id'         => '',
		'client_secret'     => '',
		'channels'          => array(
			'email'     => 1,
			'sms'       => 0,
			'whatsapp'  => 0,
			'voicecall' => 0,
		),
		'defaults'          => array(
			'otp_length'                  => 6,
			'expiry_minutes'              => 5,
			'resend_cooldown'             => 30,
			'max_resends'                 => 3,
			'primary_phone_method'        => 'sms',
			'fallback_timer'              => 30,
			'allow_visitor_method_choice' => 0,
		),
		'country_config'    => array(
			'display_mode'       => 'all',
			'selected_countries' => array(),
			'single_country'     => '',
			'default_country'    => '',
		),
		'skip_verification' => array(
			'email' => 0,
			'phone' => 0,
		),
	);

	$opt = get_option( AUTHYO_BF_SETTINGS_OPTION, array() );
	if ( ! is_array( $opt ) ) {
		$opt = array();
	}

	// Decrypt credentials if security class is available.
	if ( class_exists( 'Authyo_BF_Security' ) ) {
		if ( isset( $opt['client_id'] ) && ! empty( $opt['client_id'] ) ) {
			$opt['client_id'] = authyo_bf_maybe_decrypt( $opt['client_id'] );
		}
		if ( isset( $opt['client_secret'] ) && ! empty( $opt['client_secret'] ) ) {
			$opt['client_secret'] = authyo_bf_maybe_decrypt( $opt['client_secret'] );
		}
	}

	$GLOBALS['authyo_bf_cached_settings'] = wp_parse_args( $opt, $defaults );
	return $GLOBALS['authyo_bf_cached_settings'];
}

/**
 * Drop the request-scoped settings cache.
 *
 * Call after directly mutating the settings option (e.g. from a migration)
 * so a subsequent authyo_bf_get_settings() call in the same request re-reads
 * from the database instead of returning stale cached data.
 *
 * @return void
 */
function authyo_bf_flush_settings_cache() {
	$GLOBALS['authyo_bf_cached_settings'] = null;
}

/**
 * Decrypt a value, handling backward compatibility with plain text values.
 *
 * @param string $value Value that may be encrypted or plain text.
 * @return string Decrypted value.
 */
function authyo_bf_maybe_decrypt( $value ) {
	if ( empty( $value ) ) {
		return '';
	}
	if ( ! Authyo_BF_Security::is_encrypted( $value ) ) {
		return $value;
	}
	$decrypted = Authyo_BF_Security::decrypt( $value );
	// If decryption fails return empty string so callers (e.g. API requests)
	// fail cleanly rather than sending raw ciphertext as a credential.
	if ( empty( $decrypted ) ) {
		return '';
	}
	return $decrypted;
}

/**
 * Get API credentials.
 *
 * @return array|false ['client_id' => ..., 'client_secret' => ...], or false if not configured.
 */
function authyo_bf_get_credentials() {
	$settings = authyo_bf_get_settings();

	$client_id     = isset( $settings['client_id'] ) ? $settings['client_id'] : '';
	$client_secret = isset( $settings['client_secret'] ) ? $settings['client_secret'] : '';

	if ( empty( $client_id ) || empty( $client_secret ) ) {
		return false;
	}

	return array(
		'client_id'     => $client_id,
		'client_secret' => $client_secret,
	);
}

/**
 * Get default OTP settings (timer, OTP length, etc).
 *
 * @return array
 */
function authyo_bf_get_defaults() {
	$settings = authyo_bf_get_settings();
	$defaults = isset( $settings['defaults'] ) ? $settings['defaults'] : array();

	return wp_parse_args(
		$defaults,
		array(
			'otp_length'                  => 6,
			'expiry_minutes'              => 5,
			'resend_cooldown'             => 30,
			'max_resends'                 => 3,
			'primary_phone_method'        => 'sms',
			'fallback_timer'              => 30,
			'allow_visitor_method_choice' => 0,
		)
	);
}

/**
 * Get enabled OTP channels.
 *
 * @return array
 */
function authyo_bf_get_enabled_channels() {
	$settings = authyo_bf_get_settings();
	$channels = isset( $settings['channels'] ) ? $settings['channels'] : array();

	return wp_parse_args(
		$channels,
		array(
			'email'     => 1,
			'sms'       => 0,
			'whatsapp'  => 0,
			'voicecall' => 0,
		)
	);
}

/**
 * Whether OTP verification is active for a channel type, site-wide.
 *
 * This is the global switch: a channel is active when it is enabled on the
 * Verification Methods tab AND Authyo API credentials have been saved.
 * Without credentials the plugin cannot send an OTP, so nothing may be
 * enforced, buffered or enqueued either — otherwise activating the plugin
 * on a site with existing forms would block every email/phone form until
 * an administrator found the settings screen. Everything that acts on a
 * visitor request (asset loading, the page-cache exclusion, the submission
 * gate, the REST endpoints via authyo_bf_form_allows_otp()) funnels
 * through this check, so "no credentials" means "fully dormant".
 *
 * Per-form control is layered on top of this global switch: the Forms tab
 * toggle (authyo_bf_is_form_otp_enabled()) can turn OTP off for one form.
 * A form that contains an email/phone field is otherwise covered
 * automatically — a form author only has to add the field.
 *
 * @param string $channel_type 'email' or 'phone'.
 * @return bool
 */
function authyo_bf_channel_active( $channel_type ) {
	if ( false === authyo_bf_get_credentials() ) {
		return false;
	}

	$channels = authyo_bf_get_enabled_channels();

	if ( 'email' === $channel_type ) {
		return ! empty( $channels['email'] );
	}

	return ! empty( $channels['sms'] ) || ! empty( $channels['whatsapp'] ) || ! empty( $channels['voicecall'] );
}

/**
 * Get country selector configuration.
 *
 * @return array
 */
function authyo_bf_get_country_config() {
	$settings = authyo_bf_get_settings();
	return isset( $settings['country_config'] ) ? $settings['country_config'] : array(
		'display_mode'       => 'all',
		'selected_countries' => array(),
		'single_country'     => '',
		'default_country'    => '',
	);
}

/**
 * Get skip-verification settings.
 *
 * @return array
 */
function authyo_bf_get_skip_settings() {
	$settings = authyo_bf_get_settings();
	return isset( $settings['skip_verification'] ) ? $settings['skip_verification'] : array(
		'email' => 0,
		'phone' => 0,
	);
}

/**
 * Whether OTP verification is enabled for a specific Bit Form form.
 *
 * Stored separately from authyo_bf_settings (its own option, keyed by
 * form_id) rather than folded into the Settings API option, since it grows
 * with the number of forms rather than being a fixed set of fields, and is
 * written via its own AJAX action rather than the settings save flow.
 *
 * A form with no entry in the map defaults to enabled, so existing sites are
 * unaffected until an admin explicitly disables a form on the Forms tab.
 *
 * @param int $form_id Form ID.
 * @return bool
 */
function authyo_bf_is_form_otp_enabled( $form_id ) {
	$form_id = (int) $form_id;
	$map     = get_option( 'authyo_bf_form_settings', array() );

	if ( ! is_array( $map ) || ! isset( $map[ $form_id ] ) ) {
		return true;
	}

	return ! empty( $map[ $form_id ]['enabled'] );
}

/**
 * The stored field definition of a Bit Form form, decoded.
 *
 * Reads Bit Form's own `{prefix}bitforms_form` table (column `form_content`,
 * a JSON object whose `fields` member maps each field key — e.g. "b12-3" —
 * to its config, which carries `typ` ("email", "phone-number", ...),
 * `lbl` and `fieldName`), decoded the way Bit Form's own FormManager decodes
 * it (plain JSON decode). Looked up by primary key, skipping trashed forms
 * (status 2), and cached per request.
 *
 * This is the authoritative source for "what kind of field is this": the
 * submission gate decides from the STORED field type, never from anything
 * the client sends.
 *
 * @param int $form_id Form ID.
 * @return array|false The decoded `fields` map (fieldKey => config) for an
 *                     existing form — empty if unparseable — or false if no
 *                     such form exists.
 */
function authyo_bf_get_bitform_form_definition( $form_id ) {
	static $cache = array();

	$form_id = (int) $form_id;
	if ( $form_id <= 0 ) {
		return false;
	}
	if ( array_key_exists( $form_id, $cache ) ) {
		return $cache[ $form_id ];
	}

	global $wpdb;

	// Bit Form's own table ({prefix}bitforms_form); the only variable value,
	// $form_id, is prepared. Result is memoised above for the request.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$content = $wpdb->get_var( $wpdb->prepare( "SELECT form_content FROM {$wpdb->prefix}bitforms_form WHERE id = %d AND ( status IS NULL OR status <> 2 ) LIMIT 1", $form_id ) );

	if ( null === $content ) {
		$cache[ $form_id ] = false;
		return false;
	}

	$decoded = json_decode( (string) $content, true );
	if ( ! is_array( $decoded ) ) {
		$decoded = json_decode( wp_unslash( (string) $content ), true );
	}

	$cache[ $form_id ] = ( is_array( $decoded ) && isset( $decoded['fields'] ) && is_array( $decoded['fields'] ) ) ? $decoded['fields'] : array();
	return $cache[ $form_id ];
}

/**
 * The form's fields in STORED order, each as array( 'key' => fieldKey,
 * 'type' => Bit Form field type ) — only fields that carry a `typ`.
 *
 * @param int $form_id Form ID.
 * @return array|false Ordered field list, or false if no such form exists.
 */
function authyo_bf_get_bitform_form_fields_ordered( $form_id ) {
	$definition = authyo_bf_get_bitform_form_definition( $form_id );
	if ( false === $definition ) {
		return false;
	}

	$fields = array();
	foreach ( $definition as $key => $field ) {
		if ( ! is_array( $field ) || empty( $field['typ'] ) || ! is_scalar( $field['typ'] ) ) {
			continue;
		}
		$fields[] = array(
			'key'  => (string) $key,
			'type' => (string) $field['typ'],
		);
	}

	return $fields;
}

/**
 * The OTP channel type a Bit Form field type maps to.
 *
 * Bit Form's native Email field is `email`; its native Phone Number field
 * (with its own country picker) is `phone-number`. Bit Form Pro's separate
 * `email-otp` field verifies itself and is deliberately not handled here.
 *
 * @param string $type Bit Form field type.
 * @return string 'email', 'phone' or '' (not an OTP field).
 */
function authyo_bf_channel_for_field_type( $type ) {
	if ( 'email' === $type ) {
		return 'email';
	}
	if ( 'phone-number' === $type ) {
		return 'phone';
	}
	return '';
}

/**
 * The form's OTP-relevant fields: fieldKey => 'email' | 'phone'.
 *
 * @param int $form_id Form ID.
 * @return array|false Map for an existing form (may be empty), or false if
 *                     no such form exists.
 */
function authyo_bf_get_bitform_otp_field_map( $form_id ) {
	$fields = authyo_bf_get_bitform_form_fields_ordered( $form_id );
	if ( false === $fields ) {
		return false;
	}

	$map = array();
	foreach ( $fields as $field ) {
		$channel = authyo_bf_channel_for_field_type( $field['type'] );
		if ( '' !== $channel ) {
			$map[ $field['key'] ] = $channel;
		}
	}

	return $map;
}

/**
 * Which OTP-relevant field types a Bit Form form actually contains.
 *
 * @param int $form_id Form ID.
 * @return array|false array( 'email' => bool, 'phone' => bool ) for an
 *                     existing form, or false if no such form exists.
 */
function authyo_bf_get_bitform_form_fields( $form_id ) {
	$map = authyo_bf_get_bitform_otp_field_map( $form_id );
	if ( false === $map ) {
		return false;
	}

	return array(
		'email' => in_array( 'email', $map, true ),
		'phone' => in_array( 'phone', $map, true ),
	);
}

/**
 * Whether OTP verification genuinely applies to a channel on a specific
 * Bit Form form.
 *
 * True only when ALL of the following hold:
 *  1. the form exists in Bit Form's form table (authyo_bf_get_bitform_form_fields());
 *  2. OTP is switched on for that form on this plugin's Forms tab
 *     (authyo_bf_is_form_otp_enabled());
 *  3. the form's stored definition actually contains a field of the given
 *     type (an `email` field for 'email', a `tel` field for 'phone');
 *  4. that channel type is enabled site-wide (authyo_bf_channel_active()).
 *
 * This is the single authoritative answer used by the public REST send /
 * verify endpoints and by the page-cache exclusion. Checking only the
 * Forms-tab toggle (which defaults to enabled for any ID it has no entry
 * for) would treat a made-up form_id as a valid OTP-enabled form, and
 * checking only rendered markup would treat a form the admin disabled — or
 * a field for a channel that is not enabled — as one that needs OTP.
 *
 * @param int    $form_id      Form ID.
 * @param string $channel_type 'email' or 'phone'.
 * @return bool
 */
function authyo_bf_form_allows_otp( $form_id, $channel_type ) {
	$channel_type = ( 'email' === $channel_type ) ? 'email' : 'phone';

	if ( ! authyo_bf_channel_active( $channel_type ) ) {
		return false;
	}

	if ( ! authyo_bf_is_form_otp_enabled( $form_id ) ) {
		return false;
	}

	$fields = authyo_bf_get_bitform_form_fields( $form_id );

	return is_array( $fields ) && ! empty( $fields[ $channel_type ] );
}

/**
 * Whether a digit string is the dial code of a country in the stored Authyo
 * country list.
 *
 * Used to confirm that the "national number" a visitor reports for a phone
 * OTP really is the verified number with a genuine country dial code removed,
 * rather than an arbitrary suffix of it.
 *
 * @param string $dial Candidate dial code (digits; a leading "+" is ignored).
 * @return bool
 */
function authyo_bf_is_known_dial_code( $dial ) {
	static $known = null;

	$dial = preg_replace( '/[^0-9]/', '', (string) $dial );
	if ( '' === $dial ) {
		return false;
	}

	if ( null === $known ) {
		$known = array();
		foreach ( authyo_bf_get_country_list( false ) as $country ) {
			if ( ! is_array( $country ) ) {
				continue;
			}
			foreach ( array( 'countryCode', 'dial_code', 'dialCode', 'code' ) as $key ) {
				if ( isset( $country[ $key ] ) && is_scalar( $country[ $key ] ) ) {
					$digits = preg_replace( '/[^0-9]/', '', (string) $country[ $key ] );
					if ( '' !== $digits ) {
						$known[ $digits ] = true;
					}
				}
			}
		}
	}

	return isset( $known[ $dial ] );
}

/**
 * Get the list of form IDs that currently have OTP disabled.
 *
 * @return int[]
 */
function authyo_bf_get_disabled_form_ids() {
	$map = get_option( 'authyo_bf_form_settings', array() );
	if ( ! is_array( $map ) ) {
		return array();
	}

	$disabled = array();
	foreach ( $map as $form_id => $cfg ) {
		if ( empty( $cfg['enabled'] ) ) {
			$disabled[] = (int) $form_id;
		}
	}

	return $disabled;
}

// =============================================================================
// SESSION TOKEN MANAGEMENT
// =============================================================================

/**
 * Deterministic per-visitor verification key for a form + channel.
 *
 * Both the OTP send/verify REST endpoints AND the server-side submission
 * gate (authyo_bf_visitor_is_verified(), used from
 * class-authyo-bf-submission-gate.php) derive the *same* deterministic key
 * from signals available independently on both sides: the visitor's
 * identity (logged-in user id, or the guest's own cookie secret) plus the
 * form id and channel, so the gate never depends on anything the
 * browser adds to Bit Form's submission (frontend.js deliberately injects
 * no named inputs into the Bit Form <form> — Bit Form posts the whole form
 * via FormData and would store any extra named input as entry meta). The
 * 30-minute TTL and one-time-use clearing on successful gate-pass limit the
 * exposure window.
 *
 * A separate, random per-render token (generated client-side in
 * frontend.js, never persisted server-side outside the OTP mask transient)
 * is still used to correlate the send -> verify round trip within our own
 * REST calls.
 *
 * A logged-in visitor is identified by user id. A guest is identified by a
 * random per-visitor secret held in a first-party cookie (see
 * authyo_bf_guest_secret()), NOT by IP address: another visitor sharing the
 * same IP (office, school, mobile carrier NAT) does not hold that secret and
 * so cannot reuse someone else's verification.
 *
 * @param int    $form_id Form ID.
 * @param string $channel OTP channel (email|sms|whatsapp|voicecall).
 * @param bool   $create  Whether a guest secret may be created (only when an
 *                        OTP is being sent). Everywhere else a guest without
 *                        the cookie simply has no verified state.
 * @return string Hashed key.
 */
function authyo_bf_visitor_session_key( $form_id, $channel, $create = false ) {
	if ( is_user_logged_in() ) {
		$seed = 'u:' . get_current_user_id();
	} else {
		$secret = authyo_bf_guest_secret( $create );
		// No secret: use a throw-away random seed, so this key can never match
		// anything stored earlier or later (and never a shared "no cookie" key).
		$seed = 'g:' . ( '' !== $secret ? $secret : 'none-' . bin2hex( random_bytes( 8 ) ) );
	}

	return wp_hash( $seed . '|' . $form_id . '|' . $channel );
}

/**
 * Name of the first-party cookie holding a guest's random verification secret.
 *
 * @return string
 */
function authyo_bf_guest_cookie_name() {
	return 'authyo_bf_vid';
}

/**
 * The guest visitor's random verification secret.
 *
 * Read from the visitor's own cookie. When $create is true and the visitor has
 * none yet, a new 128-bit random value is generated and set as a first-party,
 * HttpOnly, SameSite=Lax cookie lasting as long as a verification (30 minutes).
 * It holds no personal data and is used only to tell visitors apart for the
 * OTP verification state.
 *
 * @param bool $create Whether to create the secret if missing.
 * @return string 32 hex characters, or '' when there is none.
 */
function authyo_bf_guest_secret( $create = false ) {
	$name = authyo_bf_guest_cookie_name();

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated against a strict pattern below.
	$secret = isset( $_COOKIE[ $name ] ) ? (string) wp_unslash( $_COOKIE[ $name ] ) : '';
	if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $secret ) ) {
		return $secret;
	}

	if ( ! $create || headers_sent() ) {
		return '';
	}

	try {
		$secret = bin2hex( random_bytes( 16 ) );
	} catch ( Exception $e ) {
		return '';
	}

	setcookie(
		$name,
		$secret,
		array(
			'expires'  => time() + ( 30 * MINUTE_IN_SECONDS ),
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
	// Visible to the rest of this same request (the key derived right now).
	$_COOKIE[ $name ] = $secret;

	return $secret;
}

/**
 * Transient key for a pending OTP (maskId) — fixed length regardless of the
 * client-supplied token, so a long token can never overflow
 * wp_options.option_name (varchar 191).
 *
 * @param string $token   Session token.
 * @param int    $form_id Form ID.
 * @return string
 */
function authyo_bf_mask_key( $token, $form_id ) {
	return 'authyo_bf_mask:' . md5( $token . '|' . (int) $form_id );
}

/**
 * Store a pending OTP server-side: the Authyo maskId AND a fingerprint of
 * the address the OTP was actually sent to.
 *
 * The fingerprint is what /verify later records as "verified" — never the
 * address the /verify request itself claims — so a caller cannot obtain an
 * OTP for one address and have a different one marked verified.
 *
 * @param string $token   Session token.
 * @param int    $form_id Form ID.
 * @param string $mask_id The maskId from the Authyo API.
 * @param string $target  The email/phone the OTP was sent to.
 * @param int    $ttl     Time to live in seconds.
 * @param string $national For phone: the number as the visitor typed it into
 *                         the field (digits, no dial code) — see
 *                         authyo_bf_visitor_is_verified(). Empty otherwise.
 * @return void
 */
function authyo_bf_set_mask( $token, $form_id, $mask_id, $target, $ttl = 600, $national = '' ) {
	set_transient(
		authyo_bf_mask_key( $token, $form_id ),
		array(
			'mask'   => (string) $mask_id,
			'fp'     => authyo_bf_target_fingerprint( $target ),
			'fp_alt' => '' !== $national ? authyo_bf_target_fingerprint( $national ) : '',
		),
		$ttl
	);
}

/**
 * Retrieve a pending OTP from server-side storage.
 *
 * Tolerates the legacy bare-string payload (maskId only, no fingerprint)
 * an earlier version wrote, which may still be in flight during an update.
 *
 * @param string $token   Session token.
 * @param int    $form_id Form ID.
 * @return array|null array( 'mask' => string, 'fp' => string, 'fp_alt' => string )
 *                    — 'fp' is '' for a legacy payload, 'fp_alt' is '' when
 *                    there is no second form of the value — or null if not found.
 */
function authyo_bf_get_mask( $token, $form_id ) {
	$stored = get_transient( authyo_bf_mask_key( $token, $form_id ) );

	if ( is_array( $stored ) && ! empty( $stored['mask'] ) ) {
		return array(
			'mask'   => (string) $stored['mask'],
			'fp'     => isset( $stored['fp'] ) && is_string( $stored['fp'] ) ? $stored['fp'] : '',
			'fp_alt' => isset( $stored['fp_alt'] ) && is_string( $stored['fp_alt'] ) ? $stored['fp_alt'] : '',
		);
	}

	if ( is_string( $stored ) && '' !== $stored ) {
		return array(
			'mask'   => $stored,
			'fp'     => '',
			'fp_alt' => '',
		);
	}

	return null;
}

/**
 * Clear a pending OTP.
 *
 * @param string $token   Session token.
 * @param int    $form_id Form ID.
 * @return void
 */
function authyo_bf_clear_mask( $token, $form_id ) {
	delete_transient( authyo_bf_mask_key( $token, $form_id ) );
}

// =============================================================================
// VERIFICATION STATUS
// =============================================================================

/**
 * Normalize an email/phone value so trivial formatting differences (case,
 * surrounding whitespace, a leading "+") don't cause an otherwise-identical
 * value to hash differently between the /send, /verify, and submission-gate
 * call sites.
 *
 * @param string $value Raw email or phone value.
 * @return string Normalized value.
 */
function authyo_bf_normalize_target( $value ) {
	$value = strtolower( trim( (string) $value ) );
	// Phone values: keep digits only, so "+1 555-0100" and "15550100" match.
	if ( ! is_email( $value ) ) {
		$value = preg_replace( '/[^0-9]/', '', $value );
	}
	return $value;
}

/**
 * A short, non-reversible fingerprint of the verified email/phone value.
 *
 * Stored as the transient's payload (instead of a bare `1`) so the
 * submission gate can confirm the value being submitted is the same one
 * that was actually OTP-verified, not merely that "some" value for this
 * visitor+form+channel was verified at some point. See
 * authyo_bf_visitor_is_verified()'s docblock for the failure mode this
 * closes.
 *
 * @param string $value Raw email or phone value.
 * @return string Hex-encoded HMAC.
 */
function authyo_bf_target_fingerprint( $value ) {
	return hash_hmac( 'sha256', authyo_bf_normalize_target( $value ), wp_salt( 'auth' ) );
}

/**
 * Record a precomputed value fingerprint as verified for a token.
 *
 * The transient holds a LIST of fingerprints (one per verified value) so a
 * form with two email fields — each verified separately — still passes
 * the submission gate, which checks every submitted email/tel value. A
 * fingerprint already present is not duplicated; a legacy single-string
 * payload written by an earlier version is upgraded to a list in place.
 *
 * The TTL defaults to 30 minutes — enough time for the visitor to fill in
 * the rest of the form and submit it after completing OTP verification.
 *
 * @param string   $token       Session token (may include channel suffix).
 * @param int      $form_id     Form ID.
 * @param string   $fingerprint Output of authyo_bf_target_fingerprint().
 * @param int|null $ttl         Time-to-live in seconds. Default: 30 minutes.
 * @return void
 */
function authyo_bf_set_verified_fingerprint( $token, $form_id, $fingerprint, $ttl = null ) {
	if ( null === $ttl ) {
		$ttl = 30 * MINUTE_IN_SECONDS;
	}

	$key    = "authyo_bf_verified:{$token}:{$form_id}";
	$stored = get_transient( $key );

	if ( is_string( $stored ) && '' !== $stored ) {
		$list = array( $stored );
	} elseif ( is_array( $stored ) ) {
		$list = array_values( array_filter( $stored, 'is_string' ) );
	} else {
		$list = array();
	}

	if ( ! in_array( $fingerprint, $list, true ) ) {
		$list[] = $fingerprint;
	}

	set_transient( $key, $list, (int) $ttl );
}

/**
 * Mark a token as verified for a specific email/phone value.
 *
 * @param string   $token   Session token (may include channel suffix).
 * @param int      $form_id Form ID.
 * @param string   $value   The email/phone value that was verified.
 * @param int|null $ttl     Time-to-live in seconds. Default: 30 minutes.
 * @param string   $national For phone: the number as typed into the field
 *                           (no dial code), recorded as a second accepted
 *                           form of the same value. Empty otherwise.
 * @return void
 */
function authyo_bf_set_verified( $token, $form_id, $value, $ttl = null, $national = '' ) {
	authyo_bf_set_verified_fingerprint( $token, $form_id, authyo_bf_target_fingerprint( $value ), $ttl );
	if ( '' !== $national ) {
		authyo_bf_set_verified_fingerprint( $token, $form_id, authyo_bf_target_fingerprint( $national ), $ttl );
	}
}

/**
 * Check whether a token is verified — optionally for a specific email/phone
 * value.
 *
 * Accepts both the current list-of-fingerprints payload and the legacy
 * single-string payload an earlier version wrote.
 *
 * @param string      $token   Session token.
 * @param int         $form_id Form ID.
 * @param string|null $value   The value to check against the ones that were
 *                             actually verified. Pass null to only check
 *                             that *some* value was verified, without
 *                             binding to which one (used for phone — see
 *                             authyo_bf_visitor_is_verified()'s docblock).
 * @return bool
 */
function authyo_bf_is_verified( $token, $form_id, $value = null ) {
	$stored = get_transient( "authyo_bf_verified:{$token}:{$form_id}" );

	if ( is_string( $stored ) && '' !== $stored ) {
		$list = array( $stored );
	} elseif ( is_array( $stored ) ) {
		$list = array_values( array_filter( $stored, 'is_string' ) );
	} else {
		return false;
	}

	if ( empty( $list ) ) {
		return false;
	}
	if ( null === $value ) {
		return true;
	}

	$fingerprint = authyo_bf_target_fingerprint( $value );
	foreach ( $list as $candidate ) {
		if ( hash_equals( $candidate, $fingerprint ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Clear a verified token (security cleanup after successful submission).
 *
 * @param string $token   Session token.
 * @param int    $form_id Form ID.
 * @return void
 */
function authyo_bf_clear_verified( $token, $form_id ) {
	delete_transient( "authyo_bf_verified:{$token}:{$form_id}" );
}

/**
 * Whether the current visitor has completed OTP verification (or a valid
 * bypass) for the given form + channel, for the specific email/phone value
 * they are now submitting.
 *
 * Used by the server-side submission gate (class-authyo-bf-submission-gate.php),
 * which cannot read a token out of the submission body — see
 * authyo_bf_visitor_session_key() for why. Checks the requested channel
 * plus, for phone, every phone sub-channel (sms/whatsapp/voicecall), since a
 * visitor may have verified via a fallback method different from the site's
 * configured primary phone method.
 *
 * For email, $value must match the value that was actually verified
 * (compared via authyo_bf_is_verified()'s HMAC check) — without this, a
 * visitor who legitimately verifies one email address could submit a
 * *different* one in the same request and still pass the gate, since "this
 * visitor+form+channel was verified" alone says nothing about which value
 * they verified.
 *
 * Phone is value-bound too. Bit Form's Phone Number field submits its own
 * formatted value, normally "+<dial code> <digits>" (e.g. "+91 9876 543 210"),
 * which matches the full number the OTP was sent to once reduced to digits;
 * a field configured with a value format that omits the dial code submits
 * only the national digits instead. So when an OTP is sent,
 * BOTH forms are recorded as acceptable (the full number, and the number as
 * typed — see authyo_bf_set_mask()), and a submitted phone value passes if
 * it matches either. A visitor who typed the dial code themselves
 * ("+91 98765…", "0091 98765…") matches the full number once a leading
 * "+"/"00" is dropped, which is tried as well.
 *
 * @param int         $form_id      Form ID.
 * @param string      $channel_type 'email' or 'phone'.
 * @param string|null $value        The value being submitted now.
 * @return bool
 */
function authyo_bf_visitor_is_verified( $form_id, $channel_type, $value = null ) {
	$is_email   = 'email' === $channel_type;
	$channels   = $is_email ? array( 'email' ) : array( 'sms', 'whatsapp', 'voicecall' );
	$candidates = array( (string) $value );

	if ( ! $is_email ) {
		$digits = authyo_bf_normalize_target( (string) $value );
		if ( 0 === strpos( $digits, '00' ) ) {
			$candidates[] = substr( $digits, 2 );
		}
	}

	foreach ( $channels as $ch ) {
		$key = authyo_bf_visitor_session_key( $form_id, $ch );
		foreach ( $candidates as $candidate ) {
			if ( '' !== $candidate && authyo_bf_is_verified( $key, $form_id, $candidate ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Clear every channel's verified state for a form + channel type.
 *
 * Called after a successful submission-gate pass so verification is
 * one-time-use.
 *
 * @param int    $form_id      Form ID.
 * @param string $channel_type 'email' or 'phone'.
 * @return void
 */
function authyo_bf_visitor_clear_verified( $form_id, $channel_type ) {
	$channels = 'email' === $channel_type ? array( 'email' ) : array( 'sms', 'whatsapp', 'voicecall' );

	foreach ( $channels as $ch ) {
		authyo_bf_clear_verified( authyo_bf_visitor_session_key( $form_id, $ch ), $form_id );
	}
}

// =============================================================================
// WALLET-LOW NOTIFICATION
// =============================================================================

/**
 * Record a wallet-low event and alert the site admin.
 *
 * Saves a persistent option so the admin dashboard can keep showing a
 * warning banner until the admin explicitly dismisses it. Email delivery is
 * rate-limited to once per hour via a short-lived transient so a burst of
 * form submissions while the wallet is empty does not flood the inbox.
 *
 * @return void
 */
function authyo_bf_notify_wallet_low() {
	// Persist the detection time so the admin notice survives page loads.
	update_option( 'authyo_bf_wallet_low', current_time( 'mysql' ), false );

	// One email per hour maximum.
	if ( get_transient( 'authyo_bf_wallet_low_email_sent' ) ) {
		return;
	}
	set_transient( 'authyo_bf_wallet_low_email_sent', 1, HOUR_IN_SECONDS );

	$admin_email = get_option( 'admin_email' );
	$subject     = __( '[Action Required] Authyo OTP wallet balance is low', 'authyo-otp-for-bit-form' );
	$message     = sprintf(
		/* translators: 1: site home URL  2: plugin settings admin URL */
		__( "Your Authyo OTP wallet balance is low or exhausted.\n\nOTP verification on %1\$s is currently bypassed — visitors can submit forms without completing OTP verification until the balance is topped up.\n\nPlease log into your Authyo account, add credits, and then dismiss the warning notice in your WordPress admin:\n%2\$s", 'authyo-otp-for-bit-form' ),
		home_url(),
		admin_url( 'options-general.php?page=authyo-bf' )
	);

	wp_mail( $admin_email, $subject, $message );
}

/**
 * Remove the wallet-low persistent flag (called when admin dismisses the notice).
 *
 * @return void
 */
function authyo_bf_dismiss_wallet_low_notice() {
	delete_option( 'authyo_bf_wallet_low' );
}

// =============================================================================
// RATE LIMITING
// =============================================================================

/**
 * Get the client's remote IP address safely.
 *
 * Only REMOTE_ADDR is consulted: forwarded headers (X-Forwarded-For,
 * CF-Connecting-IP, ...) are client-controlled unless a trusted proxy sets
 * them, so honouring them blindly would let any caller pick their own
 * rate-limit bucket. A site that really sits behind a reverse proxy or CDN
 * — where REMOTE_ADDR is the proxy's address and every visitor would
 * otherwise share one bucket — can supply the real client IP through the
 * `authyo_bf_remote_ip` filter (or fix REMOTE_ADDR at the server level,
 * as most such hosts already do).
 *
 * The address is returned through authyo_bf_ip_bucket(), so an IPv6 visitor
 * is identified by the /64 network prefix rather than the full address.
 *
 * @return string IP address (IPv6: its /64 prefix) or '0.0.0.0' as fallback.
 */
function authyo_bf_get_remote_ip() {
	$ip = filter_input(
		INPUT_SERVER,
		'REMOTE_ADDR',
		FILTER_VALIDATE_IP,
		array( 'flags' => FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6 )
	);
	if ( ! $ip ) {
		// Fallback.
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip  = filter_var( $raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6 );
	}
	$ip = $ip ? $ip : '0.0.0.0';

	/**
	 * Filters the visitor IP address used for OTP rate limiting.
	 *
	 * Return the real client IP when this site sits behind a reverse proxy
	 * or CDN that leaves the proxy's address in REMOTE_ADDR. Only do so from
	 * a header your proxy is known to set and overwrite; anything else lets
	 * a caller choose their own rate-limit bucket. Non-IP return values are
	 * ignored.
	 *
	 * @since 1.0.0
	 *
	 * @param string $ip Detected IP address ('0.0.0.0' when none).
	 */
	$filtered = apply_filters( 'authyo_bf_remote_ip', $ip );
	if ( is_string( $filtered ) && filter_var( $filtered, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6 ) ) {
		return authyo_bf_ip_bucket( $filtered );
	}

	return authyo_bf_ip_bucket( $ip );
}

/**
 * Reduce an IP address to the unit that identifies one visitor for rate
 * limiting and verification state.
 *
 * An IPv4 address is kept as it is. An IPv6 address is reduced to its /64
 * network prefix: a single subscriber normally controls a whole /64 and can
 * move between billions of addresses inside it (privacy extensions rotate them
 * constantly), so keying on the full address would hand a caller a fresh rate
 * limit bucket on every request. An IPv4-mapped IPv6 address (::ffff:a.b.c.d)
 * is treated as the IPv4 address it wraps.
 *
 * @param string $ip A valid IPv4 or IPv6 address.
 * @return string The IPv4 address, or the IPv6 /64 prefix written as an address.
 */
function authyo_bf_ip_bucket( $ip ) {
	if ( false === strpos( $ip, ':' ) ) {
		return $ip;
	}

	$packed = inet_pton( $ip );
	if ( false === $packed || 16 !== strlen( $packed ) ) {
		return $ip;
	}

	if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
		$mapped = inet_ntop( substr( $packed, 12 ) );
		return $mapped ? $mapped : $ip;
	}

	$prefix = inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) );

	return $prefix ? $prefix : $ip;
}

/**
 * Build a rate limiting key scoped to one specific target (email/phone).
 *
 * @param string $kind    Type of action (send/verify).
 * @param int    $form_id Form ID.
 * @param string $target  Target (email/phone).
 * @return string Transient key.
 */
function authyo_bf_rate_key( $kind, $form_id, $target ) {
	$ip = authyo_bf_get_remote_ip();
	return "authyo_bf_{$kind}:" . wp_hash( "{$ip}|{$form_id}|{$target}" );
}

/**
 * Build a rate limiting key scoped to the caller's IP + form only, with no
 * $target component.
 *
 * The REST /send and /verify endpoints are intentionally public (any site
 * visitor must be able to request/verify an OTP for a public contact form),
 * so wp_rest nonce verification alone is not an authorization boundary — a
 * fresh nonce is trivially obtainable by any anonymous visitor. Real abuse
 * resistance comes from rate limiting instead. The per-target key from
 * authyo_bf_rate_key() alone is not enough: a caller on one IP can rotate
 * $target (a different email/phone each call) to get a fresh bucket every
 * time, sidestepping the per-target limit while still burning Authyo wallet
 * credit on every send. This IP+form-only key closes that gap by capping
 * total attempts from one caller regardless of which target they claim.
 *
 * @param string $kind    Type of action (send/verify).
 * @param int    $form_id Form ID.
 * @return string Transient key.
 */
function authyo_bf_rate_key_global( $kind, $form_id ) {
	$ip = authyo_bf_get_remote_ip();
	return "authyo_bf_{$kind}_ip:" . wp_hash( "{$ip}|{$form_id}" );
}

/**
 * Build a rate limiting key scoped to the caller ONLY — no form, no
 * target, no token.
 *
 * The per-form keys above still leave one rotation axis open: form_id.
 * Because the public endpoints accept any integer there, a caller could
 * cycle form IDs to obtain a fresh per-form bucket each time. This key
 * caps a caller's total attempts across every form on the site, so no
 * request parameter at all can be varied to escape the limit.
 *
 * "The caller" is the logged-in user id when there is one (so several
 * members behind one office/NAT address do not exhaust each other's
 * allowance), and the remote IP for guests. (Rate limiting is the one place
 * the IP is used; verification state itself is keyed on a per-visitor secret,
 * see authyo_bf_visitor_session_key().)
 *
 * @param string $kind Type of action (send/verify).
 * @return string Transient key.
 */
function authyo_bf_rate_key_caller( $kind ) {
	$identity = is_user_logged_in()
		? 'u:' . get_current_user_id()
		: 'g:' . authyo_bf_get_remote_ip();

	return "authyo_bf_{$kind}_caller:" . wp_hash( $identity );
}

/**
 * Check rate limit (bucket-based with transients).
 *
 * The counter is a read-modify-write on a transient, so it is best-effort
 * under concurrency: two requests that race on the same bucket in the same
 * instant can each see the same count and one extra attempt may slip past
 * the cap. When a persistent object cache is present the counter is instead
 * incremented atomically with wp_cache_incr(), which closes that window.
 *
 * @param string $key        Transient key from authyo_bf_rate_key().
 * @param int    $limit      Max attempts allowed in window.
 * @param int    $window_sec Window duration in seconds.
 * @return bool True if within limit, false if rate limited.
 */
function authyo_bf_rate_check( $key, $limit, $window_sec ) {
	if ( wp_using_ext_object_cache() ) {
		$cache_key = 'rate_' . md5( $key );
		// wp_cache_add() only sets the key when it does not exist yet, so the
		// window's expiry is fixed by whichever request opened the bucket.
		wp_cache_add( $cache_key, 0, 'authyo_bf', (int) $window_sec );
		$count = wp_cache_incr( $cache_key, 1, 'authyo_bf' );
		if ( false !== $count ) {
			return (int) $count <= $limit;
		}
		// Backend without increment support — fall through to the transient path.
	}

	$now    = time();
	$bucket = get_transient( $key );
	if ( ! is_array( $bucket ) ) {
		$bucket = array(
			'count' => 0,
			'until' => $now + $window_sec,
		);
	}
	if ( $bucket['until'] < $now ) {
		$bucket = array(
			'count' => 0,
			'until' => $now + $window_sec,
		);
	}
	++$bucket['count'];
	set_transient( $key, $bucket, $window_sec );
	return $bucket['count'] <= $limit;
}

// =============================================================================
// COUNTRY LIST STORAGE
//
// The country list lives in a durable option (AUTHYO_BF_COUNTRIES_OPTION)
// rather than an expiring transient, and is only ever fetched from the
// Authyo API on three EXPLICIT triggers: when credentials are saved (the
// opt-in moment), when an administrator clicks the Refresh button, and by
// the weekly WP-Cron event. Nothing else fetches: a visitor's page load
// never does, and neither does merely opening an admin screen — the
// settings page and the frontend both read the stored copy only
// (authyo_bf_get_country_list( false )). An expiring transient with
// nothing to refresh it would eventually leave the phone country selector
// empty; a durable copy that is refreshed on a schedule never does.
// =============================================================================

// AUTHYO_BF_COUNTRIES_OPTION / AUTHYO_BF_COUNTRIES_CRON are defined in the
// main plugin file alongside the other AUTHYO_BF_* constants; uninstall.php
// (which runs without the plugin loaded) repeats them as literals.

/**
 * Get the stored country list, optionally fetching it if none is stored.
 *
 * Never contacts the Authyo API until the site admin has actually saved
 * Client ID + Client Secret — entering real credentials is what constitutes
 * opt-in to the service. Without this guard, a fresh install (Email channel
 * is on by default) would contact app.authyo.io before the admin has
 * configured, or agreed to use, the service at all.
 *
 * @param bool $allow_fetch Whether an empty store may be filled by an API
 *                          call. Defaults to false (read-only). Only the
 *                          explicit triggers listed in the section comment
 *                          above pass true; the frontend and every admin
 *                          screen render use the read-only default so no
 *                          page load ever waits on a third-party request.
 * @return array Array of countries (possibly empty).
 */
function authyo_bf_get_country_list( $allow_fetch = false ) {
	if ( false === authyo_bf_get_credentials() ) {
		return array();
	}

	$stored = get_option( AUTHYO_BF_COUNTRIES_OPTION );
	if ( is_array( $stored ) && ! empty( $stored['countries'] ) && is_array( $stored['countries'] ) ) {
		return $stored['countries'];
	}

	// One-time migration from the transient earlier versions used, so a
	// site upgrading with a warm cache does not need a fresh API call.
	$legacy = get_transient( 'authyo_bf_country_list' );
	if ( is_array( $legacy ) && ! empty( $legacy ) ) {
		authyo_bf_store_country_list( $legacy );
		delete_transient( 'authyo_bf_country_list' );
		return $legacy;
	}

	if ( ! $allow_fetch ) {
		return array();
	}

	// Don't hammer a failing API: after a failed fetch, back off for a while.
	if ( get_transient( 'authyo_bf_country_fetch_failed' ) ) {
		return array();
	}

	return authyo_bf_refresh_country_list() ? authyo_bf_get_country_list( false ) : array();
}

/**
 * Persist a fetched country list.
 *
 * Stored with autoload disabled: it is only read on frontend requests where
 * an OTP channel is enabled (one non-autoloaded option read, the same cost
 * the previous expiring transient had) and on the settings screen.
 *
 * @param array $countries Country list.
 * @return void
 */
function authyo_bf_store_country_list( $countries ) {
	update_option(
		AUTHYO_BF_COUNTRIES_OPTION,
		array(
			'countries'  => array_values( $countries ),
			'fetched_at' => time(),
		),
		false
	);
}

/**
 * Fetch the country list from the Authyo API and store it.
 *
 * Only for the explicit administrative triggers (Refresh button, credential
 * save, WP-Cron) — never called from a visitor's request, and never as a
 * side effect of rendering an admin screen. A failed fetch leaves any
 * previously stored list untouched, so a temporary API outage never blanks
 * the phone country selector for visitors.
 *
 * @return bool True if a non-empty list was fetched and stored.
 */
function authyo_bf_refresh_country_list() {
	if ( false === authyo_bf_get_credentials() ) {
		return false;
	}

	$api  = new Authyo_BF_API();
	$resp = $api->get_country_list();

	if ( is_wp_error( $resp ) ) {
		set_transient( 'authyo_bf_country_fetch_failed', 1, 5 * MINUTE_IN_SECONDS );
		return false;
	}

	// API returns array directly or wrapped in a data key.
	$countries = is_array( $resp ) ? $resp : array();
	if ( isset( $resp['data'] ) && is_array( $resp['data'] ) ) {
		$countries = $resp['data'];
	}

	if ( empty( $countries ) ) {
		set_transient( 'authyo_bf_country_fetch_failed', 1, 5 * MINUTE_IN_SECONDS );
		return false;
	}

	usort(
		$countries,
		function ( $a, $b ) {
			$name_a = isset( $a['name'] ) ? $a['name'] : '';
			$name_b = isset( $b['name'] ) ? $b['name'] : '';
			return strcmp( $name_a, $name_b );
		}
	);

	delete_transient( 'authyo_bf_country_fetch_failed' );
	authyo_bf_store_country_list( $countries );

	return true;
}

/**
 * Fill the country store if it is empty and credentials exist.
 *
 * The single entry point for the two non-interactive triggers: the
 * credential save hooks and the weekly cron handler. (The Refresh button
 * calls authyo_bf_refresh_country_list() directly so it can bypass the
 * failure back-off.)
 *
 * @param bool $force Refresh even if a list is already stored (cron uses
 *                    this so the list cannot go stale indefinitely).
 * @return void
 */
function authyo_bf_maybe_populate_country_list( $force = false ) {
	if ( false === authyo_bf_get_credentials() ) {
		return;
	}

	if ( $force ) {
		authyo_bf_refresh_country_list();
		return;
	}

	authyo_bf_get_country_list( true );
}

/**
 * Weekly WP-Cron handler: re-fetch so the stored list cannot go stale
 * indefinitely. Runs in the cron request, never in a visitor's page render;
 * a failed fetch keeps the existing list.
 *
 * @return void
 */
function authyo_bf_cron_refresh_countries() {
	authyo_bf_maybe_populate_country_list( true );
}

/**
 * After the settings option is written: if credentials now exist and no
 * country list is stored yet, fetch it. Runs in the admin request that
 * saved the settings — the explicit opt-in moment — so the list is ready
 * before the first visitor ever needs it.
 *
 * @return void
 */
function authyo_bf_on_settings_saved() {
	// The request-scoped settings cache was filled before the save.
	authyo_bf_flush_settings_cache();
	authyo_bf_maybe_populate_country_list();
	authyo_bf_schedule_country_refresh();
}

/**
 * Make sure the weekly refresh event is scheduled (only once credentials
 * exist — a cron event on a site that has not opted in would be pointless).
 *
 * @return void
 */
function authyo_bf_schedule_country_refresh() {
	if ( false === authyo_bf_get_credentials() ) {
		return;
	}
	if ( ! wp_next_scheduled( AUTHYO_BF_COUNTRIES_CRON ) ) {
		wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', AUTHYO_BF_COUNTRIES_CRON );
	}
}

/**
 * Remove the weekly refresh event (deactivation / uninstall).
 *
 * @return void
 */
function authyo_bf_unschedule_country_refresh() {
	wp_clear_scheduled_hook( AUTHYO_BF_COUNTRIES_CRON );
}

/**
 * Admin-init: make sure the weekly refresh event exists once credentials
 * do (it may have been cleared by a deactivate/reactivate cycle).
 *
 * Deliberately does NOT fetch anything: opening an admin screen must never
 * be what triggers a request to the Authyo API. If the store is empty the
 * settings screen says so and offers the Refresh button, and the weekly
 * event scheduled here fills it in the background. One wp_next_scheduled()
 * lookup; no remote call, no option write unless the event is missing.
 *
 * @return void
 */
function authyo_bf_admin_ensure_country_cron() {
	if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	authyo_bf_schedule_country_refresh();
}

/**
 * Get timestamp of the last successful country list fetch.
 *
 * @return int|null Timestamp or null.
 */
function authyo_bf_get_country_cache_time() {
	$stored = get_option( AUTHYO_BF_COUNTRIES_OPTION );
	if ( is_array( $stored ) && ! empty( $stored['fetched_at'] ) ) {
		return (int) $stored['fetched_at'];
	}
	return null;
}

/**
 * Get filtered country list based on admin config, for the frontend.
 *
 * Read-only: passes $allow_fetch = false so a visitor's page load never
 * performs an HTTP request — see the section comment above.
 *
 * @return array Filtered countries for frontend.
 */
function authyo_bf_get_filtered_countries() {
	$all_countries = authyo_bf_get_country_list( false );
	$config        = authyo_bf_get_country_config();
	$display_mode  = isset( $config['display_mode'] ) ? $config['display_mode'] : 'all';

	if ( 'all' === $display_mode || empty( $all_countries ) ) {
		return $all_countries;
	}

	if ( 'single' === $display_mode && ! empty( $config['single_country'] ) ) {
		$single = $config['single_country'];
		foreach ( $all_countries as $country ) {
			$codes = authyo_bf_extract_country_codes( $country );
			if ( in_array( strtoupper( $single ), array_map( 'strtoupper', $codes ), true ) ) {
				return array( $country );
			}
		}
		return $all_countries; // Fallback.
	}

	if ( 'selected' === $display_mode && ! empty( $config['selected_countries'] ) ) {
		$selected = array_map( 'strtoupper', $config['selected_countries'] );
		$filtered = array();
		foreach ( $all_countries as $country ) {
			$codes = array_map( 'strtoupper', authyo_bf_extract_country_codes( $country ) );
			if ( array_intersect( $codes, $selected ) ) {
				$filtered[] = $country;
			}
		}
		return ! empty( $filtered ) ? $filtered : $all_countries; // Fallback.
	}

	return $all_countries;
}

/**
 * Extract all possible code identifiers from a country array.
 *
 * @param array $country Country data.
 * @return array Array of code strings.
 */
function authyo_bf_extract_country_codes( $country ) {
	$codes = array();
	$keys  = array( 'code', 'countryCode', 'countryIso', 'iso', 'iso2', 'alpha2' );
	foreach ( $keys as $k ) {
		if ( ! empty( $country[ $k ] ) ) {
			$codes[] = trim( $country[ $k ] );
		}
	}
	return array_filter( $codes );
}

/**
 * Normalize country data for frontend JS consumption.
 *
 * @param array $countries Raw country list.
 * @return array Normalized countries.
 */
function authyo_bf_normalize_countries( $countries ) {
	$normalized = array();
	foreach ( $countries as $country ) {
		$name = isset( $country['name'] ) ? $country['name'] : ( isset( $country['countryName'] ) ? $country['countryName'] : '' );
		$code = isset( $country['countryCode'] ) ? $country['countryCode'] : ( isset( $country['code'] ) ? $country['code'] : '' );
		$iso  = isset( $country['countryIso'] ) ? $country['countryIso'] : ( isset( $country['iso'] ) ? $country['iso'] : '' );
		$dial = isset( $country['dial_code'] ) ? $country['dial_code'] : ( isset( $country['dialCode'] ) ? $country['dialCode'] : '' );

		if ( empty( $code ) && ! empty( $dial ) ) {
			$code = $dial;
		}
		if ( empty( $iso ) && ! empty( $code ) ) {
			$iso = $code;
		}

		if ( ! empty( $name ) && ! empty( $code ) ) {
			$normalized[] = array(
				'name'        => $name,
				'countryCode' => $code,
				'countryIso'  => $iso,
			);
		}
	}
	return $normalized;
}

// =============================================================================
// MISC
// =============================================================================

/**
 * Whether the current admin screen is one where this plugin's persistent
 * error notices belong: the Dashboard, the Plugins screen, or this plugin's
 * own settings page.
 *
 * The salt-mismatch, compatibility and missing-dependency notices describe a
 * condition that has to be fixed but is not urgent on every screen, so they
 * are kept off unrelated admin pages (editing a post, WooCommerce, ...) rather
 * than shown site-wide.
 *
 * @return bool
 */
function authyo_bf_is_notice_screen() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( ! $screen ) {
		return false;
	}

	return in_array(
		$screen->id,
		array( 'dashboard', 'dashboard-network', 'plugins', 'plugins-network', 'settings_page_authyo-bf' ),
		true
	);
}

/**
 * Prevent page caching for the current request.
 *
 * Called from Authyo_BF_Frontend::maybe_enqueue_assets(), which runs in the
 * footer of a page that rendered an Bit Form form while OTP is
 * active site-wide — see that method for why defining the constant at that
 * point is early enough for the page-cache plugins. Idempotent (guarded by
 * `! defined( 'DONOTCACHEPAGE' )`), so calling it more than once is never an
 * error.
 *
 * @return void
 */
function authyo_bf_set_nocache() {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		// DONOTCACHEPAGE is a WordPress core / caching-plugin convention
		// constant (not one this plugin defines the identity of) — it must
		// keep this exact, unprefixed name to be honored by page-cache
		// plugins, so it cannot be renamed with a plugin-specific prefix.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		define( 'DONOTCACHEPAGE', true );
	}
}
