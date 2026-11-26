<?php
/**
 * Admin settings screen for Authyo OTP for Bit Form.
 *
 * Settings are organised in tabs:
 *  - General: client_id + client_secret
 *  - a Forms tab (render_forms_tab()) lets an admin disable OTP for
 *    individual forms; a form with no stored preference defaults to
 *    enabled, matching the site-wide behaviour otherwise (see
 *    authyo_bf_is_form_otp_enabled() in helpers.php)
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Authyo_BF_Admin' ) ) :

	/**
	 * Settings screen, its AJAX handlers, and the admin notices.
	 */
	class Authyo_BF_Admin {

		/**
		 * Menu/page slug of the settings screen.
		 *
		 * @var string
		 */
		const PAGE_SLUG = 'authyo-bf';

		/**
		 * Nonce action for the wallet-low "Dismiss" link.
		 *
		 * @var string
		 */
		const DISMISS_WALLET_ACTION = 'authyo_bf_dismiss_wallet_low';

		/**
		 * Settings option name.
		 *
		 * @var string
		 */
		private $option_name = 'authyo_bf_settings';

		/**
		 * Decrypted settings, loaded when the page renders.
		 *
		 * @var array
		 */
		private $options = array();

		/**
		 * Hook everything up.
		 */
		public function __construct() {
			add_action( 'admin_menu', array( $this, 'add_plugin_page' ) );
			add_action( 'admin_init', array( $this, 'page_init' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_filter( 'wp_redirect', array( $this, 'preserve_tab_on_redirect' ) );

			add_action( 'wp_ajax_authyo_bf_refresh_countries', array( $this, 'ajax_refresh_countries' ) );
			add_action( 'wp_ajax_authyo_bf_toggle_form_otp', array( $this, 'ajax_toggle_form_otp' ) );
			add_action( 'wp_ajax_authyo_bf_remove_credentials', array( $this, 'ajax_remove_credentials' ) );

			// Wallet-low warning banner (shown on all admin screens until
			// dismissed). Dismissal is a nonce-protected admin-post link, so no
			// script has to be loaded on screens other than this plugin's own.
			add_action( 'admin_notices', array( $this, 'maybe_show_wallet_low_notice' ) );
			add_action( 'admin_post_' . self::DISMISS_WALLET_ACTION, array( $this, 'handle_dismiss_wallet_low' ) );

			// Salt-mismatch warning banner (shown when WP auth salts have changed).
			add_action( 'admin_notices', array( $this, 'maybe_show_salt_mismatch_notice' ) );

			add_filter( 'plugin_action_links_' . plugin_basename( AUTHYO_BF_FILE ), array( $this, 'action_links' ) );
		}

		/**
		 * URL of one settings tab.
		 *
		 * @param string $tab One of general|methods|forms|howto.
		 * @return string Escaped admin URL.
		 */
		private static function tab_url( $tab ) {
			return add_query_arg(
				array(
					'page' => self::PAGE_SLUG,
					'tab'  => self::sanitize_tab( $tab ),
				),
				admin_url( 'options-general.php' )
			);
		}

		/**
		 * Add "Settings" link on the Plugins list screen.
		 *
		 * @param array $links Existing action links.
		 * @return array
		 */
		public function action_links( $links ) {
			$settings_link = '<a href="' . esc_url( self::tab_url( 'general' ) ) . '">' . esc_html__( 'Settings', 'authyo-otp-for-bit-form' ) . '</a>';
			array_unshift( $links, $settings_link );
			return $links;
		}

		/**
		 * Load the admin stylesheet and script — on this plugin's own settings
		 * screen only. Nothing is enqueued on any other admin page.
		 *
		 * @param string $hook Current admin page hook suffix.
		 * @return void
		 */
		public function enqueue_assets( $hook ) {
			// The hook suffix of a page under Settings is "settings_page_{slug}".
			if ( 'settings_page_' . self::PAGE_SLUG !== $hook ) {
				return;
			}

			wp_enqueue_style( 'authyo-bf-admin-css', AUTHYO_BF_URL . 'assets/css/admin.css', array(), AUTHYO_BF_VERSION );
			wp_enqueue_script( 'authyo-bf-admin-js', AUTHYO_BF_URL . 'assets/js/admin.js', array( 'jquery' ), AUTHYO_BF_VERSION, true );

			wp_localize_script(
				'authyo-bf-admin-js',
				'AUTHYO_BF_ADMIN',
				array(
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'authyo_bf_admin' ),
					'i18n'     => array(
						'refreshing'    => __( 'Refreshing...', 'authyo-otp-for-bit-form' ),
						'error'         => __( 'Error refreshing countries', 'authyo-otp-for-bit-form' ),
						/* translators: %d: number of countries ticked in the list */
						'selectedCount' => __( 'Selected: %d', 'authyo-otp-for-bit-form' ),
						/* translators: 1: number of countries matching the search, 2: total number of countries */
						'filterCount'   => __( '%1$d of %2$d countries', 'authyo-otp-for-bit-form' ),
						'removeError'   => __( 'Could not remove the keys. Please try again.', 'authyo-otp-for-bit-form' ),
					),
				)
			);
		}

		/**
		 * Re-append the active tab query arg after the Settings API's own
		 * redirect back from options.php, so Save keeps the admin on the
		 * tab they were editing.
		 *
		 * The Settings API has already verified its own nonce (options.php
		 * calls check_admin_referer() before it ever redirects), and the only
		 * thing read here is a tab slug that is whitelisted before use; the
		 * redirect target itself is not changed, only a query arg is added.
		 *
		 * @param string $location Redirect target.
		 * @return string
		 */
		public function preserve_tab_on_redirect( $location ) {
			global $pagenow;

			// Only the Settings API's own save-and-redirect (options.php) is
			// relevant; leave every other redirect on the site alone.
			if ( 'options.php' !== $pagenow ) {
				return $location;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by options.php; value is whitelisted below.
			if ( isset( $_POST['authyo_active_tab'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
				$location = add_query_arg( 'tab', self::sanitize_tab( sanitize_key( wp_unslash( $_POST['authyo_active_tab'] ) ) ), $location );
			}
			return $location;
		}

		/**
		 * Reduce an already-sanitized tab slug to one of the known tabs.
		 *
		 * @param string $tab Slug, already passed through sanitize_key().
		 * @return string One of general|methods|forms|howto.
		 */
		private static function sanitize_tab( $tab ) {
			return in_array( $tab, array( 'general', 'methods', 'forms', 'howto' ), true ) ? $tab : 'general';
		}

		/**
		 * Register the settings screen in the admin menu.
		 *
		 * @return void
		 */
		public function add_plugin_page() {
			add_options_page(
				__( 'Authyo OTP for Bit Form', 'authyo-otp-for-bit-form' ),
				__( 'Authyo OTP for Bit Form', 'authyo-otp-for-bit-form' ),
				'manage_options',
				self::PAGE_SLUG,
				array( $this, 'create_admin_page' )
			);
		}

		/**
		 * Register the settings option with the Settings API.
		 *
		 * @return void
		 */
		public function page_init() {
			// Ensure the option row exists so update_option() does not fall
			// through to add_option(), which skips the
			// pre_update_option_authyo_bf_settings encryption filter.
			// Covers installs that activated before that fix existed.
			if ( false === get_option( $this->option_name ) ) {
				add_option( $this->option_name, array() );
			}

			register_setting(
				'authyo_bf_group',
				$this->option_name,
				array(
					'type'              => 'array',
					'sanitize_callback' => array( $this, 'sanitize' ),
					'show_in_rest'      => false,
				)
			);
		}

		/**
		 * Settings API sanitize callback.
		 *
		 * Only overwrites the sub-arrays that were actually submitted (each
		 * tab posts only its own keys), so switching tabs never clobbers
		 * settings from a tab that was not on-screen.
		 *
		 * @param array $input Raw POSTed settings array.
		 * @return array
		 */
		public function sanitize( $input ) {
			$existing = authyo_bf_get_settings();

			// A stored credential that cannot be decrypted (e.g. the WordPress
			// salts changed) reads back as ''. Keep its stored ciphertext
			// instead, so saving another tab never silently overwrites it with
			// an empty value. A value the admin types below still replaces it.
			$stored_raw = get_option( $this->option_name, array() );
			if ( is_array( $stored_raw ) ) {
				foreach ( array( 'client_id', 'client_secret' ) as $cred_key ) {
					if ( empty( $existing[ $cred_key ] ) && ! empty( $stored_raw[ $cred_key ] ) && is_string( $stored_raw[ $cred_key ] ) ) {
						$existing[ $cred_key ] = $stored_raw[ $cred_key ];
					}
				}
			}

			if ( ! is_array( $input ) ) {
				// register_setting() hands us whatever was posted under the
				// option name; anything but the expected array (a bare
				// string, null from a stripped-down request) must not be
				// able to blank the stored settings.
				return $existing;
			}

			$get = function ( $arr, $key, $def = null ) {
				return isset( $arr[ $key ] ) ? $arr[ $key ] : $def;
			};

			// Tab: General (API credentials).
			if ( array_key_exists( 'client_id', $input ) || array_key_exists( 'client_secret', $input ) ) {
				// A blank credential means "leave the stored value alone",
				// NOT "erase it". Without this guard, any save from a page
				// whose inputs rendered empty (browser autofill quirks,
				// submitting before the page finished loading) silently
				// wipes working credentials. To change a credential, type
				// the new value over the old one.
				//
				// Credentials are opaque API keys, so they are validated
				// (printable ASCII only, no whitespace, bounded length) rather
				// than run through sanitize_text_field(), which is lossy for
				// this kind of value: it deletes every "%xx" sequence and
				// strips anything that looks like a tag, silently corrupting a
				// key that happens to contain such characters. The value has
				// already been unslashed by options.php before it reaches a
				// Settings API sanitize callback. A key that fails validation
				// is ignored (the stored one is kept), never partially saved.
				foreach ( array( 'client_id', 'client_secret' ) as $cred_key ) {
					$raw = $get( $input, $cred_key, '' );
					if ( ! is_scalar( $raw ) ) {
						continue;
					}

					$posted = trim( (string) $raw );
					if ( '' === $posted ) {
						continue;
					}

					if ( 1 === preg_match( '/^[\x21-\x7E]{1,255}$/', $posted ) ) {
						$existing[ $cred_key ] = $posted;
					}
				}
			}

			// Tab: Verification Methods.
			if ( isset( $input['defaults'] ) && is_array( $input['defaults'] ) ) {
				if ( ! isset( $existing['defaults'] ) ) {
					$existing['defaults'] = array();
				}

				$d = $input['defaults'];

				$existing['defaults']['otp_length']      = max( 4, min( 8, intval( $get( $d, 'otp_length', 6 ) ) ) );
				$existing['defaults']['expiry_minutes']  = max( 1, min( 10, intval( $get( $d, 'expiry_minutes', 5 ) ) ) );
				$existing['defaults']['resend_cooldown'] = max( 10, min( 120, intval( $get( $d, 'resend_cooldown', 30 ) ) ) );
				$existing['defaults']['max_resends']     = max( 1, min( 5, intval( $get( $d, 'max_resends', 3 ) ) ) );
				$existing['defaults']['fallback_timer']  = max( 15, min( 120, intval( $get( $d, 'fallback_timer', 30 ) ) ) );

				$ppm = $get( $d, 'primary_phone_method', 'sms' );
				$existing['defaults']['primary_phone_method'] = in_array( $ppm, array( 'sms', 'whatsapp', 'voicecall' ), true ) ? $ppm : 'sms';

				$existing['defaults']['allow_visitor_method_choice'] = ! empty( $d['allow_visitor_method_choice'] ) ? 1 : 0;

				// Channels.
				$ch_input     = ( isset( $input['channels'] ) && is_array( $input['channels'] ) ) ? $input['channels'] : array();
				$new_channels = array(
					'email'     => ! empty( $ch_input['email'] ) ? 1 : 0,
					'sms'       => ! empty( $ch_input['sms'] ) ? 1 : 0,
					'whatsapp'  => ! empty( $ch_input['whatsapp'] ) ? 1 : 0,
					'voicecall' => ! empty( $ch_input['voicecall'] ) ? 1 : 0,
				);
				if ( 0 === array_sum( $new_channels ) ) {
					$new_channels['email'] = 1;
				}
				$existing['channels'] = $new_channels;

				// Skip Verification.
				$skip_input                    = ( isset( $input['skip_verification'] ) && is_array( $input['skip_verification'] ) ) ? $input['skip_verification'] : array();
				$existing['skip_verification'] = array(
					'email' => ! empty( $skip_input['email'] ) ? 1 : 0,
					'phone' => ! empty( $skip_input['phone'] ) ? 1 : 0,
				);

				// Country Config.
				if ( isset( $input['country_config'] ) && is_array( $input['country_config'] ) ) {
					$cc   = $input['country_config'];
					$mode = isset( $cc['display_mode'] ) ? sanitize_text_field( $cc['display_mode'] ) : 'all';
					if ( ! in_array( $mode, array( 'all', 'selected', 'single' ), true ) ) {
						$mode = 'all';
					}

					$selected = array();
					if ( isset( $cc['selected_countries'] ) && is_array( $cc['selected_countries'] ) ) {
						$selected = array_map( 'sanitize_text_field', $cc['selected_countries'] );
					}

					$single  = isset( $cc['single_country'] ) ? sanitize_text_field( $cc['single_country'] ) : '';
					$default = isset( $cc['default_country'] ) ? sanitize_text_field( $cc['default_country'] ) : '';

					$existing['country_config'] = array(
						'display_mode'       => $mode,
						'selected_countries' => $selected,
						'single_country'     => $single,
						'default_country'    => $default,
					);
				}
			}

			return $existing;
		}

		/**
		 * AJAX: toggle OTP on/off for a single Bit Form form.
		 *
		 * Deliberately not routed through the Settings API (authyo_bf_settings
		 * option's sanitize()) — that callback is scoped to fixed field shapes
		 * per tab, and this setting grows with the number of forms rather than
		 * being a fixed field set. Uses its own option (authyo_bf_form_settings)
		 * instead.
		 */
		public function ajax_toggle_form_otp() {
			check_ajax_referer( 'authyo_bf_admin', 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( __( 'Permission denied', 'authyo-otp-for-bit-form' ) );
			}

			$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
			$enabled = ! empty( $_POST['enabled'] );

			if ( ! $form_id ) {
				wp_send_json_error( __( 'Invalid form', 'authyo-otp-for-bit-form' ) );
			}

			$map = get_option( 'authyo_bf_form_settings', array() );
			if ( ! is_array( $map ) ) {
				$map = array();
			}

			$map[ $form_id ] = array( 'enabled' => $enabled ? 1 : 0 );
			update_option( 'authyo_bf_form_settings', $map );

			wp_send_json_success();
		}

		/**
		 * AJAX: re-fetch the stored Authyo country list (explicit admin
		 * action, so it bypasses the short "recent fetch failed" back-off).
		 */
		public function ajax_refresh_countries() {
			check_ajax_referer( 'authyo_bf_admin', 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( __( 'Permission denied', 'authyo-otp-for-bit-form' ) );
			}
			if ( ! authyo_bf_refresh_country_list() ) {
				wp_send_json_error( __( 'Could not fetch the country list from Authyo. Check your credentials and try again.', 'authyo-otp-for-bit-form' ) );
			}
			$countries = authyo_bf_get_country_list( false );
			wp_send_json_success( array( 'count' => count( $countries ) ) );
		}

		/**
		 * AJAX: remove the saved Client ID and Client Secret.
		 *
		 * An explicit, administrator-only action (nonce + manage_options). It clears
		 * both credentials, keeps every other setting, and drops what belonged to the
		 * removed account: the downloaded country list, the wallet-low flag, the
		 * salt-mismatch flag and the weekly country-refresh event. Without
		 * credentials the plugin is dormant again (no OTP is requested or enforced).
		 *
		 * The Settings API sanitize callback deliberately treats a blank credential as
		 * "leave the stored value alone", so it is stepped around for this one removal.
		 *
		 * @return void
		 */
		public function ajax_remove_credentials() {
			check_ajax_referer( 'authyo_bf_admin', 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( __( 'Permission denied', 'authyo-otp-for-bit-form' ) );
			}

			$settings = get_option( $this->option_name, array() );
			if ( ! is_array( $settings ) ) {
				$settings = array();
			}
			$settings['client_id']     = '';
			$settings['client_secret'] = '';

			remove_filter( 'sanitize_option_' . $this->option_name, array( $this, 'sanitize' ) );
			update_option( $this->option_name, $settings );
			add_filter( 'sanitize_option_' . $this->option_name, array( $this, 'sanitize' ) );

			// Never report success unless the keys are really gone.
			$stored = get_option( $this->option_name, array() );
			if ( ! empty( $stored['client_id'] ) || ! empty( $stored['client_secret'] ) ) {
				wp_send_json_error( __( 'Could not remove the keys. Please try again.', 'authyo-otp-for-bit-form' ) );
			}

			delete_option( AUTHYO_BF_COUNTRIES_OPTION );
			delete_option( 'authyo_bf_wallet_low' );
			delete_option( Authyo_BF_Security::SALT_MISMATCH_OPTION );
			authyo_bf_unschedule_country_refresh();
			authyo_bf_flush_settings_cache();

			wp_send_json_success(
				array(
					'redirect' => add_query_arg( 'authyo_keys_removed', '1', self::tab_url( 'general' ) ),
				)
			);
		}

		/**
		 * Banner shown while the Authyo wallet is low/exhausted.
		 *
		 * Limited to the Dashboard, the Plugins screen and this plugin's own
		 * settings page (not every admin screen), and only for administrators.
		 * Dismissed through a nonce-protected admin-post link (see
		 * handle_dismiss_wallet_low()) rather than JavaScript, so no script
		 * has to be loaded outside this plugin's own settings page.
		 *
		 * @return void
		 */
		public function maybe_show_wallet_low_notice() {
			if ( ! current_user_can( 'manage_options' ) || ! authyo_bf_is_notice_screen() ) {
				return;
			}
			if ( ! get_option( 'authyo_bf_wallet_low' ) ) {
				return;
			}

			$dismiss_url = wp_nonce_url(
				add_query_arg( 'action', self::DISMISS_WALLET_ACTION, admin_url( 'admin-post.php' ) ),
				self::DISMISS_WALLET_ACTION
			);
			?>
			<div class="notice notice-warning authyo-bf-wallet-low-notice">
				<p>
					<?php
					esc_html_e(
						'Your Authyo OTP wallet balance is low or exhausted. OTP verification is currently bypassed on your Bit Form forms until you top up your balance.',
						'authyo-otp-for-bit-form'
					);
					?>
					<a href="https://app.authyo.io/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Add credits', 'authyo-otp-for-bit-form' ); ?></a>
					&nbsp;|&nbsp;
					<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss this notice', 'authyo-otp-for-bit-form' ); ?></a>
				</p>
			</div>
			<?php
		}

		/**
		 * Handler (admin-post.php) for the wallet-low "Dismiss this notice" link.
		 *
		 * @return void
		 */
		public function handle_dismiss_wallet_low() {
			check_admin_referer( self::DISMISS_WALLET_ACTION );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Permission denied', 'authyo-otp-for-bit-form' ), 403 );
			}

			authyo_bf_dismiss_wallet_low_notice();

			$back = wp_get_referer();
			wp_safe_redirect( $back ? $back : admin_url() );
			exit;
		}

		/**
		 * Banner shown when WordPress auth salts changed and stored
		 * credentials can no longer be decrypted.
		 *
		 * @return void
		 */
		public function maybe_show_salt_mismatch_notice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			if ( ! authyo_bf_is_notice_screen() ) {
				return;
			}
			if ( ! class_exists( 'Authyo_BF_Security' ) || ! get_option( Authyo_BF_Security::SALT_MISMATCH_OPTION ) ) {
				return;
			}
			?>
			<div class="notice notice-error is-dismissible">
				<p>
					<?php
					esc_html_e(
						'Authyo OTP for Bit Form: your WordPress security keys changed, so the stored Authyo API credentials could not be decrypted. Please re-enter your Client ID and Client Secret in the plugin settings.',
						'authyo-otp-for-bit-form'
					);
					?>
					<a href="<?php echo esc_url( self::tab_url( 'general' ) ); ?>"><?php esc_html_e( 'Go to settings', 'authyo-otp-for-bit-form' ); ?></a>
				</p>
			</div>
			<?php
		}

		/**
		 * Render the settings screen.
		 *
		 * @return void
		 */
		public function create_admin_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$this->options = authyo_bf_get_settings();

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection; value is whitelisted.
			$active_tab = isset( $_GET['tab'] ) ? self::sanitize_tab( sanitize_key( wp_unslash( $_GET['tab'] ) ) ) : 'general';

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag that only selects a message.
			$keys_removed = isset( $_GET['authyo_keys_removed'] ) && empty( $this->options['client_id'] ) && empty( $this->options['client_secret'] );

			$tabs = array(
				'general' => __( 'General', 'authyo-otp-for-bit-form' ),
				'methods' => __( 'Verification Methods', 'authyo-otp-for-bit-form' ),
				'forms'   => __( 'Forms', 'authyo-otp-for-bit-form' ),
				'howto'   => __( 'How to Use', 'authyo-otp-for-bit-form' ),
			);
			?>
			<div class="wrap authyo-bf-admin-wrap">
				<h1 data-tour="title"><?php esc_html_e( 'Authyo OTP for Bit Form', 'authyo-otp-for-bit-form' ); ?></h1>


				<?php Authyo_BF_Tour::render_controls(); ?>

				<?php if ( $keys_removed ) : ?>
					<div class="notice notice-success is-dismissible inline">
						<p><?php esc_html_e( 'Your Authyo keys were removed. OTP verification is switched off until you add new keys.', 'authyo-otp-for-bit-form' ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( in_array( $active_tab, array( 'general', 'methods', 'forms' ), true ) && ( empty( $this->options['client_id'] ) || empty( $this->options['client_secret'] ) ) ) : ?>
					<div class="notice notice-warning inline">
						<p>
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: link to the General tab */
									__( 'Setup incomplete — add your Authyo API credentials to activate OTP verification. %s', 'authyo-otp-for-bit-form' ),
									'<a href="' . esc_url( self::tab_url( 'general' ) ) . '">' . esc_html__( 'Go to General settings', 'authyo-otp-for-bit-form' ) . '</a>'
								)
							);
							?>
						</p>
					</div>
				<?php endif; ?>

				<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Authyo OTP settings sections', 'authyo-otp-for-bit-form' ); ?>">
					<?php foreach ( $tabs as $tab_slug => $tab_label ) : ?>
						<a href="<?php echo esc_url( self::tab_url( $tab_slug ) ); ?>" class="nav-tab<?php echo $tab_slug === $active_tab ? ' nav-tab-active' : ''; ?>"<?php echo $tab_slug === $active_tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $tab_label ); ?></a>
					<?php endforeach; ?>
				</nav>

				<?php if ( 'forms' === $active_tab ) : ?>
					<?php $this->render_forms_tab(); ?>
				<?php else : ?>
					<form method="post" action="options.php">
						<?php settings_fields( 'authyo_bf_group' ); ?>
						<input type="hidden" name="authyo_active_tab" value="<?php echo esc_attr( $active_tab ); ?>" />

						<?php
						if ( 'general' === $active_tab ) {
							$this->render_general_tab();
						} elseif ( 'methods' === $active_tab ) {
							$this->render_methods_tab();
						} elseif ( 'howto' === $active_tab ) {
							$this->render_howto_tab();
						}
						?>

						<?php if ( 'howto' !== $active_tab ) : ?>
							<?php submit_button(); ?>
						<?php endif; ?>
					</form>
				<?php endif; ?>

				<p class="authyo-bf-support">
					<span class="dashicons dashicons-sos" aria-hidden="true"></span>
					<span>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: link to the Authyo support form */
								__( 'Need help? If you want support, you can connect with the Authyo support team by filling out %s.', 'authyo-otp-for-bit-form' ),
								'<a href="' . esc_url( 'https://authyo.io/support/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'this form', 'authyo-otp-for-bit-form' ) . '</a>'
							)
						);
						?>
					</span>
				</p>
			</div>
			<?php
		}

		// =====================================================================
		// TAB RENDERERS
		// =====================================================================

		/**
		 * General tab: account sign-up pointer and API credentials.
		 *
		 * @return void
		 */
		private function render_general_tab() {
			$has_client_id     = ! empty( $this->options['client_id'] );
			$has_client_secret = ! empty( $this->options['client_secret'] );
			$saved_label       = __( 'Saved — leave blank to keep current value', 'authyo-otp-for-bit-form' );

			// Offer removal whenever something is stored, even if it can no longer be
			// decrypted (changed security keys), so a stale credential can always be cleared.
			$stored_keys    = get_option( $this->option_name, array() );
			$has_saved_keys = is_array( $stored_keys ) && ( ! empty( $stored_keys['client_id'] ) || ! empty( $stored_keys['client_secret'] ) );
			?>
			<div class="authyo-bf-tab-content active">
				<?php Authyo_BF_Tour::render_checklist(); ?>
				<div class="authyo-bf-general-layout">
				<div class="authyo-bf-settings-card authyo-bf-getstarted-card">
					<h3><?php esc_html_e( "Don't have an Authyo account yet?", 'authyo-otp-for-bit-form' ); ?></h3>
					<p class="description">
						<?php esc_html_e( 'Create a free Authyo account to get your Client ID and Client Secret — you\'ll need them below to activate OTP verification.', 'authyo-otp-for-bit-form' ); ?>
					</p>
					<p>
						<a href="https://app.authyo.io/account/welcome" target="_blank" rel="noopener noreferrer" class="button button-primary button-hero" data-tour="signup">
							<?php esc_html_e( 'Create Your Free Authyo Account', 'authyo-otp-for-bit-form' ); ?>
						</a>
					</p>
					<p class="description">
						<?php esc_html_e( 'This button opens the Authyo sign-up page.', 'authyo-otp-for-bit-form' ); ?>
					</p>
					<p class="description">
						<?php esc_html_e( 'Once your account is ready, open your app in the Authyo dashboard to find your Client ID and Client Secret, as shown below:', 'authyo-otp-for-bit-form' ); ?>
					</p>
					<p>
						<img
							src="<?php echo esc_url( AUTHYO_BF_URL . 'assets/authyo-account.png' ); ?>"
							alt="<?php esc_attr_e( 'Authyo dashboard showing the Client ID and Client Secret fields for an app', 'authyo-otp-for-bit-form' ); ?>"
							class="authyo-bf-account-screenshot"
							data-tour="screenshot"
						/>
					</p>
				</div>

				<div class="authyo-bf-settings-card" data-tour="credentials">
					<h3><?php esc_html_e( 'API Credentials', 'authyo-otp-for-bit-form' ); ?></h3>
					<p class="description">
						<?php esc_html_e( 'Enter the Client ID and Client Secret from your Authyo dashboard below. This plugin sends the email addresses and/or phone numbers visitors enter to the Authyo API in order to deliver and verify one-time passcodes — no other form data is transmitted.', 'authyo-otp-for-bit-form' ); ?>
					</p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="authyo-bf-client-id"><?php esc_html_e( 'Client ID', 'authyo-otp-for-bit-form' ); ?></label></th>
							<td>
								<input
									type="text"
									id="authyo-bf-client-id"
									name="<?php echo esc_attr( $this->option_name ); ?>[client_id]"
									value=""
									placeholder="<?php echo $has_client_id ? esc_attr( $saved_label ) : ''; ?>"
									class="regular-text"
									autocomplete="off"
									spellcheck="false"
								/>
								<?php if ( $has_client_id ) : ?>
									<span class="description authyo-bf-saved-label">&#10003; <?php esc_html_e( 'Saved', 'authyo-otp-for-bit-form' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="authyo-bf-client-secret"><?php esc_html_e( 'Client Secret', 'authyo-otp-for-bit-form' ); ?></label></th>
							<td>
								<input
									type="password"
									id="authyo-bf-client-secret"
									name="<?php echo esc_attr( $this->option_name ); ?>[client_secret]"
									value=""
									placeholder="<?php echo $has_client_secret ? esc_attr( $saved_label ) : ''; ?>"
									class="regular-text"
									autocomplete="new-password"
									spellcheck="false"
								/>
								<?php if ( $has_client_secret ) : ?>
									<span class="description authyo-bf-saved-label">&#10003; <?php esc_html_e( 'Saved', 'authyo-otp-for-bit-form' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					</table>

					<?php if ( $has_saved_keys ) : ?>
						<div class="authyo-bf-remove-keys">
							<button type="button" class="button-link button-link-delete" id="authyo-bf-remove-keys" aria-expanded="false" aria-controls="authyo-bf-remove-keys-confirm"><?php esc_html_e( 'Remove saved keys', 'authyo-otp-for-bit-form' ); ?></button>
							<div class="authyo-bf-remove-keys-confirm authyo-bf-is-hidden" id="authyo-bf-remove-keys-confirm" role="group" aria-labelledby="authyo-bf-remove-keys-question">
								<p id="authyo-bf-remove-keys-question"><?php esc_html_e( 'Remove your saved Client ID and Client Secret? OTP verification will switch off on all forms until you add new keys. Your other settings are kept.', 'authyo-otp-for-bit-form' ); ?></p>
								<p class="authyo-bf-remove-keys-actions">
									<button type="button" class="button authyo-bf-danger" id="authyo-bf-remove-keys-yes"><?php esc_html_e( 'Yes, remove keys', 'authyo-otp-for-bit-form' ); ?></button>
									<button type="button" class="button" id="authyo-bf-remove-keys-cancel"><?php esc_html_e( 'Cancel', 'authyo-otp-for-bit-form' ); ?></button>
								</p>
							</div>
						</div>
					<?php endif; ?>
				</div>
				</div>
			</div>
			<?php
		}

		/**
		 * Verification Methods tab: channels, OTP defaults, skip options and
		 * the country selector configuration.
		 *
		 * @return void
		 */
		private function render_methods_tab() {
			$opt                = $this->option_name;
			$ch                 = isset( $this->options['channels'] ) ? $this->options['channels'] : array( 'email' => 1 );
			$def                = isset( $this->options['defaults'] ) ? $this->options['defaults'] : array();
			$skip               = isset( $this->options['skip_verification'] ) ? $this->options['skip_verification'] : array();
			$country_config     = isset( $this->options['country_config'] ) ? $this->options['country_config'] : array();
			$display_mode       = isset( $country_config['display_mode'] ) ? $country_config['display_mode'] : 'all';
			$selected_countries = isset( $country_config['selected_countries'] ) ? $country_config['selected_countries'] : array();
			$single_country     = isset( $country_config['single_country'] ) ? $country_config['single_country'] : '';
			$default_country    = isset( $country_config['default_country'] ) ? $country_config['default_country'] : '';
			$all_countries      = authyo_bf_get_country_list();
			$ppm                = isset( $def['primary_phone_method'] ) ? $def['primary_phone_method'] : 'sms';

			// channel key => array( label, dashicon ).
			$channels = array(
				'email'     => array( __( 'Email', 'authyo-otp-for-bit-form' ), 'dashicons-email-alt' ),
				'sms'       => array( __( 'SMS', 'authyo-otp-for-bit-form' ), 'dashicons-smartphone' ),
				'whatsapp'  => array( __( 'WhatsApp', 'authyo-otp-for-bit-form' ), 'dashicons-whatsapp' ),
				'voicecall' => array( __( 'Voice Call', 'authyo-otp-for-bit-form' ), 'dashicons-phone' ),
			);

			// defaults key => array( label, element id, fallback value, min, max ).
			$number_fields = array(
				'otp_length'      => array( __( 'OTP Length', 'authyo-otp-for-bit-form' ), 'authyo-bf-otp-length', 6, 4, 8 ),
				'expiry_minutes'  => array( __( 'Expiry (min)', 'authyo-otp-for-bit-form' ), 'authyo-bf-expiry-minutes', 5, 1, 10 ),
				'resend_cooldown' => array( __( 'Resend Cooldown (sec)', 'authyo-otp-for-bit-form' ), 'authyo-bf-resend-cooldown', 30, 10, 120 ),
				'max_resends'     => array( __( 'Max Resends', 'authyo-otp-for-bit-form' ), 'authyo-bf-max-resends', 3, 1, 5 ),
			);

			$display_modes = array(
				'all'      => __( 'All countries', 'authyo-otp-for-bit-form' ),
				'selected' => __( 'Selected countries only', 'authyo-otp-for-bit-form' ),
				'single'   => __( 'Single country (dropdown hidden)', 'authyo-otp-for-bit-form' ),
			);

			// ISO code => country name, built once for the three country controls.
			$country_options = array();
			foreach ( $all_countries as $country ) {
				$code = isset( $country['countryIso'] ) ? $country['countryIso'] : ( isset( $country['code'] ) ? $country['code'] : '' );
				$name = isset( $country['name'] ) ? $country['name'] : '';
				if ( $code && $name ) {
					$country_options[ $code ] = $name;
				}
			}
			?>
			<div class="authyo-bf-tab-content">
				<div class="authyo-bf-grid">
					<section class="authyo-bf-card authyo-bf-span-2" data-tour="channels">
						<h3><?php esc_html_e( 'Enable OTP Channels', 'authyo-otp-for-bit-form' ); ?></h3>
						<p class="authyo-bf-card-desc"><?php esc_html_e( 'Select which methods to enable for your visitors.', 'authyo-otp-for-bit-form' ); ?></p>
						<fieldset class="authyo-bf-chips">
							<legend class="screen-reader-text"><?php esc_html_e( 'Enable OTP Channels', 'authyo-otp-for-bit-form' ); ?></legend>
							<?php foreach ( $channels as $key => $channel ) : ?>
								<label class="authyo-bf-chip">
									<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[channels][<?php echo esc_attr( $key ); ?>]" <?php checked( ! empty( $ch[ $key ] ) ); ?>>
									<span class="authyo-bf-chip-body"><span class="dashicons <?php echo esc_attr( $channel[1] ); ?>" aria-hidden="true"></span><?php echo esc_html( $channel[0] ); ?></span>
								</label>
							<?php endforeach; ?>
						</fieldset>
					</section>

					<section class="authyo-bf-card" data-tour="defaults">
						<h3><?php esc_html_e( 'OTP Defaults', 'authyo-otp-for-bit-form' ); ?></h3>
						<div class="authyo-bf-fields">
							<?php foreach ( $number_fields as $key => $field ) : ?>
								<div class="authyo-bf-field">
									<label for="<?php echo esc_attr( $field[1] ); ?>"><?php echo esc_html( $field[0] ); ?></label>
									<input type="number" id="<?php echo esc_attr( $field[1] ); ?>" name="<?php echo esc_attr( $opt ); ?>[defaults][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( isset( $def[ $key ] ) ? $def[ $key ] : $field[2] ); ?>" min="<?php echo esc_attr( $field[3] ); ?>" max="<?php echo esc_attr( $field[4] ); ?>">
								</div>
							<?php endforeach; ?>
						</div>
					</section>

					<section class="authyo-bf-card" data-tour="phone">
						<h3><?php esc_html_e( 'Phone OTP Settings', 'authyo-otp-for-bit-form' ); ?></h3>
						<fieldset class="authyo-bf-block">
							<legend class="authyo-bf-field-label"><?php esc_html_e( 'Primary Method', 'authyo-otp-for-bit-form' ); ?></legend>
							<div class="authyo-bf-chips">
								<?php foreach ( array( 'sms', 'whatsapp', 'voicecall' ) as $key ) : ?>
									<label class="authyo-bf-chip">
										<input type="radio" name="<?php echo esc_attr( $opt ); ?>[defaults][primary_phone_method]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $ppm, $key ); ?>>
										<span class="authyo-bf-chip-body"><span class="dashicons <?php echo esc_attr( $channels[ $key ][1] ); ?>" aria-hidden="true"></span><?php echo esc_html( $channels[ $key ][0] ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>
						<div class="authyo-bf-field authyo-bf-block">
							<label for="authyo-bf-fallback-timer"><?php esc_html_e( 'Fallback Timer (sec)', 'authyo-otp-for-bit-form' ); ?></label>
							<input type="number" id="authyo-bf-fallback-timer" name="<?php echo esc_attr( $opt ); ?>[defaults][fallback_timer]" value="<?php echo esc_attr( isset( $def['fallback_timer'] ) ? $def['fallback_timer'] : 30 ); ?>" min="15" max="120" />
						</div>
						<label class="authyo-bf-switch-row">
							<span class="authyo-bf-toggle-switch">
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[defaults][allow_visitor_method_choice]" value="1" <?php checked( ! empty( $def['allow_visitor_method_choice'] ) ); ?>>
								<span class="authyo-bf-toggle-slider" aria-hidden="true"></span>
							</span>
							<span><?php esc_html_e( 'Allow visitor to choose method immediately', 'authyo-otp-for-bit-form' ); ?></span>
						</label>
					</section>

					<section class="authyo-bf-card authyo-bf-span-2" data-tour="skip">
						<h3><?php esc_html_e( 'Skip Verification', 'authyo-otp-for-bit-form' ); ?></h3>
						<p class="authyo-bf-card-desc"><?php esc_html_e( 'Allow visitors to skip OTP verification for specific channels. Use with caution.', 'authyo-otp-for-bit-form' ); ?></p>
						<fieldset class="authyo-bf-switches">
							<legend class="screen-reader-text"><?php esc_html_e( 'Skip Verification', 'authyo-otp-for-bit-form' ); ?></legend>
							<label class="authyo-bf-switch-row">
								<span class="authyo-bf-toggle-switch">
									<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[skip_verification][email]" value="1" <?php checked( ! empty( $skip['email'] ) ); ?>>
									<span class="authyo-bf-toggle-slider" aria-hidden="true"></span>
								</span>
								<span><?php esc_html_e( 'Allow skip for Email verification', 'authyo-otp-for-bit-form' ); ?></span>
							</label>
							<label class="authyo-bf-switch-row">
								<span class="authyo-bf-toggle-switch">
									<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[skip_verification][phone]" value="1" <?php checked( ! empty( $skip['phone'] ) ); ?>>
									<span class="authyo-bf-toggle-slider" aria-hidden="true"></span>
								</span>
								<span><?php esc_html_e( 'Allow skip for Phone verification', 'authyo-otp-for-bit-form' ); ?></span>
							</label>
						</fieldset>
					</section>

					<section class="authyo-bf-card authyo-bf-span-2" data-tour="country">
						<div class="authyo-bf-card-head">
							<h3><?php esc_html_e( 'Country Dropdown Configuration', 'authyo-otp-for-bit-form' ); ?></h3>
							<button type="button" class="button button-small" id="authyo-bf-refresh-countries"><?php esc_html_e( 'Refresh', 'authyo-otp-for-bit-form' ); ?></button>
						</div>
						<p class="authyo-bf-card-desc">
							<?php
							$cache_time    = authyo_bf_get_country_cache_time();
							$country_count = count( $all_countries );
							if ( $cache_time && $country_count > 0 ) {
								echo esc_html(
									sprintf(
										/* translators: 1: country count, 2: time ago */
										_n( '%1$d country loaded (updated %2$s ago).', '%1$d countries loaded (updated %2$s ago).', $country_count, 'authyo-otp-for-bit-form' ),
										$country_count,
										human_time_diff( $cache_time, time() )
									)
								);
							} else {
								esc_html_e( 'Country list not loaded yet. It is downloaded from Authyo when you save your API credentials; you can also click Refresh to fetch it now.', 'authyo-otp-for-bit-form' );
							}
							?>
						</p>

						<fieldset class="authyo-bf-chips">
							<legend class="screen-reader-text"><?php esc_html_e( 'Country display mode', 'authyo-otp-for-bit-form' ); ?></legend>
							<?php foreach ( $display_modes as $mode => $mode_label ) : ?>
								<label class="authyo-bf-chip">
									<input type="radio" name="<?php echo esc_attr( $opt ); ?>[country_config][display_mode]" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $display_mode, $mode ); ?>>
									<span class="authyo-bf-chip-body"><?php echo esc_html( $mode_label ); ?></span>
								</label>
							<?php endforeach; ?>
						</fieldset>

						<?php if ( ! empty( $country_options ) ) : ?>
							<div id="authyo-bf-single-country-row" class="authyo-bf-field authyo-bf-country-subrow<?php echo 'single' !== $display_mode ? ' authyo-bf-is-hidden' : ''; ?>">
								<label for="authyo-bf-single-country"><?php esc_html_e( 'Single country', 'authyo-otp-for-bit-form' ); ?></label>
								<select name="<?php echo esc_attr( $opt ); ?>[country_config][single_country]" id="authyo-bf-single-country">
									<option value=""><?php esc_html_e( '-- Choose a country --', 'authyo-otp-for-bit-form' ); ?></option>
									<?php foreach ( $country_options as $code => $name ) : ?>
										<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $single_country, $code ); ?>><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>

							<fieldset id="authyo-bf-selected-countries-row" class="authyo-bf-country-subrow<?php echo 'selected' !== $display_mode ? ' authyo-bf-is-hidden' : ''; ?>">
								<legend class="authyo-bf-field-label"><?php esc_html_e( 'Selected countries', 'authyo-otp-for-bit-form' ); ?></legend>
								<div class="authyo-bf-country-search">
									<label class="screen-reader-text" for="authyo-bf-country-filter"><?php esc_html_e( 'Search countries', 'authyo-otp-for-bit-form' ); ?></label>
									<input type="search" id="authyo-bf-country-filter" class="authyo-bf-country-filter" placeholder="<?php esc_attr_e( 'Search country...', 'authyo-otp-for-bit-form' ); ?>" autocomplete="off" spellcheck="false" />
									<span class="authyo-bf-country-status" id="authyo-bf-country-status" aria-live="polite">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %d: number of countries ticked in the list */
												__( 'Selected: %d', 'authyo-otp-for-bit-form' ),
												count( array_intersect( array_keys( $country_options ), $selected_countries ) )
											)
										);
										?>
									</span>
								</div>
								<div class="authyo-bf-country-grid">
									<?php foreach ( $country_options as $code => $name ) : ?>
										<label class="authyo-bf-country-checkbox-label"><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[country_config][selected_countries][]" value="<?php echo esc_attr( $code ); ?>" <?php checked( in_array( $code, $selected_countries, true ) ); ?>> <?php echo esc_html( $name ); ?></label>
									<?php endforeach; ?>
								</div>
								<p class="description authyo-bf-country-empty authyo-bf-is-hidden" id="authyo-bf-country-empty" role="status"><?php esc_html_e( 'No matching countries', 'authyo-otp-for-bit-form' ); ?></p>
							</fieldset>

							<div id="authyo-bf-default-country-row" class="authyo-bf-field authyo-bf-country-subrow<?php echo 'single' === $display_mode ? ' authyo-bf-is-hidden' : ''; ?>">
								<label for="authyo-bf-default-country"><?php esc_html_e( 'Default country', 'authyo-otp-for-bit-form' ); ?></label>
								<select name="<?php echo esc_attr( $opt ); ?>[country_config][default_country]" id="authyo-bf-default-country" aria-describedby="authyo-bf-default-country-desc">
									<option value=""><?php esc_html_e( '-- None --', 'authyo-otp-for-bit-form' ); ?></option>
									<?php foreach ( $country_options as $code => $name ) : ?>
										<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $default_country, $code ); ?>><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
								<p id="authyo-bf-default-country-desc" class="authyo-bf-hint"><?php esc_html_e( 'Pre-selected automatically on page load for your visitors\' convenience. They can still change it from the dropdown.', 'authyo-otp-for-bit-form' ); ?></p>
							</div>
						<?php endif; ?>
					</section>
				</div>
			</div>
			<?php
		}

		/**
		 * Per-form OTP enable/disable list.
		 *
		 * Reads Bit Form's own `{prefix}bitforms_form` table directly so
		 * every form (including one with zero submissions) appears here. Both
		 * queries are read-only, run once per render of this tab only, and
		 * contain no user-supplied values — the only variable in either is
		 * the table name built from $wpdb->prefix, which is why the direct
		 * query sniffs are silenced here.
		 *
		 * @return void
		 */
		private function render_forms_tab() {
			global $wpdb;

			// 50 forms per page: a site can have far more forms than fit on one screen.
			$per_page = 50;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page number, clamped below.
			$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check of another plugin's table; prepared (underscores in the name escaped for LIKE).
			$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'bitforms_form' ) ) ) === $wpdb->prefix . 'bitforms_form';

			$disabled_map = get_option( 'authyo_bf_form_settings', array() );
			if ( ! is_array( $disabled_map ) ) {
				$disabled_map = array();
			}
			?>
			<div class="authyo-bf-tab-content active">
				<div class="authyo-bf-settings-card authyo-bf-settings-card--full" data-tour="forms">
					<h3><?php esc_html_e( 'Per-Form OTP Verification', 'authyo-otp-for-bit-form' ); ?></h3>
					<p class="description">
						<?php esc_html_e( 'Turn OTP verification off for individual forms — useful while building or testing a form, or for a form where OTP isn\'t needed. Forms stay OTP-enabled by default.', 'authyo-otp-for-bit-form' ); ?>
					</p>

					<?php if ( ! $table_exists ) : ?>
						<p><?php esc_html_e( 'Bit Form does not appear to be active, so no forms could be loaded.', 'authyo-otp-for-bit-form' ); ?></p>
					<?php else : ?>
						<?php
						// The table name is $wpdb->prefix + a literal; the only variable
						// values (page size and offset) are prepared integers.
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only count of another plugin's forms, rendered once on this tab.
						$total_forms = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bitforms_form WHERE status IS NULL OR status <> 2" );
						$total_pages = max( 1, (int) ceil( $total_forms / $per_page ) );
						$paged       = min( $paged, $total_pages );
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only page of another plugin's forms, rendered once on this tab.
						$forms = $wpdb->get_results( $wpdb->prepare( "SELECT id AS form_id, form_name FROM {$wpdb->prefix}bitforms_form WHERE status IS NULL OR status <> 2 ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ), ARRAY_A );
						?>
						<?php if ( empty( $forms ) ) : ?>
							<p><?php esc_html_e( 'No Bit Form forms found yet.', 'authyo-otp-for-bit-form' ); ?></p>
						<?php else : ?>
							<table class="wp-list-table widefat fixed striped">
								<thead>
									<tr>
										<th scope="col"><?php esc_html_e( 'Form', 'authyo-otp-for-bit-form' ); ?></th>
										<th scope="col" class="authyo-bf-col-narrow"><?php esc_html_e( 'OTP Verification', 'authyo-otp-for-bit-form' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $forms as $form ) : ?>
										<?php
										$form_id_int = (int) $form['form_id'];
										$form_label  = ! empty( $form['form_name'] ) ? (string) $form['form_name'] : '#' . $form_id_int;
										$is_enabled  = ! isset( $disabled_map[ $form_id_int ] ) || ! empty( $disabled_map[ $form_id_int ]['enabled'] );
										?>
										<tr>
											<td><?php echo esc_html( $form_label ); ?></td>
											<td>
												<label class="authyo-bf-toggle-switch">
													<input
														type="checkbox"
														class="authyo-bf-form-otp-toggle"
														data-form-id="<?php echo esc_attr( $form_id_int ); ?>"
														aria-label="<?php echo esc_attr( sprintf( /* translators: %s: form name */ __( 'OTP verification for %s', 'authyo-otp-for-bit-form' ), $form_label ) ); ?>"
														<?php checked( $is_enabled ); ?>
													/>
													<span class="authyo-bf-toggle-slider" aria-hidden="true"></span>
												</label>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
							<?php if ( $total_pages > 1 ) : ?>
								<div class="tablenav bottom">
									<div class="tablenav-pages">
										<?php
										echo wp_kses(
											paginate_links(
												array(
													'base' => self::tab_url( 'forms' ) . '&paged=%#%',
													'format' => '',
													'current' => $paged,
													'total' => $total_pages,
													'prev_text' => '&laquo;',
													'next_text' => '&raquo;',
												)
											),
											array(
												'a'    => array(
													'class' => true,
													'href' => true,
													'aria-current' => true,
												),
												'span' => array(
													'class'        => true,
													'aria-current' => true,
												),
											)
										);
										?>
									</div>
								</div>
							<?php endif; ?>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</div>
			<?php
		}

		/**
		 * How to Use tab: static setup walkthrough.
		 *
		 * @return void
		 */
		private function render_howto_tab() {
			$steps = array(
				array(
					'title' => __( 'Connect Authyo', 'authyo-otp-for-bit-form' ),
					'text'  => __( 'Save your Client ID and Client Secret from the Authyo dashboard.', 'authyo-otp-for-bit-form' ),
					'link'  => self::tab_url( 'general' ),
					'cta'   => __( 'Open General', 'authyo-otp-for-bit-form' ),
				),
				array(
					'title' => __( 'Pick channels', 'authyo-otp-for-bit-form' ),
					'text'  => __( 'Turn on Email, SMS, WhatsApp or Voice Call and adjust OTP length, expiry and resend limits.', 'authyo-otp-for-bit-form' ),
					'link'  => self::tab_url( 'methods' ),
					'cta'   => __( 'Open Verification Methods', 'authyo-otp-for-bit-form' ),
				),
				array(
					'title' => __( 'Build your form', 'authyo-otp-for-bit-form' ),
					'text'  => __( 'Add a native Email or Phone Number field in Bit Form. The Send OTP button appears on its own.', 'authyo-otp-for-bit-form' ),
					'link'  => '',
					'cta'   => '',
				),
				array(
					'title' => __( 'Choose forms', 'authyo-otp-for-bit-form' ),
					'text'  => __( 'Every matching form uses OTP by default. Switch it off for any form that doesn\'t need it.', 'authyo-otp-for-bit-form' ),
					'link'  => self::tab_url( 'forms' ),
					'cta'   => __( 'Open Forms', 'authyo-otp-for-bit-form' ),
				),
			);
			?>
			<div class="authyo-bf-tab-content active">
				<ol class="authyo-bf-steps">
					<?php foreach ( $steps as $index => $step ) : ?>
						<li class="authyo-bf-step">
							<span class="authyo-bf-step-num" aria-hidden="true"><?php echo esc_html( number_format_i18n( $index + 1 ) ); ?></span>
							<h3 class="authyo-bf-step-title"><?php echo esc_html( $step['title'] ); ?></h3>
							<p class="authyo-bf-step-text"><?php echo esc_html( $step['text'] ); ?></p>
							<?php if ( $step['link'] ) : ?>
								<a class="authyo-bf-step-link" href="<?php echo esc_url( $step['link'] ); ?>"><?php echo esc_html( $step['cta'] ); ?> <span aria-hidden="true">&rarr;</span></a>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>

				<div class="authyo-bf-tips">
					<div class="authyo-bf-tip">
						<span class="dashicons dashicons-lightbulb" aria-hidden="true"></span>
						<p>
							<strong><?php esc_html_e( 'Testing a form?', 'authyo-otp-for-bit-form' ); ?></strong>
							<?php esc_html_e( 'Switch it off on the Forms tab so no real OTPs are sent, then switch it back on to go live.', 'authyo-otp-for-bit-form' ); ?>
						</p>
					</div>
					<div class="authyo-bf-tip">
						<span class="dashicons dashicons-performance" aria-hidden="true"></span>
						<p>
							<strong><?php esc_html_e( 'Using a page cache?', 'authyo-otp-for-bit-form' ); ?></strong>
							<?php esc_html_e( 'OTP pages are excluded automatically. If you turn OTP on after a page was cached, clear the cache once.', 'authyo-otp-for-bit-form' ); ?>
						</p>
					</div>
				</div>
			</div>
			<?php
		}
	}

endif;
