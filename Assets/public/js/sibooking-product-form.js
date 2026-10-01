/**
 * The rental product form (Includes\RentBuy, the product page's add-to-cart form):
 *
 *  - "How many": WooCommerce's own quantity box, labelled "How many" and given − / + round
 *    buttons like the Guests stepper (44px, labelled for screen readers); the number itself is
 *    drawn plain, like Guests' (.sib-qty-input). The input stays WooCommerce's (name="quantity"),
 *    focusable, so everything that reads or moves it keeps working.
 *    A quantity WooCommerce renders hidden (one in stock, sold individually) gets nothing;
 *    a theme that already draws its own − / + keeps them and only gets the label.
 *  - Rent / Buy (a product that is rented and sold): the switch shows one view at a time.
 *    Its two buttons carry aria-pressed; Enter / Space press them, the arrow keys move
 *    between them. Add to cart posts the Buy view's own How many as the quantity, with
 *    isbookingpurchase, and none of the rental fields matter to it (DatesCart ignores
 *    them for a purchase). Reserve clears the purchase flag again.
 *
 * Without JavaScript the quantity box is WooCommerce's plain input, and both views show
 * stacked (RentBuy prints a heading over each).
 */
( function ( $ ) {
	'use strict';

	var __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : function ( s ) { return s; };
	var uid = 0;

	function icon( plus ) {
		return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="' + ( plus ? 'M6 12h12M12 6v12' : 'M6 12h12' ) + '"></path></svg>';
	}

	function num( v, d ) {
		var n = parseFloat( v );
		return isNaN( n ) ? d : n;
	}

	/** − / + buttons around a number input, in a .sib-qty wrapper. */
	function stepper( $input, $wrap ) {
		if ( $input.data( 'sibStepper' ) ) { return; }
		$input.data( 'sibStepper', true ).addClass( 'sib-qty-input' );
		var $minus = $( '<button type="button" class="sib-qty-btn sib-qty-minus"></button>' ).html( icon( false ) ).attr( 'aria-label', __( 'One fewer', 'sales-igniter-rentals-bookings-lite' ) );
		var $plus = $( '<button type="button" class="sib-qty-btn sib-qty-plus"></button>' ).html( icon( true ) ).attr( 'aria-label', __( 'One more', 'sales-igniter-rentals-bookings-lite' ) );
		var id = $input.attr( 'id' );
		if ( id ) { $minus.attr( 'aria-controls', id ); $plus.attr( 'aria-controls', id ); }
		var $box = $( '<span class="sib-qty-stepper"></span>' );
		$input.before( $box );
		$box.append( $minus, $input, $plus );
		$wrap.addClass( 'sib-qty--stepper' );

		function bounds() {
			return { min: num( $input.attr( 'min' ), 1 ), max: num( $input.attr( 'max' ), Infinity ), step: num( $input.attr( 'step' ), 1 ) || 1 };
		}
		function paint() {
			var b = bounds(), v = num( $input.val(), b.min );
			$minus.attr( 'aria-disabled', v <= b.min ? 'true' : 'false' );
			$plus.attr( 'aria-disabled', v >= b.max ? 'true' : 'false' );
		}
		function move( dir ) {
			var b = bounds(), v = num( $input.val(), b.min ) + dir * b.step;
			v = Math.max( b.min, Math.min( b.max, v ) );
			if ( String( v ) !== String( $input.val() ) ) {
				$input.val( v ).trigger( 'input' ).trigger( 'change' );
			}
			paint();
		}
		$minus.on( 'click', function () { move( -1 ); } );
		$plus.on( 'click', function () { move( 1 ); } );
		$input.on( 'input change', paint );
		// another script may change the limits (Guests: at least the units the party needs)
		if ( window.MutationObserver ) {
			new window.MutationObserver( paint ).observe( $input[ 0 ], { attributes: true, attributeFilter: [ 'min', 'max', 'value' ] } );
		}
		paint();
	}

	/** WooCommerce's quantity box on a rental form becomes "How many". */
	function howMany( $form ) {
		var $q = $form.find( 'input[name="quantity"]' ).first();
		if ( ! $q.length || 'hidden' === $q.attr( 'type' ) ) { return; }
		var $wrap = $q.closest( '.quantity' );
		if ( ! $wrap.length || $wrap.hasClass( 'sib-qty' ) ) { return; }
		$wrap.addClass( 'sib-qty' );
		var id = $q.attr( 'id' );
		if ( ! id ) { id = 'sib-qty-' + ( ++uid ); $q.attr( 'id', id ); }
		var label = __( 'How many', 'sales-igniter-rentals-bookings-lite' );
		var $label = $wrap.find( 'label[for="' + id + '"]' ).first();
		if ( $label.length ) {
			$label.text( label ).removeClass( 'screen-reader-text' ).addClass( 'sib-qty-label' );
		} else {
			$wrap.prepend( $( '<label class="sib-qty-label"></label>' ).attr( 'for', id ).text( label ) );
		}
		// the visible label names it; WooCommerce's "Product quantity" aria-label would win over it
		$q.removeAttr( 'aria-label' );
		// a theme's own − / + (Astra's, WooCommerce's block stepper) stay; ours only where there are none
		if ( ! $wrap.find( 'button, .minus, .plus' ).length ) {
			stepper( $q, $wrap );
		}
	}

	/** The Rent / Buy switch of one form. */
	function rentBuy( $form ) {
		var $switch = $form.find( '.sib-rb-switch' ).first();
		if ( ! $switch.length || $switch.data( 'sibReady' ) ) { return; }
		$switch.data( 'sibReady', true );
		$form.addClass( 'sib-rb-js sib-rb-ready' );
		var $options = $switch.find( '.sib-rb-option' );
		var $views = $form.find( '.sib-rb-view' );
		var $flag = $form.find( 'input[name="isbookingpurchase"][type="hidden"]' );
		var $buyQty = $form.find( '.sib-rb-qty-input' );
		if ( $buyQty.length ) { stepper( $buyQty, $buyQty.closest( '.sib-rb-qty' ) ); }

		function show( view, focus ) {
			$options.each( function () {
				var on = $( this ).attr( 'data-sib-view' ) === view;
				$( this ).attr( 'aria-pressed', on ? 'true' : 'false' ).attr( 'tabindex', on ? '0' : '-1' );
				if ( on && focus ) { this.focus(); }
			} );
			$views.each( function () {
				var on = $( this ).attr( 'data-sib-view' ) === view;
				$( this ).toggleClass( 'is-active', on ).prop( 'hidden', ! on );
			} );
			$form.attr( 'data-sib-mode', view );
			if ( 'rent' === view ) { $flag.val( '' ); }
			$( document ).trigger( 'sib:rentbuy', [ view, $form[ 0 ] ] );
		}

		$options.on( 'click', function () { show( $( this ).attr( 'data-sib-view' ), false ); } );
		$options.on( 'keydown', function ( e ) {
			var i = $options.index( this ), n = $options.length, next = -1;
			if ( 'ArrowRight' === e.key || 'ArrowDown' === e.key ) { next = ( i + 1 ) % n; }
			if ( 'ArrowLeft' === e.key || 'ArrowUp' === e.key ) { next = ( i - 1 + n ) % n; }
			if ( 'Home' === e.key ) { next = 0; }
			if ( 'End' === e.key ) { next = n - 1; }
			if ( next < 0 ) { return; }
			e.preventDefault();
			// right to left: the visual order is mirrored, so are the arrows
			if ( ( 'ArrowRight' === e.key || 'ArrowLeft' === e.key ) && 'rtl' === ( $( this ).closest( '[dir]' ).attr( 'dir' ) || document.documentElement.dir ) ) {
				next = ( 'ArrowRight' === e.key ) ? ( i - 1 + n ) % n : ( i + 1 ) % n;
			}
			show( $options.eq( next ).attr( 'data-sib-view' ), true );
		} );

		// Add to cart: the Buy view's How many is the quantity; the flag says "buy"
		$form.find( '.sib-rb-view--buy .single_add_to_cart_button' ).on( 'click', function () {
			$flag.val( 'true' );
			if ( $buyQty.length ) {
				$form.find( 'input[name="quantity"]' ).first().val( $buyQty.val() );
			}
		} );
		// Reserve: a rental again, whatever was clicked before
		$form.find( '.sib-rb-view--rent .single_add_to_cart_button' ).on( 'click', function () { $flag.val( '' ); } );

		show( $switch.attr( 'data-sib-default' ) === 'buy' ? 'buy' : 'rent', false );
	}

	function init() {
		$( 'form.cart' ).each( function () {
			var $form = $( this );
			if ( ! $form.find( '#sib-cal, .sib-rb-switch' ).length ) { return; }
			howMany( $form );
			rentBuy( $form );
		} );
	}

	$( init );
	// a variation's form re-renders nothing we own, but a quick view or a page builder may add a form later
	$( document ).on( 'sib:product-form', init );
}( jQuery ) );
