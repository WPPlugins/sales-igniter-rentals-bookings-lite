/**
 * The pricing card Includes\\Price prints, on a product page and on the loop cards of the shop,
 * category and related-product grids.
 *
 * The "Rates" toggle: only on a card that can start folded (data-open "false" / "true": the loop
 * cards); the first click reads the table's real state, so the toggle never fights the stylesheet.
 *
 * "Show all N prices": a table of more than 4 rows shows its first 4 (class sib-rates--folded); the
 * button under it shows the rest and folds them back. Its two labels come translated in
 * data-more / data-less.
 */
( function ( $ ) {
	'use strict';

	function pricingOpen( card ) {
		var t = card.querySelector( '.sib-rates' );
		return !! ( t && window.getComputedStyle( t ).display !== 'none' );
	}

	$( function () {
		$( '.sib-pricing[data-open="auto"]' ).each( function () {
			var b = this.querySelector( '.sib-pricing-toggle' );
			if ( b ) {
				b.setAttribute( 'aria-expanded', pricingOpen( this ) ? 'true' : 'false' );
			}
		} );
	} );

	$( document ).on( 'click', '.sib-pricing-toggle', function () {
		var card = $( this ).closest( '.sib-pricing' )[ 0 ];
		if ( ! card ) {
			return;
		}
		var open = pricingOpen( card );
		card.setAttribute( 'data-open', open ? 'false' : 'true' );
		this.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
	} );

	$( document ).on( 'click', '.sib-rates-more', function () {
		var id = this.getAttribute( 'aria-controls' );
		var t = id ? document.getElementById( id ) : null;
		if ( ! t ) {
			var card = $( this ).closest( '.sib-pricing' )[ 0 ];
			t = card ? card.querySelector( '.sib-rates' ) : null;
		}
		if ( ! t ) {
			return;
		}
		var open = t.classList.contains( 'sib-rates--folded' );
		t.classList.toggle( 'sib-rates--folded', ! open );
		this.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		var label = this.getAttribute( open ? 'data-less' : 'data-more' );
		if ( label ) {
			this.textContent = label;
		}
	} );
}( jQuery ) );
