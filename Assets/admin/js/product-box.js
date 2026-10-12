/**
 * The product edit screen's "Rentals & Bookings" box (Admin\ProductBox, W-35).
 *
 * - A summary chip opens the place that holds its setting: an ACF tab of a box
 *   (data-sib-box + data-sib-tab), or a WooCommerce Product data panel (data-sib-panel).
 *   A closed box is opened first; a box other than the one the chip is in is scrolled to.
 * - The note under WooCommerce's Regular price shows while "Enable Booking" is ticked.
 */
(function () {
	'use strict';

	var BOX = 'acf-group_61d28753aedd5';
	var ENABLE = 'field_61d2877003819';

	function openBox(box) {
		if (box.classList.contains('closed')) {
			box.classList.remove('closed');
			var toggle = box.querySelector('.handlediv');
			if (toggle) {
				toggle.setAttribute('aria-expanded', 'true');
			}
		}
	}

	function bringIntoView(el) {
		var r = el.getBoundingClientRect();
		if (r.top < 0 || r.top > window.innerHeight * 0.6) {
			el.scrollIntoView({ block: 'start', behavior: 'smooth' });
		}
	}

	document.addEventListener('click', function (e) {
		var chip = e.target.closest ? e.target.closest('.sib-sum-chip') : null;
		if (!chip) {
			return;
		}
		var panel = chip.getAttribute('data-sib-panel');
		var boxId = chip.getAttribute('data-sib-box');
		var tab = chip.getAttribute('data-sib-tab');
		var box = null;
		if (panel) {
			var link = document.querySelector('.product_data_tabs a[href="#' + panel + '"]');
			box = document.getElementById('woocommerce-product-data');
			if (!link || !box) {
				return;
			}
			e.preventDefault();
			openBox(box);
			link.click();
			bringIntoView(box);
			return;
		}
		box = boxId ? document.getElementById(boxId) : null;
		if (!box) {
			return;
		}
		e.preventDefault();
		openBox(box);
		if (tab) {
			var button = box.querySelector('.acf-tab-wrap .acf-tab-button[data-key="' + tab + '"]');
			if (button) {
				button.click();
			}
		}
		if (!box.contains(chip)) {
			bringIntoView(box);
		}
	});

	function note() {
		var n = document.querySelector('.sib-regular-price-note');
		var box = document.getElementById(BOX);
		var input = box ? box.querySelector('.acf-field[data-key="' + ENABLE + '"] input[type="checkbox"]') : null;
		if (!n || !input) {
			return;
		}
		var sync = function () {
			n.hidden = !input.checked;
		};
		input.addEventListener('change', sync);
		sync();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', note);
	} else {
		note();
	}
})();
