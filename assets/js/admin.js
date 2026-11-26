/* Authyo OTP for Bit Form — admin settings screen. */
( function ( $ ) {
	'use strict';

	if ( typeof AUTHYO_BF_ADMIN === 'undefined' ) {
		return;
	}

	/**
	 * Show an error as a WordPress notice under the page title (announced to
	 * assistive technology through role="alert") instead of a blocking
	 * window.alert() dialog. Replaces any earlier message of its own.
	 *
	 * @param {string} message Already-translated text.
	 */
	function showError( message ) {
		var $wrap = $( '.authyo-bf-admin-wrap' );

		$wrap.find( '.authyo-bf-ajax-error' ).remove();

		var $notice = $( '<div class="notice notice-error inline authyo-bf-ajax-error" role="alert"></div>' )
			.append( $( '<p></p>' ).text( message ) );

		$wrap.find( 'h1' ).first().after( $notice );
	}

	$( function () {
		var $refreshBtn = $( '#authyo-bf-refresh-countries' );

		$refreshBtn.on( 'click', function () {
			var $btn = $( this );
			var originalText = $btn.text();

			$btn.prop( 'disabled', true ).text( AUTHYO_BF_ADMIN.i18n.refreshing );

			$.post( AUTHYO_BF_ADMIN.ajax_url, {
				action: 'authyo_bf_refresh_countries',
				nonce: AUTHYO_BF_ADMIN.nonce
			} )
				.done( function ( response ) {
					if ( response && response.success ) {
						window.location.reload();
					} else {
						showError( AUTHYO_BF_ADMIN.i18n.error );
						$btn.prop( 'disabled', false ).text( originalText );
					}
				} )
				.fail( function () {
					showError( AUTHYO_BF_ADMIN.i18n.error );
					$btn.prop( 'disabled', false ).text( originalText );
				} );
		} );

		// Country display-mode toggling: show/hide the single-country select
		// and the selected-countries checklist based on the chosen radio.
		var $modeRadios   = $( 'input[name$="[country_config][display_mode]"]' );
		var $singleRow    = $( '#authyo-bf-single-country-row' );
		var $selectedRow  = $( '#authyo-bf-selected-countries-row' );
		var $defaultRow   = $( '#authyo-bf-default-country-row' );

		function syncCountryRows() {
			var mode = $modeRadios.filter( ':checked' ).val();
			$singleRow.toggleClass( 'authyo-bf-is-hidden', mode !== 'single' );
			$selectedRow.toggleClass( 'authyo-bf-is-hidden', mode !== 'selected' );
			$defaultRow.toggleClass( 'authyo-bf-is-hidden', mode === 'single' );
		}

		if ( $modeRadios.length ) {
			$modeRadios.on( 'change', syncCountryRows );
			syncCountryRows();
		}

		// Selected-countries checklist: live search and a "Selected: N" counter.
		// A country hidden by the search keeps its tick and is still saved: it is only
		// hidden from view, never removed from the form.
		var $filter = $( '#authyo-bf-country-filter' );

		if ( $filter.length ) {
			var $labels = $( '.authyo-bf-country-grid .authyo-bf-country-checkbox-label' );
			var $status = $( '#authyo-bf-country-status' );
			var $empty  = $( '#authyo-bf-country-empty' );
			var i18n    = AUTHYO_BF_ADMIN.i18n;

			// Lower-cased name and ISO code of every country, worked out once.
			var index = $labels.map( function () {
				var $label = $( this );
				return { $el: $label, name: $.trim( $label.text() ).toLowerCase(), code: String( $label.find( 'input' ).val() || '' ).toLowerCase() };
			} ).get();

			function fill( template, a, b ) {
				return String( template ).replace( '%1$d', a ).replace( '%2$d', b ).replace( '%d', a );
			}

			function applyFilter() {
				var query = $.trim( $filter.val() ).toLowerCase();
				var shown = 0;

				index.forEach( function ( item ) {
					var match = ! query || -1 !== item.name.indexOf( query ) || item.code === query;
					item.$el.toggleClass( 'authyo-bf-is-hidden', ! match );
					if ( match ) {
						shown++;
					}
				} );

				var text = fill( i18n.selectedCount, $labels.find( 'input:checked' ).length );
				if ( query ) {
					text = fill( i18n.filterCount, shown, index.length ) + ' \u00b7 ' + text;
				}
				$status.text( text );
				$empty.toggleClass( 'authyo-bf-is-hidden', shown > 0 );
			}

			$filter.on( 'input search', applyFilter );

			// Enter in the search box must not submit the settings form.
			$filter.on( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
				}
			} );

			$( document ).on( 'change', '.authyo-bf-country-grid input[type="checkbox"]', applyFilter );
		}

		// API Credentials: remove the saved keys. Two steps (button, then an inline
		// "Yes, remove keys"), so it cannot happen by accident; Esc or Cancel backs out.
		var $removeStart = $( '#authyo-bf-remove-keys' );

		if ( $removeStart.length ) {
			var $removePanel = $( '#authyo-bf-remove-keys-confirm' );
			var $removeYes   = $( '#authyo-bf-remove-keys-yes' );
			var $removeNo    = $( '#authyo-bf-remove-keys-cancel' );

			var closeRemovePanel = function () {
				$removePanel.addClass( 'authyo-bf-is-hidden' );
				$removeStart.attr( 'aria-expanded', 'false' ).trigger( 'focus' );
			};

			$removeStart.on( 'click', function () {
				$removePanel.removeClass( 'authyo-bf-is-hidden' );
				$removeStart.attr( 'aria-expanded', 'true' );
				// Focus the safe choice first.
				$removeNo.trigger( 'focus' );
			} );

			$removeNo.on( 'click', closeRemovePanel );

			$removePanel.on( 'keydown', function ( event ) {
				if ( 'Escape' === event.key ) {
					event.preventDefault();
					closeRemovePanel();
				}
			} );

			$removeYes.on( 'click', function () {
				// One request at a time, whatever delivers the click.
				if ( $removeYes.prop( 'disabled' ) ) {
					return;
				}

				var fail = function () {
					showError( AUTHYO_BF_ADMIN.i18n.removeError );
					$removeYes.prop( 'disabled', false );
					$removeNo.prop( 'disabled', false );
				};

				// One request at a time.
				$removeYes.prop( 'disabled', true );
				$removeNo.prop( 'disabled', true );

				$.post( AUTHYO_BF_ADMIN.ajax_url, {
					action: 'authyo_bf_remove_credentials',
					nonce: AUTHYO_BF_ADMIN.nonce
				} )
					.done( function ( response ) {
						if ( response && response.success && response.data && response.data.redirect ) {
							window.location.href = response.data.redirect;
						} else {
							fail();
						}
					} )
					.fail( fail );
			} );
		}

		// (The wallet-low admin notice is dismissed through a nonce-protected
		// link handled in PHP, so it needs no script on other admin screens.)

		// Forms tab: per-form OTP on/off toggle switches.
		$( document ).on( 'change', '.authyo-bf-form-otp-toggle', function () {
			var $toggle = $( this );
			var formId  = $toggle.data( 'form-id' );
			var enabled = $toggle.prop( 'checked' );

			$toggle.prop( 'disabled', true );

			$.post( AUTHYO_BF_ADMIN.ajax_url, {
				action: 'authyo_bf_toggle_form_otp',
				nonce: AUTHYO_BF_ADMIN.nonce,
				form_id: formId,
				enabled: enabled ? 1 : 0
			} )
				.done( function ( response ) {
					if ( ! response || ! response.success ) {
						showError( AUTHYO_BF_ADMIN.i18n.error );
						$toggle.prop( 'checked', ! enabled );
					}
				} )
				.fail( function () {
					showError( AUTHYO_BF_ADMIN.i18n.error );
					$toggle.prop( 'checked', ! enabled );
				} )
				.always( function () {
					$toggle.prop( 'disabled', false );
				} );
		} );
	} );
} )( jQuery );
