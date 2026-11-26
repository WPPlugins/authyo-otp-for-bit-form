<?php
/**
 * Frontend OTP overlay for Authyo OTP for Bit Form.
 *
 * This plugin does not add a new draggable Bit Form field. Instead it
 * detects Bit Form's *existing* native Email and Phone Number fields on the
 * rendered frontend form and injects a Send-OTP / OTP-input overlay after
 * them via JS. Bit Form renders the form root as
 * `<form id="form-{contentId}" class="... _frm-b{formId} bf-form">`
 * (Views/FormViewer.php) and each field's outer wrapper as
 * `<div class="btcd-fld-itm {fieldKey}">` (Views/Theme/ThemeBase.php), with
 * readable per-field classes such as `{fieldKey}-fld` (email input) and
 * `{fieldKey}-phone-number-input` / `{fieldKey}-phone-hidden-input` (phone)
 * from FieldHelpers::getAtomicCls(). Which field keys are Email / Phone
 * Number fields is taken from the form's stored definition and localized
 * per rendered form (see on_form_render()).
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Authyo_BF_Frontend' ) ) :

	/**
	 * Frontend assets, the public OTP REST endpoints, and the page-cache
	 * exclusion for pages that render an OTP-protected form.
	 */
	class Authyo_BF_Frontend {

		/**
		 * REST namespace for the OTP send/verify endpoints.
		 *
		 * @var string
		 */
		const REST_NAMESPACE = 'authyo-bf/v1';

		/**
		 * Whether maybe_enqueue_assets() has already localized the config on
		 * this request (a page can render several Bit Form forms; the data
		 * must only be attached once).
		 *
		 * @var bool
		 */
		private $assets_enqueued = false;

		/**
		 * Form IDs whose field map has already been attached on this request.
		 *
		 * @var int[]
		 */
		private $forms_attached = array();

		/**
		 * Wire up the frontend integration.
		 *
		 * Instantiated once from authyo_bf_bootstrap() on plugins_loaded,
		 * and only when Bit Form is active. Everything hooked here
		 * is inert until Authyo credentials are saved and at least one
		 * channel is enabled (see authyo_bf_channel_active()).
		 */
		public function __construct() {
			add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
			// Bit Form fires `bitform_onload_fields` ( $fields, $formId ) from
			// FormRenderController every time it renders a form — shortcode,
			// block, Elementor/Bricks element, and its standalone,
			// conversational and preview pages alike. See on_form_render().
			add_action( 'bitform_onload_fields', array( $this, 'on_form_render' ), 10, 2 );
			add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
			add_action( 'wp_ajax_nopriv_authyo_bf_refresh_nonce', array( $this, 'ajax_refresh_nonce' ) );
			add_action( 'wp_ajax_authyo_bf_refresh_nonce', array( $this, 'ajax_refresh_nonce' ) );

			$this->register_optimizer_compat();
		}

		/**
		 * Keep caching / optimisation plugins away from this widget's assets.
		 *
		 * The widget is built entirely by frontend.js and its inline config,
		 * so "delay JS", "combine/minify JS", "defer", Cloudflare Rocket
		 * Loader and "remove unused CSS" features are the usual reasons it
		 * silently does not appear on a live site while working locally.
		 * Each hook below is a no-op when its plugin is not installed.
		 *
		 * @return void
		 */
		private function register_optimizer_compat() {
			// Generic opt-out attributes understood by Cloudflare Rocket
			// Loader, LiteSpeed, WP Rocket, SG Optimizer, Jetpack Boost,
			// WP Meteor, Flying Scripts, PageSpeed, etc.
			add_filter( 'script_loader_tag', array( $this, 'filter_script_tag' ), 10, 2 );
			add_filter( 'wp_inline_script_attributes', array( $this, 'filter_inline_script_attributes' ) );
			add_filter( 'style_loader_tag', array( $this, 'filter_style_tag' ), 10, 2 );

			$js_patterns  = array( 'authyo-otp-for-bit-form/assets/js/frontend.js', 'AUTHYO_BF', 'authyo-bf-frontend-js' );
			$css_patterns = array( 'authyo-otp-for-bit-form/assets/css/frontend.css' );

			$add_js      = function ( $existing ) use ( $js_patterns ) {
				return array_merge( is_array( $existing ) ? $existing : array(), $js_patterns );
			};
			$add_css     = function ( $existing ) use ( $css_patterns ) {
				return array_merge( is_array( $existing ) ? $existing : array(), $css_patterns );
			};
			$add_js_csv  = function ( $csv ) use ( $js_patterns ) {
				return trim( (string) $csv . ',' . implode( ',', $js_patterns ), ',' );
			};
			$add_css_csv = function ( $csv ) use ( $css_patterns ) {
				return trim( (string) $csv . ',' . implode( ',', $css_patterns ), ',' );
			};
			$safelist    = function ( $existing ) {
				return array_merge( is_array( $existing ) ? $existing : array(), array( '.authyo-bf-(.*)', 'authyo-bf-' ) );
			};

			// WP Rocket.
			foreach ( array( 'rocket_exclude_js', 'rocket_exclude_inline_js', 'rocket_delay_js_exclusions', 'rocket_exclude_defer_js', 'rocket_minify_excluded_external_js' ) as $hook ) {
				add_filter( $hook, $add_js );
			}
			add_filter( 'rocket_exclude_css', $add_css );
			add_filter( 'rocket_rucss_safelist', $safelist );
			add_filter( 'rocket_rucss_external_exclusions', $add_css );

			// LiteSpeed Cache.
			foreach ( array( 'litespeed_optimize_js_excludes', 'litespeed_optm_js_defer_exc', 'litespeed_optm_gm_js_exc' ) as $hook ) {
				add_filter( $hook, $add_js );
			}
			add_filter( 'litespeed_optimize_css_excludes', $add_css );
			add_filter( 'litespeed_ucss_whitelist', $safelist );

			// Autoptimize (comma-separated strings).
			add_filter( 'autoptimize_filter_js_exclude', $add_js_csv );
			add_filter( 'autoptimize_filter_css_exclude', $add_css_csv );

			// SiteGround Optimizer.
			foreach ( array( 'sgo_js_minify_exclude', 'sgo_javascript_combine_exclude', 'sgo_js_async_exclude', 'sgo_javascript_combine_excluded_inline_content' ) as $hook ) {
				add_filter( $hook, $add_js );
			}
			add_filter( 'sgo_css_combine_exclude', $add_css );

			// Perfmatters / FlyingPress / Hummingbird delay lists.
			foreach ( array( 'perfmatters_delay_js_exclusions', 'flying_press_exclude_from_delay:js' ) as $hook ) {
				add_filter( $hook, $add_js );
			}
		}

		/**
		 * Add optimiser opt-out attributes to this plugin's script tag.
		 *
		 * @param string $tag    Script HTML.
		 * @param string $handle Script handle.
		 * @return string
		 */
		public function filter_script_tag( $tag, $handle ) {
			if ( 'authyo-bf-frontend-js' !== $handle ) {
				return $tag;
			}
			$attrs = ' data-cfasync="false" data-no-optimize="1" data-no-defer="1" data-no-minify="1" data-pagespeed-no-defer data-wpmeteor-nooptimize="true" data-jetpack-boost="ignore" nowprocket';
			// Every <script> of the handle (localized config, inline field
			// maps and the file itself) gets the attributes.
			return preg_replace( '/<script(?![^>]*data-cfasync)/i', '<script' . $attrs, $tag );
		}

		/**
		 * Same opt-out attributes for inline scripts printed through
		 * wp_print_inline_script_tag() (WP 5.7+), e.g. the localized config.
		 *
		 * @param array $attributes Script attributes.
		 * @return array
		 */
		public function filter_inline_script_attributes( $attributes ) {
			if ( isset( $attributes['id'] ) && 0 === strpos( (string) $attributes['id'], 'authyo-bf-frontend-js' ) ) {
				$attributes['data-cfasync']            = 'false';
				$attributes['data-no-optimize']        = '1';
				$attributes['data-no-defer']           = '1';
				$attributes['data-pagespeed-no-defer'] = true;
				$attributes['data-jetpack-boost']      = 'ignore';
			}
			return $attributes;
		}

		/**
		 * Keep CSS optimisers from combining / stripping this stylesheet.
		 *
		 * @param string $tag    Link HTML.
		 * @param string $handle Style handle.
		 * @return string
		 */
		public function filter_style_tag( $tag, $handle ) {
			if ( 'authyo-bf-frontend-css' !== $handle ) {
				return $tag;
			}
			return str_replace( '<link ', '<link data-no-optimize="1" data-noptimize="1" ', $tag );
		}

		/**
		 * Register (not enqueue) the frontend stylesheet and script.
		 *
		 * Registration is free — nothing is printed until a handle is
		 * enqueued — so this can safely run on every frontend request. The
		 * actual enqueue is deferred to maybe_enqueue_assets(), which only
		 * fires on pages where Bit Form really rendered a form.
		 *
		 * @return void
		 */
		public function register_assets() {
			if ( ! authyo_bf_channel_active( 'email' ) && ! authyo_bf_channel_active( 'phone' ) ) {
				// No channel enabled (or no credentials saved yet) — nothing
				// for the widget to do anywhere on the site.
				return;
			}

			// Version = plugin version + file mtime, so an edited asset is
			// never served stale from browser/CDN caches.
			$css_ver = AUTHYO_BF_VERSION . '.' . (int) @filemtime( AUTHYO_BF_PATH . 'assets/css/frontend.css' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$js_ver  = AUTHYO_BF_VERSION . '.' . (int) @filemtime( AUTHYO_BF_PATH . 'assets/js/frontend.js' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			wp_register_style( 'authyo-bf-frontend-css', AUTHYO_BF_URL . 'assets/css/frontend.css', array(), $css_ver );

			// No dependencies: frontend.js talks to this site's own REST/AJAX
			// endpoints with the browser's native fetch(); it does not use
			// wp.apiFetch, so declaring wp-api-fetch here only dragged that
			// script and its dependency chain onto every page for nothing.
			wp_register_script(
				'authyo-bf-frontend-js',
				AUTHYO_BF_URL . 'assets/js/frontend.js',
				array(),
				$js_ver,
				true
			);
		}

		/**
		 * Action callback (bitform_onload_fields): a Bit Form form is being
		 * rendered on this request.
		 *
		 * Enqueues the widget (once) and attaches this form's field map —
		 * which of its field keys are native Email / Phone Number fields,
		 * read from the form's stored definition — so frontend.js knows
		 * exactly which inputs to enhance. Attached as an inline script
		 * before the widget, so several forms on one page each add their own
		 * entry.
		 *
		 * @param mixed $fields  Bit Form's field configs (unused — the stored
		 *                       definition is the authoritative source).
		 * @param mixed $form_id Bit Form form ID.
		 * @return void
		 */
		public function on_form_render( $fields, $form_id ) {
			unset( $fields );

			$form_id = absint( $form_id );
			if ( ! $form_id || in_array( $form_id, $this->forms_attached, true ) ) {
				return;
			}

			$this->maybe_enqueue_assets();
			if ( ! $this->assets_enqueued ) {
				return;
			}

			$map = authyo_bf_get_bitform_otp_field_map( $form_id );
			if ( empty( $map ) ) {
				return;
			}
			$this->forms_attached[] = $form_id;

			wp_add_inline_script(
				'authyo-bf-frontend-js',
				'window.AUTHYO_BF_FORM_FIELDS = window.AUTHYO_BF_FORM_FIELDS || {}; window.AUTHYO_BF_FORM_FIELDS[' . wp_json_encode( (string) $form_id ) . '] = ' . wp_json_encode( $map ) . ';',
				'before'
			);
		}

		/**
		 * Enqueue the frontend assets — but only on a page that actually
		 * contains a Bit Form form.
		 *
		 * Called from on_form_render(), i.e. from inside Bit Form's own form
		 * renderer, so it only ever runs once a form has really been rendered
		 * on the current request — via shortcode, block, page-builder element
		 * or Bit Form's standalone page alike. Our widget script, stylesheet
		 * and localized settings are therefore loaded on exactly those pages
		 * and on no others. (Both handles print in the footer — or, on Bit
		 * Form's standalone pages, from its own wp_print_scripts() call; the
		 * OTP panel is injected by JavaScript anyway, so the stylesheet is
		 * never needed before then.)
		 *
		 * Per-form disabling, on top of the site-wide channel switch checked
		 * here, is handled by the disabledForms list localized below and
		 * enforced by frontend.js.
		 *
		 * @return void
		 */
		public function maybe_enqueue_assets() {
			if ( is_admin() && ! wp_doing_ajax() ) {
				return;
			}

			if ( ! authyo_bf_channel_active( 'email' ) && ! authyo_bf_channel_active( 'phone' ) ) {
				return;
			}

			// A Bit Form form is on this page and OTP is active site-wide, so
			// the page carries per-visitor state (the REST nonce localized
			// below and the OTP panel itself) and must stay out of full-page
			// caches. DONOTCACHEPAGE is read by the page-cache plugins when the
			// finished page is handed over, which is after the form renders, so
			// defining it here is in time. Pages without a Bit Form form are
			// not touched.
			authyo_bf_set_nocache();

			if ( ! wp_script_is( 'authyo-bf-frontend-js', 'registered' ) ) {
				// Bit Form's standalone / preview pages render without
				// wp_enqueue_scripts — register here instead.
				$this->register_assets();
			}
			if ( ! wp_script_is( 'authyo-bf-frontend-js', 'registered' ) ) {
				return;
			}

			if ( $this->assets_enqueued ) {
				return;
			}
			$this->assets_enqueued = true;

			wp_enqueue_style( 'authyo-bf-frontend-css' );
			wp_enqueue_script( 'authyo-bf-frontend-js' );

			$defaults       = authyo_bf_get_defaults();
			$country_config = authyo_bf_get_country_config();

			wp_localize_script(
				'authyo-bf-frontend-js',
				'AUTHYO_BF',
				array(
					'ajax_url'      => admin_url( 'admin-ajax.php' ),
					'rest_root'     => esc_url_raw( rest_url( self::REST_NAMESPACE ) ),
					'rest_nonce'    => wp_create_nonce( 'wp_rest' ),
					// Lets frontend.js re-load its own stylesheet if an
					// optimisation plugin stripped it (see ensureStyles()).
					'cssUrl'        => esc_url_raw( add_query_arg( 'ver', rawurlencode( AUTHYO_BF_VERSION . '.' . (int) @filemtime( AUTHYO_BF_PATH . 'assets/css/frontend.css' ) ), AUTHYO_BF_URL . 'assets/css/frontend.css' ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					'config'        => array(
						'otp_length'                  => (int) $defaults['otp_length'],
						'resend_cooldown'             => (int) $defaults['resend_cooldown'],
						'expiry_minutes'              => (int) $defaults['expiry_minutes'],
						'max_resends'                 => (int) $defaults['max_resends'],
						'primary_phone_method'        => $defaults['primary_phone_method'],
						'fallback_timer'              => (int) $defaults['fallback_timer'],
						'allow_visitor_method_choice' => ! empty( $defaults['allow_visitor_method_choice'] ),
					),
					'channels'      => authyo_bf_get_enabled_channels(),
					'skip'          => authyo_bf_get_skip_settings(),
					'disabledForms' => array_map( 'strval', authyo_bf_get_disabled_form_ids() ),
					// The country list only serves phone fields; on an
					// email-only site it would be a few hundred rows of dead
					// weight on every form page. frontend.js reads both keys
					// defensively (CFG.countries || [], CFG.countryConfig || {}).
					'countries'     => authyo_bf_channel_active( 'phone' ) ? authyo_bf_normalize_countries( authyo_bf_get_filtered_countries() ) : array(),
					'countryConfig' => authyo_bf_channel_active( 'phone' ) ? array(
						'displayMode'    => isset( $country_config['display_mode'] ) ? $country_config['display_mode'] : 'all',
						'singleCountry'  => isset( $country_config['single_country'] ) ? $country_config['single_country'] : '',
						'defaultCountry' => isset( $country_config['default_country'] ) ? $country_config['default_country'] : '',
					) : array(),
					'i18n'          => array(
						'sendOtp'             => __( 'Send OTP', 'authyo-otp-for-bit-form' ),
						'sendSms'             => __( 'Send SMS', 'authyo-otp-for-bit-form' ),
						'sendWhatsapp'        => __( 'Send via WhatsApp', 'authyo-otp-for-bit-form' ),
						'callMe'              => __( 'Call Me', 'authyo-otp-for-bit-form' ),
						'sending'             => __( 'Sending OTP...', 'authyo-otp-for-bit-form' ),
						'sendingResend'       => __( 'Resending...', 'authyo-otp-for-bit-form' ),
						'sendingSms'          => __( 'Sending SMS...', 'authyo-otp-for-bit-form' ),
						'sendingWhatsapp'     => __( 'Sending via WhatsApp...', 'authyo-otp-for-bit-form' ),
						'calling'             => __( 'Calling...', 'authyo-otp-for-bit-form' ),
						'otpSent'             => __( 'OTP Sent!', 'authyo-otp-for-bit-form' ),
						'otpSentLabel'        => __( 'OTP Sent', 'authyo-otp-for-bit-form' ),
						'verify'              => __( 'Verify OTP', 'authyo-otp-for-bit-form' ),
						'verifying'           => __( 'Verifying...', 'authyo-otp-for-bit-form' ),
						'resend'              => __( 'Resend OTP', 'authyo-otp-for-bit-form' ),
						/* translators: %s: number of seconds remaining */
						'resendIn'            => __( 'Resend in %ss', 'authyo-otp-for-bit-form' ),
						/* translators: %d: number of digits */
						'enterOtp'            => __( 'Enter %d-digit OTP', 'authyo-otp-for-bit-form' ),
						'regionEmail'         => __( 'Email verification', 'authyo-otp-for-bit-form' ),
						'regionPhone'         => __( 'Phone verification', 'authyo-otp-for-bit-form' ),
						'verifiedEmail'       => __( 'Email verified', 'authyo-otp-for-bit-form' ),
						'verifiedPhone'       => __( 'Phone verified', 'authyo-otp-for-bit-form' ),
						/* translators: 1: status label (e.g. "Email verified"), 2: the verified email address or phone number */
						'statusWithValue'     => __( '%1$s: %2$s ✓', 'authyo-otp-for-bit-form' ),
						/* translators: %s: status label (e.g. "Email verification skipped") */
						'statusNoValue'       => __( '%s ✓', 'authyo-otp-for-bit-form' ),
						'autoVerifiedEmail'   => __( 'Email verified (Auto-Verified)', 'authyo-otp-for-bit-form' ),
						'autoVerifiedPhone'   => __( 'Phone verified (Auto-Verified)', 'authyo-otp-for-bit-form' ),
						'changeEmail'         => __( 'Change email', 'authyo-otp-for-bit-form' ),
						'changeNumber'        => __( 'Change number', 'authyo-otp-for-bit-form' ),
						'skippedEmail'        => __( 'Email verification skipped', 'authyo-otp-for-bit-form' ),
						'skippedPhone'        => __( 'Phone verification skipped', 'authyo-otp-for-bit-form' ),
						'skipBtn'             => __( 'Skip Verification', 'authyo-otp-for-bit-form' ),
						'chooseMethod'        => __( 'Choose your preferred OTP delivery method:', 'authyo-otp-for-bit-form' ),
						'labelSms'            => __( 'SMS', 'authyo-otp-for-bit-form' ),
						'labelWhatsapp'       => __( 'WhatsApp', 'authyo-otp-for-bit-form' ),
						'labelVoice'          => __( 'Voice Call', 'authyo-otp-for-bit-form' ),
						'labelEmail'          => __( 'Email', 'authyo-otp-for-bit-form' ),
						'tryWhatsapp'         => __( 'Try via WhatsApp', 'authyo-otp-for-bit-form' ),
						'tryVoice'            => __( 'Try via Voice Call', 'authyo-otp-for-bit-form' ),
						'trySms'              => __( 'Try via SMS', 'authyo-otp-for-bit-form' ),
						'errorInvalidEmail'   => __( 'Please enter a valid email', 'authyo-otp-for-bit-form' ),
						'errorInvalidPhone'   => __( 'Please enter a valid phone number', 'authyo-otp-for-bit-form' ),
						'errorInvalidValue'   => __( 'Please enter a valid value', 'authyo-otp-for-bit-form' ),
						'errorSelectCountry'  => __( 'Please select a country first', 'authyo-otp-for-bit-form' ),
						'selectCountry'       => __( 'Select country', 'authyo-otp-for-bit-form' ),
						'searchCountry'       => __( 'Search country...', 'authyo-otp-for-bit-form' ),
						'noCountries'         => __( 'No matching countries', 'authyo-otp-for-bit-form' ),
						'errorSendingOtp'     => __( 'Error sending OTP', 'authyo-otp-for-bit-form' ),
						'errorNetwork'        => __( 'Network error. Please try again.', 'authyo-otp-for-bit-form' ),
						'errorEnterOtp'       => __( 'Please enter OTP', 'authyo-otp-for-bit-form' ),
						'errorOtpRange'       => __( 'OTP must be 4-8 digits', 'authyo-otp-for-bit-form' ),
						'errorInvalidOtp'     => __( 'Invalid OTP', 'authyo-otp-for-bit-form' ),
						'errorEnterEmailSkip' => __( 'Please enter your email before skipping', 'authyo-otp-for-bit-form' ),
						'errorEnterPhoneSkip' => __( 'Please enter your phone number before skipping', 'authyo-otp-for-bit-form' ),
						'mustVerify'          => __( 'Please verify this field before submitting the form.', 'authyo-otp-for-bit-form' ),
					),
				)
			);
		}

		/**
		 * AJAX: issue a fresh wp_rest nonce for visitors on a cached page
		 * whose embedded nonce has gone stale.
		 *
		 * Open to logged-out visitors by design (a cached page's embedded
		 * nonce can go stale for anyone). Rate-limited per caller purely as
		 * a cheap throttle on a public, no-op-cost endpoint — not a security
		 * boundary, since the wp_rest nonce it issues is not itself a secret
		 * (WordPress already exposes it to any visitor via wp-api-fetch on
		 * every page that enqueues it).
		 */
		public function ajax_refresh_nonce() {
			$rate_key = authyo_bf_rate_key_global( 'nonce', 0 );
			if ( ! authyo_bf_rate_check( $rate_key, 30, 10 * MINUTE_IN_SECONDS ) ) {
				wp_send_json_error( array(), 429 );
			}
			wp_send_json_success( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
		}

		/**
		 * Register the /send and /verify REST routes with full argument
		 * validation and sanitization.
		 *
		 * Both routes are intentionally PUBLIC. They serve the visitors of a
		 * public-facing contact/lead form, who are not logged in, so no
		 * capability check (current_user_can()) can apply — the same as any
		 * other endpoint that exists for unauthenticated visitors. Following
		 * the Plugin Directory's guidance for endpoints designed for
		 * unauthenticated access, `permission_callback` is `__return_true`
		 * to state that explicitly.
		 *
		 * Authorization and abuse resistance are enforced INSIDE each
		 * callback (see rest_send() / rest_verify()), in this order:
		 *  1. a `wp_rest` nonce (require_same_origin()). This is
		 *     a same-origin/CSRF check, not an identity check: it ensures the
		 *     request was made from a page this site rendered, so a
		 *     third-party site cannot make visitors' browsers spend this
		 *     site's OTP credits;
		 *  2. a caller-wide rate limit keyed on the visitor alone
		 *     (authyo_bf_rate_key_caller()) — no request parameter can be
		 *     varied to escape it;
		 *  3. the requested channel must have been enabled by the
		 *     administrator;
		 *  4. authyo_bf_form_allows_otp(): form_id must identify a REAL
		 *     Bit Form form (looked up in Bit Form's own form table),
		 *     switched on on the Forms tab, whose stored definition contains
		 *     a field of the requested channel's type;
		 *  5. per-form and per-target rate limits, so neither the form nor
		 *     the target can be rotated to obtain fresh buckets;
		 *  6. nothing at all works until the administrator has saved Authyo
		 *     credentials (authyo_bf_channel_active()).
		 *
		 * @return void
		 */
		public function register_rest_routes() {
			register_rest_route(
				self::REST_NAMESPACE,
				'/send',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'rest_send' ),
					// Public by design — see the docblock above. Authorization
					// happens inside rest_send().
					'permission_callback' => '__return_true',
					'args'                => array(
						'form_id'  => array(
							'required'          => true,
							'type'              => 'integer',
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
						'token'    => array(
							'required'          => true,
							'type'              => 'string',
							'validate_callback' => array( $this, 'validate_token_arg' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'target'   => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						// Phone only: the number as typed into the field, without
						// the dial code (used when Bit Form submits the national digits only).
						// See rest_send().
						'national' => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'channel'  => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'email', 'sms', 'whatsapp', 'voicecall' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/verify',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'rest_verify' ),
					// Public by design — see the docblock above. Authorization
					// happens inside rest_verify().
					'permission_callback' => '__return_true',
					'args'                => array(
						'form_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
						'token'   => array(
							'required'          => true,
							'type'              => 'string',
							'validate_callback' => array( $this, 'validate_token_arg' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'otp'     => array(
							'required'          => true,
							'type'              => 'string',
							'pattern'           => '^[0-9]{4,8}$',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'channel' => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'email', 'sms', 'whatsapp', 'voicecall' ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						// Optional: the verified value is taken from what /send
						// stored, not from this request (see rest_verify()). Kept
						// accepted so a cached older frontend.js that still sends
						// it keeps working.
						'target'  => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				)
			);
		}

		/**
		 * Validation callback for the `token` argument of both endpoints.
		 *
		 * The frontend script builds the token as `<session token>:<field id>`, where
		 * the session token is 32 hex characters (or a `tok` + timestamp +
		 * hex fallback) and the field id is the Bit Form input's own element
		 * id or its field key (e.g. `b12-3`). Anything
		 * outside that shape — control characters, slashes, kilobytes of
		 * padding — is rejected before the callback runs.
		 *
		 * @param mixed $value Raw parameter value.
		 * @return bool
		 */
		public function validate_token_arg( $value ) {
			return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_:\-]{8,120}$/', $value );
		}

		/**
		 * Same-origin (CSRF) gate, run as the FIRST statement of both public
		 * callbacks.
		 *
		 * Requires a valid `wp_rest` nonce in the X-WP-Nonce header. A missing
		 * header is rejected outright rather than handed to wp_verify_nonce().
		 * This is deliberately not presented as a permission_callback: it is
		 * not an identity or capability check (any visitor can obtain a nonce
		 * by loading a page), it only proves the request came from a page this
		 * site rendered. That matters because WordPress answers REST requests
		 * with permissive CORS headers — without this gate a third-party site
		 * could make its visitors' browsers spend this site's OTP credits.
		 * The real abuse resistance is the rate limiting and real-form
		 * validation that follow it in each callback.
		 *
		 * The error code `rest_forbidden` (HTTP 403) is the one frontend.js
		 * recognises as "stale nonce — refresh it and retry once".
		 *
		 * @param WP_REST_Request $request Request object.
		 * @return WP_Error|null WP_Error to return to the client, or null to proceed.
		 */
		private function require_same_origin( WP_REST_Request $request ) {
			$nonce = (string) $request->get_header( 'X-WP-Nonce' );

			if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return new WP_Error(
					'rest_forbidden',
					__( 'Invalid request.', 'authyo-otp-for-bit-form' ),
					array( 'status' => 403 )
				);
			}

			return null;
		}

		/**
		 * The message a visitor may be shown for a failed Authyo call.
		 *
		 * The API client's own messages are relayed (a fixed "OTP Is Invalid or
		 * Expired", or Authyo's validation text for a send, such as an invalid
		 * number). Anything that could describe this site's setup is replaced by
		 * a generic line instead: transport errors (cURL text that names hosts and
		 * ports) and Authyo's 401/403 answers (credential problems). The detail
		 * stays available to the site owner through the Authyo dashboard.
		 *
		 * @param WP_Error $error Error from Authyo_BF_API.
		 * @return string
		 */
		private function public_error_message( $error ) {
			$code = $error->get_error_code();

			if ( 'authyo_verify_failed' === $code ) {
				return $error->get_error_message();
			}

			if ( 'authyo_send_failed' === $code ) {
				$data   = $error->get_error_data();
				$status = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0;

				if ( ! in_array( $status, array( 401, 403 ), true ) ) {
					return $error->get_error_message();
				}
			}

			return __( 'We could not complete the verification right now. Please try again later.', 'authyo-otp-for-bit-form' );
		}

		/**
		 * POST /authyo-bf/v1/send
		 *
		 * @param WP_REST_Request $request Request object.
		 * @return WP_REST_Response|WP_Error
		 */
		public function rest_send( WP_REST_Request $request ) {
			$origin_error = $this->require_same_origin( $request );
			if ( null !== $origin_error ) {
				return $origin_error;
			}

			$form_id = absint( $request->get_param( 'form_id' ) );
			$token   = sanitize_text_field( (string) $request->get_param( 'token' ) );
			$target  = sanitize_text_field( (string) $request->get_param( 'target' ) );
			$channel = sanitize_text_field( (string) $request->get_param( 'channel' ) );

			if ( ! $form_id || '' === $token || '' === $target ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid request.', 'authyo-otp-for-bit-form' ),
					),
					400
				);
			}

			// Caller-wide cap FIRST, keyed on IP alone: no request parameter
			// (form_id, target, token, channel) can be varied to escape it,
			// and it is checked before anything below can create a per-form
			// bucket or touch the database.
			if ( ! authyo_bf_rate_check( authyo_bf_rate_key_caller( 'send' ), 30, 10 * MINUTE_IN_SECONDS ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Too many requests. Please try again later.', 'authyo-otp-for-bit-form' ),
					),
					429
				);
			}

			// Only send for a specific channel the admin actually enabled —
			// prevents the endpoint being used as a free-standing OTP relay,
			// and (for phone) prevents a caller from requesting a channel
			// (e.g. voicecall) the admin never turned on, which would still
			// burn Authyo wallet credit on every call.
			$is_email         = 'email' === $channel;
			$channel_type     = $is_email ? 'email' : 'phone';
			$enabled_channels = authyo_bf_get_enabled_channels();

			if ( empty( $enabled_channels[ $channel ] ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'OTP verification is not enabled on this site.', 'authyo-otp-for-bit-form' ),
					),
					403
				);
			}

			// form_id must identify a REAL Bit Form form that has
			// OTP switched on and actually contains a field of this channel's
			// type — verified against Bit Form's own form table, not merely
			// "not present in the disabled list" (which would accept any
			// made-up ID). See authyo_bf_form_allows_otp().
			if ( ! authyo_bf_form_allows_otp( $form_id, $channel_type ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'OTP verification is not enabled for this form.', 'authyo-otp-for-bit-form' ),
					),
					403
				);
			}

			if ( $is_email ) {
				if ( ! is_email( $target ) ) {
					return new WP_REST_Response(
						array(
							'success' => false,
							'message' => __( 'Enter a valid email address.', 'authyo-otp-for-bit-form' ),
						),
						400
					);
				}
			} elseif ( ! preg_match( '/^\+?[0-9]{7,15}$/', $target ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Enter a valid phone number.', 'authyo-otp-for-bit-form' ),
					),
					400
				);
			}

			// Phone: the number as typed (no dial code) is recorded alongside the
			// full number so the submission gate can match what Bit Form submits.
			// It is accepted ONLY when it is exactly the number the OTP is sent to
			// with a real country dial code (from Authyo's country list) removed
			// from the front — never an arbitrary caller-chosen suffix.
			$national = '';
			if ( ! $is_email ) {
				$national_digits = preg_replace( '/[^0-9]/', '', (string) $request->get_param( 'national' ) );
				$target_digits   = preg_replace( '/[^0-9]/', '', $target );
				$national_len    = strlen( $national_digits );
				$target_len      = strlen( $target_digits );

				if (
					$national_len >= 4
					&& $national_len < $target_len
					&& substr( $target_digits, -$national_len ) === $national_digits
					&& authyo_bf_is_known_dial_code( substr( $target_digits, 0, $target_len - $national_len ) )
				) {
					$national = $national_digits;
				}
			}

			// Per-target limit, plus a per-caller limit with no target
			// component so rotating the target on every call cannot be used
			// to dodge the per-target bucket — see register_rest_routes()'s
			// docblock for why this endpoint's real abuse resistance lives
			// here rather than in the nonce check.
			$rate_key        = authyo_bf_rate_key( 'send', $form_id, $target );
			$rate_key_global = authyo_bf_rate_key_global( 'send', $form_id );
			$within_limit    = authyo_bf_rate_check( $rate_key, 5, 10 * MINUTE_IN_SECONDS );
			$within_global   = authyo_bf_rate_check( $rate_key_global, 15, 10 * MINUTE_IN_SECONDS );

			if ( ! $within_limit || ! $within_global ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Too many requests. Please try again later.', 'authyo-otp-for-bit-form' ),
					),
					429
				);
			}

			$credentials = authyo_bf_get_credentials();
			if ( false === $credentials ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'OTP verification is not configured on this site yet.', 'authyo-otp-for-bit-form' ),
					),
					503
				);
			}

			$defaults = authyo_bf_get_defaults();
			$api      = new Authyo_BF_API();
			$result   = $api->send_otp( $target, $channel, (int) $defaults['otp_length'], (int) $defaults['expiry_minutes'] * MINUTE_IN_SECONDS );

			if ( is_wp_error( $result ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => $this->public_error_message( $result ),
					),
					502
				);
			}

			$token_key = $token . ':' . $channel;
			// A guest's verification secret (cookie) is created here, when the
			// visitor first asks for an OTP — see authyo_bf_guest_secret().
			$session_key = authyo_bf_visitor_session_key( $form_id, $channel, true );

			if ( ! empty( $result['bypass'] ) ) {
				// The submission gate re-derives $session_key independently
				// (see authyo_bf_visitor_session_key() docblock) — it never
				// relies on the client-supplied $token, which is not part of
				// Bit Form's submission. $target is recorded (as a fingerprint,
				// not in the clear) so the gate can confirm the submitted
				// value matches what was verified — see
				// authyo_bf_visitor_is_verified()'s docblock.
				authyo_bf_set_verified( $session_key, $form_id, $target, null, $national );

				if ( isset( $result['bypass_reason'] ) && 'wallet_low' === $result['bypass_reason'] ) {
					authyo_bf_notify_wallet_low();
				}

				return new WP_REST_Response(
					array(
						'success' => true,
						'bypass'  => true,
					),
					200
				);
			}

			// The send-time $target (already validated above) is stored with the
			// mask; rest_verify() records THAT as the verified value, never the
			// address the verify request claims.
			authyo_bf_set_mask( $token_key, $form_id, $result['maskId'], $target, ( (int) $defaults['expiry_minutes'] * MINUTE_IN_SECONDS ) + 120, $national );

			return new WP_REST_Response(
				array(
					'success' => true,
					'bypass'  => false,
				),
				200
			);
		}

		/**
		 * POST /authyo-bf/v1/verify
		 *
		 * @param WP_REST_Request $request Request object.
		 * @return WP_REST_Response|WP_Error
		 */
		public function rest_verify( WP_REST_Request $request ) {
			$origin_error = $this->require_same_origin( $request );
			if ( null !== $origin_error ) {
				return $origin_error;
			}

			$form_id = absint( $request->get_param( 'form_id' ) );
			$token   = sanitize_text_field( (string) $request->get_param( 'token' ) );
			$otp     = sanitize_text_field( (string) $request->get_param( 'otp' ) );
			$channel = sanitize_text_field( (string) $request->get_param( 'channel' ) );
			$target  = sanitize_text_field( (string) $request->get_param( 'target' ) );

			if ( ! $form_id || '' === $token || ! preg_match( '/^\d{4,8}$/', $otp ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid request.', 'authyo-otp-for-bit-form' ),
					),
					400
				);
			}

			// Caller-wide cap first, keyed on IP alone — see rest_send().
			if ( ! authyo_bf_rate_check( authyo_bf_rate_key_caller( 'verify' ), 40, 10 * MINUTE_IN_SECONDS ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Too many attempts. Please try again later.', 'authyo-otp-for-bit-form' ),
					),
					429
				);
			}

			// Same real-form check as rest_send(): the form must exist in
			// Bit Form's table, be OTP-enabled, and contain a field of this
			// channel's type.
			$channel_type = ( 'email' === $channel ) ? 'email' : 'phone';
			if ( ! authyo_bf_form_allows_otp( $form_id, $channel_type ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'OTP verification is not enabled for this form.', 'authyo-otp-for-bit-form' ),
					),
					403
				);
			}

			// Per-token limit, plus a per-form limit with no token
			// component — otherwise a caller could reset their own bucket on
			// every guess simply by generating a new random client-side
			// token, turning this into an unthrottled OTP brute-force
			// surface. See register_rest_routes()'s docblock.
			$rate_key        = authyo_bf_rate_key( 'verify', $form_id, $token );
			$rate_key_global = authyo_bf_rate_key_global( 'verify', $form_id );
			$within_limit    = authyo_bf_rate_check( $rate_key, 8, 10 * MINUTE_IN_SECONDS );
			$within_global   = authyo_bf_rate_check( $rate_key_global, 20, 10 * MINUTE_IN_SECONDS );

			if ( ! $within_limit || ! $within_global ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Too many attempts. Please try again later.', 'authyo-otp-for-bit-form' ),
					),
					429
				);
			}

			// A guest must still hold the cookie set when the OTP was sent;
			// without it the verification could never be matched at submit.
			if ( ! is_user_logged_in() && '' === authyo_bf_guest_secret() ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'This OTP has expired. Please request a new one.', 'authyo-otp-for-bit-form' ),
					),
					400
				);
			}

			$token_key   = $token . ':' . $channel;
			$pending     = authyo_bf_get_mask( $token_key, $form_id );
			$session_key = authyo_bf_visitor_session_key( $form_id, $channel );

			if ( null === $pending || '' === $pending['mask'] ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'This OTP has expired. Please request a new one.', 'authyo-otp-for-bit-form' ),
					),
					400
				);
			}

			// The value recorded as verified is the one /send actually sent
			// the OTP to (its fingerprint travels with the mask), NEVER the
			// `target` this request claims — otherwise a caller could obtain
			// an OTP for their own address and have a different address
			// marked verified. Only a legacy pending record written by an
			// earlier version (no fingerprint) falls back to the request
			// value, and then only after the same validation /send applies.
			$fingerprint = $pending['fp'];
			if ( '' === $fingerprint ) {
				$is_email = ( 'email' === $channel );
				$valid    = $is_email ? is_email( $target ) : (bool) preg_match( '/^\+?[0-9]{7,15}$/', $target );
				if ( ! $valid ) {
					return new WP_REST_Response(
						array(
							'success' => false,
							'message' => __( 'Invalid request.', 'authyo-otp-for-bit-form' ),
						),
						400
					);
				}
				$fingerprint = authyo_bf_target_fingerprint( $target );
			}

			$api    = new Authyo_BF_API();
			$result = $api->verify_otp( $pending['mask'], $otp );

			if ( is_wp_error( $result ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => $this->public_error_message( $result ),
					),
					400
				);
			}

			authyo_bf_clear_mask( $token_key, $form_id );
			// See authyo_bf_visitor_session_key() docblock: the submission
			// gate keys off the visitor's identity + form + channel, not the
			// client-supplied $token, which Bit Form's submission does not carry.
			// The fingerprint lets the gate confirm the submitted value is the
			// one that was verified — see authyo_bf_visitor_is_verified().
			authyo_bf_set_verified_fingerprint( $session_key, $form_id, $fingerprint );
			if ( '' !== $pending['fp_alt'] ) {
				authyo_bf_set_verified_fingerprint( $session_key, $form_id, $pending['fp_alt'] );
			}

			return new WP_REST_Response(
				array(
					'success' => true,
				),
				200
			);
		}
	}

endif;
