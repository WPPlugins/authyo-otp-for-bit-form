<?php
/**
 * Server-side submission gate.
 *
 * Client-side, frontend.js already blocks Bit Form's submission until every
 * OTP-enabled field is verified — but that is a UX nicety only; a visitor
 * (or a bot) can POST directly to Bit Form's admin-ajax submission action
 * and bypass it entirely. This class is the authoritative gate.
 *
 * Interception point: Bit Form's own validation filter
 * `bitform_filter_form_validation` ( $validated, $form_id ), applied by
 * BitApps\BitForm\Services\Frontend\SubmissionPipeline in both submit() (new
 * entries — `bitforms_submit_form`) and update() (entry edits and the final
 * submit of a resumed draft — `bitforms_update_form_entry`). It runs after
 * Bit Form has checked its own CSRF pair, renamed every posted field name to
 * its field key (so a field's value is `$_POST[ fieldKey ]`) and run its own
 * field validation, and BEFORE anything is saved, emailed or handed to an
 * integration. Returning a WP_Error there makes Bit Form abort the
 * submission (SubmissionPipeline fires `bitform_validation_error` and
 * returns the error).
 *
 * The rejection is returned in the exact shape Bit Form's own validator
 * produces — `WP_Error( 'validation_error', array( fieldKey => message ) )`
 * — which Bit Form's controller sends as `wp_send_json_error( $messages,
 * 400 )` and its frontend (bfValidationErrMsg) renders under that field.
 * See rejection_response().
 *
 * Bit Form's multi-step "Next" validation (`bitforms_before_submit_validate`)
 * does not run this filter, so a step change is gated client-side only; the
 * final submission — the only request that saves anything — always passes
 * through here.
 *
 * Verification state is correlated via authyo_bf_visitor_session_key()
 * (visitor identity + form id + channel), independently re-derivable on both
 * the OTP-verify side and this gate — see that function's docblock.
 *
 * check_compatibility() re-verifies that Bit Form's submission pipeline is
 * still present in the shape this gate expects. If a future Bit Form update
 * removes or reshapes it, this class fails open (submissions keep working,
 * per this plugin's general "never lose a genuine lead" design) and surfaces
 * an admin notice so the site owner finds out immediately.
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Authyo_BF_Submission_Gate' ) ) :

	/**
	 * Server-side enforcement: a form submission is only accepted once every
	 * email/phone value it carries has been OTP-verified (or skipping is on).
	 */
	class Authyo_BF_Submission_Gate {

		/**
		 * Option flag set when the compatibility check below finds Bit Form's
		 * submission pipeline missing or reshaped.
		 *
		 * @var string
		 */
		const COMPAT_MISMATCH_OPTION = 'authyo_bf_compat_mismatch';

		/**
		 * The Bit Form class that applies `bitform_filter_form_validation`.
		 *
		 * @var string
		 */
		const PIPELINE_CLASS = '\BitApps\BitForm\Services\Frontend\SubmissionPipeline';

		/**
		 * Hook the gate and the compatibility check.
		 */
		public function __construct() {
			// Priority 20: after Bit Form's own (and most add-ons') validation
			// filters, so an earlier WP_Error is seen and extended.
			add_filter( 'bitform_filter_form_validation', array( $this, 'maybe_block_submission' ), 20, 2 );

			add_action( 'admin_init', array( $this, 'check_compatibility' ) );
			add_action( 'admin_notices', array( $this, 'maybe_show_compat_notice' ) );
		}

		/**
		 * Verify Bit Form's submission pipeline still exists in the shape this
		 * gate depends on (the class that applies the validation filter, with
		 * its submit() and update() entry points).
		 *
		 * Runs on admin_init only — a class/method existence check against
		 * Bit Form's own autoloader, no queries or HTTP calls.
		 *
		 * @return void
		 */
		public function check_compatibility() {
			$compatible = class_exists( self::PIPELINE_CLASS )
				&& method_exists( self::PIPELINE_CLASS, 'submit' )
				&& method_exists( self::PIPELINE_CLASS, 'update' );

			// Autoloaded flag ('' = compatible, a timestamp = mismatch), so this
			// check costs no extra query on a normal admin request.
			$flag = get_option( self::COMPAT_MISMATCH_OPTION, null );
			if ( null === $flag ) {
				add_option( self::COMPAT_MISMATCH_OPTION, '', '', 'yes' );
				$flag = '';
			}

			if ( $compatible ) {
				if ( $flag ) {
					update_option( self::COMPAT_MISMATCH_OPTION, '', true );
				}
				return;
			}

			// Record the mismatch once (only when it is first detected).
			if ( ! $flag ) {
				update_option( self::COMPAT_MISMATCH_OPTION, current_time( 'mysql' ), true );
			}
		}

		/**
		 * Admin notice shown when the compatibility check above could not
		 * find Bit Form's submission pipeline in the expected shape.
		 *
		 * @return void
		 */
		public function maybe_show_compat_notice() {
			if ( ! current_user_can( 'manage_options' ) || ! authyo_bf_is_notice_screen() ) {
				return;
			}
			if ( ! get_option( self::COMPAT_MISMATCH_OPTION ) ) {
				return;
			}
			?>
			<div class="notice notice-error is-dismissible">
				<p>
					<?php
					esc_html_e(
						'Authyo OTP for Bit Form: the Bit Form submission pipeline this plugin depends on could not be found in the expected shape (a Bit Form update may have changed it). OTP verification may no longer be enforced on form submission. Please check that both plugins are up to date, and contact Authyo support if this continues.',
						'authyo-otp-for-bit-form'
					);
					?>
				</p>
			</div>
			<?php
		}

		/**
		 * Filter callback (bitform_filter_form_validation): reject a Bit Form
		 * submission whose email/phone values have not been OTP-verified by
		 * this visitor.
		 *
		 * @param true|WP_Error $validated Bit Form's validation result so far.
		 * @param int|string    $form_id   Bit Form form ID.
		 * @return true|WP_Error
		 */
		public function maybe_block_submission( $validated, $form_id ) {
			// Fully dormant until an administrator has saved credentials and
			// enabled at least one channel: without that there is nothing to
			// enforce, so Bit Form's own flow runs untouched — and no lookup of
			// the form definition is made on the way through.
			if ( ! authyo_bf_channel_active( 'email' ) && ! authyo_bf_channel_active( 'phone' ) ) {
				return $validated;
			}

			$form_id = absint( $form_id );
			if ( ! $form_id ) {
				return $validated;
			}

			if ( ! authyo_bf_is_form_otp_enabled( $form_id ) ) {
				// OTP disabled for this specific form (Forms tab).
				return $validated;
			}

			// Beyond the per-form toggle above, OTP applies automatically to
			// every enabled form that actually contains a native Email / Phone
			// Number field, once that channel is enabled site-wide. So the
			// gate looks at which field types this form's STORED definition
			// contains to decide which channels to require — a form with no
			// email field must never be blocked just because email OTP is
			// enabled elsewhere on the site.
			$otp_fields = authyo_bf_get_bitform_otp_field_map( $form_id );
			if ( false === $otp_fields ) {
				// No such form in Bit Form's table — nothing for this plugin to
				// enforce; Bit Form itself rejects it.
				return $validated;
			}

			// channel => array( fieldKey => submitted value ).
			$present = array(
				'email' => array(),
				'phone' => array(),
			);
			foreach ( $otp_fields as $field_key => $channel_type ) {
				$value = $this->posted_value( $field_key );

				// Bit Form's Phone Number field can submit just the selected
				// dial code ("+91") when the visitor typed no number. No real
				// number has this few digits, so it is an empty field (Bit
				// Form's own "required" check rejects it if the field is
				// required).
				if ( 'phone' === $channel_type && strlen( preg_replace( '/[^0-9]/', '', $value ) ) <= 4 ) {
					$value = '';
				}

				$present[ $channel_type ][ $field_key ] = $value;
			}

			$skip = authyo_bf_get_skip_settings();

			foreach ( array( 'email', 'phone' ) as $channel_type ) {
				// Only non-empty values are enforced: an optional email/phone
				// field left blank is simply not an OTP target (Bit Form's own
				// required-field validation decides whether blank is allowed).
				$values = array_filter( $present[ $channel_type ], 'strlen' );
				if ( empty( $values ) || ! authyo_bf_channel_active( $channel_type ) ) {
					$present[ $channel_type ] = array();
					continue;
				}

				if ( ! empty( $skip[ $channel_type ] ) ) {
					// Skip-verification is allowed for this channel; nothing to
					// enforce. This server-side check is authoritative
					// regardless of what the client did or didn't show.
					$present[ $channel_type ] = array();
					continue;
				}

				// EVERY submitted value for this channel must have been
				// verified (a form may have two email fields).
				foreach ( $values as $field_key => $value ) {
					if ( ! authyo_bf_visitor_is_verified( $form_id, $channel_type, $value ) ) {
						return $this->rejection_response( $validated, $channel_type, $field_key );
					}
				}
				$present[ $channel_type ] = $values;
			}

			// An earlier validator (Bit Form's own, or another add-on) already
			// rejected this submission: nothing will be saved, so the visitor's
			// verification is kept for their corrected re-submit.
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			// All required channels verified for this submission — clear them
			// so verification is one-time-use. If Bit Form later rejects the
			// submission for an unrelated reason (e.g. a WP-auth step), the
			// visitor will need to re-verify OTP, which is an acceptable
			// trade-off for not persisting verification indefinitely.
			foreach ( array( 'email', 'phone' ) as $channel_type ) {
				if ( ! empty( $present[ $channel_type ] ) ) {
					authyo_bf_visitor_clear_verified( $form_id, $channel_type );
				}
			}

			return $validated;
		}

		/**
		 * A field's submitted value as a string.
		 *
		 * Bit Form has already renamed posted names to field keys by the time
		 * its validation filter runs, and collapses a confirm-enabled email
		 * (`array( 'primary', 'confirm' )`) to its primary value; an array is
		 * still handled defensively the same way.
		 *
		 * @param string $field_key Bit Form field key.
		 * @return string
		 */
		private function posted_value( $field_key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Bit Form verified its own CSRF pair before applying this filter; the value is only compared against server-side state.
			if ( ! isset( $_POST[ $field_key ] ) ) {
				return '';
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above; sanitized below.
			$raw = wp_unslash( $_POST[ $field_key ] );
			if ( is_array( $raw ) ) {
				$raw = isset( $raw['primary'] ) ? $raw['primary'] : reset( $raw );
			}
			return is_scalar( $raw ) ? trim( sanitize_text_field( (string) $raw ) ) : '';
		}

		/**
		 * Build the rejection in the exact shape Bit Form's own validator
		 * produces for a field error, so Bit Form's frontend shows the message
		 * under that field.
		 *
		 * An earlier WP_Error whose message is already a field => message map
		 * is extended (Bit Form's own message for a field wins); one carrying
		 * a plain string message is returned untouched (the submission is
		 * rejected either way).
		 *
		 * @param true|WP_Error $validated    Result so far.
		 * @param string        $channel_type 'email' or 'phone'.
		 * @param string        $field_key    Field to attach the error to.
		 * @return WP_Error
		 */
		private function rejection_response( $validated, $channel_type, $field_key ) {
			$message = 'email' === $channel_type
				? __( 'Please verify your email address before submitting this form.', 'authyo-otp-for-bit-form' )
				: __( 'Please verify your phone number before submitting this form.', 'authyo-otp-for-bit-form' );

			if ( is_wp_error( $validated ) ) {
				$existing = $validated->get_error_message();
				if ( is_array( $existing ) ) {
					return new WP_Error( $validated->get_error_code(), $existing + array( $field_key => $message ) );
				}
				return $validated;
			}

			return new WP_Error( 'validation_error', array( $field_key => $message ) );
		}
	}

endif;
