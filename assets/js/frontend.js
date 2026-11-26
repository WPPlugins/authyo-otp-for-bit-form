/**
 * Authyo OTP for Bit Form — frontend field detection & OTP UI injection.
 *
 * UX flow: the OTP panel is hidden until the field holds a valid value,
 * then slides in; Send OTP shows a spinner state; on success the panel is
 * replaced by a single success banner with a Change link; a resend cooldown
 * timer and (for phone, when enabled) a method-selector grid and
 * post-timeout fallback-channel links are included; ARIA roles/live-regions
 * and focus management keep the panel usable with a keyboard and a screen
 * reader.
 *
 * Bit Form renders each form as:
 *   <form id="form-{contentId}" class="... _frm-b{formId} bf-form">
 *     <div class="btcd-fld-itm {fieldKey}">
 *       ... <input class="{fieldKey}-fld ..." type="email"> (Email field)
 *       ... <input class="{fieldKey}-phone-number-input ..." type="tel">
 *           <input class="{fieldKey}-phone-hidden-input d-none" name="...">
 *           (Phone Number field: Bit Form's own widget formats the visible
 *           tel input and writes the submitted value into the hidden one)
 *     </div>
 *   </form>
 * Which field keys of each form are Email / Phone Number fields is
 * localized by the server from the form's stored definition
 * (window.AUTHYO_BF_FORM_FIELDS[formId] = { fieldKey: 'email'|'phone' }).
 *
 * This script finds every such Email / Phone input on a page whose matching
 * channel is enabled site-wide, injects the OTP panel immediately after it,
 * and blocks submission of that form until every OTP-enabled field present
 * is verified (or skipped, where allowed). "Blocks submission" covers two
 * paths: Bit Form's Submit button is a native submit that fires a 'submit'
 * event on the <form> (Bit Form's own handler then fetch()es
 * bitforms_submit_form), and a multi-step form's ".next-step-btn" — see the
 * Submit gate section below.
 *
 * Phone fields: Bit Form's Phone Number field already carries its own
 * country dropdown. To keep this plugin's own country selector (with the
 * admin's display-mode / default-country settings), Bit Form's dropdown is
 * hidden and every selection made in ours is pushed into Bit Form's widget
 * (setSelectedCountryItem()), so the number Bit Form submits always carries
 * the dial code the OTP was sent to.
 *
 * The hidden token/verified-flag <input> elements this script injects next
 * to each field are for the client-side submit gate ONLY and deliberately
 * carry no `name`: Bit Form submits the whole <form> as FormData and would
 * otherwise store them as entry meta. The authoritative, server-side gate
 * (includes/class-authyo-bf-submission-gate.php) re-derives verification
 * state independently from the visitor's identity + form id + channel — see
 * authyo_bf_visitor_session_key() in includes/helpers.php.
 */
( function ( start ) {
	'use strict';

	// Boot loader. Optimisation plugins (delay/defer/combine JS) on live
	// sites can run this file before — or twice, or long after — the inline
	// script that defines AUTHYO_BF. Wait for the config instead of silently
	// giving up, and never start twice.
	var tries = 0;
	( function attempt() {
		if ( window.__authyoBfStarted ) {
			return;
		}
		if ( typeof window.AUTHYO_BF !== 'undefined' && window.AUTHYO_BF ) {
			window.__authyoBfStarted = true;
			start( window.AUTHYO_BF );
			return;
		}
		if ( ++tries < 100 ) {
			setTimeout( attempt, 100 ); // Up to ~10s.
		}
	} )();
} )( function ( CFG ) {
	'use strict';

	// -------------------------------------------------------------------
	// Self-contained styling: make sure our stylesheet really applies.
	//
	// "Remove unused CSS" features (WP Rocket RUCSS, LiteSpeed UCSS, …)
	// scan the server HTML, where none of this widget's elements exist yet
	// (they are built by this script), and strip every rule — or drop the
	// file. A probe element tells us whether the rules arrived; if not, the
	// original file is loaded straight from the plugin.
	// -------------------------------------------------------------------
	( function ensureStyles() {
		if ( ! CFG.cssUrl || ! document.body ) {
			return;
		}
		var probe = document.createElement( 'div' );
		probe.className = 'authyo-bf-css-probe';
		probe.setAttribute( 'aria-hidden', 'true' );
		document.body.appendChild( probe );
		var ok = '7357' === String( window.getComputedStyle( probe ).zIndex );
		probe.parentNode.removeChild( probe );
		if ( ok || document.getElementById( 'authyo-bf-frontend-css-fallback' ) ) {
			return;
		}
		var link = document.createElement( 'link' );
		link.id = 'authyo-bf-frontend-css-fallback';
		link.rel = 'stylesheet';
		link.href = CFG.cssUrl;
		link.setAttribute( 'data-no-optimize', '1' );
		( document.head || document.body ).appendChild( link );
	} )();

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	// Show/hide through a CSS class (rule lives in frontend.css) rather than
	// writing element.style, so no inline style is ever set for visibility.
	var HIDDEN_CLASS = 'authyo-bf-is-hidden';

	function setHidden( el, hidden ) {
		if ( ! el ) {
			return;
		}
		if ( hidden ) {
			el.classList.add( HIDDEN_CLASS );
		} else {
			el.classList.remove( HIDDEN_CLASS );
		}
	}

	function isHidden( el ) {
		return !! el && el.classList.contains( HIDDEN_CLASS );
	}

	// Measured values (the country list's position) cannot be a fixed class,
	// and are NOT written to element.style / a style="" attribute either.
	// Each such element gets its own class and one rule in a constructed
	// stylesheet (CSSOM), updated in place. Older browsers without
	// constructable stylesheets fall back to this plugin's own enqueued CSS.
	var dynSheet = null;
	var dynCount = 0;

	function dynamicSheet() {
		if ( dynSheet ) {
			return dynSheet;
		}
		try {
			if ( 'adoptedStyleSheets' in document && 'function' === typeof window.CSSStyleSheet ) {
				var created = new window.CSSStyleSheet();
				document.adoptedStyleSheets = Array.prototype.slice.call( document.adoptedStyleSheets ).concat( [ created ] );
				dynSheet = created;
				return dynSheet;
			}
		} catch ( e ) { /* fall through to the enqueued stylesheet */ }
		var link = document.getElementById( 'authyo-bf-frontend-css-css' ) || document.getElementById( 'authyo-bf-frontend-css-fallback' );
		try {
			if ( link && link.sheet && link.sheet.cssRules ) {
				dynSheet = link.sheet;
			}
		} catch ( e2 ) { /* cross-origin stylesheet: not accessible */ }
		return dynSheet;
	}

	/**
	 * Set CSS properties for an element through its own stylesheet rule.
	 * A null or '' value removes that property.
	 */
	function setDynamicStyles( el, props ) {
		var sheet = dynamicSheet();
		if ( ! el || ! sheet ) {
			return;
		}
		var rule = el.authyoBfRule;
		if ( ! rule ) {
			var cls = 'authyo-bf-dyn-' + ( ++dynCount );
			try {
				rule = sheet.cssRules[ sheet.insertRule( 'html body .' + cls + ' {}', sheet.cssRules.length ) ];
			} catch ( e ) {
				return;
			}
			el.classList.add( cls );
			el.authyoBfRule = rule;
		}
		Object.keys( props ).forEach( function ( name ) {
			var value = props[ name ];
			if ( null === value || '' === value ) {
				rule.style.removeProperty( name );
			} else {
				rule.style.setProperty( name, String( value ), 'important' );
			}
		} );
	}

	function channelEnabled( key ) {
		return !! ( CFG.channels && CFG.channels[ key ] );
	}

	function isFormDisabled( formId ) {
		return !! ( CFG.disabledForms && CFG.disabledForms.indexOf( String( formId ) ) !== -1 );
	}

	function emailValid( value ) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( value );
	}

	function phoneDigitsValid( value ) {
		return String( value || '' ).trim().length >= 6;
	}

	function isInputValid( channelType, value ) {
		return channelType === 'email' ? emailValid( value ) : phoneDigitsValid( value );
	}

	function randomToken() {
		if ( window.crypto && window.crypto.getRandomValues ) {
			var arr = new Uint8Array( 16 );
			window.crypto.getRandomValues( arr );
			return Array.prototype.map.call( arr, function ( b ) {
				return b.toString( 16 ).padStart( 2, '0' );
			} ).join( '' );
		}
		return 'tok' + Date.now() + Math.random().toString( 16 ).slice( 2 );
	}

	// Persist the session token across same-tab reloads (an OTP sent before a
	// reload can still be verified afterwards). Cleared naturally when the
	// tab closes.
	var SESSION_TOKEN = ( function () {
		var key = 'authyo_bf_session_token';
		try {
			var stored = sessionStorage.getItem( key );
			if ( stored ) {
				return stored;
			}
		} catch ( e ) { /* private browsing / quota — fall through */ }

		var fresh = randomToken();
		try { sessionStorage.setItem( key, fresh ); } catch ( e ) { /* ignore */ }
		return fresh;
	}() );

	// -------------------------------------------------------------------
	// REST helpers
	// -------------------------------------------------------------------

	var currentNonce = CFG.rest_nonce;

	function refreshNonce() {
		return fetch( CFG.ajax_url + '?action=authyo_bf_refresh_nonce', { credentials: 'same-origin' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) {
				if ( json && json.success && json.data && json.data.nonce ) {
					currentNonce = json.data.nonce;
				}
				return currentNonce;
			} )
			.catch( function () { return currentNonce; } );
	}

	function apiPostOnce( endpoint, body ) {
		return fetch( CFG.rest_root + '/' + endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': currentNonce
			},
			body: JSON.stringify( body )
		} ).then( function ( response ) {
			return response.json().then( function ( json ) {
				return { ok: response.ok, status: response.status, data: json };
			} );
		} );
	}

	/**
	 * Whether a REST response means "your nonce is stale", as opposed to
	 * one of this plugin's own 403s (form not OTP-enabled, channel off,
	 * ...), which no fresh nonce would change. WordPress core answers a
	 * bad X-WP-Nonce header with rest_cookie_invalid_nonce, and a
	 * permission_callback failure with rest_forbidden.
	 */
	function isNonceError( result ) {
		if ( result.status !== 401 && result.status !== 403 ) {
			return false;
		}
		var code = result.data && result.data.code;
		return code === 'rest_cookie_invalid_nonce' || code === 'rest_forbidden';
	}

	function apiPost( endpoint, body ) {
		return apiPostOnce( endpoint, body ).then( function ( result ) {
			if ( isNonceError( result ) ) {
				return refreshNonce().then( function () {
					return apiPostOnce( endpoint, body );
				} );
			}
			return result;
		} );
	}

	// -------------------------------------------------------------------
	// Country dropdown (phone fields only)
	//
	// A searchable country list that wraps the phone input, writes the
	// selected dial code into a hidden input, and shows the code as a prefix
	// label. This plugin has no server-side hand in the field's markup — Bit
	// Form renders the phone field itself, so the wrapper is built
	// client-side around the existing input.
	// -------------------------------------------------------------------

	var COUNTRIES = CFG.countries || [];

	function countryCodeOf( c ) {
		return c.countryCode || c.dial_code || c.code || '';
	}

	function countryIsoOf( c ) {
		return c.countryIso || c.iso || c.code || '';
	}

	/**
	 * Dial code formatted for display, e.g. "+91" (API may send "91" or "+91").
	 *
	 * @param {Object} c Country.
	 * @return {string}
	 */
	function countryDialLabel( c ) {
		var digits = String( countryCodeOf( c ) ).replace( /[^0-9]/g, '' );
		return digits ? '+' + digits : '';
	}

	/**
	 * Emoji flag for a two-letter ISO code ("IN" -> 🇮🇳). Returns '' for
	 * anything that is not two A-Z letters. Platforms without flag emoji
	 * (e.g. Windows) render the two regional-indicator letters instead.
	 *
	 * @param {string} iso ISO 3166-1 alpha-2 code.
	 * @return {string}
	 */
	function isoToFlag( iso ) {
		var s = String( iso || '' ).toUpperCase();
		if ( ! /^[A-Z]{2}$/.test( s ) || ! String.fromCodePoint ) {
			return '';
		}
		return String.fromCodePoint( 0x1F1E6 + s.charCodeAt( 0 ) - 65, 0x1F1E6 + s.charCodeAt( 1 ) - 65 );
	}

	/**
	 * Label shown in the closed selector, e.g. "India (+91)".
	 *
	 * @param {Object} c Country.
	 * @return {string}
	 */
	function countrySelectedLabel( c ) {
		var dial = countryDialLabel( c );
		var name = c.name || '';
		return dial ? name + ' (' + dial + ')' : name;
	}

	/**
	 * Move the keyboard highlight to one option and expose it to assistive
	 * tech through aria-activedescendant on the combobox input.
	 *
	 * @param {HTMLElement}      listEl List container.
	 * @param {HTMLInputElement} search Combobox input that owns the list.
	 * @param {HTMLElement|null} item   Option to highlight (null clears).
	 */
	function highlightCountryItem( listEl, search, item ) {
		var current = listEl.querySelector( '.authyo-bf-highlighted' );
		if ( current ) {
			current.classList.remove( 'authyo-bf-highlighted' );
		}
		if ( item ) {
			item.classList.add( 'authyo-bf-highlighted' );
			search.setAttribute( 'aria-activedescendant', item.id );
		} else {
			search.removeAttribute( 'aria-activedescendant' );
		}
	}

	/**
	 * Render the filtered country list into the dropdown panel.
	 *
	 * @param {HTMLElement}      listEl       List container (must have an id).
	 * @param {HTMLInputElement} search       Combobox input that owns the list.
	 * @param {string}           filter       Search string.
	 * @param {string}           selectedName Currently selected country's name, for aria-selected.
	 */
	function populateCountryList( listEl, search, filter, selectedName ) {
		if ( ! COUNTRIES.length ) {
			return;
		}
		var filterLower = ( filter || '' ).toLowerCase().trim();
		var filterDigits = filterLower.replace( /[^0-9]/g, '' );
		var filtered = filterLower
			? COUNTRIES.filter( function ( c ) {
				if ( ( c.name || '' ).toLowerCase().indexOf( filterLower ) !== -1 ) {
					return true;
				}
				// Also match by dial code ("91", "+91").
				return !! filterDigits && countryDialLabel( c ).indexOf( filterDigits ) === 1;
			} )
			: COUNTRIES;

		listEl.innerHTML = '';
		search.removeAttribute( 'aria-activedescendant' );

		if ( ! filtered.length ) {
			var none = document.createElement( 'div' );
			none.className = 'authyo-bf-country-item authyo-bf-no-results';
			none.setAttribute( 'role', 'presentation' );
			none.textContent = CFG.i18n.noCountries || '';
			listEl.appendChild( none );
			return;
		}

		var toHighlight = null;
		filtered.forEach( function ( c, index ) {
			var item = document.createElement( 'div' );
			item.className = 'authyo-bf-country-item';
			item.id = listEl.id + '-opt-' + index;
			item.setAttribute( 'role', 'option' );
			item.dataset.code = countryCodeOf( c );
			item.dataset.iso = countryIsoOf( c );
			item.dataset.name = c.name || '';

			var isSelected = !! ( selectedName && c.name === selectedName );
			item.setAttribute( 'aria-selected', isSelected ? 'true' : 'false' );
			if ( isSelected ) {
				toHighlight = item;
			}

			var iso = document.createElement( 'span' );
			iso.className = 'authyo-bf-country-flag';
			iso.setAttribute( 'aria-hidden', 'true' );
			iso.textContent = isoToFlag( countryIsoOf( c ) ) || countryIsoOf( c );

			var name = document.createElement( 'span' );
			name.className = 'authyo-bf-country-name';
			name.textContent = c.name || '';

			var dial = document.createElement( 'span' );
			dial.className = 'authyo-bf-country-dial';
			dial.textContent = countryDialLabel( c );

			item.appendChild( iso );
			item.appendChild( name );
			item.appendChild( dial );
			listEl.appendChild( item );
		} );

		if ( ! toHighlight ) {
			toHighlight = listEl.firstElementChild;
		}
		highlightCountryItem( listEl, search, toHighlight );
	}

	/**
	 * Build the country-selector wrapper around a phone <input>, wiring open/
	 * close, search, keyboard navigation, and selection. Returns a small API
	 * used by initField() to read/set the current selection.
	 *
	 * @param {HTMLInputElement} input    Phone <input> to wrap.
	 * @param {Function}         onSelect Optional. Called with the chosen
	 *                                    country before the input is notified
	 *                                    (used to sync Bit Form's own widget).
	 * @return {Object} { getDialCode, setDefault }
	 */
	function buildCountrySelector( input, onSelect ) {
		var wrapper = document.createElement( 'div' );
		wrapper.className = 'authyo-bf-phone-wrapper';
		input.parentNode.insertBefore( wrapper, input );

		var selectorContainer = document.createElement( 'div' );
		selectorContainer.className = 'authyo-bf-country-selector-container';

		var dropdownWrap = document.createElement( 'div' );
		dropdownWrap.className = 'authyo-bf-country-dropdown-wrapper';

		// Stable per-field ids so the combobox can reference its listbox
		// (aria-controls) and the highlighted option (aria-activedescendant).
		var listId = 'authyo-bf-countries-' + ( input.id || Math.random().toString( 36 ).slice( 2, 8 ) ).replace( /[^A-Za-z0-9_-]/g, '' );

		var search = document.createElement( 'input' );
		search.type = 'text';
		search.className = 'authyo-bf-country-search';
		// Chrome ignores autocomplete="off" and, seeing "country" in the
		// label, pops its address autofill over our list. An unrecognised
		// token switches browser autofill off for this box.
		search.setAttribute( 'autocomplete', 'authyo-country-search' );
		search.setAttribute( 'autocorrect', 'off' );
		search.setAttribute( 'autocapitalize', 'off' );
		search.spellcheck = false;
		search.placeholder = CFG.i18n.selectCountry || '';
		search.setAttribute( 'role', 'combobox' );
		search.setAttribute( 'aria-label', CFG.i18n.selectCountry || '' );
		search.setAttribute( 'aria-haspopup', 'listbox' );
		search.setAttribute( 'aria-autocomplete', 'list' );
		search.setAttribute( 'aria-controls', listId );
		search.setAttribute( 'aria-expanded', 'false' );

		var arrow = document.createElement( 'span' );
		arrow.className = 'authyo-bf-dropdown-arrow';
		arrow.setAttribute( 'aria-hidden', 'true' );
		arrow.textContent = '▼';

		var list = document.createElement( 'div' );
		list.className = 'authyo-bf-country-list';
		list.id = listId;
		list.setAttribute( 'role', 'listbox' );
		list.setAttribute( 'aria-label', CFG.i18n.selectCountry || '' );
		setHidden( list, true );

		dropdownWrap.appendChild( search );
		dropdownWrap.appendChild( arrow );

		// The list lives on <body>, not inside the field: Bit Form's phone
		// wrapper is a 40px box with overflow:hidden, which clipped an
		// in-field dropdown to nothing. Positioned (fixed) under the
		// selector by positionList() each time it opens.
		document.body.appendChild( list );

		// Keep focus on the search box while the visitor clicks/taps/scrolls
		// the list, so its blur handler doesn't close the list mid-click.
		list.addEventListener( 'mousedown', function ( e ) {
			e.preventDefault();
		} );

		var hiddenCode = document.createElement( 'input' );
		hiddenCode.type = 'hidden';
		hiddenCode.className = 'authyo-bf-selected-country-code';

		selectorContainer.appendChild( dropdownWrap );
		selectorContainer.appendChild( hiddenCode );

		wrapper.appendChild( selectorContainer );
		wrapper.appendChild( input );

		var selectedName = '';
		var selectedLabel = '';

		/**
		 * Place the (fixed, body-level) list under the selector — or above
		 * it when there isn't room below — kept inside the viewport. Wider
		 * than the 170px selector so names + codes stay readable, but never
		 * wider than the screen (mobile).
		 */
		function positionList() {
			var rect = dropdownWrap.getBoundingClientRect();
			var vw = document.documentElement.clientWidth || window.innerWidth;
			var vh = window.innerHeight;
			var gap = 4;
			var margin = 8;

			var width = Math.min( Math.max( rect.width, 280 ), vw - margin * 2 );
			var left = Math.min( Math.max( rect.left, margin ), vw - width - margin );

			var below = vh - rect.bottom - gap - margin;
			var above = rect.top - gap - margin;
			var openUp = below < 160 && above > below;
			var maxH = Math.max( 120, Math.min( 300, openUp ? above : below ) );

			setDynamicStyles(
				list,
				{
					'left': left + 'px',
					'width': width + 'px',
					'max-height': maxH + 'px',
					'top': openUp ? 'auto' : ( rect.bottom + gap ) + 'px',
					'bottom': openUp ? ( vh - rect.top + gap ) + 'px' : 'auto'
				}
			);
		}

		function onViewportChange() {
			if ( isHidden( list ) ) {
				return;
			}
			// Selector scrolled out of view or hidden: close rather than
			// leave a list floating over unrelated content.
			var rect = dropdownWrap.getBoundingClientRect();
			if ( ! rect.width || rect.bottom < 0 || rect.top > window.innerHeight ) {
				closeList();
				return;
			}
			positionList();
		}

		function showList() {
			positionList();
			setHidden( list, false );
			search.setAttribute( 'aria-expanded', 'true' );
			window.addEventListener( 'scroll', onViewportChange, true );
			window.addEventListener( 'resize', onViewportChange );
		}

		function hideList() {
			setHidden( list, true );
			search.setAttribute( 'aria-expanded', 'false' );
			search.removeAttribute( 'aria-activedescendant' );
			window.removeEventListener( 'scroll', onViewportChange, true );
			window.removeEventListener( 'resize', onViewportChange );
		}

		function selectCountry( country ) {
			var code = countryCodeOf( country );
			selectedName = country.name || '';
			selectedLabel = countrySelectedLabel( country );
			search.value = selectedLabel;
			search.placeholder = selectedLabel;
			search.title = selectedLabel;
			hiddenCode.value = code;
			hideList();
			if ( typeof onSelect === 'function' ) {
				onSelect( country );
			}
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}

		function openList() {
			if ( search.readOnly ) {
				return; // Single-country mode: nothing to choose.
			}
			if ( ! isHidden( list ) ) {
				return; // Already open (focus + click both fire on a tap).
			}
			if ( selectedName ) {
				search.value = '';
				search.placeholder = CFG.i18n.searchCountry || '';
			}
			populateCountryList( list, search, '', selectedName );
			showList();
			var current = list.querySelector( '.authyo-bf-highlighted' );
			if ( current ) {
				current.scrollIntoView( { block: 'nearest' } );
			}
		}

		function closeList() {
			hideList();
			if ( selectedName ) {
				search.value = selectedLabel;
				search.placeholder = selectedLabel;
			}
		}

		search.addEventListener( 'focus', openList );
		search.addEventListener( 'click', openList );
		search.addEventListener( 'blur', function () {
			setTimeout( function () {
				if ( document.activeElement !== search ) {
					closeList();
				}
			}, 150 );
		} );
		search.addEventListener( 'input', function () {
			populateCountryList( list, search, search.value, selectedName );
			if ( isHidden( list ) ) {
				showList();
			}
		} );
		search.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && ! isHidden( list ) ) {
				e.preventDefault();
				closeList();
				return;
			}

			if ( isHidden( list ) ) {
				if ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) {
					e.preventDefault();
					openList();
				}
				return;
			}

			var items = Array.prototype.filter.call(
				list.querySelectorAll( '.authyo-bf-country-item' ),
				function ( el ) { return ! el.classList.contains( 'authyo-bf-no-results' ); }
			);
			if ( ! items.length ) {
				return;
			}

			var current = list.querySelector( '.authyo-bf-highlighted' );
			var idx = current ? items.indexOf( current ) : -1;
			var next = null;

			if ( 'ArrowDown' === e.key ) {
				e.preventDefault();
				next = items[ idx + 1 ] || items[ 0 ];
			} else if ( 'ArrowUp' === e.key ) {
				e.preventDefault();
				next = idx > 0 ? items[ idx - 1 ] : items[ items.length - 1 ];
			} else if ( 'Home' === e.key ) {
				e.preventDefault();
				next = items[ 0 ];
			} else if ( 'End' === e.key ) {
				e.preventDefault();
				next = items[ items.length - 1 ];
			} else if ( 'Enter' === e.key ) {
				e.preventDefault();
				( current || items[ 0 ] ).click();
				return;
			}

			if ( next ) {
				highlightCountryItem( list, search, next );
				next.scrollIntoView( { block: 'nearest' } );
			}
		} );

		list.addEventListener( 'click', function ( e ) {
			var item = e.target.closest ? e.target.closest( '.authyo-bf-country-item:not(.authyo-bf-no-results)' ) : null;
			if ( ! item ) {
				return;
			}
			selectCountry( { name: item.dataset.name, countryCode: item.dataset.code, countryIso: item.dataset.iso } );
		} );

		return {
			wrapper: wrapper,
			getDialCode: function () {
				return hiddenCode.value;
			},
			setDefault: function () {
				// The server already applies country_config's display_mode
				// filtering to COUNTRIES (authyo_bf_get_filtered_countries())
				// — in 'single' mode that list is pre-narrowed to exactly the
				// one configured country, so a 1-item list here reliably means
				// single-country mode without needing to duplicate the ISO
				// match server already did.
				var config = CFG.countryConfig || {};
				if ( 'single' === config.displayMode && 1 === COUNTRIES.length ) {
					selectCountry( COUNTRIES[ 0 ] );
					setHidden( arrow, true );
					search.readOnly = true;
					return;
				}

				if ( ! COUNTRIES.length ) {
					return;
				}

				// Admin-configured default (e.g. India for a mostly-Indian
				// audience) — pre-selected but still editable by the visitor.
				// Falls back to the first country in the list if the default
				// isn't present in the (possibly admin-restricted) list.
				if ( config.defaultCountry ) {
					var wanted = String( config.defaultCountry ).toUpperCase();
					var match = null;
					for ( var i = 0; i < COUNTRIES.length; i++ ) {
						if ( countryIsoOf( COUNTRIES[ i ] ).toUpperCase() === wanted ) {
							match = COUNTRIES[ i ];
							break;
						}
					}
					if ( match ) {
						selectCountry( match );
						return;
					}
				}

				selectCountry( COUNTRIES[ 0 ] );
			}
		};
	}

	// -------------------------------------------------------------------
	// Panel markup
	// -------------------------------------------------------------------

	function methodLabel( method ) {
		if ( method === 'whatsapp' ) { return CFG.i18n.labelWhatsapp; }
		if ( method === 'voicecall' ) { return CFG.i18n.labelVoice; }
		if ( method === 'email' ) { return CFG.i18n.labelEmail; }
		return CFG.i18n.labelSms;
	}

	/**
	 * Build the OTP panel DOM for one field: a container with a "send" step
	 * and a "verify" step, plus a message region and hidden state inputs.
	 */
	function buildPanel( channelType, uniqueId ) {
		var enabledMethods = [];
		var showSelector = false;
		var primaryMethod = CFG.config.primary_phone_method || 'sms';

		if ( CFG.config.allow_visitor_method_choice && channelType === 'phone' ) {
			if ( channelEnabled( 'sms' ) ) { enabledMethods.push( 'sms' ); }
			if ( channelEnabled( 'whatsapp' ) ) { enabledMethods.push( 'whatsapp' ); }
			if ( channelEnabled( 'voicecall' ) ) { enabledMethods.push( 'voicecall' ); }
			showSelector = enabledMethods.length > 1;
		}

		var canSkip = !! ( CFG.skip && CFG.skip[ channelType ] );

		var container = document.createElement( 'div' );
		container.className = 'authyo-bf-panel';
		container.id = uniqueId;
		container.setAttribute( 'role', 'region' );
		container.setAttribute( 'aria-label', channelType === 'email' ? CFG.i18n.regionEmail : CFG.i18n.regionPhone );
		container.dataset.channelType = channelType;
		container.dataset.primaryMethod = primaryMethod;

		var stepSend = document.createElement( 'div' );
		stepSend.className = 'authyo-bf-step-send';

		var methodSelector = null;
		if ( showSelector ) {
			methodSelector = document.createElement( 'div' );
			methodSelector.className = 'authyo-bf-method-selector';

			var msg = document.createElement( 'p' );
			msg.className = 'authyo-bf-method-selector-message';
			msg.textContent = CFG.i18n.chooseMethod;
			methodSelector.appendChild( msg );

			var btnRow = document.createElement( 'div' );
			btnRow.className = 'authyo-bf-method-selector-buttons';

			enabledMethods.forEach( function ( method ) {
				var btn = document.createElement( 'button' );
				btn.type = 'button';
				btn.className = 'authyo-bf-method-btn';
				btn.dataset.method = method;
				btn.textContent = methodLabel( method );
				btnRow.appendChild( btn );
			} );

			if ( canSkip ) {
				var skipBtn = document.createElement( 'button' );
				skipBtn.type = 'button';
				skipBtn.className = 'authyo-bf-method-btn authyo-bf-skip-btn';
				skipBtn.dataset.skip = '1';
				skipBtn.textContent = CFG.i18n.skipBtn;
				btnRow.appendChild( skipBtn );
			}

			methodSelector.appendChild( btnRow );
			stepSend.appendChild( methodSelector );
		}

		var sendBtn = document.createElement( 'button' );
		sendBtn.type = 'button';
		sendBtn.className = 'authyo-bf-btn authyo-bf-send-btn';
		sendBtn.dataset.method = channelType === 'email' ? 'email' : primaryMethod;
		if ( showSelector ) {
			setHidden( sendBtn, true );
		}
		sendBtn.textContent = defaultSendLabel( channelType, primaryMethod );
		stepSend.appendChild( sendBtn );

		var standaloneSkipBtn = null;
		if ( canSkip && ! showSelector ) {
			standaloneSkipBtn = document.createElement( 'button' );
			standaloneSkipBtn.type = 'button';
			standaloneSkipBtn.className = 'authyo-bf-btn authyo-bf-skip-btn authyo-bf-skip-standalone';
			standaloneSkipBtn.textContent = CFG.i18n.skipBtn;
			stepSend.appendChild( standaloneSkipBtn );
		}

		var stepVerify = document.createElement( 'div' );
		stepVerify.className = 'authyo-bf-step-verify';
		setHidden( stepVerify, true );

		var sentMsg = document.createElement( 'p' );
		sentMsg.className = 'authyo-bf-sent-msg';
		sentMsg.setAttribute( 'role', 'status' );
		sentMsg.setAttribute( 'aria-live', 'polite' );
		stepVerify.appendChild( sentMsg );

		var inputGroup = document.createElement( 'div' );
		inputGroup.className = 'authyo-bf-input-group';

		var otpInputId = uniqueId + '-otp';
		var otpLabel = document.createElement( 'label' );
		otpLabel.className = 'authyo-bf-sr-only';
		otpLabel.setAttribute( 'for', otpInputId );
		otpLabel.textContent = CFG.i18n.enterOtp.replace( '%d', CFG.config.otp_length );

		var otpInput = document.createElement( 'input' );
		otpInput.type = 'text';
		otpInput.id = otpInputId;
		otpInput.className = 'authyo-bf-otp-input';
		otpInput.inputMode = 'numeric';
		otpInput.autocomplete = 'one-time-code';
		otpInput.maxLength = CFG.config.otp_length;
		otpInput.placeholder = CFG.i18n.enterOtp.replace( '%d', CFG.config.otp_length );

		var verifyBtn = document.createElement( 'button' );
		verifyBtn.type = 'button';
		verifyBtn.className = 'authyo-bf-btn authyo-bf-verify-btn';
		verifyBtn.textContent = CFG.i18n.verify;

		inputGroup.appendChild( otpLabel );
		inputGroup.appendChild( otpInput );
		inputGroup.appendChild( verifyBtn );
		stepVerify.appendChild( inputGroup );

		var resendWrap = document.createElement( 'div' );
		resendWrap.className = 'authyo-bf-resend-wrapper';

		var timer = document.createElement( 'span' );
		timer.className = 'authyo-bf-timer';
		timer.setAttribute( 'role', 'status' );
		timer.setAttribute( 'aria-live', 'polite' );
		setHidden( timer, true );

		var resendBtn = document.createElement( 'button' );
		resendBtn.type = 'button';
		resendBtn.className = 'authyo-bf-btn-link authyo-bf-resend-btn';
		resendBtn.disabled = true;
		setHidden( resendBtn, true );
		resendBtn.textContent = CFG.i18n.resend;

		resendWrap.appendChild( timer );
		resendWrap.appendChild( resendBtn );
		stepVerify.appendChild( resendWrap );

		var fallbackWrap = null;
		if ( channelType === 'phone' && ! showSelector ) {
			fallbackWrap = document.createElement( 'div' );
			fallbackWrap.className = 'authyo-bf-fallback-options';
			setHidden( fallbackWrap, true );

			[ 'whatsapp', 'voicecall', 'sms' ].forEach( function ( method ) {
				if ( method === primaryMethod || ! channelEnabled( method ) ) {
					return;
				}
				var link = document.createElement( 'button' );
				link.type = 'button';
				link.className = 'authyo-bf-fallback-link';
				link.dataset.method = method;
				link.textContent = method === 'whatsapp' ? CFG.i18n.tryWhatsapp : ( method === 'voicecall' ? CFG.i18n.tryVoice : CFG.i18n.trySms );
				fallbackWrap.appendChild( link );
			} );

			if ( fallbackWrap.children.length ) {
				stepVerify.appendChild( fallbackWrap );
			} else {
				fallbackWrap = null;
			}
		}

		var message = document.createElement( 'div' );
		message.className = 'authyo-bf-message';
		message.id = uniqueId + '-msg';
		message.setAttribute( 'role', 'status' );
		message.setAttribute( 'aria-live', 'polite' );
		// Ties the OTP field to the region that reports its errors, so a screen
		// reader announces the message together with the field.
		otpInput.setAttribute( 'aria-describedby', message.id );

		container.appendChild( stepSend );
		container.appendChild( stepVerify );
		container.appendChild( message );

		return {
			container: container,
			stepSend: stepSend,
			stepVerify: stepVerify,
			methodSelector: methodSelector,
			sendBtn: sendBtn,
			standaloneSkipBtn: standaloneSkipBtn,
			sentMsg: sentMsg,
			otpInput: otpInput,
			verifyBtn: verifyBtn,
			timer: timer,
			resendBtn: resendBtn,
			fallbackWrap: fallbackWrap,
			message: message,
			enabledMethods: enabledMethods,
			showSelector: showSelector
		};
	}

	function defaultSendLabel( channelType, primaryMethod ) {
		if ( channelType === 'email' ) {
			return CFG.i18n.sendOtp;
		}
		if ( primaryMethod === 'whatsapp' ) { return CFG.i18n.sendWhatsapp; }
		if ( primaryMethod === 'voicecall' ) { return CFG.i18n.callMe; }
		return CFG.i18n.sendSms;
	}

	// -------------------------------------------------------------------
	// Field wiring
	// -------------------------------------------------------------------

	var initialized = new WeakSet();
	var containerState = {};

	function findFieldWrap( input ) {
		return input.closest( '.btcd-fld-itm' );
	}

	/**
	 * Bit Form's own JS instance for a field (bf_globals[contentId].inits),
	 * or null. contentId is the <form> id without its "form-" prefix.
	 */
	function bitFormFieldInstance( formEl, fieldKey ) {
		var globals = window.bf_globals;
		var contentId = String( formEl.id || '' ).replace( /^form-/, '' );
		if ( ! globals || ! contentId || ! globals[ contentId ] || ! globals[ contentId ].inits ) {
			return null;
		}
		return globals[ contentId ].inits[ fieldKey ] || null;
	}

	function findForm( input ) {
		return input.closest( 'form' );
	}

	function getState( containerId ) {
		if ( ! containerState[ containerId ] ) {
			containerState[ containerId ] = { resendCount: 0, currentChannel: '', countdownInterval: null, fallbackTimeout: null };
		}
		return containerState[ containerId ];
	}

	function showPanel( panel ) {
		if ( panel.container.classList.contains( 'authyo-bf-active' ) ) {
			return;
		}
		panel.container.classList.remove( 'authyo-bf-sliding-out' );
		panel.container.classList.add( 'authyo-bf-active' );
	}

	function hidePanel( panel ) {
		if ( ! panel.container.classList.contains( 'authyo-bf-active' ) ) {
			return;
		}
		panel.container.classList.add( 'authyo-bf-sliding-out' );
		panel.container.classList.remove( 'authyo-bf-active' );
		setTimeout( function () {
			panel.container.classList.remove( 'authyo-bf-sliding-out' );
		}, 300 );
	}

	function setMessage( panel, text, cls ) {
		panel.message.textContent = text || '';
		panel.message.classList.remove( 'authyo-bf-success', 'authyo-bf-error' );
		if ( cls ) {
			panel.message.classList.add( cls );
		}
	}

	function startTimer( panel, state, channelType ) {
		var maxResends = CFG.config.max_resends || 3;
		var cooldownSec = CFG.config.resend_cooldown || 30;
		var fallbackSec = CFG.config.fallback_timer || 30;
		var left = cooldownSec;

		panel.resendBtn.disabled = true;
		panel.resendBtn.setAttribute( 'aria-disabled', 'true' );
		setHidden( panel.resendBtn, true );
		setHidden( panel.timer, false );
		panel.timer.textContent = CFG.i18n.resendIn.replace( '%s', left );

		clearInterval( state.countdownInterval );
		state.countdownInterval = setInterval( function () {
			left--;
			if ( left <= 0 ) {
				clearInterval( state.countdownInterval );
				setHidden( panel.timer, true );
				if ( state.resendCount < maxResends ) {
					panel.resendBtn.disabled = false;
					panel.resendBtn.setAttribute( 'aria-disabled', 'false' );
					setHidden( panel.resendBtn, false );
				}
			} else {
				panel.timer.textContent = CFG.i18n.resendIn.replace( '%s', left );
			}
		}, 1000 );

		if ( channelType === 'phone' && panel.fallbackWrap ) {
			clearTimeout( state.fallbackTimeout );
			state.fallbackTimeout = setTimeout( function () {
				setHidden( panel.fallbackWrap, false );
			}, fallbackSec * 1000 );
		}
	}

	function buildSuccessBanner( labelText, valueText, changeLabel, isSkipped ) {
		var banner = document.createElement( 'div' );
		banner.className = 'authyo-bf-success-banner' + ( isSkipped ? ' authyo-bf-skipped-banner' : '' );
		banner.setAttribute( 'role', 'status' );
		banner.setAttribute( 'aria-live', 'polite' );
		banner.setAttribute( 'tabindex', '-1' );

		// Whole-sentence templates from PHP so word order and punctuation
		// stay translatable (never assembled by concatenation here).
		var text = document.createElement( 'span' );
		text.className = 'authyo-bf-success-text';
		if ( valueText ) {
			text.textContent = ( CFG.i18n.statusWithValue || '%1$s: %2$s' ).replace( '%1$s', labelText ).replace( '%2$s', valueText );
		} else {
			text.textContent = ( CFG.i18n.statusNoValue || '%s' ).replace( '%s', labelText );
		}
		banner.appendChild( text );

		var changeBtn = document.createElement( 'button' );
		changeBtn.type = 'button';
		changeBtn.className = 'authyo-bf-btn-change';
		changeBtn.textContent = changeLabel;
		banner.appendChild( changeBtn );

		return { banner: banner, changeBtn: changeBtn };
	}

	function initField( input, channelType, formId, fieldKey ) {
		if ( initialized.has( input ) ) {
			return;
		}
		initialized.add( input );

		var wrapEl = findFieldWrap( input );
		var formEl = findForm( input );
		if ( ! wrapEl || ! formEl ) {
			return;
		}

		var countrySelector = null;
		if ( channelType === 'phone' ) {
			// Bit Form's Phone Number field has its own country dropdown; this
			// plugin's selector replaces it, so hide Bit Form's and keep Bit
			// Form's widget on whatever country is chosen in ours.
			//
			// Bit Form's widget only puts the dial code into the value it
			// SUBMITS when the visitor picked a country in its own dropdown, or
			// when the number typed into the visible input starts with
			// "+<dial code>" (it then detects the country and formats the
			// number, e.g. "+91 9876 543 210" — the same way Bit Form itself
			// displays a number once a country is chosen). So the visible
			// number is kept in that "+<dial code> <digits>" form, which makes
			// the submitted value carry exactly the dial code the OTP is sent to.
			// Hidden by class + !important rules (frontend.css), so Bit Form
			// re-rendering its widget can't bring it back.
			wrapEl.classList.add( 'authyo-bf-has-country' );
			var bfDropdown = wrapEl.querySelector( '.' + fieldKey + '-dpd-wrp' ) || wrapEl.querySelector( '.bf-dpd-wrp' );
			if ( bfDropdown ) {
				setHidden( bfDropdown, true );
				bfDropdown.setAttribute( 'aria-hidden', 'true' );
				bfDropdown.setAttribute( 'tabindex', '-1' );
			}

			var lastDial = '';
			var dialDigits = function ( code ) {
				return String( code || '' ).replace( /[^0-9]/g, '' );
			};

			countrySelector = buildCountrySelector( input, function ( country ) {
				var newDial = dialDigits( countryCodeOf( country ) );

				// The number already typed, without its dial code — read BEFORE
				// Bit Form's setSelectedCountryItem(), which rewrites the
				// visible input's dial-code prefix itself.
				var typed = String( input.value || '' ).replace( /^\s*(\+|00)/, '' ).replace( /[^0-9]/g, '' );
				if ( lastDial && 0 === typed.indexOf( lastDial ) ) {
					typed = typed.substring( lastDial.length );
				}

				var instance = bitFormFieldInstance( formEl, fieldKey );
				var iso = String( countryIsoOf( country ) || '' ).toUpperCase();
				if ( instance && iso && typeof instance.setSelectedCountryItem === 'function' ) {
					try {
						instance.setSelectedCountryItem( iso );
					} catch ( e ) { /* Country not offered by this Bit Form field. */ }
				}

				// Re-express the typed number under the new dial code
				// (selectCountry() then notifies the input, so Bit Form
				// re-formats it and updates the value it submits).
				input.value = typed && newDial ? '+' + newDial + ' ' + typed : typed;
				lastDial = newDial;
			} );

			// Capture phase on the field wrapper: runs before Bit Form's own
			// listener on the input, whatever order the scripts loaded in.
			wrapEl.addEventListener( 'input', function ( e ) {
				if ( e.target !== input ) {
					return;
				}
				var value = String( input.value || '' );
				if ( '' === value.trim() || /^\s*\+/.test( value ) ) {
					return;
				}
				if ( /^\s*00/.test( value ) ) {
					input.value = '+' + value.replace( /^\s*00/, '' );
					return;
				}
				var dial = dialDigits( countrySelector.getDialCode() );
				if ( dial && /[0-9]/.test( value ) ) {
					input.value = '+' + dial + ' ' + value.trim();
				}
			}, true );

			countrySelector.setDefault();
		}

		// Derived from the persisted SESSION_TOKEN (stable across a same-tab
		// reload) plus this field's own id or Bit Form field key (both stable
		// across a reload of the same page), so a mask stored under this key
		// by rest_send() before a reload can still be found by rest_verify()
		// after one.
		var maskToken = SESSION_TOKEN + ':' + ( input.id || fieldKey );
		var apiChannel = channelType === 'email' ? 'email' : CFG.config.primary_phone_method;
		var uniqueId = 'authyo-bf-' + channelType + '-' + Math.random().toString( 36 ).slice( 2, 8 );

		// No `name` on either hidden input: Bit Form submits the whole
		// <form> as FormData and would save named extras as entry meta.
		var tokenInput = document.createElement( 'input' );
		tokenInput.type = 'hidden';
		tokenInput.className = 'authyo-bf-token';
		tokenInput.value = SESSION_TOKEN;

		var verifiedInput = document.createElement( 'input' );
		verifiedInput.type = 'hidden';
		verifiedInput.className = 'authyo-bf-verified-flag';
		verifiedInput.value = '0';

		var panel = buildPanel( channelType, uniqueId );
		panel.container.appendChild( tokenInput );
		panel.container.appendChild( verifiedInput );
		// Referenced by the submit gate (findUnverifiedPanel /
		// blockAndNotify) so it can look at the field's *current* value and
		// re-open the panel, instead of only reading the hidden flag.
		panel.container._authyoInput = input;
		panel.container._authyoPanel = panel;
		// For phone fields the input now lives inside the flex
		// .authyo-bf-phone-wrapper (see buildCountrySelector) — insert the
		// panel after that whole wrapper, not after the input itself, or it
		// becomes a flex sibling squeezed next to the country/phone row.
		// In Bit Form the input sits inside `.{fieldKey}-inp-wrp`, which Bit
		// Form styles as the bordered input box (and, for phone, as a flex
		// row) — so the panel goes after that whole wrapper, above the
		// field's own error area.
		var insertAfterEl = wrapEl.querySelector( '.' + fieldKey + '-inp-wrp' ) || ( ( countrySelector && countrySelector.wrapper ) ? countrySelector.wrapper : input );
		insertAfterEl.insertAdjacentElement( 'afterend', panel.container );

		var state = getState( uniqueId );
		var currentBanner = null;

		function currentTarget() {
			return input.value.trim();
		}

		/**
		 * The value actually sent to the Authyo API: the raw digits for
		 * email, or the selected country's dial code + digits for phone
		 * (the shape the Authyo API expects). Returns '' if a phone number is
		 * entered but no country is selected yet, so callers can treat that the
		 * same as "not ready".
		 */
		function apiTarget() {
			var raw = currentTarget();
			if ( channelType !== 'phone' ) {
				return raw;
			}
			if ( ! countrySelector ) {
				return raw;
			}
			var dialCode = countrySelector.getDialCode();
			if ( ! dialCode || ! raw ) {
				return '';
			}
			return dialCode + nationalNumber();
		}

		/**
		 * Phone only: the typed number without the dial code. Sent with the
		 * OTP request so the server can also match a Bit Form phone field
		 * whose value format omits the dial code. (Bit Form formats the
		 * visible input itself, normally as "+<dial> <digits>"; the dial code
		 * is stripped below.)
		 */
		function nationalNumber() {
			var dialCode = countrySelector ? countrySelector.getDialCode() : '';
			// Strip a leading + or 00 and a duplicated dial code the visitor
			// may have typed themselves (e.g. "+1 555..." with US selected).
			var digits = currentTarget().replace( /^\+/, '' ).replace( /^00/, '' );
			var cleanDial = dialCode.replace( /^\+/, '' );
			if ( cleanDial && 0 === digits.indexOf( cleanDial ) ) {
				digits = digits.substring( cleanDial.length );
			}
			return digits.replace( /[^0-9]/g, '' );
		}

		function targetValid() {
			if ( channelType === 'phone' && countrySelector && ! countrySelector.getDialCode() ) {
				return false;
			}
			if ( channelType === 'phone' ) {
				// Bit Form shows the dial code inside the input itself, so
				// judge the number by its digits after the dial code.
				return isInputValid( channelType, nationalNumber() );
			}
			return isInputValid( channelType, currentTarget() );
		}

		var hideDebounce = null;

		function revealIfValid() {
			if ( verifiedInput.value === '1' ) {
				return;
			}
			if ( ! isHidden( panel.stepVerify ) ) {
				return;
			}

			var valid = targetValid();

			if ( valid ) {
				clearTimeout( hideDebounce );
				showPanel( panel );
				if ( panel.showSelector ) {
					Array.prototype.forEach.call( panel.methodSelector.querySelectorAll( '.authyo-bf-method-btn' ), function ( b ) {
						b.disabled = false;
						b.classList.remove( 'authyo-bf-disabled' );
					} );
				} else {
					panel.sendBtn.disabled = false;
					panel.sendBtn.classList.remove( 'authyo-bf-disabled' );
				}
			} else {
				clearTimeout( hideDebounce );
				hideDebounce = setTimeout( function () {
					if ( ! isInputValid( channelType, input.value.trim() ) ) {
						hidePanel( panel );
					}
				}, 400 );
			}
		}

		input.addEventListener( 'input', revealIfValid );
		input.addEventListener( 'change', revealIfValid );
		input.addEventListener( 'blur', revealIfValid );

		if ( ! panel.showSelector ) {
			panel.sendBtn.disabled = true;
			panel.sendBtn.classList.add( 'authyo-bf-disabled' );
		}

		function doSend( method ) {
			var authWay = channelType === 'email' ? 'email' : ( method || CFG.config.primary_phone_method || 'sms' );
			state.currentChannel = authWay;

			if ( channelType === 'phone' && countrySelector && ! countrySelector.getDialCode() ) {
				setMessage( panel, CFG.i18n.errorSelectCountry, 'authyo-bf-error' );
				return;
			}

			var value = apiTarget();
			if ( ! value ) {
				setMessage( panel, CFG.i18n.errorInvalidValue, 'authyo-bf-error' );
				return;
			}
			if ( ! isInputValid( channelType, currentTarget() ) ) {
				setMessage( panel, channelType === 'email' ? CFG.i18n.errorInvalidEmail : CFG.i18n.errorInvalidPhone, 'authyo-bf-error' );
				return;
			}

			setMessage( panel, '' );
			if ( state.resendCount > 0 ) {
				panel.resendBtn.disabled = true;
				panel.resendBtn.setAttribute( 'aria-busy', 'true' );
				panel.resendBtn.setAttribute( 'aria-disabled', 'true' );
				panel.resendBtn.textContent = CFG.i18n.sendingResend;
			} else {
				panel.sendBtn.disabled = true;
				panel.sendBtn.setAttribute( 'aria-busy', 'true' );
				panel.sendBtn.textContent = CFG.i18n.sending;
			}

			apiPost( 'send', {
				form_id: formId,
				token: maskToken,
				target: value,
				national: channelType === 'phone' ? nationalNumber() : '',
				channel: authWay
			} ).then( function ( result ) {
				if ( ! result.data || ! result.data.success ) {
					setMessage( panel, ( result.data && result.data.message ) || CFG.i18n.errorSendingOtp, 'authyo-bf-error' );
					panel.sendBtn.disabled = false;
					panel.sendBtn.setAttribute( 'aria-busy', 'false' );
					panel.sendBtn.textContent = defaultSendLabel( channelType, CFG.config.primary_phone_method );
					panel.resendBtn.disabled = false;
					panel.resendBtn.setAttribute( 'aria-busy', 'false' );
					panel.resendBtn.setAttribute( 'aria-disabled', 'false' );
					panel.resendBtn.textContent = CFG.i18n.resend;
					return;
				}

				setMessage( panel, CFG.i18n.otpSent, 'authyo-bf-success' );

				if ( result.data.bypass ) {
					handleBypass( authWay );
					return;
				}

				setHidden( panel.stepVerify, false );
				setHidden( panel.stepSend, true );
				startTimer( panel, state, channelType );
				state.resendCount++;
				panel.sendBtn.textContent = CFG.i18n.otpSentLabel;
				panel.sendBtn.setAttribute( 'aria-busy', 'false' );
				panel.resendBtn.textContent = CFG.i18n.resend;
				panel.resendBtn.setAttribute( 'aria-busy', 'false' );
			} ).catch( function () {
				setMessage( panel, CFG.i18n.errorNetwork, 'authyo-bf-error' );
				panel.sendBtn.disabled = false;
				panel.sendBtn.setAttribute( 'aria-busy', 'false' );
				panel.sendBtn.textContent = defaultSendLabel( channelType, CFG.config.primary_phone_method );
			} );
		}

		function replaceWithBanner( labelText, valueText, changeLabel, isSkipped ) {
			var built = buildSuccessBanner( labelText, valueText, changeLabel, isSkipped );

			setHidden( panel.stepVerify, true );
			setHidden( panel.stepSend, true );
			setMessage( panel, '' );
			setHidden( panel.message, true );
			if ( currentBanner ) {
				currentBanner.remove();
			}
			panel.container.appendChild( built.banner );
			currentBanner = built.banner;
			built.banner.focus();

			built.changeBtn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				handleChange();
			} );
		}

		function handleBypass( channel ) {
			verifiedInput.value = '1';
			var bannerText = channelType === 'email' ? CFG.i18n.autoVerifiedEmail : CFG.i18n.autoVerifiedPhone;
			var changeLabel = channelType === 'email' ? CFG.i18n.changeEmail : CFG.i18n.changeNumber;
			replaceWithBanner( bannerText, '', changeLabel, false );
			input.setAttribute( 'readonly', 'readonly' );
			input.classList.add( 'authyo-bf-disabled-input' );
		}

		function handleVerified() {
			verifiedInput.value = '1';
			clearInterval( state.countdownInterval );
			clearTimeout( state.fallbackTimeout );

			var labelText = channelType === 'email' ? CFG.i18n.verifiedEmail : CFG.i18n.verifiedPhone;
			var changeLabel = channelType === 'email' ? CFG.i18n.changeEmail : CFG.i18n.changeNumber;
			var displayValue = channelType === 'phone' ? apiTarget() : currentTarget();
			replaceWithBanner( labelText, displayValue, changeLabel, false );
			setHidden( input, true );
			input.setAttribute( 'aria-hidden', 'true' );
			if ( countrySelector ) {
				setHidden( input.parentNode.querySelector( '.authyo-bf-country-selector-container' ), true );
			}
		}

		function handleSkip() {
			var val = currentTarget();
			if ( ! val ) {
				setMessage( panel, channelType === 'email' ? CFG.i18n.errorEnterEmailSkip : CFG.i18n.errorEnterPhoneSkip, 'authyo-bf-error' );
				return;
			}
			if ( ! isInputValid( channelType, val ) ) {
				setMessage( panel, channelType === 'email' ? CFG.i18n.errorInvalidEmail : CFG.i18n.errorInvalidPhone, 'authyo-bf-error' );
				return;
			}
			if ( channelType === 'phone' && countrySelector && ! countrySelector.getDialCode() ) {
				setMessage( panel, CFG.i18n.errorSelectCountry, 'authyo-bf-error' );
				return;
			}

			setMessage( panel, '' );
			verifiedInput.value = '1';

			var bannerText = channelType === 'email' ? CFG.i18n.skippedEmail : CFG.i18n.skippedPhone;
			var changeLabel = channelType === 'email' ? CFG.i18n.changeEmail : CFG.i18n.changeNumber;
			replaceWithBanner( bannerText, '', changeLabel, true );
			input.setAttribute( 'readonly', 'readonly' );
			input.classList.add( 'authyo-bf-disabled-input' );
		}

		function handleChange() {
			if ( currentBanner ) {
				currentBanner.remove();
				currentBanner = null;
			}
			setHidden( panel.stepSend, false );
			setHidden( panel.stepVerify, true );
			setHidden( panel.message, false );
			setMessage( panel, '' );

			input.value = '';
			// Let Bit Form's own field widget (phone formatter, validation
			// state) see the cleared value.
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			setHidden( input, false );
			input.removeAttribute( 'readonly' );
			input.removeAttribute( 'aria-hidden' );
			input.classList.remove( 'authyo-bf-disabled-input' );
			if ( countrySelector ) {
				setHidden( input.parentNode.querySelector( '.authyo-bf-country-selector-container' ), false );
			}

			verifiedInput.value = '0';
			panel.otpInput.value = '';
			panel.otpInput.removeAttribute( 'aria-invalid' );
			state.currentChannel = '';
			state.resendCount = 0;
			clearInterval( state.countdownInterval );
			clearTimeout( state.fallbackTimeout );

			if ( panel.showSelector ) {
				setHidden( panel.methodSelector, false );
				setHidden( panel.sendBtn, true );
			} else {
				panel.sendBtn.disabled = true;
				panel.sendBtn.classList.add( 'authyo-bf-disabled' );
			}
			panel.sendBtn.textContent = defaultSendLabel( channelType, CFG.config.primary_phone_method );
			panel.sendBtn.setAttribute( 'aria-busy', 'false' );

			panel.verifyBtn.disabled = false;
			panel.verifyBtn.textContent = CFG.i18n.verify;
			panel.resendBtn.disabled = true;
			setHidden( panel.resendBtn, true );
			setHidden( panel.timer, true );
			if ( panel.fallbackWrap ) {
				setHidden( panel.fallbackWrap, true );
			}

			hidePanel( panel );
			revealIfValid();
		}

		panel.sendBtn.addEventListener( 'click', function () {
			doSend( panel.sendBtn.dataset.method );
		} );

		panel.resendBtn.addEventListener( 'click', function () {
			doSend( state.currentChannel );
		} );

		if ( panel.fallbackWrap ) {
			Array.prototype.forEach.call( panel.fallbackWrap.querySelectorAll( '.authyo-bf-fallback-link' ), function ( link ) {
				link.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					doSend( link.dataset.method );
				} );
			} );
		}

		if ( panel.methodSelector ) {
			Array.prototype.forEach.call( panel.methodSelector.querySelectorAll( '.authyo-bf-method-btn' ), function ( btn ) {
				btn.addEventListener( 'click', function () {
					if ( btn.dataset.skip ) {
						handleSkip();
						return;
					}
					var method = btn.dataset.method;
					setHidden( panel.methodSelector, true );
					setHidden( panel.sendBtn, false );
					panel.sendBtn.setAttribute( 'aria-busy', 'true' );
					panel.sendBtn.textContent = method === 'whatsapp' ? CFG.i18n.sendingWhatsapp : ( method === 'voicecall' ? CFG.i18n.calling : CFG.i18n.sendingSms );
					doSend( method );
				} );
			} );
		}

		if ( panel.standaloneSkipBtn ) {
			panel.standaloneSkipBtn.addEventListener( 'click', function () {
				handleSkip();
			} );
		}

		var verifyTimer = null;
		function doVerify() {
			var otp = panel.otpInput.value.trim();
			if ( ! otp ) {
				setMessage( panel, CFG.i18n.errorEnterOtp, 'authyo-bf-error' );
				return;
			}
			if ( ! /^\d{4,8}$/.test( otp ) ) {
				setMessage( panel, CFG.i18n.errorOtpRange, 'authyo-bf-error' );
				return;
			}

			panel.verifyBtn.disabled = true;
			panel.verifyBtn.setAttribute( 'aria-busy', 'true' );
			panel.verifyBtn.textContent = CFG.i18n.verifying;
			setMessage( panel, '' );

			apiPost( 'verify', {
				form_id: formId,
				token: maskToken,
				otp: otp,
				channel: state.currentChannel || apiChannel,
				target: apiTarget()
			} ).then( function ( result ) {
				if ( result.data && result.data.success ) {
					handleVerified();
				} else {
					setMessage( panel, ( result.data && result.data.message ) || CFG.i18n.errorInvalidOtp, 'authyo-bf-error' );
					panel.otpInput.setAttribute( 'aria-invalid', 'true' );
					panel.verifyBtn.disabled = false;
					panel.verifyBtn.setAttribute( 'aria-busy', 'false' );
					panel.verifyBtn.textContent = CFG.i18n.verify;
				}
			} ).catch( function () {
				setMessage( panel, CFG.i18n.errorNetwork, 'authyo-bf-error' );
				panel.verifyBtn.disabled = false;
				panel.verifyBtn.setAttribute( 'aria-busy', 'false' );
				panel.verifyBtn.textContent = CFG.i18n.verify;
			} );
		}

		panel.verifyBtn.addEventListener( 'click', doVerify );
		panel.otpInput.addEventListener( 'input', function () {
			panel.otpInput.removeAttribute( 'aria-invalid' );
			if ( verifyTimer ) {
				clearTimeout( verifyTimer );
			}
			if ( panel.otpInput.value.trim().length !== CFG.config.otp_length ) {
				return;
			}
			verifyTimer = setTimeout( doVerify, 300 );
		} );

		// Used after a successful Bit Form submission (Bit Form resets the
		// form in place instead of leaving the page) — see the
		// bf-form-submit-success listener below.
		panel.container._authyoReset = function () {
			handleChange();
			if ( countrySelector ) {
				// Bit Form's reset puts its own widget back on its default
				// country; re-apply ours so the two stay in sync.
				countrySelector.setDefault();
			}
		};
		panel.container._authyoIsEmpty = function () {
			return channelType === 'phone' ? '' === nationalNumber() : '' === currentTarget();
		};

		// Handle the case where the field already holds a valid value at
		// init time (e.g. browser autofill ran before the script did).
		revealIfValid();
	}

	// -------------------------------------------------------------------
	// Discovery
	// -------------------------------------------------------------------

	var FORM_SELECTOR = 'form.bf-form, form[id^="form-bitforms_"]';

	/**
	 * Bit Form form ID of a rendered <form>: from its `_frm-b{id}` class, or
	 * its hidden `bitforms_id` input ("bitforms_{id}").
	 */
	function bitFormIdOf( formEl ) {
		var m = String( formEl.className || '' ).match( /(?:^|\s)_frm-b(\d+)(?:\s|$)/ );
		if ( m ) {
			return m[ 1 ];
		}
		var idInput = formEl.querySelector( 'input[name="bitforms_id"]' );
		var m2 = idInput ? String( idInput.value ).match( /^bitforms_(\d+)$/ ) : null;
		return m2 ? m2[ 1 ] : '';
	}

	/**
	 * The input this plugin attaches to for a Bit Form field: the Email
	 * field's own input, or the Phone Number field's visible tel input.
	 */
	function bitFormFieldInput( itemEl, fieldKey, channelType ) {
		if ( 'email' === channelType ) {
			return itemEl.querySelector( 'input.' + fieldKey + '-fld[type="email"]' ) || itemEl.querySelector( 'input.' + fieldKey + '-fld' );
		}
		return itemEl.querySelector( 'input.' + fieldKey + '-phone-number-input' );
	}

	function scan( root ) {
		var scope = root || document;
		var fieldMaps = window.AUTHYO_BF_FORM_FIELDS || {};

		// querySelectorAll only matches descendants — when the MutationObserver
		// reports a freshly-inserted node, that node itself may be (or sit
		// inside) a Bit Form <form>; closest() catches that case. Fields are
		// deduplicated via `initialized` in initField().
		var forms = scope.querySelectorAll ? Array.prototype.slice.call( scope.querySelectorAll( FORM_SELECTOR ) ) : [];
		if ( scope.nodeType === 1 && typeof scope.closest === 'function' ) {
			var own = scope.closest( FORM_SELECTOR );
			if ( own && forms.indexOf( own ) === -1 ) {
				forms.push( own );
			}
		}

		forms.forEach( function ( formEl ) {
			var formId = bitFormIdOf( formEl );
			if ( ! formId || ! fieldMaps[ formId ] ) {
				return;
			}

			if ( isFormDisabled( formId ) ) {
				return;
			}

			var map = fieldMaps[ formId ];
			Object.keys( map ).forEach( function ( fieldKey ) {
				// Bit Form field keys are [A-Za-z0-9-] ("b12-3"); anything
				// else could not be a class name and is ignored.
				if ( ! /^[A-Za-z0-9_-]+$/.test( fieldKey ) ) {
					return;
				}
				var itemEl = formEl.querySelector( '.btcd-fld-itm.' + fieldKey );
				var channelType = map[ fieldKey ];
				var input = itemEl ? bitFormFieldInput( itemEl, fieldKey, channelType ) : null;
				if ( ! input || initialized.has( input ) ) {
					return;
				}

				if ( 'email' === channelType && channelEnabled( 'email' ) ) {
					initField( input, 'email', formId, fieldKey );
				} else if ( 'phone' === channelType && ( channelEnabled( 'sms' ) || channelEnabled( 'whatsapp' ) || channelEnabled( 'voicecall' ) ) ) {
					initField( input, 'phone', formId, fieldKey );
				}
			} );
		} );
	}

	// -------------------------------------------------------------------
	// Submit gate (client-side UX only — the server-side gate
	// (class-authyo-bf-submission-gate.php) is authoritative and enforced
	// independently of this script running).
	//
	// Bit Form's Submit button is a native <button type="submit">: Bit Form
	// listens for the 'submit' event on the <form> itself
	// (assets/submit-form.js: preventDefault, validateForm, then fetch() to
	// admin-ajax `bitforms_submit_form`). The capture-phase 'submit'
	// listener on document below runs before that form-level listener, so
	// stopping propagation there means Bit Form never sends the request.
	// A multi-step form's ".next-step-btn" is a plain click (Bit Form then
	// validates the step via `bitforms_before_submit_validate`, a request the
	// server-side gate does not see), so it is gated by the capture-phase
	// click listener.
	// -------------------------------------------------------------------

	/**
	 * First OTP panel in `scope` whose field still needs verification.
	 *
	 * Mirrors the server-side gate exactly: a field that is EMPTY is not
	 * gated at all (the server ignores empty values too, and Bit Form's own
	 * "required" validation is what decides whether an empty field may be
	 * submitted). Only a field that actually holds a value must have been
	 * verified (or skipped) first. Without this, an optional email/phone
	 * field the visitor never touched would block the whole form with a
	 * "please verify" message pointing at a panel that is not even shown.
	 */
	function findUnverifiedPanel( scope ) {
		var panels = scope.querySelectorAll( '.authyo-bf-panel' );
		var blocked = null;
		panels.forEach( function ( panel ) {
			if ( blocked ) {
				return;
			}
			var verifiedFlag = panel.querySelector( '.authyo-bf-verified-flag' );
			if ( ! verifiedFlag || '1' === verifiedFlag.value ) {
				return;
			}
			var input = panel._authyoInput;
			if ( input && '' === String( input.value || '' ).trim() ) {
				return;
			}
			// Bit Form's phone input can hold just the dial code ("+91")
			// once a country is selected — that is still an empty field.
			if ( typeof panel._authyoIsEmpty === 'function' && panel._authyoIsEmpty() ) {
				return;
			}
			blocked = panel;
		} );
		return blocked;
	}

	function blockAndNotify( blocked ) {
		var panel = blocked._authyoPanel;
		var input = blocked._authyoInput;
		var text  = CFG.i18n.mustVerify;

		// The panel auto-hides while the field's value is invalid, so a
		// visitor who typed a malformed address would otherwise be told to
		// "verify" something they cannot see. Re-open it and, when the
		// value is the problem, say so instead.
		if ( panel ) {
			showPanel( panel );
			if ( input && ! isInputValid( panel.container.dataset.channelType, String( input.value || '' ).trim() ) ) {
				text = 'email' === panel.container.dataset.channelType ? CFG.i18n.errorInvalidEmail : CFG.i18n.errorInvalidPhone;
			}
			setHidden( panel.message, false );
			setMessage( panel, text, 'authyo-bf-error' );
			// Move keyboard focus to the message so it is read out and the next
			// Tab continues from the problem, not from the Submit control.
			panel.message.setAttribute( 'tabindex', '-1' );
			panel.message.focus( { preventScroll: true } );
		} else {
			var msg = blocked.querySelector( '.authyo-bf-message' );
			if ( msg ) {
				msg.textContent = text;
				msg.classList.add( 'authyo-bf-error' );
				msg.setAttribute( 'tabindex', '-1' );
				msg.focus( { preventScroll: true } );
			}
		}
		blocked.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	}

	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( ! form || 'FORM' !== form.tagName ) {
			return;
		}

		var blocked = findUnverifiedPanel( form );
		if ( blocked ) {
			e.preventDefault();
			e.stopPropagation();
			blockAndNotify( blocked );
		}
	}, true );

	document.addEventListener( 'click', function ( e ) {
		var target = e.target.closest ? e.target.closest( '.next-step-btn' ) : null;
		if ( ! target ) {
			return;
		}

		var form = target.closest( 'form' );
		var scope = form || document;
		var blocked = findUnverifiedPanel( scope );
		if ( blocked ) {
			e.preventDefault();
			e.stopPropagation();
			e.stopImmediatePropagation();
			blockAndNotify( blocked );
		}
	}, true );

	// Bit Form resets the form in place after a successful submission
	// (bfReset) and dispatches `bf-form-submit-success` on the <form>; the
	// verification was consumed server-side, so put every OTP panel of that
	// form back to its initial state for the next submission.
	document.addEventListener( 'bf-form-submit-success', function ( e ) {
		var form = e.target;
		if ( ! form || 'FORM' !== form.tagName ) {
			return;
		}
		setTimeout( function () {
			Array.prototype.forEach.call( form.querySelectorAll( '.authyo-bf-panel' ), function ( panel ) {
				if ( typeof panel._authyoReset === 'function' ) {
					panel._authyoReset();
				}
			} );
		}, 0 );
	} );

	// -------------------------------------------------------------------
	// Init + re-scan for dynamically rendered forms (multi-step / AJAX)
	// -------------------------------------------------------------------

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		scan();

		var observer = new MutationObserver( function ( mutations ) {
			mutations.forEach( function ( mutation ) {
				mutation.addedNodes.forEach( function ( node ) {
					if ( node.nodeType === 1 ) {
						scan( node );
					}
				} );
			} );
		} );

		observer.observe( document.body, { childList: true, subtree: true } );

		// Forms or field maps that arrive late (lazy-loaded builders, delayed
		// inline scripts): cheap re-scans; initField() de-duplicates.
		[ 500, 1500, 3500 ].forEach( function ( ms ) {
			setTimeout( function () { scan(); }, ms );
		} );
		window.addEventListener( 'load', function () { scan(); } );
	} );
} );
