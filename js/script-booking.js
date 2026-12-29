/* Battle Plan Web Design — Booking on the public site
 *
 * Anything with data-book-session="ID" is bookable: the Book buttons on the calendar
 * (script-events.js draws them from eventLog) and on event pages
 * (includes-site-pulse-booking-public.php).
 *
 *   1. Seats are LIVE. Pages are edge-cached, so after load — and after every calendar
 *      month change (bp:calendar-rendered) — this asks the server for the real seats
 *      and flips a sold-out date's button to its "full" text.
 *   2. Clicking opens a dialog: the date, the price, how many people. A paid date goes
 *      into the Store cart (store:add-booking, heard by script-store.js); a free one is
 *      reserved right here with a name and an email.
 */
( function () {
	'use strict';

	var cfg = window.BPBook || {};
	var ajaxUrl = cfg.ajax || '/wp-admin/admin-ajax.php';

	function post( action, data ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		Object.keys( data || {} ).forEach( function ( k ) { body.append( k, data[ k ] ); } );
		return fetch( ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( r ) { return r.json(); } );
	}

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( ch ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ ch ];
		} );
	}

	/* ------------------------------------------------------------ live seats */

	function refreshSeats() {
		var els = document.querySelectorAll( '[data-book-session]' );
		if ( ! els.length ) return;
		var ids = [];
		els.forEach( function ( el ) {
			var id = el.getAttribute( 'data-book-session' );
			if ( ids.indexOf( id ) < 0 ) ids.push( id );
		} );
		post( 'bp_book_seats', { ids: ids.join( ',' ) } ).then( function ( res ) {
			if ( ! res || ! res.success ) return;
			var seats = res.data || {};
			document.querySelectorAll( '.event-book[data-book-session]' ).forEach( function ( btn ) {
				var s = seats[ btn.getAttribute( 'data-book-session' ) ];
				if ( ! btn.hasAttribute( 'data-book-label' ) && ! btn.classList.contains( 'is-full' ) ) {
					btn.setAttribute( 'data-book-label', btn.textContent );
				}
				var full = ! s || ! s.open || s.left <= 0;
				// Full but bookable, with a waitlist: the button stays live and opens the waitlist form.
				var wait = full && s && s.open && s.waitlist;
				btn.classList.toggle( 'is-full', full );
				btn.disabled = full && ! wait;
				if ( wait ) btn.setAttribute( 'data-book-waitlist', '1' ); else btn.removeAttribute( 'data-book-waitlist' );
				// Not open yet: say when booking opens instead of "Full".
				btn.textContent = wait ? 'Join Waitlist' : full ? ( s && s.opens ? 'Opens ' + s.opens : ( btn.getAttribute( 'data-book-full' ) || 'Full' ) ) : ( btn.getAttribute( 'data-book-label' ) || btn.textContent );
				var slot = btn.closest( '.event-booking-slot' );
				if ( slot ) {
					slot.classList.toggle( 'is-full', full );
					// On phones the whole entry is what's tapped, so it carries the waitlist mark too.
					if ( wait ) slot.setAttribute( 'data-book-waitlist', '1' ); else slot.removeAttribute( 'data-book-waitlist' );
				}
			} );
			document.querySelectorAll( '[data-book-left]' ).forEach( function ( el ) {
				var s = seats[ el.getAttribute( 'data-book-left' ) ];
				el.textContent = ( s && s.open && s.left > 0 && s.left <= 5 ) ? ( s.left === 1 ? '1 spot left' : s.left + ' spots left' ) : '';
			} );
		} ).catch( function () {} );
	}

	/* ---------------------------------------------------------------- dialog */

	var dialog = null;

	function closeDialog() {
		if ( ! dialog ) return;
		dialog.remove();
		dialog = null;
		document.body.classList.remove( 'bp-book-open' );
	}

	function openDialog( sessionId ) {
		closeDialog();
		dialog = document.createElement( 'div' );
		dialog.className = 'bp-book-dialog';
		dialog.innerHTML = '<div class="bp-book-scrim" data-book-close></div>'
			+ '<div class="bp-book-panel" role="dialog" aria-modal="true" aria-label="Book">'
			+ '<button type="button" class="unique bp-book-x" data-book-close aria-label="Close">&times;</button>'
			+ '<div class="bp-book-body"><p class="bp-book-loading">Loading…</p></div></div>';
		document.body.appendChild( dialog );
		document.body.classList.add( 'bp-book-open' );

		post( 'bp_book_session', { id: sessionId } ).then( function ( res ) {
			if ( ! dialog ) return;
			if ( ! res || ! res.success ) { showMessage( ( res && res.data && res.data.message ) || 'That date is no longer available.' ); return; }
			render( res.data );
		} ).catch( function () { showMessage( 'Something went wrong. Please try again.' ); } );
	}

	function body() { return dialog && dialog.querySelector( '.bp-book-body' ); }

	function showMessage( text, ok ) {
		var b = body();
		if ( b ) b.innerHTML = '<p class="bp-book-msg' + ( ok ? ' is-ok' : '' ) + '">' + esc( text ) + '</p>';
	}

	function render( s ) {
		var b = body();
		if ( ! b ) return;
		var html = '<h2 class="bp-book-title">' + esc( s.title ) + '</h2>'
			+ '<p class="bp-book-when">' + esc( s.when ) + '</p>';
		// Already cleaned on the server (wp_kses_post), and formatted, so it goes in as HTML.
		if ( s.description ) html += '<div class="bp-book-desc">' + s.description + '</div>';
		// A series (one price, every date): list the dates the seat covers.
		if ( s.series > 1 && s.dates && s.dates.length ) {
			html += '<ul class="bp-book-dates">' + s.dates.map( function ( d ) { return '<li>' + esc( d ) + '</li>'; } ).join( '' ) + '</ul>';
		}
		var options = s.options || [];
		if ( s.price && ! options.length ) html += '<p class="bp-book-price">' + esc( s.price ) + ( s.deposit ? ' deposit' : '' ) + ' per person' + ( s.series > 1 ? ' for all ' + esc( s.series_text ) : '' ) + '</p>';

		if ( s.open && s.left <= 0 && s.waitlist ) { renderWaitlist( b, html, s ); return; }

		if ( ! s.open || s.left <= 0 ) {
			var why = s.closed || ( s.left <= 0 ? ( s.full_label || 'This date is full.' ) : 'This date can no longer be booked online.' );
			b.innerHTML = html + '<p class="bp-book-msg">' + esc( why ) + '</p>';
			return;
		}

		var numbers = function ( max ) {
			var out = '';
			for ( var i = 1; i <= max; i++ ) out += '<option value="' + i + '">' + i + '</option>';
			return out;
		};

		// Price options (a king bed, a bunk): pick one, then how many of it. The choice decides the price,
		// the quantity on offer, and whether it is paid in the cart or reserved right here.
		if ( options.length ) { renderOptions( b, html, s, options, numbers ); return; }

		html += '<label class="bp-book-field bp-book-seats"><span>How many people?</span><select data-book-seats>' + numbers( s.max ) + '</select></label>';
		if ( s.left <= 5 ) html += '<p class="bp-book-left">' + ( s.left === 1 ? 'Only 1 spot left.' : 'Only ' + s.left + ' spots left.' ) + '</p>';

		renderBooking( b, html, s, s.checkout );
	}

	function renderOptions( b, html, s, options, numbers ) {
		var first = options.filter( function ( o ) { return o.max > 0; } )[ 0 ];
		html += '<div class="bp-book-options" role="radiogroup" aria-label="Choose an option">' + options.map( function ( o ) {
			var out = o.max <= 0;
			return '<label class="bp-book-choice bp-book-option' + ( out ? ' is-full' : '' ) + '">'
				+ '<input type="radio" name="bp-book-option" value="' + esc( o.key ) + '"' + ( out ? ' disabled' : '' ) + ( o === first ? ' checked' : '' ) + '>'
				+ '<div class="bp-book-option-text"><strong>' + esc( o.name ) + '</strong>'
				+ ( o.who ? '<div class="bp-book-option-note">' + esc( o.who ) + '</div>' : '' )
				+ ( o.note ? '<div class="bp-book-option-note">' + esc( o.note ) + '</div>' : '' ) + '</div>'
				+ '<div class="bp-book-choice-state">' + esc( out ? 'Sold out' : o.price ) + ( ! out && s.deposit && o.checkout ? ' deposit' : '' ) + '</div></label>';
		} ).join( '' ) + '</div>'
			+ '<label class="bp-book-field bp-book-seats" data-book-seats-row><span>How many?</span><select data-book-seats></select></label>'
			+ '<div data-book-rest></div>';
		b.innerHTML = html;

		var rest   = b.querySelector( '[data-book-rest]' );
		var row    = b.querySelector( '[data-book-seats-row]' );
		var select = b.querySelector( '[data-book-seats]' );
		var paid   = null;
		var sync   = function () {
			var on = b.querySelector( '[name="bp-book-option"]:checked' );
			var o  = on && options.filter( function ( x ) { return x.key === on.value; } )[ 0 ];
			if ( ! o ) return;
			var was = parseInt( select.value, 10 ) || 1;
			select.innerHTML = numbers( o.max );
			select.value = String( Math.min( was, o.max ) );
			row.hidden = o.max < 2;
			// Only redrawn when it changes between paying and reserving, so a typed name is kept.
			if ( paid !== o.checkout ) { paid = o.checkout; renderBooking( rest, '', s, paid, b ); }
		};
		b.querySelectorAll( '[name="bp-book-option"]' ).forEach( function ( r ) { r.addEventListener( 'change', sync ); } );
		sync();
	}

	/* The last step: Add to Cart for a paid date, or the name-and-email form for a free one. `root` is
	   where the quantity and option controls are, when they sit outside `b`. */
	function renderBooking( b, html, s, checkout, root ) {
		root = root || b;
		var seatsNow  = function () { return parseInt( root.querySelector( '[data-book-seats]' ).value, 10 ) || 1; };
		var optionNow = function () { var on = root.querySelector( '[name="bp-book-option"]:checked' ); return on ? on.value : ''; };

		if ( checkout ) {
			var canCart = s.store_ready && document.querySelector( '[data-store-drawer]' );
			html += canCart
				? '<button type="button" class="bp-book-go" data-book-cart>Add to Cart</button>'
				: '<p class="bp-book-msg">Online payment isn\'t set up yet — please contact us to book.</p>';
			b.innerHTML = html;
			var cartBtn = b.querySelector( '[data-book-cart]' );
			if ( cartBtn ) cartBtn.addEventListener( 'click', function () {
				document.dispatchEvent( new CustomEvent( 'store:add-booking', { detail: { sessionId: s.id, qty: seatsNow(), option: optionNow() } } ) );
				closeDialog();
			} );
			return;
		}

		// Agreements to accept before booking: the text in a scrolling box, an "I agree" under each,
		// and one typed-name signature when any of them asks for it. The server re-checks all of it.
		var agree = s.agreements || [];
		var needSign = agree.some( function ( a ) { return a.signature; } );
		var agreeHtml = agree.map( function ( a ) {
			return '<div class="bp-book-agreement"><p class="bp-book-agreement-title">' + esc( a.title ) + '</p>'
				+ '<div class="bp-book-agreement-text" tabindex="0" role="document" aria-label="' + esc( a.title ) + '">' + a.body + '</div>'
				+ '<label class="bp-book-agreement-check"><input type="checkbox" name="agree" value="' + a.id + '"> I have read and agree to the ' + esc( a.title ) + '.</label></div>';
		} ).join( '' );
		if ( needSign ) agreeHtml += '<label class="bp-book-field"><span>Type your full name as your signature</span><input type="text" name="sign_name" autocomplete="name"></label>';

		html += '<form class="bp-book-form" novalidate>'
			+ '<label class="bp-book-field"><span>Name</span><input type="text" name="name" autocomplete="name" required></label>'
			+ '<label class="bp-book-field"><span>Email</span><input type="email" name="email" autocomplete="email" required></label>'
			+ '<label class="bp-book-field"><span>Phone <em>(optional)</em></span><input type="tel" name="phone" autocomplete="tel"></label>'
			+ '<label class="bp-book-hp" aria-hidden="true">Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label>'
			+ agreeHtml
			+ '<p class="bp-book-err" hidden></p>'
			+ '<button type="submit" class="bp-book-go">' + esc( s.book_label || 'Book Now' ) + '</button>'
			+ '</form>';
		b.innerHTML = html;

		var form = b.querySelector( 'form' );
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var err = form.querySelector( '.bp-book-err' );
			var go  = form.querySelector( '.bp-book-go' );
			var field = function ( n ) { return form.querySelector( '[name="' + n + '"]' ).value; };
			var data = {
				id: s.id,
				seats: seatsNow(),
				option: optionNow(),
				name: field( 'name' ).trim(),
				email: field( 'email' ).trim(),
				phone: field( 'phone' ).trim(),
				website: field( 'website' )
			};
			if ( ! data.name || ! /.+@.+\..+/.test( data.email ) ) {
				err.textContent = 'Please enter your name and email.';
				err.hidden = false;
				return;
			}
			var unticked = agree.filter( function ( a ) { return ! form.querySelector( '[name="agree"][value="' + a.id + '"]' ).checked; } )[ 0 ];
			if ( unticked ) {
				err.textContent = 'Please read and accept the ' + unticked.title + ' to continue.';
				err.hidden = false;
				return;
			}
			if ( agree.length ) data.agree = agree.map( function ( a ) { return a.id; } ).join( ',' );
			if ( needSign ) {
				data.sign_name = field( 'sign_name' ).trim();
				if ( data.sign_name.length < 2 ) {
					err.textContent = 'Please type your full name as your signature.';
					err.hidden = false;
					return;
				}
			}
			go.disabled = true;
			go.textContent = 'Booking…';
			post( 'bp_book_reserve', data ).then( function ( res ) {
				if ( res && res.success ) { showMessage( res.data.message, true ); refreshSeats(); return; }
				err.textContent = ( res && res.data && res.data.message ) || 'Something went wrong. Please try again.';
				err.hidden = false;
				go.disabled = false;
				go.textContent = s.book_label || 'Book Now';
			} ).catch( function () {
				err.textContent = 'Something went wrong. Please try again.';
				err.hidden = false;
				go.disabled = false;
				go.textContent = s.book_label || 'Book Now';
			} );
		} );
	}

	/* Full, with a waitlist: name + email, and they're emailed the moment a spot opens. */
	function renderWaitlist( b, html, s ) {
		// The class's own "full" wording ("Sold Out") gets a full stop when it doesn't end in one.
		var fullText = ( s.full_label || 'This is full' ).trim().replace( /([^.!?])$/, '$1.' );
		html += '<p class="bp-book-msg">' + esc( fullText ) + ' Join the waitlist and we\'ll email you as soon as a spot opens up.</p>'
			+ '<form class="bp-book-form" novalidate>'
			+ '<label class="bp-book-field"><span>Name</span><input type="text" name="name" autocomplete="name" required></label>'
			+ '<label class="bp-book-field"><span>Email</span><input type="email" name="email" autocomplete="email" required></label>'
			+ '<label class="bp-book-hp" aria-hidden="true">Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label>'
			+ '<p class="bp-book-err" hidden></p>'
			+ '<button type="submit" class="bp-book-go">Join Waitlist</button>'
			+ '</form>';
		b.innerHTML = html;
		var form = b.querySelector( 'form' );
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var err = form.querySelector( '.bp-book-err' );
			var go  = form.querySelector( '.bp-book-go' );
			var field = function ( n ) { return form.querySelector( '[name="' + n + '"]' ).value; };
			var data = { kind: s.wl_kind, id: s.wl_id, name: field( 'name' ).trim(), email: field( 'email' ).trim(), website: field( 'website' ) };
			if ( ! data.name || ! /.+@.+\..+/.test( data.email ) ) {
				err.textContent = 'Please enter your name and email.';
				err.hidden = false;
				return;
			}
			go.disabled = true;
			go.textContent = 'Joining…';
			var fail = function ( msg ) {
				err.textContent = msg || 'Something went wrong. Please try again.';
				err.hidden = false;
				go.disabled = false;
				go.textContent = 'Join Waitlist';
			};
			post( 'sp_waitlist_join', data ).then( function ( res ) {
				if ( res && res.success ) { showMessage( res.data.message, true ); return; }
				fail( res && res.data && res.data.message );
			} ).catch( function () { fail(); } );
		} );
	}

	/* A phone's calendar day is too small to tap one of several classes, so tapping a day that has
	   more than one opens a short list of them first; picking one opens its booking dialog. */
	function openChooser( entry ) {
		closeDialog();
		var slots = entry.querySelectorAll( '.event-booking-slot[data-book-session]' );
		var html = '<h2 class="bp-book-title">Choose a class</h2><div class="bp-book-choices">';
		slots.forEach( function ( slot ) {
			var full  = slot.classList.contains( 'is-full' );
			var label = ( slot.querySelector( '.event-booking-label' ) || slot ).textContent.replace( /\s+/g, ' ' ).trim();
			var btn   = slot.querySelector( '.event-book' );
			var wait  = full && btn && btn.hasAttribute( 'data-book-waitlist' );
			html += '<button type="button" class="unique bp-book-choice' + ( full ? ' is-full' : '' ) + '" data-book-pick="' + slot.getAttribute( 'data-book-session' ) + '"' + ( full && ! wait ? ' disabled' : '' ) + '>'
				+ '<span>' + esc( label ) + '</span><span class="bp-book-choice-state">' + esc( wait ? 'Join Waitlist' : full ? ( btn && btn.getAttribute( 'data-book-full' ) || 'Full' ) : ( btn && ( btn.getAttribute( 'data-book-label' ) || btn.textContent ) || 'Book' ) ) + '</span></button>';
		} );
		html += '</div>';
		dialog = document.createElement( 'div' );
		dialog.className = 'bp-book-dialog';
		dialog.innerHTML = '<div class="bp-book-scrim" data-book-close></div>'
			+ '<div class="bp-book-panel" role="dialog" aria-modal="true" aria-label="Choose a class">'
			+ '<button type="button" class="unique bp-book-x" data-book-close aria-label="Close">&times;</button>'
			+ '<div class="bp-book-body">' + html + '</div></div>';
		document.body.appendChild( dialog );
		document.body.classList.add( 'bp-book-open' );
	}

	/* ----------------------------------------------------------------- wiring */

	document.addEventListener( 'click', function ( e ) {
		if ( dialog && e.target.closest( '[data-book-close]' ) ) { closeDialog(); return; }
		var pick = e.target.closest( '[data-book-pick]' );
		if ( pick && ! pick.disabled ) { openDialog( pick.getAttribute( 'data-book-pick' ) ); return; }
		var multi = e.target.closest( '#calendar .event-booking-multi' );
		if ( multi && window.matchMedia( '(max-width: 860px)' ).matches ) { e.preventDefault(); openChooser( multi ); return; }
		var el = e.target.closest( '[data-book-session]' );
		if ( ! el || el.disabled || ( el.classList.contains( 'is-full' ) && ! el.hasAttribute( 'data-book-waitlist' ) ) ) return;
		// The calendar entry links to the event page; only its button (or a plain session entry) books.
		if ( e.target.closest( 'a' ) && ! e.target.closest( '.event-book' ) ) return;
		e.preventDefault();
		openDialog( el.getAttribute( 'data-book-session' ) );
	} );

	document.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Escape' ) closeDialog(); } );
	document.addEventListener( 'bp:calendar-rendered', refreshSeats );
	if ( document.readyState === 'loading' ) document.addEventListener( 'DOMContentLoaded', refreshSeats );
	else refreshSeats();
} )();
