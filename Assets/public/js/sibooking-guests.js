/**
 * The party size on a product page (templates/single-product/add-to-cart/guests.php).
 *
 * Progressive enhancement of real number inputs: without this file each row is a
 * plain <input type="number"> that posts under its own name. With it every row
 * becomes a stepper -- 44px minus / plus <button>s around a polite <output> -- and
 * more than one row folds into a "2 guests" button that opens a dialog (a bottom
 * sheet under 640px, CSS).
 *
 * What it keeps in step with the rest of the form:
 *   - person mode: the quantity IS the seats, so input[name=quantity] follows the
 *     party (and is hidden);
 *   - unit mode: the quantity never drops below the units the party needs
 *     (5 guests in rooms for 2 = 3 rooms), and says so when it raises it;
 *   - both: a `sib:guests:change` event on the document, which the booking bar
 *     (sibookingCalendarUi.js) answers with a fresh quote.
 *
 * At a limit the button gets aria-disabled, not disabled, so keyboard focus stays
 * where it is, and the reason is written under the row.
 */
( function ( $ ) {
	'use strict';

	var i18n = ( window.wp && window.wp.i18n ) ? window.wp.i18n : {
		__: function ( s ) { return s; },
		_n: function ( s, p, n ) { return 1 === n ? s : p; },
		sprintf: function ( s ) {
			var args = Array.prototype.slice.call( arguments, 1 ), i = 0;
			return String( s ).replace( /%(\d+\$)?d|%(\d+\$)?s/g, function () { return args[ i++ ]; } );
		}
	};
	var __ = i18n.__, _n = i18n._n, sprintf = i18n.sprintf;

	function int( v, fallback ) {
		var n = parseInt( v, 10 );
		return isNaN( n ) ? fallback : n;
	}

	function Guests( root ) {
		var self = this;
		this.root = root;
		this.$root = $( root );
		this.$form = this.$root.closest( 'form' );
		this.mode = root.getAttribute( 'data-mode' ) || 'off';
		this.max = int( root.getAttribute( 'data-max' ), 0 );           // per unit (unit) / per booking (person)
		this.min = int( root.getAttribute( 'data-min' ), 1 );
		this.capacity = int( root.getAttribute( 'data-capacity' ), 0 ); // 0 = no limit we know of
		this.infantsSeat = '1' === root.getAttribute( 'data-infants-seat' );
		this.multi = this.$root.hasClass( 'sib-guests--multi' );
		this.touched = false;
		this.rows = [];
		this.$root.find( '.sib-guests-row' ).each( function () {
			var $r = $( this );
			self.rows.push( {
				key: $r.attr( 'data-key' ),
				$el: $r,
				label: $.trim( $r.find( '.sib-guests-label' ).text() ),
				$input: $r.find( '.sib-guests-input' ),
				$output: $r.find( '.sib-guests-value' ),
				$minus: $r.find( '.sib-guests-minus' ),
				$plus: $r.find( '.sib-guests-plus' ),
				$why: $r.find( '.sib-guests-why' ),
				min: int( $r.attr( 'data-min' ), 0 ),
				max: '' === ( $r.attr( 'data-max' ) || '' ) ? 0 : int( $r.attr( 'data-max' ), 0 ),
				// the per-unit limits (pets, infants): so many per room booked
				perUnit: int( $r.attr( 'data-per-unit' ), 0 ),
				def: int( $r.find( '.sib-guests-input' ).val(), 0 ),
				counts: '1' === $r.attr( 'data-counts' )
			} );
		} );
		this.$total = this.$root.find( '.sib-guests-total' );
		this.$msg = this.$root.find( '.sib-guests-msg' );
		this.enhance();
		this.bind();
		this.applySession();
		this.render( false );
		this.syncQuantity( true );
	}

	Guests.prototype.row = function ( key ) {
		for ( var i = 0; i < this.rows.length; i++ ) {
			if ( this.rows[ i ].key === key ) { return this.rows[ i ]; }
		}
		return null;
	};

	Guests.prototype.value = function ( key ) {
		var r = this.row( key );
		return r ? Math.max( 0, int( r.$input.val(), 0 ) ) : 0;
	};

	/** The types that add up to the guests once there is a breakdown (Model\\Guests::COUNTED). */
	var COUNTED = [ 'adults', 'children', 'seniors', 'students', 'type1', 'type2', 'type3' ];

	/** Whether the picker asks for a breakdown (adults and other types) rather than a plain total. */
	Guests.prototype.typed = function () {
		var self = this;
		return COUNTED.some( function ( k ) { return !! self.row( k ); } );
	};

	/** { guests, adults, children, seniors, students, type1-3, infants, pets }: guests = the breakdown's sum when there is one. */
	Guests.prototype.values = function () {
		var self = this, v = { guests: this.value( 'guests' ), infants: this.value( 'infants' ), pets: this.value( 'pets' ) };
		COUNTED.forEach( function ( k ) { v[ k ] = self.value( k ); } );
		if ( this.typed() ) { v.guests = COUNTED.reduce( function ( n, k ) { return n + v[ k ]; }, 0 ); }
		return v;
	};

	/** Guests who count toward the maximum (adults + children, or the plain total). */
	Guests.prototype.counted = function () {
		var n = 0;
		this.rows.forEach( function ( r ) { if ( r.counts ) { n += Math.max( 0, int( r.$input.val(), 0 ) ); } } );
		return n;
	};

	Guests.prototype.seats = function () {
		var v = this.values();
		return Math.max( 1, v.guests + ( this.infantsSeat ? v.infants : 0 ) );
	};

	Guests.prototype.unitsNeeded = function () {
		if ( 'person' === this.mode ) { return this.seats(); }
		if ( 'unit' === this.mode && this.max > 0 ) { return Math.max( 1, Math.ceil( this.values().guests / this.max ) ); }
		return 1;
	};

	Guests.prototype.enhance = function () {
		if ( this.$root.hasClass( 'sib-guests--plain' ) ) { return; }
		this.$root.addClass( 'is-enhanced' );
		this.$root.find( '.sib-guests-btn, .sib-guests-value' ).prop( 'hidden', false );
		this.$root.find( '.sib-guests-input' ).attr( { tabindex: '-1', 'aria-hidden': 'true' } );
		if ( this.multi ) {
			this.$trigger = this.$root.find( '.sib-guests-trigger' ).prop( 'hidden', false );
			this.$pop = this.$root.find( '.sib-guests-pop' ).prop( 'hidden', true );
		}
		if ( 'person' === this.mode ) {
			// the quantity is the seats: nothing to type
			this.$form.addClass( 'sib-guests-person' );
		}
		if ( 'unit' === this.mode ) {
			// the quantity box counts units (rooms, cabins, boats); sibooking-product-form.js
			// labels it "How many" on every rental form
			this.$form.addClass( 'sib-guests-unit' );
		}
	};

	Guests.prototype.bind = function () {
		var self = this;
		this.$root.on( 'click', '.sib-guests-btn', function ( e ) {
			e.preventDefault();
			if ( 'true' === this.getAttribute( 'aria-disabled' ) ) { return; }
			var key = $( this ).closest( '.sib-guests-row' ).attr( 'data-key' );
			self.step( key, $( this ).hasClass( 'sib-guests-plus' ) ? 1 : -1 );
		} );
		// plain inputs (previous picker) and typed values
		this.$root.on( 'change', '.sib-guests-input', function () {
			var key = $( this ).closest( '.sib-guests-row' ).attr( 'data-key' );
			self.touched = true;
			self.set( key, int( this.value, 0 ) );
		} );
		if ( this.multi && this.$trigger && this.$trigger.length ) {
			this.$trigger.on( 'click', function () { self.$pop.prop( 'hidden' ) ? self.open() : self.close( true ); } );
			this.$root.on( 'click', '.sib-guests-done', function () { self.close( true ); } );
			this.$root.on( 'keydown', function ( e ) { if ( 'Escape' === e.key && ! self.$pop.prop( 'hidden' ) ) { e.preventDefault(); self.escaped = true; self.close( true ); } } );
			// the Escape that closed our dialog is ours: a theme listening on the document
			// (Astra's mobile cart) would otherwise act on its keyup and move the focus away
			this.$root.on( 'keyup', function ( e ) { if ( 'Escape' === e.key && self.escaped ) { e.stopPropagation(); self.escaped = false; } } );
			$( document ).on( 'mousedown touchstart', function ( e ) {
				if ( ! self.$pop.prop( 'hidden' ) && ! $( e.target ).closest( self.root ).length ) { self.close( false ); }
			} );
		}
		// the quantity box, where it is still the customer's to set (unit mode)
		this.$form.on( 'change', 'input[name="quantity"]', function () {
			if ( self.syncing ) { return; }
			self.syncQuantity( false );
			// a per-room limit (pets) follows the rooms booked
			var moved = self.clampAll();
			self.render( false );
			if ( moved ) { self.changed(); }
		} );
		// a cached page learns the visitor's own party after load (sibooking-fresh.js):
		// the party the cached copy carried may be whoever filled the cache, so a visitor
		// with none gets the rows' defaults back, and a quote on screen is asked again
		$( document.body ).on( 'sibooking_data_refreshed', function () {
			if ( self.touched ) { return; }
			var before = JSON.stringify( self.values() );
			var d = window.sibooking && window.sibooking.data;
			if ( d && d.sessionGuests ) {
				self.applySession();
			} else {
				self.rows.forEach( function ( r ) { r.$input.val( r.def ); } );
				self.say( '' );
			}
			self.render( false );
			self.syncQuantity( true );
			if ( JSON.stringify( self.values() ) !== before ) { self.changed(); }
		} );
	};

	Guests.prototype.open = function () {
		this.$pop.prop( 'hidden', false );
		// a dialog that would run past the product's column (or the screen) opens from the other edge
		this.$pop.removeClass( 'is-end' );
		var box = this.$pop.get( 0 ).getBoundingClientRect();
		var column = ( this.$form.get( 0 ) || document.documentElement ).getBoundingClientRect();
		var right = Math.min( column.right, document.documentElement.clientWidth );
		var left = Math.max( column.left, 0 );
		if ( 'fixed' !== this.$pop.css( 'position' ) && ( box.right > right + 1 || box.left < left - 1 ) ) {
			this.$pop.addClass( 'is-end' );
		}
		this.$trigger.attr( 'aria-expanded', 'true' );
		this.$root.addClass( 'is-open' );
		var first = this.$pop.find( '.sib-guests-btn:not([aria-disabled="true"])' ).first();
		if ( first.length ) { first.trigger( 'focus' ); }
	};

	Guests.prototype.close = function ( refocus ) {
		if ( ! this.$pop || this.$pop.prop( 'hidden' ) ) { return; }
		this.$pop.prop( 'hidden', true );
		this.$trigger.attr( 'aria-expanded', 'false' );
		this.$root.removeClass( 'is-open' );
		if ( refocus ) { this.$trigger.trigger( 'focus' ); }
	};

	/** The most a row can go to right now, and why it cannot go further. */
	Guests.prototype.ceiling = function ( r ) {
		var cap = r.max > 0 ? r.max : Infinity;
		var why = r.max > 0 ? 'row' : '';
		if ( r.perUnit > 0 && 'unit' === this.mode ) {
			// per room booked, as the server counts it: the quantity, or the rooms the party needs
			cap = r.perUnit * Math.max( this.quantity(), this.unitsNeeded() );
			why = 'row';
		}
		if ( r.counts && this.capacity > 0 ) {
			var others = this.counted() - Math.max( 0, int( r.$input.val(), 0 ) );
			// the rental's capacity is the reason whenever it is what stops the row
			if ( this.capacity - others <= cap ) { cap = this.capacity - others; why = 'capacity'; }
		}
		return { max: Math.max( r.min, cap ), why: why };
	};

	/** The quantity box's value (1 when there is none). */
	Guests.prototype.quantity = function () {
		var $q = this.$form.find( 'input[name="quantity"]' ).first();
		return $q.length ? Math.max( 1, int( $q.val(), 1 ) ) : 1;
	};

	/** Clamp every row to what it may hold now; true when one moved. */
	Guests.prototype.clampAll = function () {
		var self = this, moved = false;
		this.rows.forEach( function ( r ) {
			var c = self.ceiling( r );
			var before = int( r.$input.val(), r.min );
			var n = Math.max( r.min, Math.min( c.max, before ) );
			if ( n !== before ) { moved = true; }
			r.$input.val( n );
		} );
		return moved;
	};

	Guests.prototype.limitText = function ( r, why, cap ) {
		if ( 'capacity' === why ) {
			return 'person' === this.mode
				? sprintf( _n( 'Up to %d guest can book at once.', 'Up to %d guests can book at once.', this.capacity, 'sales-igniter-rentals-bookings-lite' ), this.capacity )
				: sprintf( _n( 'This rental takes up to %d guest.', 'This rental takes up to %d guests.', this.capacity, 'sales-igniter-rentals-bookings-lite' ), this.capacity );
		}
		if ( 'row' === why ) {
			// the per-type limits: "Up to 2 pets are allowed."
			switch ( r.key ) {
				case 'pets': return sprintf( _n( 'Up to %d pet is allowed.', 'Up to %d pets are allowed.', cap || r.max, 'sales-igniter-rentals-bookings-lite' ), cap || r.max );
				case 'infants': return sprintf( _n( 'Up to %d infant is allowed.', 'Up to %d infants are allowed.', cap || r.max, 'sales-igniter-rentals-bookings-lite' ), cap || r.max );
			}
			return sprintf( _n( 'Up to %d guest can book at once.', 'Up to %d guests can book at once.', r.max, 'sales-igniter-rentals-bookings-lite' ), r.max );
		}
		return '';
	};

	Guests.prototype.step = function ( key, delta ) {
		this.touched = true;
		var before = this.value( key );
		// a child or an infant without an adult: the party gets one adult first
		if ( delta > 0 && ( 'children' === key || 'infants' === key ) && this.row( 'adults' ) && 0 === this.value( 'adults' ) ) {
			this.set( 'adults', 1, true );
		}
		this.set( key, before + delta );
	};

	Guests.prototype.set = function ( key, n, quiet ) {
		var r = this.row( key );
		if ( ! r ) { return; }
		var c = this.ceiling( r );
		n = Math.max( r.min, Math.min( c.max, int( n, r.min ) ) );
		r.$input.val( n );
		this.render( true );
		if ( ! quiet ) { this.syncQuantity( false ); this.changed(); }
	};

	/** Buttons, outputs, the reasons under the rows, the trigger text and the posted total. */
	Guests.prototype.render = function () {
		var self = this;
		this.rows.forEach( function ( r ) {
			var n = Math.max( 0, int( r.$input.val(), r.min ) );
			var c = self.ceiling( r );
			r.$output.text( n );
			var atMin = n <= r.min, atMax = n >= c.max;
			r.$minus.attr( 'aria-disabled', atMin ? 'true' : 'false' );
			r.$plus.attr( 'aria-disabled', atMax ? 'true' : 'false' );
			// the rental's capacity stops adults and children alike: say it once, under the last row it stops
			var why = atMax && c.why ? c.why : '';
			if ( 'capacity' === why ) { r.capacityStop = true; } else { r.capacityStop = false; }
			r.$why.text( why && 'capacity' !== why ? self.limitText( r, why, c.max ) : '' );
		} );
		var stopped = this.rows.filter( function ( r ) { return r.capacityStop; } );
		if ( stopped.length ) {
			stopped[ stopped.length - 1 ].$why.text( this.limitText( stopped[ 0 ], 'capacity', 0 ) );
		}
		if ( this.$total.length ) { this.$total.val( this.values().guests ); }
		if ( this.$trigger ) {
			this.$trigger.find( '.sib-guests-trigger-text' ).text( this.summary() );
		}
	};

	/** "2 adults, 1 child" / "3 guests" / "Riders: 3" -- as Model\Guests::summary() words it. */
	Guests.prototype.summary = function () {
		var v = this.values(), parts = [];
		if ( this.typed() ) {
			var self = this;
			if ( v.adults ) { parts.push( sprintf( _n( '%d adult', '%d adults', v.adults, 'sales-igniter-rentals-bookings-lite' ), v.adults ) ); }
			if ( v.children ) { parts.push( sprintf( _n( '%d child', '%d children', v.children, 'sales-igniter-rentals-bookings-lite' ), v.children ) ); }
			if ( v.seniors ) { parts.push( sprintf( _n( '%d senior', '%d seniors', v.seniors, 'sales-igniter-rentals-bookings-lite' ), v.seniors ) ); }
			if ( v.students ) { parts.push( sprintf( _n( '%d student', '%d students', v.students, 'sales-igniter-rentals-bookings-lite' ), v.students ) ); }
			[ 'type1', 'type2', 'type3' ].forEach( function ( k ) {
				/* translators: 1: how many, 2: the store's name for the guest type ("Youth") */
				if ( v[ k ] && self.row( k ) ) { parts.push( sprintf( __( '%1$d %2$s', 'sales-igniter-rentals-bookings-lite' ), v[ k ], self.row( k ).label ) ); }
			} );
		} else if ( '1' === this.root.getAttribute( 'data-custom-label' ) ) {
			/* translators: 1: what the product calls its guests ("Riders"), 2: how many */
			parts.push( sprintf( __( '%1$s: %2$d', 'sales-igniter-rentals-bookings-lite' ), this.root.getAttribute( 'data-label' ), v.guests ) );
		} else {
			parts.push( sprintf( _n( '%d guest', '%d guests', v.guests, 'sales-igniter-rentals-bookings-lite' ), v.guests ) );
		}
		if ( v.infants ) { parts.push( sprintf( _n( '%d infant', '%d infants', v.infants, 'sales-igniter-rentals-bookings-lite' ), v.infants ) ); }
		if ( v.pets ) { parts.push( sprintf( _n( '%d pet', '%d pets', v.pets, 'sales-igniter-rentals-bookings-lite' ), v.pets ) ); }
		return parts.join( ', ' );
	};

	Guests.prototype.say = function ( text ) {
		this.$msg.text( text || '' ).prop( 'hidden', ! text );
	};

	/**
	 * Keep the quantity box in step with the party: person mode sets it to the seats;
	 * unit mode raises it to the units the party needs and says so.
	 */
	Guests.prototype.syncQuantity = function ( silent ) {
		var $q = this.$form.find( 'input[name="quantity"]' ).first();
		if ( ! $q.length ) { return; }
		var have = Math.max( 1, int( $q.val(), 1 ) );
		var want = have;
		if ( 'person' === this.mode ) {
			want = this.seats();
		} else if ( 'unit' === this.mode ) {
			var needed = this.unitsNeeded();
			if ( have < needed ) {
				want = needed;
				if ( ! silent ) {
					this.say( sprintf( _n( '%1$d guest needs %2$d of these, so How many is now %2$d.', '%1$d guests need %2$d of these, so How many is now %2$d.', this.values().guests, 'sales-igniter-rentals-bookings-lite' ), this.values().guests, needed ) );
				}
			} else if ( ! silent ) {
				this.say( '' );
			}
		}
		if ( want !== have ) {
			this.syncing = true;
			$q.val( want ).trigger( 'change' );
			this.syncing = false;
		}
	};

	/** The party last searched for or booked (session), clamped to this product's limits -- and said so when it was. */
	Guests.prototype.applySession = function () {
		var d = window.sibooking && window.sibooking.data;
		var s = d && d.sessionGuests;
		if ( ! s || this.touched ) { return; }
		var self = this;
		var wanted = 0;
		if ( this.row( 'adults' ) || this.row( 'children' ) ) {
			[ 'adults', 'children', 'seniors', 'students', 'type1', 'type2', 'type3', 'infants', 'pets' ].forEach( function ( k ) {
				if ( self.row( k ) && s[ k ] ) { self.row( k ).$input.val( s[ k ] ); }
			} );
			// no Children row here: the searched children travel as adults
			if ( ! this.row( 'children' ) && s.children && this.row( 'adults' ) ) {
				this.row( 'adults' ).$input.val( ( s.adults || 0 ) + s.children );
			}
			if ( ! s.adults && ! s.children && s.guests && this.row( 'adults' ) ) { this.row( 'adults' ).$input.val( s.guests ); }
			wanted = ( s.adults || 0 ) + ( s.children || 0 ) || s.guests || 0;
		} else if ( this.row( 'guests' ) && s.guests ) {
			this.row( 'guests' ).$input.val( s.guests );
			wanted = s.guests;
		}
		// clamp every row, counted rows against the capacity
		this.rows.forEach( function ( r ) {
			var c = self.ceiling( r );
			var n = Math.max( r.min, Math.min( c.max, int( r.$input.val(), r.min ) ) );
			r.$input.val( n );
		} );
		var got = this.values().guests;
		if ( wanted && got !== wanted ) {
			// "You searched for" only when a search remembered it; a party carried over from
			// the last add to cart is simply held to this rental's limit
			if ( false === s.searched ) {
				this.say( this.capacity ? this.limitText( null, 'capacity' ) : '' );
			} else {
				this.say( sprintf( _n( 'You searched for %1$d guest; this rental takes %2$d, so the party is set to %2$d.', 'You searched for %1$d guests; this rental takes %2$d, so the party is set to %2$d.', wanted, 'sales-igniter-rentals-bookings-lite' ), wanted, got ) );
			}
		}
	};

	Guests.prototype.changed = function () {
		$( document ).trigger( 'sib:guests:change', [ this.values(), this.root ] );
	};

	function boot( scope ) {
		$( scope || document ).find( '.sib-guests' ).each( function () {
			if ( ! this.sibGuests ) { this.sibGuests = new Guests( this ); }
		} );
	}

	window.SibookingGuests = {
		boot: boot,
		/** The party of the form a node is in, or null. */
		values: function ( node ) {
			var el = $( node ).closest( 'form' ).find( '.sib-guests' ).get( 0 );
			return el && el.sibGuests ? el.sibGuests.values() : null;
		}
	};

	$( function () { boot(); } );
}( jQuery ) );
