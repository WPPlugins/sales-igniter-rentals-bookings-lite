/* Theme Import / Export (Rentals > Settings > Advanced): confirm a package delete, keep the "front page" option tied to the homepage step,
   and ask for a licence note before exporting photos. No dependencies. */
( function () {
	'use strict';
	var t = window.sibookingKits || {};

	document.addEventListener( 'click', function ( e ) {
		var b = e.target.closest ? e.target.closest( '[data-sib-confirm="delete"]' ) : null;
		if ( b && ! window.confirm( t.confirmDelete || 'Delete?' ) ) {
			e.preventDefault();
		}
	} );

	var home = document.getElementById( 'sib-kit-step-homepage' );
	var front = document.getElementById( 'sib-kit-front' );
	if ( home && front ) {
		var sync = function () {
			front.disabled = ! home.checked;
			if ( ! home.checked ) {
				front.checked = false;
			}
		};
		home.addEventListener( 'change', sync );
		sync();
	}

	var form = document.getElementById( 'sib-kits-export' );
	if ( form ) {
		form.addEventListener( 'submit', function ( e ) {
			var img = document.getElementById( 'sib-exp-images' );
			var note = document.getElementById( 'sib-exp-note' );
			if ( img && img.checked && note && ! note.value.trim() ) {
				e.preventDefault();
				note.setAttribute( 'aria-invalid', 'true' );
				note.focus();
				window.alert( t.needNote || '' );
			}
		} );
	}
}() );
