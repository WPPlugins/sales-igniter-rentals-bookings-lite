/**
 * The "Rates" toggle on the pricing card Includes\\Price prints, on a product page and on
 * the loop cards of the shop, category and related-product grids. data-open="auto" means
 * open on wide screens and folded under 640px (CSS); the first click reads the table's real
 * state, so the toggle never fights the stylesheet.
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
}( jQuery ) );
