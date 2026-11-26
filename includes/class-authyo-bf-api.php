<?php
/**
 * Authyo API Class - Handles communication with the Authyo REST API.
 *
 * Requests are sent with wp_remote_post() and a JSON body, authenticated by
 * client_id + client_secret + origin headers; a wallet-exhaustion response is
 * detected and reported as a bypass.
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Authyo_BF_API' ) ) :

	/**
	 * Thin client for the three Authyo endpoints this plugin uses
	 * (send OTP, verify OTP, country list).
	 */
	class Authyo_BF_API {

		const SEND_URL         = 'https://app.authyo.io/api/v1/auth/sendotp';
		const VERIFY_URL       = 'https://app.authyo.io/api/v1/auth/verifyotp';
		const COUNTRY_LIST_URL = 'https://app.authyo.io/api/v1/user/getcountrylist';

		/**
		 * Authyo Client ID (decrypted).
		 *
		 * @var string
		 */
		private $client_id;

		/**
		 * Authyo Client Secret (decrypted).
		 *
		 * @var string
		 */
		private $client_secret;

		/**
		 * Load the stored (decrypted) credentials.
		 *
		 * Every caller relies on the saved settings; there is no path that
		 * hands credentials in from a request, so nothing here is ever taken
		 * from user input.
		 */
		public function __construct() {
			$creds = authyo_bf_get_credentials();

			$this->client_id     = isset( $creds['client_id'] ) ? $creds['client_id'] : '';
			$this->client_secret = isset( $creds['client_secret'] ) ? $creds['client_secret'] : '';
		}

		/**
		 * This site's bare origin: scheme + host, plus a non-default port.
		 *
		 * Derived from home_url() but stripped of any path, so a WordPress
		 * install in a subdirectory still reports the domain Authyo has
		 * registered:
		 *
		 *   https://example.com           -> https://example.com
		 *   https://example.com/blog      -> https://example.com
		 *   https://example.com:8443/blog -> https://example.com:8443
		 *
		 * Default ports (80 for http, 443 for https) are omitted, matching
		 * the canonical form a browser would send.
		 *
		 * @return string Bare origin, or the raw home URL if the host cannot be parsed.
		 */
		private function origin() {
			$home  = home_url();
			$parts = wp_parse_url( $home );

			if ( empty( $parts['host'] ) ) {
				return $home;
			}

			$scheme = ! empty( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'http';
			$origin = $scheme . '://' . strtolower( $parts['host'] );

			if ( ! empty( $parts['port'] ) ) {
				$port    = (int) $parts['port'];
				$default = ( 'https' === $scheme ) ? 443 : 80;

				if ( $port !== $default ) {
					$origin .= ':' . $port;
				}
			}

			return $origin;
		}

		/**
		 * Auth headers sent with every Authyo API request.
		 *
		 * `origin` carries this site's bare origin so Authyo can attribute
		 * the call to the domain registered against the account. No `appId`
		 * header — this plugin authenticates with client_id + client_secret
		 * only.
		 *
		 * @return array
		 */
		private function headers() {
			return array(
				'clientId'     => $this->client_id,
				'clientSecret' => $this->client_secret,
				'origin'       => $this->origin(),
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			);
		}

		/**
		 * Send an OTP to the given target.
		 *
		 * @param string $to             Email address or phone number (with dial code) to send the OTP to.
		 * @param string $channel        One of email|sms|whatsapp|voicecall (voice is normalized to voicecall).
		 * @param int    $otp_length     Number of digits in the OTP.
		 * @param int    $expiry_seconds OTP validity window in seconds.
		 * @return array|WP_Error
		 */
		public function send_otp( $to, $channel = 'email', $otp_length = 6, $expiry_seconds = 300 ) {
			// Normalize channel.
			$normalized = strtolower( trim( $channel ) );
			if ( 'voice' === $normalized ) {
				$normalized = 'voicecall';
			}
			if ( ! in_array( $normalized, array( 'email', 'sms', 'whatsapp', 'voicecall' ), true ) ) {
				$normalized = 'email';
			}

			$args = array(
				'headers'     => $this->headers(),
				'timeout'     => 15,
				'redirection' => 2,
				'body'        => wp_json_encode(
					array(
						'to'        => $to,
						'otpLength' => $otp_length,
						'expiry'    => $expiry_seconds,
						'authWay'   => $normalized,
					)
				),
			);

			$res = wp_remote_post( self::SEND_URL, $args );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$code     = wp_remote_retrieve_response_code( $res );
			$body_raw = wp_remote_retrieve_body( $res );
			$body     = json_decode( $body_raw, true );

			// Extract bypass flag.
			$bypass = false;
			if ( isset( $body['bypass'] ) ) {
				$bypass = (bool) $body['bypass'];
			} elseif ( isset( $body['data']['bypass'] ) ) {
				$bypass = (bool) $body['data']['bypass'];
			}

			// Check for "Wallet Balance" error which counts as bypass. Track
			// the reason separately so callers can alert the admin only for
			// wallet exhaustion, not for legitimate plan-level bypasses.
			$bypass_reason = 'plan';
			if ( ! $bypass && isset( $body['data']['results'][0]['message'] ) && is_string( $body['data']['results'][0]['message'] ) ) {
				$result_msg = strtolower( $body['data']['results'][0]['message'] );
				if ( false !== strpos( $result_msg, 'wallet balance is low' ) ) {
					$bypass        = true;
					$bypass_reason = 'wallet_low';
				}
			}

			// Comprehensive maskId search.
			$mask_id = '';
			if ( ! empty( $body['data']['results'][0]['maskId'] ) ) {
				$mask_id = $body['data']['results'][0]['maskId'];
			} elseif ( ! empty( $body['maskId'] ) ) {
				$mask_id = $body['maskId'];
			} elseif ( ! empty( $body['mask_id'] ) ) {
				$mask_id = $body['mask_id'];
			} elseif ( ! empty( $body['data']['maskId'] ) ) {
				$mask_id = $body['data']['maskId'];
			} elseif ( ! empty( $body['data']['mask_id'] ) ) {
				$mask_id = $body['data']['mask_id'];
			}

			// If bypass is true, return success regardless of HTTP status.
			// Include bypass_reason so the caller can distinguish wallet
			// exhaustion from a legitimate plan-level bypass.
			if ( $bypass ) {
				return array(
					'success'       => true,
					'maskId'        => sanitize_text_field( $mask_id ),
					'bypass'        => true,
					'bypass_reason' => $bypass_reason,
					'http'          => array( 'status' => $code ),
					'raw'           => $body,
				);
			}

			// Normal success check (2xx + maskId).
			if ( $code >= 200 && $code < 300 && ! empty( $mask_id ) ) {
				return array(
					'success' => true,
					'maskId'  => sanitize_text_field( $mask_id ),
					'bypass'  => false,
					'http'    => array( 'status' => $code ),
					'raw'     => $body,
				);
			}

			// The upstream message is relayed to the visitor as plain text
			// (frontend.js renders it via textContent); strip any markup the
			// remote service might include so the PHP layer never trusts it.
			$error_msg = __( 'Failed to send OTP', 'authyo-otp-for-bit-form' );
			if ( isset( $body['message'] ) && is_scalar( $body['message'] ) ) {
				$error_msg = wp_strip_all_tags( (string) $body['message'] );
			} elseif ( isset( $body['data']['message'] ) && is_scalar( $body['data']['message'] ) ) {
				$error_msg = wp_strip_all_tags( (string) $body['data']['message'] );
			}

			return new WP_Error(
				'authyo_send_failed',
				$error_msg,
				array(
					'status' => $code,
					'body'   => $body ? $body : $body_raw,
				)
			);
		}

		/**
		 * Verify an OTP against a previously issued maskId.
		 *
		 * @param string $mask_id maskId returned by send_otp().
		 * @param string $otp     OTP digits entered by the visitor.
		 * @return array|WP_Error
		 */
		public function verify_otp( $mask_id, $otp ) {
			$args = array(
				'headers' => $this->headers(),
				'timeout' => 15,
				'body'    => wp_json_encode(
					array(
						'maskId' => $mask_id,
						'otp'    => $otp,
					)
				),
			);

			$res = wp_remote_post( self::VERIFY_URL, $args );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$code     = wp_remote_retrieve_response_code( $res );
			$body_raw = wp_remote_retrieve_body( $res );
			$body     = json_decode( $body_raw, true );

			$success = false;
			if ( isset( $body['success'] ) ) {
				if ( is_bool( $body['success'] ) ) {
					$success = $body['success'];
				} else {
					$parsed  = filter_var( $body['success'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
					$success = ( true === $parsed );
				}
			}

			$verified_flag = null;
			if ( isset( $body['data']['verified'] ) ) {
				$verified_flag = (bool) $body['data']['verified'];
			} elseif ( isset( $body['data']['status'] ) ) {
				$verified_flag = ( strtoupper( (string) $body['data']['status'] ) === 'VERIFIED' );
			}

			$ok = ( $code >= 200 && $code < 300 ) && true === $success && ( true === $verified_flag || null === $verified_flag );

			if ( $ok ) {
				return array(
					'success' => true,
					'http'    => array( 'status' => $code ),
				);
			}

			return new WP_Error(
				'authyo_verify_failed',
				__( 'OTP Is Invalid or Expired', 'authyo-otp-for-bit-form' ),
				array(
					'status' => $code,
					'body'   => $body ? $body : $body_raw,
				)
			);
		}

		/**
		 * Fetch the list of countries Authyo supports for phone verification.
		 *
		 * @return array|WP_Error
		 */
		public function get_country_list() {
			$args = array(
				'headers' => $this->headers(),
				'timeout' => 15,
			);

			$res = wp_remote_get( self::COUNTRY_LIST_URL, $args );
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$code     = wp_remote_retrieve_response_code( $res );
			$body_raw = wp_remote_retrieve_body( $res );
			$body     = json_decode( $body_raw, true );

			if ( $code >= 200 && $code < 300 && is_array( $body ) ) {
				return $body;
			}

			return new WP_Error( 'country_list_failed', __( 'Failed to fetch country list', 'authyo-otp-for-bit-form' ) );
		}
	}

endif;
