<?php
/**
 * Encrypt/decrypt Authyo API credentials at rest.
 *
 * Credentials are encrypted with AES-256-CBC using a key derived from the
 * WordPress auth salts. A salt fingerprint is stored alongside the ciphertext
 * so that salt rotation (e.g. after a site compromise) is detected early and
 * the admin is prompted to re-enter credentials rather than silently
 * producing garbage output. Covers client_id + client_secret.
 *
 * base64_encode()/base64_decode() appear in this file solely to transport
 * binary AES ciphertext (IV + cipher bytes) through the text-only
 * wp_options table. They never encode or decode PHP code, and nothing in
 * this plugin is evaluated from a decoded string.
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Authyo_BF_Security' ) ) :

	/**
	 * At-rest encryption for the Authyo Client ID / Client Secret.
	 */
	class Authyo_BF_Security {

		/**
		 * Prefix marking a string as legacy (v1) ciphertext: AES-256-CBC
		 * with a static, salt-derived IV. Superseded by MARKER_V2 (random
		 * IV per encryption, the textbook-correct way to use CBC mode), but
		 * decrypt() still recognizes this marker so credentials saved by an
		 * earlier version of this plugin keep working after an update —
		 * they are transparently re-encrypted under MARKER_V2 the next time
		 * they are saved (encrypt()'s idempotence guard only skips values
		 * already carrying MARKER_V2, so a v1 value passed to encrypt()
		 * upgrades automatically).
		 *
		 * The ":" is outside the base64 alphabet, so a marked value can never
		 * be confused with a raw base64 payload.
		 */
		const MARKER = 'authyo1:';

		/**
		 * Prefix marking a string as current (v2) ciphertext: AES-256-CBC
		 * with a random IV generated per encryption and prepended to the
		 * ciphertext before Base64-encoding. This is what encrypt() now
		 * always produces; MARKER (v1) is decrypt-only.
		 */
		const MARKER_V2 = 'authyo2:';

		/**
		 * WordPress option key set when a stored credential can no longer be
		 * decrypted (typically after the WordPress salts changed).
		 *
		 * @var string
		 */
		const SALT_MISMATCH_OPTION = 'authyo_bf_salt_mismatch';

		/**
		 * Option recording that the at-rest credential migration has run.
		 *
		 * @var string
		 */
		const MIGRATION_OPTION = 'authyo_bf_creds_secured';

		/**
		 * Settings option holding the credentials.
		 *
		 * @var string
		 */
		const SETTINGS_OPTION = 'authyo_bf_settings';

		// =====================================================================
		// DEBUG LOGGING
		// =====================================================================

		/**
		 * Write a diagnostic message to the PHP error log, but only when the
		 * site has debug logging turned on.
		 *
		 * WordPress.org review guidelines flag unconditional error_log() calls
		 * since they write to the server log regardless of site configuration.
		 * None of the messages logged by this class ever include the
		 * credential values themselves (only event descriptions and counts),
		 * but gating on WP_DEBUG_LOG keeps this class silent on production
		 * sites that have not opted into debug logging, matching how core and
		 * other WP.org-hosted plugins log diagnostics.
		 *
		 * @param string $message Message to log.
		 * @return void
		 */
		private static function debug_log( $message ) {
			if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
				return;
			}
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( $message );
		}

		// =====================================================================
		// MARKER HELPERS
		// =====================================================================

		/**
		 * Whether a value carries a ciphertext marker (v1 or v2).
		 *
		 * @param mixed $value Value to inspect.
		 * @return bool
		 */
		public static function has_marker( $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}
			return 0 === strpos( $value, self::MARKER_V2 ) || 0 === strpos( $value, self::MARKER );
		}

		// =====================================================================
		// KEY / IV DERIVATION
		// =====================================================================

		/**
		 * Derive encryption key from WordPress auth salts.
		 *
		 * @return string 32-byte raw key for AES-256-CBC.
		 */
		private static function key() {
			$base = wp_salt( 'secure_auth' ) . wp_salt( 'auth' );
			return hash( 'sha256', $base, true );
		}

		/**
		 * Derive the legacy (v1) static initialization vector from WordPress
		 * salts. Decrypt-only — kept solely so MARKER-prefixed values saved
		 * by an earlier version of this plugin still decrypt correctly.
		 * Reusing one fixed IV for every encryption is a known CBC-mode
		 * weakness (identical plaintexts produce identical ciphertexts);
		 * new writes use random_iv() instead — see MARKER_V2.
		 *
		 * @return string 16-byte raw IV for AES-256-CBC.
		 */
		private static function iv() {
			$base = wp_salt( 'logged_in' );
			return substr( hash( 'sha256', $base, true ), 0, 16 );
		}

		/**
		 * Generate a fresh random initialization vector for one encryption.
		 *
		 * @return string 16-byte raw IV for AES-256-CBC.
		 */
		private static function random_iv() {
			return random_bytes( 16 );
		}

		// =====================================================================
		// DECRYPTION-FAILURE FLAG (salt rotation notice)
		// =====================================================================
		//
		// Nothing derived from the WordPress keys or salts is stored anywhere.
		// A rotation is detected only by a stored credential that can no longer
		// be decrypted with the current key (see decrypt()).

		/**
		 * Forget an earlier decryption failure: new credentials have just been
		 * saved, so they decrypt with the current key.
		 *
		 * @return void
		 */
		private static function clear_salt_mismatch() {
			if ( false !== get_option( self::SALT_MISMATCH_OPTION, false ) ) {
				delete_option( self::SALT_MISMATCH_OPTION );
			}
		}

		/**
		 * Record that a stored credential could not be decrypted (typically
		 * after the WordPress salts changed), so the admin screens can show a
		 * warning asking for the credentials to be re-entered. Written once,
		 * not on every request.
		 *
		 * @return void
		 */
		private static function on_salt_mismatch() {
			if ( false !== get_option( self::SALT_MISMATCH_OPTION, false ) ) {
				return;
			}

			update_option( self::SALT_MISMATCH_OPTION, current_time( 'mysql' ), false );

			self::debug_log(
				'[Authyo OTP for Bit Form] A stored API credential could not be decrypted. ' .
				'The WordPress auth salts may have changed. ' .
				'Please re-enter your Client ID and Client Secret in the plugin settings.'
			);
		}

		// =====================================================================
		// ENCRYPT / DECRYPT
		// =====================================================================

		/**
		 * Encrypt a plain-text string using AES-256-CBC with a random,
		 * per-encryption IV (prepended to the ciphertext before Base64
		 * encoding, then split back off in decrypt()).
		 *
		 * Idempotent: a value that already carries the current-version
		 * marker (MARKER_V2) is returned unchanged to prevent
		 * double-encryption when the pre_update_option filter receives an
		 * already-encrypted settings array. A value carrying the older,
		 * static-IV marker (MARKER) is NOT treated as already-encrypted
		 * here — it is re-encrypted under the new scheme, which is how a
		 * credential saved by an earlier version of this plugin gets
		 * upgraded the next time it is saved.
		 *
		 * Clears any earlier decryption-failure flag after a successful
		 * encryption.
		 *
		 * @param string $plain Plain text to encrypt.
		 * @return string MARKER_V2-prefixed, Base64-encoded IV + ciphertext.
		 */
		public static function encrypt( $plain ) {
			if ( '' === $plain ) {
				return '';
			}

			// Idempotence guard — never re-encrypt our own current-version
			// ciphertext. A legacy (v1) value falls through and is
			// re-encrypted below, upgrading it to v2.
			if ( 0 === strpos( $plain, self::MARKER_V2 ) ) {
				return $plain;
			}

			if ( function_exists( 'openssl_encrypt' ) ) {
				$iv     = self::random_iv();
				$cipher = openssl_encrypt( $plain, 'AES-256-CBC', self::key(), OPENSSL_RAW_DATA, $iv );

				if ( false !== $cipher ) {
					self::clear_salt_mismatch();
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext -> text for the options table; not code.
					return self::MARKER_V2 . base64_encode( $iv . $cipher );
				}
			}

			// OpenSSL unavailable or failed — store as marked base64 encoding
			// (NOT encrypted) so the flow does not break on unusual server
			// configs.
			self::debug_log( 'Authyo OTP for Bit Form: OpenSSL encrypt failed or unavailable — falling back to plain base64 encoding. Value is NOT encrypted.' );
			self::clear_salt_mismatch();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Text transport only; not code.
			return self::MARKER_V2 . base64_encode( $plain );
		}

		/**
		 * Whether a byte string is human-readable text rather than binary data.
		 *
		 * Used as the final safety gate in decrypt(): AES output that failed
		 * to decrypt is binary, and binary must never be handed back as a
		 * credential. Anything that is not valid UTF-8, or that contains
		 * control bytes, is treated as binary.
		 *
		 * @param string $value Candidate byte string.
		 * @return bool true when the value is safe to return as plain text.
		 */
		private static function is_plain_text( $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				return false;
			}

			// \P{C} excludes control, format, surrogate, private-use and
			// unassigned code points. On invalid UTF-8 preg_match() returns
			// false, which is exactly the answer we want for raw binary.
			return 1 === preg_match( '/^[\P{C}\t\r\n]+$/u', $value );
		}

		/**
		 * Decrypt an encrypted string.
		 *
		 * If a marked value can no longer be decrypted (the WordPress salts
		 * were rotated after encryption, so the derived key is different),
		 * this method records that for an admin notice and returns an empty
		 * string instead of garbage. Decrypted output must also be readable
		 * text: a wrong key can, rarely, still produce valid padding.
		 *
		 * This method NEVER returns undecoded binary. A plain-text credential
		 * that merely looks like Base64 (a 32-character hex key is valid
		 * Base64) used to be decoded into raw bytes and returned as if it
		 * were the credential, corrupting it. Such a value is now returned
		 * unchanged.
		 *
		 * @param string $encoded MARKER_V2- or MARKER-prefixed Base64 ciphertext (or legacy plain value).
		 * @return string Decrypted plain text, or '' on failure / salt mismatch.
		 */
		public static function decrypt( $encoded ) {
			if ( ! is_string( $encoded ) || '' === $encoded ) {
				return '';
			}

			$is_v2      = 0 === strpos( $encoded, self::MARKER_V2 );
			$is_v1      = ! $is_v2 && 0 === strpos( $encoded, self::MARKER );
			$has_marker = $is_v2 || $is_v1;

			$payload = $encoded;
			if ( $is_v2 ) {
				$payload = substr( $encoded, strlen( self::MARKER_V2 ) );
			} elseif ( $is_v1 ) {
				$payload = substr( $encoded, strlen( self::MARKER ) );
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes our own stored ciphertext; never code.
			$raw = base64_decode( $payload, true );

			// Not valid Base64, so it cannot be anything we produced. An
			// unmarked value at this point is legacy plain text — hand it
			// back untouched.
			if ( false === $raw || '' === $raw ) {
				if ( $has_marker ) {
					self::on_salt_mismatch();
					return '';
				}
				return $encoded;
			}

			if ( function_exists( 'openssl_decrypt' ) ) {
				if ( $is_v2 ) {
					// v2 payload is IV (16 raw bytes) + ciphertext.
					if ( strlen( $raw ) > 16 ) {
						$iv     = substr( $raw, 0, 16 );
						$cipher = substr( $raw, 16 );
						$plain  = openssl_decrypt( $cipher, 'AES-256-CBC', self::key(), OPENSSL_RAW_DATA, $iv );

						if ( false !== $plain && self::is_plain_text( $plain ) ) {
							return $plain;
						}
					}
				} else {
					// v1 (or unmarked-but-genuinely-ciphertext, via
					// is_encrypted()) payload uses the legacy static IV.
					$plain = openssl_decrypt( $raw, 'AES-256-CBC', self::key(), OPENSSL_RAW_DATA, self::iv() );

					if ( false !== $plain && self::is_plain_text( $plain ) ) {
						return $plain;
					}
				}
			}

			// AES failed, or OpenSSL is unavailable. A marked value may
			// legitimately hold plain Base64 (encrypt() falls back to that
			// when OpenSSL is missing), so accept the decoded bytes only when
			// they are real text.
			if ( self::is_plain_text( $raw ) ) {
				return $raw;
			}

			// The decoded bytes are binary: this value was never our
			// ciphertext. Unmarked means it is plain text that merely looked
			// like Base64, so return it exactly as stored rather than
			// corrupting it.
			if ( $has_marker ) {
				self::on_salt_mismatch();
				return '';
			}
			return $encoded;
		}

		// =====================================================================
		// LEGACY HELPER
		// =====================================================================

		/**
		 * Check whether a value is ciphertext this class produced.
		 *
		 * A marked value is ours by definition. For unmarked legacy values
		 * the answer is settled by actually attempting the decryption, never
		 * by guessing from the shape of the string.
		 *
		 * @param string $value Value to check.
		 * @return bool true if the value is ciphertext produced by encrypt().
		 */
		public static function is_encrypted( $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				return false;
			}

			// A marked value is definitively our ciphertext.
			if ( self::has_marker( $value ) ) {
				return true;
			}

			// Unmarked: ciphertext only if it genuinely decrypts under our key.
			if ( ! function_exists( 'openssl_decrypt' ) ) {
				return false;
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Probe of a stored value; never code.
			$decoded = base64_decode( $value, true );
			if ( false === $decoded || '' === $decoded ) {
				return false;
			}

			return false !== openssl_decrypt( $decoded, 'AES-256-CBC', self::key(), OPENSSL_RAW_DATA, self::iv() );
		}

		// =====================================================================
		// AT-REST MIGRATION
		// =====================================================================

		/**
		 * Encrypt any credential still stored in plain text, once.
		 *
		 * Installs that saved their credentials before the activation hook
		 * guaranteed the option row existed slipped past the
		 * pre_update_option_* encryption filter (update_option() fell through
		 * to add_option(), which does not fire it) and kept the values in the
		 * clear.
		 *
		 * This walks the credential keys and normalises every one of them to
		 * marked ciphertext:
		 *   - already marked  -> left alone
		 *   - unmarked but genuinely encrypted -> decrypted and re-encrypted
		 *     so it carries the marker
		 *   - plain text -> encrypted
		 *
		 * Runs once, guarded by MIGRATION_OPTION. A credential that cannot be
		 * decrypted is skipped rather than destroyed.
		 *
		 * @return void
		 */
		public static function maybe_secure_stored_credentials() {
			if ( get_option( self::MIGRATION_OPTION ) ) {
				return;
			}

			$settings = get_option( self::SETTINGS_OPTION );

			// Nothing stored yet — mark done so this does not run on every request.
			if ( ! is_array( $settings ) ) {
				update_option( self::MIGRATION_OPTION, 1, false );
				return;
			}

			$changed   = false;
			$encrypted = 0;

			foreach ( array( 'client_id', 'client_secret' ) as $key ) {
				if ( empty( $settings[ $key ] ) || ! is_string( $settings[ $key ] ) ) {
					continue;
				}

				$value = $settings[ $key ];

				// Already normalised.
				if ( self::has_marker( $value ) ) {
					continue;
				}

				if ( self::is_encrypted( $value ) ) {
					// Unmarked but real ciphertext — re-wrap so it carries the marker.
					$plain = self::decrypt( $value );
					if ( '' === $plain ) {
						continue;
					}
					$settings[ $key ] = self::encrypt( $plain );
					$changed          = true;
					continue;
				}

				// Plain text at rest — encrypt it.
				$settings[ $key ] = self::encrypt( $value );
				$changed          = true;
				++$encrypted;
			}

			if ( $changed ) {
				// encrypt() is idempotent, so the pre_update_option_* filter
				// that fires inside update_option() leaves these values
				// untouched.
				update_option( self::SETTINGS_OPTION, $settings );

				if ( $encrypted > 0 ) {
					self::debug_log(
						sprintf(
							'[Authyo OTP for Bit Form] Secured %d API credential(s) that were stored in plain text.',
							$encrypted
						)
					);
				}

				wp_cache_delete( self::SETTINGS_OPTION, 'options' );
			}

			update_option( self::MIGRATION_OPTION, 1, false );
		}
	}

endif;
