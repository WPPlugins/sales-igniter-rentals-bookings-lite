/**
 * The product edit screen's "Rentals & Bookings" box (Admin\ProductBox, W-35).
 *
 * - A summary chip opens the place that holds its setting: an ACF tab of a box
 *   (data-sib-box + data-sib-tab), or a WooCommerce Product data panel (data-sib-panel).
 *   A closed box is opened first; a box other than the one the chip is in is scrolled to.
 * - The note under WooCommerce's Regular price shows while "Enable Booking" is ticked.
 * - The chips follow the form as it is edited (W42): after a change the form goes to
 *   wp_ajax_sibooking_product_summary, which answers the chips for the unsaved values
 *   (nothing is saved), and they replace the ones on screen.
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

	/* ---------------------------------------------------------- live chips (W42) */

	var cfg = window.sibookingProductBox || null;
	var timer = null;
	var sent = 0;

	/** The fields a save would store as product data: the custom fields and the product meta. */
	function formData(form) {
		var all = new FormData(form);
		var data = new FormData();
		all.forEach(function (value, name) {
			if (name.indexOf('acf[') === 0 || (name.charAt(0) === '_' && name.indexOf('_wp') !== 0 && name.indexOf('_ajax') !== 0) || name === 'product-type') {
				data.append(name, value);
			}
		});
		// an unticked box is not sent with the form; saving reads it as off, and so does the preview
		Array.prototype.forEach.call(form.querySelectorAll('input[type="checkbox"]:not(:checked):not(:disabled)'), function (box) {
			var name = box.name || '';
			if (name.charAt(0) === '_' && name.indexOf('[') === -1 && !data.has(name)) {
				data.append(name, '');
			}
		});
		data.append('action', cfg.action);
		data.append('nonce', cfg.nonce);
		data.append('post_ID', (form.querySelector('#post_ID') || {}).value || '');
		return data;
	}

	function refresh() {
		var form = document.getElementById('post');
		var current = document.querySelector('.sib-product-summary');
		if (!cfg || !form || !current || !window.fetch) {
			return;
		}
		var mine = ++sent;
		window.fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: formData(form) })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (r) {
				var now = document.querySelector('.sib-product-summary');
				if (mine !== sent || !r || !r.success || !now || typeof r.data.html !== 'string' || r.data.html === '') {
					return; // a later change is on its way, or nothing to show
				}
				var holder = document.createElement('div');
				holder.innerHTML = r.data.html;
				var fresh = holder.firstElementChild;
				if (fresh && fresh.outerHTML !== now.outerHTML) {
					now.replaceWith(fresh);
				}
			})
			.catch(function () {});
	}

	function schedule(wait) {
		window.clearTimeout(timer);
		timer = window.setTimeout(refresh, wait || 350);
	}

	function watched(el) {
		var form = document.getElementById('post');
		if (!form || !el || !el.closest || !form.contains(el) || el.closest('.sib-product-summary')) {
			return false;
		}
		var name = el.name || '';
		return name.indexOf('acf[') === 0 || name.charAt(0) === '_' || name === 'product-type';
	}

	document.addEventListener('change', function (e) {
		if (watched(e.target)) {
			schedule();
		}
	});
	document.addEventListener('input', function (e) {
		if (watched(e.target)) {
			schedule(500);
		}
	});

	function live() {
		// a repeater row added or removed changes the posted fields without a change event
		if (window.acf && typeof window.acf.addAction === 'function') {
			window.acf.addAction('append', function () { schedule(); });
			window.acf.addAction('remove', function () { schedule(700); });
		}
	}

	function ready() {
		note();
		live();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', ready);
	} else {
		ready();
	}
})();
