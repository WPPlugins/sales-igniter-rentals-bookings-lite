/* global jQuery, sibooking, sibookingFresh */
/**
 * Keep the calendar honest on a cached page.
 *
 * The product page prints sibooking.data inline, so a full-page cache (WP Rocket,
 * LiteSpeed, WP Super Cache, Varnish, Cloudflare ...) serves whatever availability was
 * true when the page was stored. Four things in that object go out of date: the booked
 * days and stock, the earliest and latest selectable dates (both relative to "today"),
 * the visitor's own session dates, and the nonce (nonces live 12 to 24 hours, after
 * which the price quote call is rejected and the total silently never appears).
 *
 * This asks the server for that half of the object (a GET that nothing may cache: the
 * server sends no-cache headers and jQuery adds its cache-busting parameter) and swaps
 * it in. Everything else in the payload is configuration and stays as rendered. Every
 * picker exposes window.SibookingCalendar.updateDisabledDatesAll(), which redraws it.
 */
(function ($) {
	'use strict';

	/*
	 * Shared recovery for the storefront's Ajax calls (review finding JS-01): a request
	 * refused for an out-of-date nonce (WordPress answers "-1", HTTP 403) gets a fresh
	 * nonce from sibooking_calendar_fresh and is sent again, once. Used by the price quote
	 * in sibookingCalendarUi.js; defined before any early return below so it always exists.
	 */
	window.sibAjax = window.sibAjax || {
		/**
		 * Where to send one of the two calls a product page makes on its own
		 * (sibooking_calendar_fresh, sibooking_rental_price): WooCommerce's storefront
		 * endpoint (?wc-ajax=..., sibooking.data.shopperurl, Ajax\Calendar::shopperUrl()),
		 * which skips booting wp-admin, or admin-ajax.php as before. `fallback` (a call
		 * that failed on the storefront endpoint is sent again) and any other action
		 * always get admin-ajax.php, as does the order screen's dates box.
		 *
		 * @param {string}  action
		 * @param {boolean} [fallback]
		 * @return {string}
		 */
		url: function (action, fallback) {
			var data = (window.sibooking && window.sibooking.data) || {};
			var fast = action === 'sibooking_calendar_fresh' || action === 'sibooking_rental_price';
			if (!fallback && fast && !data.orderDates && typeof data.shopperurl === 'string' && data.shopperurl.indexOf('%%endpoint%%') !== -1) {
				return data.shopperurl.replace('%%endpoint%%', action);
			}
			return data.ajaxurl;
		},
		isNonceFailure: function (xhr) {
			return !!xhr && (xhr.status === 403 || $.trim(String(xhr.responseText || '')) === '-1');
		},
		/** @return {jQuery.Promise} resolves with the new nonce */
		renewNonce: function () {
			var data = window.sibooking && window.sibooking.data;
			if (!data || !data.ajaxurl) { return $.Deferred().reject().promise(); }
			return $.ajax({ url: data.ajaxurl, type: 'GET', cache: false, dataType: 'json', data: { action: 'sibooking_calendar_fresh', productid: data.productid || 0, display: data.displayType || '' } })
				.then(function (r) {
					if (!r || !r.success || !r.data || !r.data.nonce) { return $.Deferred().reject().promise(); }
					$.extend(window.sibooking.data, r.data);
					$(document.body).trigger('sibooking_data_refreshed', [r.data]);
					return r.data.nonce;
				});
		}
	};

	// The add-to-cart form sends sibooking.data.nonce as sibooking_nonce, and the server
	// refuses posted dates without it (DatesCart::input()). This file, and the composite
	// and bundle scripts, replace sibooking.data with a newer nonce; copy the current one
	// into the form whenever it changes and again as the form is sent.
	function syncNonce(form) {
		var n = window.sibooking && window.sibooking.data && window.sibooking.data.nonce;
		if (n) { $(form || document).find('input[name="sibooking_nonce"]').val(n); }
	}
	$(document).on('submit', 'form.cart', function () { syncNonce(this); });
	$(document.body).on('sibooking_data_refreshed', function () { syncNonce(); });

	var d = window.sibooking && window.sibooking.data;
	if (!d || !d.ajaxurl) { return; }
	// composites and bundles already re-request their data on every selection change
	if (d.isComposite) { return; }
	// filter: sibooking_refresh_calendar_data
	if (typeof sibookingFresh !== 'undefined' && sibookingFresh.enabled === false) { return; }

	var send = {
		action: 'sibooking_calendar_fresh',
		productid: d.productid || 0,
		display: d.displayType || ''
	};
	if (!send.productid && send.display !== 'global') { return; }
	var cachedFrom = d.sessionFromDate || '';

	// Sent the moment this file parses, which is before the picker builds itself: the
	// picker initialises on window load, so when the answer wins that race the merge
	// below is all that is needed and there is nothing to redraw.
	// JS-01: this used to have a .done() and nothing else, so a failed refresh left the page
	// on its cached nonce and availability without a word. One retry after a pause; if that
	// fails too the page keeps what it rendered (the server still checks every booking, and
	// the price quote renews the nonce itself), and the failure is said out loud.
	// The first try goes to the storefront endpoint (sibAjax.url()); when that fails, the
	// two tries below run on admin-ajax.php exactly as before.
	var attempts = 0;
	function refresh(fallback) {
		var url = window.sibAjax.url ? window.sibAjax.url(send.action, fallback) : d.ajaxurl;
		var fast = url !== d.ajaxurl;
		if (!fast) { attempts++; }
		$.ajax({ url: url, type: 'GET', cache: false, dataType: 'json', data: send }).done(apply).fail(function () {
			if (fast) { refresh(true); return; }
			if (attempts < 2) { setTimeout(function () { refresh(true); }, 1500); return; }
			if (window.console && window.console.warn) { window.console.warn('Sales Igniter: the calendar could not refresh its availability; showing the availability the page was built with.'); }
			$(document.body).trigger('sibooking_data_refresh_failed');
		});
	}
	refresh(false);

	function pick(obj, keys) {
		var out = {};
		keys.forEach(function (k) { if (Object.prototype.hasOwnProperty.call(obj, k)) { out[k] = obj[k]; } });
		return out;
	}

	function apply(r) {
		if (!r || !r.success || !r.data) { return; }
		var fresh = r.data;
		// The page's data was replaced while this was on its way: a variable rental's chosen
		// variation (variation.js) has stock and bookings of its own, which the product's must
		// not overwrite. Only what belongs to the visitor is taken over then.
		var now = window.sibooking && window.sibooking.data;
		if (now && send.productid && now.productid && String(now.productid) !== String(send.productid)) {
			fresh = pick(fresh, ['nonce', 'minDate', 'maxFutureDaysDate', 'sessionFromDate', 'sessionToDate', 'sessionGuests', 'sameDates']);
		}
		var cal = window.SibookingCalendar;
		var picked = cal && cal.siflatpickrstart && cal.siflatpickrstart.selectedDates.length
			? moment(cal.siflatpickrstart.selectedDates[0]).format('YYYY-MM-DD')
			: '';

		// the order screen's "Dates for items you add" box opens on the order's own dates (W-29):
		// the shop's remembered dates must not replace them
		if (d.orderDates) {
			delete fresh.sessionFromDate;
			delete fresh.sessionToDate;
		}
		$.extend(window.sibooking.data, fresh);
		$(document.body).trigger('sibooking_data_refreshed', [fresh]);
		if (!cal) { return; }

		// the start calendar's minDate is only applied when it is built
		if (cal.siflatpickrstart && fresh.minDate) { cal.siflatpickrstart.set('minDate', fresh.minDate); }
		if (typeof cal.updateDisabledDatesAll === 'function') { cal.updateDisabledDatesAll(); }

		// A cached page can carry the session dates of whoever's request filled the
		// cache. Re-apply only what the customer has not chosen themselves: either
		// nothing is selected, or what is selected is exactly the prefill we now know
		// is wrong.
		var staleFill = picked && cachedFrom && picked === moment(cachedFrom).format('YYYY-MM-DD');
		var changed = !d.orderDates && (fresh.sessionFromDate || '') !== cachedFrom;
		if (!picked || (staleFill && changed)) {
			if (staleFill && typeof cal.clearStartEndDate === 'function') { cal.clearStartEndDate(); }
			if (typeof cal.setInitialDates === 'function') { cal.setInitialDates(); }
		}
	}
})(jQuery);
