/**
 * Authyo OTP for Bit Form — guided setup tour and setup checklist.
 *
 * Runs on the plugin's own settings screen only. Each step dims the page a
 * little and lights up the element it is about (a "spotlight"), with a card
 * that points at it. The dimming is only visual: the spotlight never captures
 * clicks, so the page behind stays fully usable, and the tour can be closed at
 * any time (close button, "Skip tour" or Esc). Progress is saved per
 * administrator through one AJAX action, so a tour that moves to another
 * settings tab continues there, and closing it never locks anything.
 *
 * Steps come from PHP (Authyo_BF_Tour::steps()) so every string stays
 * translatable; all text is written with textContent, never as HTML.
 */
( function () {
	'use strict';

	if ( typeof AUTHYO_BF_TOUR === 'undefined' ) {
		return;
	}

	var CFG = AUTHYO_BF_TOUR;
	var STEPS = CFG.steps || [];
	var I18N = CFG.i18n || {};
	var state = CFG.state || { status: 'new', step: 0, tried: false };

	// Space kept around the highlighted element, gap between it and the card.
	var PAD = 6;
	var GAP = 16;
	var EDGE = 8;

	// One icon per step (WordPress Dashicons, already loaded on admin screens).
	var ICONS = {
		welcome: 'dashicons-flag',
		account: 'dashicons-admin-users',
		'find-keys': 'dashicons-search',
		'add-keys': 'dashicons-admin-network',
		channels: 'dashicons-email-alt',
		defaults: 'dashicons-admin-settings',
		phone: 'dashicons-smartphone',
		skip: 'dashicons-controls-skipforward',
		country: 'dashicons-admin-site-alt3',
		forms: 'dashicons-forms',
		'try-it': 'dashicons-yes-alt'
	};

	var dialog = null;
	var spotlight = null;
	var badge = null;
	var highlighted = null;
	var observer = null;

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	function format( template, a, b ) {
		return String( template || '' ).replace( '%1$d', a ).replace( '%2$d', b );
	}

	function targetFor( step ) {
		return step ? document.querySelector( '[data-tour="' + step.target + '"]' ) : null;
	}

	/**
	 * Save part of the tour state. Fire-and-forget: a failed save never
	 * interrupts the tour; the returned promise always resolves.
	 */
	function save( data ) {
		var body = new URLSearchParams();
		body.append( 'action', 'authyo_bf_tour_state' );
		body.append( 'nonce', CFG.nonce );
		Object.keys( data ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );

		return fetch( CFG.ajax_url, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( json ) {
				if ( json && json.success && json.data ) {
					state = json.data;
				}
				return state;
			} )
			.catch( function () { return state; } );
	}

	// Measured positions cannot be fixed classes, and are NOT written to
	// element.style / a style="" attribute. Each such element gets its own class
	// and one rule in a constructed stylesheet (CSSOM), updated in place. Older
	// browsers without constructable stylesheets fall back to this plugin's own
	// enqueued tour stylesheet.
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
		var link = document.getElementById( 'authyo-bf-tour-css-css' );
		try {
			if ( link && link.sheet && link.sheet.cssRules ) {
				dynSheet = link.sheet;
			}
		} catch ( e2 ) { /* cross-origin stylesheet: not accessible */ }
		return dynSheet;
	}

	/** Set CSS properties for an element through its own rule; null or '' removes one. */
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

	function setStartLabel( text ) {
		var label = document.querySelector( '#authyo-bf-tour-start .authyo-bf-tour-start-label' );
		if ( label ) {
			label.textContent = text;
		}
	}

	// -------------------------------------------------------------------
	// Spotlight: dims the page and lights up the element of the current step
	// -------------------------------------------------------------------

	function ensureSpotlight() {
		if ( spotlight ) {
			return;
		}

		spotlight = document.createElement( 'div' );
		spotlight.className = 'authyo-bf-tour-spotlight is-instant';
		spotlight.setAttribute( 'aria-hidden', 'true' );
		// Never captures a click or a keystroke (pointer-events: none in
		// tour.css): the page behind stays usable.

		badge = document.createElement( 'span' );
		badge.className = 'authyo-bf-tour-badge';
		spotlight.appendChild( badge );

		document.body.appendChild( spotlight );
	}

	/** Size the spotlight to the highlighted element (page coordinates). */
	function placeSpotlight() {
		if ( ! spotlight || ! highlighted ) {
			return;
		}

		var rect = highlighted.getBoundingClientRect();

		setDynamicStyles(
			spotlight,
			{
				'top': ( rect.top + window.pageYOffset - PAD ) + 'px',
				'left': ( rect.left + window.pageXOffset - PAD ) + 'px',
				'width': ( rect.width + PAD * 2 ) + 'px',
				'height': ( rect.height + PAD * 2 ) + 'px'
			}
		);

		// The number badge normally sits on the outer corner; when the element is
		// at the very edge of the screen (a phone), tuck it inside so it is not cut off.
		setDynamicStyles(
			badge,
			{
				'left': ( rect.left - PAD < 16 ) ? '4px' : '',
				'top': ( rect.top - PAD < 16 ) ? '4px' : ''
			}
		);

		// The very first placement must not slide in from the corner.
		if ( spotlight.classList.contains( 'is-instant' ) ) {
			void spotlight.offsetWidth;
			spotlight.classList.remove( 'is-instant' );
		}
	}

	// -------------------------------------------------------------------
	// Card
	// -------------------------------------------------------------------

	function clearHighlight() {
		if ( highlighted ) {
			highlighted.classList.remove( 'authyo-bf-tour-highlight' );
			highlighted = null;
		}
	}

	function removeCard() {
		if ( dialog && dialog.parentNode ) {
			dialog.parentNode.removeChild( dialog );
		}
		dialog = null;
	}

	function removeAll() {
		clearHighlight();
		removeCard();

		if ( spotlight && spotlight.parentNode ) {
			spotlight.parentNode.removeChild( spotlight );
		}
		spotlight = null;
		badge = null;

		if ( observer ) {
			observer.disconnect();
			observer = null;
		}
		document.removeEventListener( 'keydown', onKeydown, true );
		window.removeEventListener( 'resize', reposition );
	}

	/**
	 * Close the tour. "dismissed" keeps the step the visitor reached (a later
	 * click on the tour button restarts from the beginning); "done" marks it
	 * finished.
	 */
	function closeTour( status ) {
		removeAll();
		save( { status: status } );
		setStartLabel( I18N.takeTour );

		var button = document.getElementById( 'authyo-bf-tour-start' );
		if ( button ) {
			button.focus();
		}
	}

	function onKeydown( event ) {
		if ( dialog && ( 'Escape' === event.key || 'Esc' === event.key ) ) {
			event.preventDefault();
			closeTour( 'dismissed' );
		}
	}

	function fits( left, top, width, height, viewportWidth, viewportHeight ) {
		return left >= EDGE && top >= EDGE && left + width <= viewportWidth - EDGE && top + height <= viewportHeight - EDGE;
	}

	function clamp( value, min, max ) {
		return Math.max( min, Math.min( value, Math.max( min, max ) ) );
	}

	/**
	 * Put the card beside the highlighted element, on the first side that has
	 * room (right, below, above, left), with a pointer aimed at the element and
	 * never on top of it. When the element is very tall, or no side has room,
	 * the card docks to the screen corner instead (no pointer) and the
	 * spotlight shows what it is about.
	 */
	function placeDialog() {
		if ( ! dialog || ! highlighted ) {
			return;
		}

		var rect = highlighted.getBoundingClientRect();
		var viewportHeight = window.innerHeight || document.documentElement.clientHeight;
		var viewportWidth = document.documentElement.clientWidth || window.innerWidth;
		var box = {
			top: rect.top - PAD,
			bottom: rect.bottom + PAD,
			left: rect.left - PAD,
			right: rect.right + PAD
		};

		dialog.classList.remove( 'is-docked' );
		setDynamicStyles( dialog, { 'top': '0px', 'left': '0px' } );

		var width = dialog.offsetWidth;
		var height = dialog.offsetHeight;
		var arrow = dialog.querySelector( '.authyo-bf-tour-arrow' );
		var placement = 'docked';
		var left = 0;
		var top = 0;

		if ( rect.height <= viewportHeight * 0.6 ) {
			var candidates = [
				{ name: 'right', left: box.right + GAP, top: clamp( box.top, EDGE, viewportHeight - height - EDGE ) },
				{ name: 'bottom', left: clamp( box.left, EDGE, viewportWidth - width - EDGE ), top: box.bottom + GAP },
				{ name: 'top', left: clamp( box.left, EDGE, viewportWidth - width - EDGE ), top: box.top - GAP - height },
				{ name: 'left', left: box.left - GAP - width, top: clamp( box.top, EDGE, viewportHeight - height - EDGE ) }
			];

			for ( var i = 0; i < candidates.length; i++ ) {
				var c = candidates[ i ];
				if ( fits( c.left, c.top, width, height, viewportWidth, viewportHeight ) ) {
					placement = c.name;
					left = c.left;
					top = c.top;
					break;
				}
			}
		}

		dialog.setAttribute( 'data-placement', placement );

		if ( 'docked' === placement ) {
			dialog.classList.add( 'is-docked' );
			setDynamicStyles( dialog, { 'top': '', 'left': '' } );
			return;
		}

		setDynamicStyles(
			dialog,
			{
				'top': ( top + window.pageYOffset ) + 'px',
				'left': ( left + window.pageXOffset ) + 'px'
			}
		);

		// Aim the pointer at the middle of the element, kept inside the card.
		if ( arrow ) {
			if ( 'top' === placement || 'bottom' === placement ) {
				setDynamicStyles( arrow, { 'left': clamp( ( box.left + box.right ) / 2 - left - 7, 14, width - 28 ) + 'px', 'top': '' } );
			} else {
				setDynamicStyles( arrow, { 'top': clamp( ( box.top + box.bottom ) / 2 - top - 7, 14, height - 28 ) + 'px', 'left': '' } );
			}
		}
	}

	/** Re-fit everything after a resize or a layout change. */
	function reposition() {
		placeSpotlight();
		placeDialog();
	}

	function buildDialog( index ) {
		var step = STEPS[ index ];
		var isLast = index >= STEPS.length - 1;

		var box = document.createElement( 'div' );
		box.className = 'authyo-bf-tour-dialog';
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-modal', 'false' );
		box.setAttribute( 'aria-labelledby', 'authyo-bf-tour-title' );
		box.setAttribute( 'aria-describedby', 'authyo-bf-tour-body' );
		box.setAttribute( 'tabindex', '-1' );

		var arrow = document.createElement( 'span' );
		arrow.className = 'authyo-bf-tour-arrow';
		arrow.setAttribute( 'aria-hidden', 'true' );
		box.appendChild( arrow );

		var progress = document.createElement( 'div' );
		progress.className = 'authyo-bf-tour-progress';
		progress.setAttribute( 'aria-hidden', 'true' );
		var fill = document.createElement( 'span' );
		fill.className = 'authyo-bf-tour-progress-fill';
		progress.appendChild( fill );
		setDynamicStyles( fill, { 'width': Math.round( ( ( index + 1 ) / STEPS.length ) * 100 ) + '%' } );
		box.appendChild( progress );

		var head = document.createElement( 'div' );
		head.className = 'authyo-bf-tour-head';

		var icon = document.createElement( 'span' );
		icon.className = 'authyo-bf-tour-icon dashicons ' + ( ICONS[ step.id ] || 'dashicons-info' );
		icon.setAttribute( 'aria-hidden', 'true' );

		var title = document.createElement( 'h2' );
		title.id = 'authyo-bf-tour-title';
		title.className = 'authyo-bf-tour-title';
		title.textContent = step.title;

		var closeBtn = document.createElement( 'button' );
		closeBtn.type = 'button';
		closeBtn.className = 'authyo-bf-tour-x';
		closeBtn.setAttribute( 'aria-label', I18N.close );
		var closeIcon = document.createElement( 'span' );
		closeIcon.className = 'dashicons dashicons-no-alt';
		closeIcon.setAttribute( 'aria-hidden', 'true' );
		closeBtn.appendChild( closeIcon );
		closeBtn.addEventListener( 'click', function () { closeTour( 'dismissed' ); } );

		head.appendChild( icon );
		head.appendChild( title );
		head.appendChild( closeBtn );

		var body = document.createElement( 'p' );
		body.id = 'authyo-bf-tour-body';
		body.className = 'authyo-bf-tour-body';
		body.textContent = step.body;

		var foot = document.createElement( 'div' );
		foot.className = 'authyo-bf-tour-foot';

		var count = document.createElement( 'span' );
		count.className = 'authyo-bf-tour-count';
		count.textContent = format( I18N.stepOf, index + 1, STEPS.length );

		var buttons = document.createElement( 'div' );
		buttons.className = 'authyo-bf-tour-buttons';

		if ( index > 0 ) {
			var back = document.createElement( 'button' );
			back.type = 'button';
			back.className = 'button authyo-bf-tour-back';
			back.textContent = I18N.back;
			back.addEventListener( 'click', function () { go( index - 1, -1 ); } );
			buttons.appendChild( back );
		}

		var next = document.createElement( 'button' );
		next.type = 'button';
		next.className = 'button button-primary authyo-bf-tour-next';
		next.textContent = isLast ? I18N.finish : I18N.next;
		next.addEventListener( 'click', function () {
			if ( isLast ) {
				closeTour( 'done' );
			} else {
				go( index + 1, 1 );
			}
		} );
		buttons.appendChild( next );

		foot.appendChild( count );
		foot.appendChild( buttons );

		var skip = document.createElement( 'button' );
		skip.type = 'button';
		skip.className = 'button-link authyo-bf-tour-skip';
		skip.textContent = I18N.skip;
		skip.addEventListener( 'click', function () { closeTour( 'dismissed' ); } );

		box.appendChild( head );
		box.appendChild( body );
		box.appendChild( foot );
		box.appendChild( skip );

		return { box: box, next: next };
	}

	function render( index, target ) {
		removeCard();
		clearHighlight();

		highlighted = target;
		highlighted.classList.add( 'authyo-bf-tour-highlight' );

		// A tall element is shown from its top; anything else is centred.
		var tall = highlighted.getBoundingClientRect().height > ( window.innerHeight || 800 ) * 0.6;
		highlighted.scrollIntoView( { block: tall ? 'start' : 'center', behavior: 'auto' } );

		ensureSpotlight();
		badge.textContent = String( index + 1 );
		placeSpotlight();

		var built = buildDialog( index );
		dialog = built.box;
		document.body.appendChild( dialog );
		placeDialog();

		document.removeEventListener( 'keydown', onKeydown, true );
		document.addEventListener( 'keydown', onKeydown, true );
		window.removeEventListener( 'resize', reposition );
		window.addEventListener( 'resize', reposition );

		// Images and fonts finishing to load can move the element after the
		// card was placed; follow it.
		if ( ! observer && 'function' === typeof window.ResizeObserver ) {
			observer = new window.ResizeObserver( reposition );
			observer.observe( document.body );
		}

		built.next.focus( { preventScroll: true } );
	}

	// -------------------------------------------------------------------
	// Navigation between steps
	// -------------------------------------------------------------------

	function navigate( url ) {
		window.location.assign( url );
	}

	/**
	 * Show step `index`, moving in direction `dir` (1 / -1) past any step whose
	 * element is not on the page. A step that lives on another settings tab
	 * saves the position first and then opens that tab; the tour resumes there.
	 */
	function go( index, dir ) {
		while ( index >= 0 && index < STEPS.length ) {
			var step = STEPS[ index ];

			if ( step.tab !== CFG.currentTab ) {
				save( { status: 'running', step: index } ).then( function () { navigate( step.url ); } );
				return;
			}

			var target = targetFor( step );
			if ( target ) {
				render( index, target );
				save( { status: 'running', step: index } );
				return;
			}

			index += dir;
		}

		// Walked off either end (every remaining step was unavailable).
		if ( dir > 0 ) {
			closeTour( 'done' );
		} else {
			removeAll();
		}
	}

	function hideWelcome() {
		var card = document.getElementById( 'authyo-bf-tour-welcome' );
		if ( card && card.parentNode ) {
			card.parentNode.removeChild( card );
		}
	}

	/** Start from the first step (or continue a tour that is still running). */
	function startTour() {
		hideWelcome();
		if ( 'running' === state.status && state.step > 0 && STEPS[ state.step ] ) {
			go( state.step, 1 );
		} else {
			go( 0, 1 );
		}
	}

	// -------------------------------------------------------------------
	// Wiring
	// -------------------------------------------------------------------

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}

		var startBtn = target.closest( '#authyo-bf-tour-start' );
		if ( startBtn ) {
			event.preventDefault();
			removeAll();
			startTour();
			return;
		}

		var action = target.closest( '[data-authyo-tour-action]' );
		if ( action ) {
			event.preventDefault();
			var kind = action.getAttribute( 'data-authyo-tour-action' );
			if ( 'start' === kind ) {
				removeAll();
				// The welcome card is the "first offer": starting always begins at step 1.
				state = { status: 'new', step: 0, tried: state.tried };
				startTour();
			} else {
				hideWelcome();
				save( { status: 'dismissed' } );
			}
			return;
		}

		var tried = target.closest( '[data-authyo-tour-tried]' );
		if ( tried ) {
			event.preventDefault();
			toggleTried( tried );
		}
	} );

	// -------------------------------------------------------------------
	// Checklist: the one item the administrator confirms themselves
	// -------------------------------------------------------------------

	function refreshProgress() {
		var items = document.querySelectorAll( '.authyo-bf-checklist-item' );
		var done = document.querySelectorAll( '.authyo-bf-checklist-item.is-done' ).length;
		var line = document.getElementById( 'authyo-bf-checklist-progress' );

		if ( line ) {
			line.textContent = ( done === items.length ) ? I18N.allDone : format( I18N.progress, done, items.length );
		}
	}

	function setTriedView( button, isDone ) {
		var item = button.closest( '.authyo-bf-checklist-item' );

		button.setAttribute( 'data-authyo-tour-tried', isDone ? '1' : '0' );
		button.textContent = isDone ? I18N.undo : I18N.markDone;

		if ( item ) {
			item.classList.toggle( 'is-done', isDone );

			// The matching segment of the progress strip in the header.
			var segment = document.querySelector( '.authyo-bf-checklist-seg[data-item="' + item.getAttribute( 'data-item' ) + '"]' );
			if ( segment ) {
				segment.classList.toggle( 'is-done', isDone );
			}

			var icon = item.querySelector( '.dashicons' );
			if ( icon ) {
				icon.classList.toggle( 'dashicons-yes-alt', isDone );
				icon.classList.toggle( 'dashicons-marker', ! isDone );
			}

			var label = item.querySelector( '.authyo-bf-checklist-state' );
			if ( label ) {
				label.textContent = isDone ? I18N.done : I18N.todo;
			}
		}

		refreshProgress();
	}

	function toggleTried( button ) {
		var wasDone = '1' === button.getAttribute( 'data-authyo-tour-tried' );

		setTriedView( button, ! wasDone );
		button.disabled = true;

		save( { tried: wasDone ? 0 : 1 } ).then( function ( saved ) {
			button.disabled = false;
			// If the save did not go through, show what the server really holds.
			setTriedView( button, !! ( saved && saved.tried ) );
		} );
	}

	// -------------------------------------------------------------------
	// Resume a tour that is still running on this tab
	// -------------------------------------------------------------------

	function init() {
		if ( 'running' === state.status && STEPS[ state.step ] && STEPS[ state.step ].tab === CFG.currentTab ) {
			go( state.step, 1 );
		}
	}

	if ( 'loading' !== document.readyState ) {
		init();
	} else {
		document.addEventListener( 'DOMContentLoaded', init );
	}
} )();
