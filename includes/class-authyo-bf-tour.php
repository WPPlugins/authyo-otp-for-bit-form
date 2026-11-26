<?php
/**
 * Guided setup tour and setup checklist for the Authyo OTP settings screen.
 *
 * The tour walks an administrator through connecting Authyo, choosing
 * channels and OTP options, and switching OTP on or off per form. It is made
 * of three small parts:
 *
 *  - the step list (steps()), written here so every string is translatable;
 *  - a per-user record of how far the tour got (user meta, one small array:
 *    status, current step, and whether the administrator marked "try it on your
 *    form" as done) saved through one nonce-protected AJAX action;
 *  - a checklist card (render_checklist()) whose items are worked out on the
 *    server from the saved settings, so it is always accurate.
 *
 * Nothing here contacts Authyo or any other service, and nothing is loaded on
 * any screen except this plugin's own settings page.
 *
 * @package Authyo_OTP_For_Bit_Form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Authyo_BF_Tour' ) ) :

	/**
	 * Tour state, step list, checklist and the assets that drive them.
	 */
	class Authyo_BF_Tour {

		/**
		 * User meta key holding the tour state of one administrator.
		 *
		 * @var string
		 */
		const META_KEY = 'authyo_bf_tour';

		/**
		 * Nonce action for the tour AJAX request.
		 *
		 * @var string
		 */
		const NONCE_ACTION = 'authyo_bf_tour';

		/**
		 * Tour statuses. "new" = never offered/started, "running" = in
		 * progress, "dismissed" = closed or skipped, "done" = finished.
		 *
		 * @var string[]
		 */
		const STATUSES = array( 'new', 'running', 'dismissed', 'done' );

		/**
		 * Settings tabs the tour may point at.
		 *
		 * @var string[]
		 */
		const TABS = array( 'general', 'methods', 'forms', 'howto' );

		/**
		 * Hook the assets and the AJAX action.
		 *
		 * Instantiated from authyo_bf_bootstrap(), only when Bit Form
		 * is active (the same condition as the settings screen itself).
		 */
		public function __construct() {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_action( 'wp_ajax_authyo_bf_tour_state', array( $this, 'ajax_save_state' ) );
		}

		// =====================================================================
		// URLS
		// =====================================================================

		/**
		 * URL of one settings tab.
		 *
		 * @param string $tab One of self::TABS.
		 * @return string
		 */
		public static function tab_url( $tab ) {
			return add_query_arg(
				array(
					'page' => Authyo_BF_Admin::PAGE_SLUG,
					'tab'  => in_array( $tab, self::TABS, true ) ? $tab : 'general',
				),
				admin_url( 'options-general.php' )
			);
		}

		// =====================================================================
		// STATE
		// =====================================================================

		/**
		 * The tour state of an administrator, always well-formed.
		 *
		 * @param int $user_id User ID; 0 = the current user.
		 * @return array { status: string, step: int, tried: bool }
		 */
		public static function get_state( $user_id = 0 ) {
			$user_id = $user_id ? (int) $user_id : get_current_user_id();
			$state   = array(
				'status' => 'new',
				'step'   => 0,
				'tried'  => false,
			);

			$raw = get_user_meta( $user_id, self::META_KEY, true );
			if ( ! is_array( $raw ) ) {
				return $state;
			}

			if ( isset( $raw['status'] ) && in_array( $raw['status'], self::STATUSES, true ) ) {
				$state['status'] = $raw['status'];
			}
			if ( isset( $raw['step'] ) ) {
				$state['step'] = max( 0, min( (int) $raw['step'], count( self::steps() ) - 1 ) );
			}
			$state['tried'] = ! empty( $raw['tried'] );

			return $state;
		}

		/**
		 * Store the tour state of an administrator.
		 *
		 * @param array $state Output of get_state().
		 * @param int   $user_id User ID; 0 = the current user.
		 * @return void
		 */
		public static function save_state( $state, $user_id = 0 ) {
			$user_id = $user_id ? (int) $user_id : get_current_user_id();

			update_user_meta(
				$user_id,
				self::META_KEY,
				array(
					'status' => $state['status'],
					'step'   => (int) $state['step'],
					'tried'  => ! empty( $state['tried'] ),
				)
			);
		}

		/**
		 * AJAX: save the tour state (status, current step, "tried" flag).
		 *
		 * Only administrators can call it, every value is validated against a
		 * fixed list or clamped, and "new" can never be set from the browser.
		 *
		 * @return void
		 */
		public function ajax_save_state() {
			check_ajax_referer( self::NONCE_ACTION, 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( __( 'Permission denied', 'authyo-otp-for-bit-form' ), 403 );
			}

			$state = self::get_state();

			if ( isset( $_POST['status'] ) ) {
				$status = sanitize_key( wp_unslash( $_POST['status'] ) );
				if ( ! in_array( $status, array( 'running', 'dismissed', 'done' ), true ) ) {
					wp_send_json_error( __( 'Invalid request.', 'authyo-otp-for-bit-form' ), 400 );
				}
				$state['status'] = $status;
			}

			if ( isset( $_POST['step'] ) ) {
				$state['step'] = min( absint( wp_unslash( $_POST['step'] ) ), count( self::steps() ) - 1 );
			}

			if ( isset( $_POST['tried'] ) ) {
				$state['tried'] = (bool) absint( wp_unslash( $_POST['tried'] ) );
			}

			self::save_state( $state );

			wp_send_json_success( $state );
		}

		// =====================================================================
		// STEPS
		// =====================================================================

		/**
		 * The tour, in order.
		 *
		 * Each step names the settings tab it lives on and the `data-tour`
		 * attribute of the element to highlight. A step whose element is not on
		 * the page is skipped by the script rather than shown pointing at
		 * nothing.
		 *
		 * @return array[] List of { id, tab, target, title, body }.
		 */
		public static function steps() {
			$has_keys = false !== authyo_bf_get_credentials();

			$keys_body = $has_keys
				? __( 'Your keys are already saved. Leave these fields blank to keep them, or type new values to replace them.', 'authyo-otp-for-bit-form' )
				: __( 'Paste your Client ID and Client Secret here, then click Save Changes. Your keys are stored encrypted.', 'authyo-otp-for-bit-form' );

			return array(
				array(
					'id'     => 'welcome',
					'tab'    => 'general',
					'target' => 'title',
					'title'  => __( 'Welcome', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'This short tour shows you how to connect Authyo and turn on OTP verification for your Bit Form forms. You can close it at any time.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'account',
					'tab'    => 'general',
					'target' => 'signup',
					'title'  => __( 'Create your Authyo account', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'You need a free Authyo account. Click this button to open the sign-up page in a new tab, then come back here.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'find-keys',
					'tab'    => 'general',
					'target' => 'screenshot',
					'title'  => __( 'Find your keys', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'In your Authyo dashboard, open your app. Your Client ID and Client Secret are shown there, as in this screenshot.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'add-keys',
					'tab'    => 'general',
					'target' => 'credentials',
					'title'  => __( 'Add your keys', 'authyo-otp-for-bit-form' ),
					'body'   => $keys_body,
				),
				array(
					'id'     => 'channels',
					'tab'    => 'methods',
					'target' => 'channels',
					'title'  => __( 'Choose your channels', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'Turn on the ways visitors can receive a code: Email, SMS, WhatsApp or Voice Call. Note: Voice Call currently works only on Indian phone numbers.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'defaults',
					'tab'    => 'methods',
					'target' => 'defaults',
					'title'  => __( 'OTP defaults', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'Set the code length, how long it stays valid, the wait before Resend, and the maximum number of resends.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'phone',
					'tab'    => 'methods',
					'target' => 'phone',
					'title'  => __( 'Phone OTP settings', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'Choose the primary phone method and the fallback timer. You can also let visitors choose their own method.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'skip',
					'tab'    => 'methods',
					'target' => 'skip',
					'title'  => __( 'Skip Verification', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'If you turn this on, visitors can skip OTP for that channel. Use it only when verification is optional.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'country',
					'tab'    => 'methods',
					'target' => 'country',
					'title'  => __( 'Country dropdown', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'Show all countries, only selected ones, or a single country. Pick a default country, and use Refresh to reload the list from Authyo.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'forms',
					'tab'    => 'forms',
					'target' => 'forms',
					'title'  => __( 'Per-form control', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'Every form with an Email or Phone field uses OTP by default. Switch it off here for any form that does not need it, for example while you are building or testing.', 'authyo-otp-for-bit-form' ),
				),
				array(
					'id'     => 'try-it',
					'tab'    => 'forms',
					'target' => 'forms',
					'title'  => __( 'Try it on your form', 'authyo-otp-for-bit-form' ),
					'body'   => __( 'You are all set. Now open the page where your form is shown, enter an email address or phone number, click Send OTP, enter the code you receive, and submit the form. If you use a caching plugin, clear its cache once.', 'authyo-otp-for-bit-form' ),
				),
			);
		}

		// =====================================================================
		// CHECKLIST
		// =====================================================================

		/**
		 * Whether at least one Bit Form form has an Email or Phone Number
		 * field and has OTP switched on.
		 *
		 * Looks at the 50 newest forms only (read-only, once per settings
		 * screen render) so a site with a very large number of forms is not
		 * slowed down.
		 *
		 * @return bool
		 */
		private static function has_otp_ready_form() {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check of another plugin's table; prepared.
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'bitforms_form' ) ) ) === $wpdb->prefix . 'bitforms_form';
			if ( ! $exists ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only list of another plugin's form ids; the table name is $wpdb->prefix plus a literal and there are no variable values.
			$form_ids = $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}bitforms_form WHERE status IS NULL OR status <> 2 ORDER BY id DESC LIMIT 50" );

			foreach ( $form_ids as $form_id ) {
				$fields = authyo_bf_get_bitform_form_fields( (int) $form_id );

				if ( is_array( $fields ) && ( $fields['email'] || $fields['phone'] ) && authyo_bf_is_form_otp_enabled( (int) $form_id ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * The setup checklist.
		 *
		 * Every "done" value is derived from saved data, except the last item,
		 * which the administrator confirms themselves (nothing on the server can
		 * know that a visitor has tried the form).
		 *
		 * @return array[] List of { id, label, hint, done, url, manual }.
		 */
		public static function checklist() {
			$raw      = get_option( 'authyo_bf_settings' );
			$has_keys = false !== authyo_bf_get_credentials();
			$channels = authyo_bf_get_enabled_channels();
			$email_on = ! empty( $channels['email'] );
			$phone_on = ! empty( $channels['sms'] ) || ! empty( $channels['whatsapp'] ) || ! empty( $channels['voicecall'] );
			$state    = self::get_state();

			$items = array(
				array(
					'id'     => 'connect',
					'label'  => __( 'Connect your Authyo account', 'authyo-otp-for-bit-form' ),
					'hint'   => __( 'Add your Client ID and Client Secret.', 'authyo-otp-for-bit-form' ),
					'done'   => $has_keys,
					'url'    => self::tab_url( 'general' ),
					'manual' => false,
				),
				array(
					'id'     => 'email',
					'label'  => __( 'Enable Email OTP', 'authyo-otp-for-bit-form' ),
					'hint'   => __( 'Turn on Email in Verification Methods.', 'authyo-otp-for-bit-form' ),
					'done'   => $email_on,
					'url'    => self::tab_url( 'methods' ),
					'manual' => false,
				),
				array(
					'id'     => 'phone',
					'label'  => __( 'Enable a phone method', 'authyo-otp-for-bit-form' ),
					'hint'   => __( 'Turn on SMS, WhatsApp or Voice Call.', 'authyo-otp-for-bit-form' ),
					'done'   => $phone_on,
					'url'    => self::tab_url( 'methods' ),
					'manual' => false,
				),
				array(
					'id'     => 'methods',
					'label'  => __( 'Review your verification methods', 'authyo-otp-for-bit-form' ),
					'hint'   => __( 'Pick your channels and OTP options, then save.', 'authyo-otp-for-bit-form' ),
					'done'   => is_array( $raw ) && isset( $raw['defaults'] ),
					'url'    => self::tab_url( 'methods' ),
					'manual' => false,
				),
				array(
					'id'     => 'form',
					'label'  => __( 'Use OTP on a form', 'authyo-otp-for-bit-form' ),
					'hint'   => __( 'Add an Email or Phone field to a form and keep OTP on.', 'authyo-otp-for-bit-form' ),
					'done'   => self::has_otp_ready_form(),
					'url'    => self::tab_url( 'forms' ),
					'manual' => false,
				),
			);

			// The country list only matters for phone fields, and it can only be
			// downloaded once credentials exist.
			if ( $has_keys && $phone_on ) {
				$items[] = array(
					'id'     => 'countries',
					'label'  => __( 'Load the country list', 'authyo-otp-for-bit-form' ),
					'hint'   => __( 'Needed for phone fields. Click Refresh in Verification Methods.', 'authyo-otp-for-bit-form' ),
					'done'   => count( authyo_bf_get_country_list( false ) ) > 0,
					'url'    => self::tab_url( 'methods' ),
					'manual' => false,
				);
			}

			$items[] = array(
				'id'     => 'tried',
				'label'  => __( 'Try it on your form page', 'authyo-otp-for-bit-form' ),
				'hint'   => __( 'Enter an email or phone on your form, send the OTP and submit.', 'authyo-otp-for-bit-form' ),
				'done'   => $state['tried'],
				'url'    => '',
				'manual' => true,
			);

			return $items;
		}

		/**
		 * Print the checklist card (General tab).
		 *
		 * @return void
		 */
		public static function render_checklist() {
			$items = self::checklist();
			$total = count( $items );
			$done  = count( array_filter( wp_list_pluck( $items, 'done' ) ) );
			?>
			<div class="authyo-bf-settings-card authyo-bf-checklist" id="authyo-bf-checklist" data-tour="checklist">
				<div class="authyo-bf-checklist-head">
					<h3><?php esc_html_e( 'Setup checklist', 'authyo-otp-for-bit-form' ); ?></h3>
					<div class="authyo-bf-checklist-summary">
						<span class="authyo-bf-checklist-steps" aria-hidden="true">
							<?php foreach ( $items as $item ) : ?>
								<span class="authyo-bf-checklist-seg<?php echo $item['done'] ? ' is-done' : ''; ?>" data-item="<?php echo esc_attr( $item['id'] ); ?>"></span>
							<?php endforeach; ?>
						</span>
						<span class="authyo-bf-checklist-count" id="authyo-bf-checklist-progress">
					<?php
					if ( $done === $total ) {
						esc_html_e( 'All steps done. You are all set.', 'authyo-otp-for-bit-form' );
					} else {
						echo esc_html(
							sprintf(
								/* translators: 1: number of finished steps, 2: total number of steps */
								__( '%1$d of %2$d steps done', 'authyo-otp-for-bit-form' ),
								$done,
								$total
							)
						);
					}
					?>
						</span>
					</div>
				</div>
				<ul class="authyo-bf-checklist-items">
					<?php foreach ( $items as $item ) : ?>
						<li class="authyo-bf-checklist-item<?php echo $item['done'] ? ' is-done' : ''; ?>" data-item="<?php echo esc_attr( $item['id'] ); ?>">
							<span class="dashicons <?php echo $item['done'] ? 'dashicons-yes-alt' : 'dashicons-marker'; ?>" aria-hidden="true"></span>
							<span class="authyo-bf-checklist-text">
								<strong>
									<span class="screen-reader-text authyo-bf-checklist-state"><?php echo $item['done'] ? esc_html__( 'Done:', 'authyo-otp-for-bit-form' ) : esc_html__( 'To do:', 'authyo-otp-for-bit-form' ); ?></span>
									<?php echo esc_html( $item['label'] ); ?>
								</strong>
								<span class="description"><?php echo esc_html( $item['hint'] ); ?></span>
							</span>
							<?php if ( $item['manual'] ) : ?>
								<button type="button" class="button button-small authyo-bf-checklist-action" data-authyo-tour-tried="<?php echo $item['done'] ? '1' : '0'; ?>">
									<?php echo $item['done'] ? esc_html__( 'Undo', 'authyo-otp-for-bit-form' ) : esc_html__( 'Mark as done', 'authyo-otp-for-bit-form' ); ?>
								</button>
							<?php elseif ( ! $item['done'] && $item['url'] ) : ?>
								<a class="button button-small authyo-bf-checklist-action" href="<?php echo esc_url( $item['url'] ); ?>"><?php esc_html_e( 'Open', 'authyo-otp-for-bit-form' ); ?></a>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php
		}

		// =====================================================================
		// CONTROLS (button + first-visit offer)
		// =====================================================================

		/**
		 * Print the "Take the tour" button and, until the administrator has
		 * started or closed it once, a small dismissible welcome card.
		 *
		 * The card is an offer, not a gate: it does not cover the page, and
		 * closing it (or "Maybe later") means it is not shown again. The button
		 * stays available at all times and always restarts the tour.
		 *
		 * @return void
		 */
		public static function render_controls() {
			$state = self::get_state();
			$label = ( 'running' === $state['status'] && $state['step'] > 0 )
				? __( 'Resume tour', 'authyo-otp-for-bit-form' )
				: __( 'Take the tour', 'authyo-otp-for-bit-form' );
			?>
			<div class="authyo-bf-tour-bar">
				<button type="button" class="button" id="authyo-bf-tour-start" data-tour="tour-button">
					<span class="dashicons dashicons-flag" aria-hidden="true"></span>
					<span class="authyo-bf-tour-start-label"><?php echo esc_html( $label ); ?></span>
				</button>
				<a class="button" id="authyo-bf-support-button" href="<?php echo esc_url( 'https://authyo.io/support/' ); ?>" target="_blank" rel="noopener noreferrer">
					<span class="dashicons dashicons-sos" aria-hidden="true"></span>
					<?php esc_html_e( 'Support', 'authyo-otp-for-bit-form' ); ?>
					<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'authyo-otp-for-bit-form' ); ?></span>
				</a>
			</div>
			<?php if ( 'new' === $state['status'] ) : ?>
				<div class="authyo-bf-tour-welcome" id="authyo-bf-tour-welcome" role="region" aria-labelledby="authyo-bf-tour-welcome-title">
					<button type="button" class="authyo-bf-tour-welcome-close" data-authyo-tour-action="later" aria-label="<?php esc_attr_e( 'Close', 'authyo-otp-for-bit-form' ); ?>">
						<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
					</button>
					<h2 id="authyo-bf-tour-welcome-title"><?php esc_html_e( 'Welcome to Authyo OTP', 'authyo-otp-for-bit-form' ); ?></h2>
					<p><?php esc_html_e( 'Take a quick 2-minute tour to set up OTP verification for your forms.', 'authyo-otp-for-bit-form' ); ?></p>
					<p class="authyo-bf-tour-welcome-actions">
						<button type="button" class="button button-primary" data-authyo-tour-action="start"><?php esc_html_e( 'Start tour', 'authyo-otp-for-bit-form' ); ?></button>
						<button type="button" class="button" data-authyo-tour-action="later"><?php esc_html_e( 'Maybe later', 'authyo-otp-for-bit-form' ); ?></button>
					</p>
				</div>
			<?php endif; ?>
			<?php
		}

		// =====================================================================
		// ASSETS
		// =====================================================================

		/**
		 * Load the tour script and stylesheet — on this plugin's settings
		 * screen only.
		 *
		 * @param string $hook Current admin page hook suffix.
		 * @return void
		 */
		public function enqueue_assets( $hook ) {
			if ( 'settings_page_' . Authyo_BF_Admin::PAGE_SLUG !== $hook || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection, whitelisted below.
			$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
			$tab = in_array( $tab, self::TABS, true ) ? $tab : 'general';

			wp_enqueue_style( 'authyo-bf-tour-css', AUTHYO_BF_URL . 'assets/css/tour.css', array(), AUTHYO_BF_VERSION );
			wp_enqueue_script( 'authyo-bf-tour-js', AUTHYO_BF_URL . 'assets/js/tour.js', array(), AUTHYO_BF_VERSION, true );

			$steps = array();
			foreach ( self::steps() as $step ) {
				$step['url'] = self::tab_url( $step['tab'] );
				$steps[]     = $step;
			}

			wp_localize_script(
				'authyo-bf-tour-js',
				'AUTHYO_BF_TOUR',
				array(
					'ajax_url'   => admin_url( 'admin-ajax.php' ),
					'nonce'      => wp_create_nonce( self::NONCE_ACTION ),
					'currentTab' => $tab,
					'state'      => self::get_state(),
					'steps'      => $steps,
					'i18n'       => array(
						'dialogLabel' => __( 'Setup tour', 'authyo-otp-for-bit-form' ),
						'next'        => __( 'Next', 'authyo-otp-for-bit-form' ),
						'back'        => __( 'Back', 'authyo-otp-for-bit-form' ),
						'finish'      => __( 'Finish', 'authyo-otp-for-bit-form' ),
						'skip'        => __( 'Skip tour', 'authyo-otp-for-bit-form' ),
						'close'       => __( 'Close tour', 'authyo-otp-for-bit-form' ),
						/* translators: 1: current step number, 2: total number of steps */
						'stepOf'      => __( 'Step %1$d of %2$d', 'authyo-otp-for-bit-form' ),
						'takeTour'    => __( 'Take the tour', 'authyo-otp-for-bit-form' ),
						'markDone'    => __( 'Mark as done', 'authyo-otp-for-bit-form' ),
						'undo'        => __( 'Undo', 'authyo-otp-for-bit-form' ),
						'done'        => __( 'Done:', 'authyo-otp-for-bit-form' ),
						'todo'        => __( 'To do:', 'authyo-otp-for-bit-form' ),
						/* translators: 1: number of finished steps, 2: total number of steps */
						'progress'    => __( '%1$d of %2$d steps done', 'authyo-otp-for-bit-form' ),
						'allDone'     => __( 'All steps done. You are all set.', 'authyo-otp-for-bit-form' ),
					),
				)
			);
		}
	}

endif;
