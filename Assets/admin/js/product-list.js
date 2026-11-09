/**
 * The Products list (Admin\ProductList): "Make rentable" asks for its choices in a panel before the
 * bulk action posts, and Quick Edit opens with the row's rental switch and rates.
 */
( function () {
	'use strict';

	var settings = window.sibookingProductList || {};
	var form     = document.getElementById( 'posts-filter' );
	var panel    = document.getElementById( 'sib-rentable-panel' );

	function checkedRows() {
		return form.querySelectorAll( 'input[name="post[]"]:checked' ).length;
	}

	function bulkPanel() {
		if ( ! form || ! panel || 'function' !== typeof panel.showModal ) {
			return;
		}
		var fields  = panel.querySelector( 'fieldset' );
		var source  = panel.querySelector( '#sib-rate-source' );
		var by      = panel.querySelector( '#sib-rental-by' );
		var unit    = panel.querySelector( '#sib-rate-unit' );
		var unitRow = panel.querySelector( '.sib-rate-unit' );
		var count   = panel.querySelector( '.sib-rentable-count' );
		var { _n, sprintf } = window.wp.i18n;
		var submitter = null;
		var confirmed = false;

		function sync() {
			unitRow.hidden = 'regular' !== source.value;
			// a rate per night is a daily rate: hours do not apply
			unit.querySelector( '[value="hourly"]' ).disabled = 'nights' === by.value;
			if ( 'nights' === by.value ) {
				unit.value = 'daily';
			} else if ( 'datetime' === by.value ) {
				unit.value = 'hourly';
			}
		}
		source.addEventListener( 'change', sync );
		by.addEventListener( 'change', sync );

		function close() {
			fields.disabled = true;
			panel.close();
		}
		panel.addEventListener( 'cancel', function () {
			fields.disabled = true;
		} );
		panel.querySelector( '.sib-rentable-cancel' ).addEventListener( 'click', close );
		panel.querySelector( '.sib-rentable-go' ).addEventListener( 'click', function () {
			confirmed = true;
			panel.close();
			form.requestSubmit( submitter );
		} );

		form.addEventListener( 'submit', function ( event ) {
			var button = event.submitter;
			if ( confirmed || ! button || ( 'doaction' !== button.id && 'doaction2' !== button.id ) ) {
				return;
			}
			var select = document.getElementById( 'doaction' === button.id ? 'bulk-action-selector-top' : 'bulk-action-selector-bottom' );
			if ( ! select || settings.action !== select.value || ! checkedRows() ) {
				return;
			}
			event.preventDefault();
			submitter       = button;
			fields.disabled = false;
			count.textContent = sprintf(
				/* translators: %d: number of products */
				_n( '%d product selected.', '%d products selected.', checkedRows(), 'sales-igniter-rentals-bookings-lite' ),
				checkedRows()
			);
			sync();
			panel.showModal();
		} );
	}

	function quickEdit() {
		var list = document.getElementById( 'the-list' );
		if ( ! list ) {
			return;
		}
		list.addEventListener( 'click', function ( event ) {
			var link = event.target.closest ? event.target.closest( '.editinline' ) : null;
			var row  = link ? link.closest( 'tr' ) : null;
			var data = row ? row.querySelector( '.sib-rental-data' ) : null;
			if ( ! data ) {
				return;
			}
			// WordPress builds the edit row in its own click handler
			window.setTimeout( function () {
				var edit = document.getElementById( row.id.replace( 'post-', 'edit-' ) );
				var box  = edit ? edit.querySelector( '.sib-quick-rental' ) : null;
				if ( ! box ) {
					return;
				}
				var can   = '1' === data.dataset.can;
				var rates = '1' === data.dataset.rates;
				box.hidden = ! can;
				box.querySelector( '[name="sib_quick_rental"]' ).value = can ? '1' : '0';
				box.querySelector( '[name="sib_rental_on"]' ).checked = '1' === data.dataset.on;
				box.querySelector( '[name="sib_daily_price"]' ).value = data.dataset.daily;
				box.querySelector( '[name="sib_hourly_price"]' ).value = data.dataset.hourly;
				box.querySelector( '.sib-quick-rates' ).hidden = ! rates;
				box.querySelector( '.sib-quick-rates-note' ).hidden = rates;
			}, 0 );
		} );
	}

	bulkPanel();
	quickEdit();
}() );
