/**
 * Date pickers on the booking add / edit page (Includes\BookingEditAssets).
 *
 * Each of the four date inputs gets a single-date flatpickr with a time row, wearing the
 * storefront skin (sibooking-calendar-ui.css + the Calendar Styler variables) in popup
 * mode. The calendars live in one wrapper on <body> (so the card and panel, which clip
 * their overflow, never cut them off) that carries the Calendar Styler style class.
 * The input keeps posting the database format; the visible alt input shows the
 * customer-side date and time formats from Settings > Date Formatting.
 *
 * Nothing is ever copied between fields. Once a Start / End date has been picked and its
 * calendar closes, the matching "With Turnover" picker opens by itself if that field is
 * still empty (cfg.follow), on the date and time just chosen (cfg.anchors) so one click
 * confirms the same day; a turnover that already has a value is left alone. The empty
 * End Date calendar opens on the start day the same way.
 *
 * MVP-10: the days other bookings fill are marked as on the order screen's editor (red for
 * fully booked, an amber dot for partly booked, the closed days hatched, with a legend under
 * each calendar), from BookingEditAssets::ajax_days() for the product and quantity in the form.
 * They stay ordinary days: saving over the stock asks for one "Overbook" confirm on the server,
 * of those who may overbook (MVP-13); anyone else gets no confirm, and Save is off until a field
 * changes.
 */
(function ($) {
	'use strict';

	var cfg = window.sibookingBookingEdit;
	var fp = window.sibookingFlatpickr413 || window.flatpickr;
	if (!cfg || !fp) { return; }

	var DB = 'Y-m-d H:i:S';
	var ORDER = ['start_datetime', 'start_with_buffer_datetime', 'end_datetime', 'end_with_buffer_datetime'];
	var pickers = {};
	var host = null;
	var t = cfg.i18n || {};
	var avail = null; // { stock, booked: { 'Y-m-d': units }, closed: [ { from, to, reason } ] }

	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
	function fmtN(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		return String(str || '').replace(/%(\d)\$s/g, function (m, n) { return args[n - 1] == null ? '' : String(args[n - 1]); });
	}
	function closedOn(y) {
		var list = (avail && avail.closed) || [];
		for (var i = 0; i < list.length; i++) {
			var from = String(list[i].from || '').slice(0, 10), to = String(list[i].to || from).slice(0, 10);
			if (y >= from && y <= to) { return list[i]; }
		}
		return null;
	}
	/** Pure rule, also exercised by tests: 'full' | 'part' | '' for a day, the units free and the stock. */
	function dayState(booked, stock, qty) {
		if (!stock || booked == null) { return { state: '', free: null }; }
		var free = Math.max(0, stock - (parseInt(booked, 10) || 0));
		return { state: free < Math.max(1, qty) ? 'full' : (free < stock ? 'part' : ''), free: free };
	}
	window.sibookingBookingEditDayState = dayState;
	function quantity() { return parseInt($('#quantity').val(), 10) || 1; }
	function decorate(dObj, dStr, inst, el) {
		if (!avail || !el.dateObj) { return; }
		var y = ymd(el.dateObj), st = dayState(Object.prototype.hasOwnProperty.call(avail.booked || {}, y) ? avail.booked[y] : null, avail.stock, quantity());
		var closed = closedOn(y);
		var say = function (tip) { el.title = tip; el.setAttribute('aria-label', (el.getAttribute('aria-label') || y) + ', ' + tip); };
		if (st.state === 'full') { el.classList.add('sib-be-full'); say(fmtN(t.fullCount, st.free, avail.stock)); }
		else if (closed) { el.classList.add('sib-be-closed'); say(closed.reason || t.closed); }
		else if (st.state === 'part') { el.classList.add('sib-be-part'); say(fmtN(t.partCount, st.free, avail.stock)); }
	}
	function legend() {
		var key = function (cls, label) { return '<span><i class="sib-be-sw sib-be-sw-' + cls + '" aria-hidden="true"></i>' + $('<div>').text(label || '').html() + '</span>'; };
		return '<div class="sib-be-legend">' + key('avail', t.legendAvail) + key('part', t.legendPart) + key('full', t.legendFull) + key('closed', t.legendClosed) + '</div>';
	}
	function redrawAll() { $.each(pickers, function (k, p) { if (p && p.redraw) { p.redraw(); } }); }
	function loadDays() {
		var pid = parseInt($('input[name="product_id"]').val() || $('select[name="product_id"]').val(), 10) || 0;
		if (!pid || !cfg.ajaxUrl) { avail = null; redrawAll(); return; }
		$.post(cfg.ajaxUrl, { action: 'sibooking_booking_edit_days', nonce: cfg.daysNonce, product_id: pid, booking_id: parseInt($('input[name="id"]').val(), 10) || 0 }, null, 'json')
			.done(function (r) { avail = r && r.success ? r.data : null; redrawAll(); $(document).trigger('sibooking:booking-edit-days', [avail]); });
	}

	function hhmm(s, fallback) {
		var m = /(\d{1,2}):(\d{2})/.exec(s || '');
		return m ? [parseInt(m[1], 10), parseInt(m[2], 10)] : fallback;
	}
	/** The value the empty field `id` opens on: its anchor field, else the nearest filled one before it. */
	function anchorValue(id) {
		var a = (cfg.anchors || {})[id];
		if (a && pickers[a] && pickers[a].input.value) { return pickers[a].input.value; }
		for (var i = ORDER.indexOf(id) - 1; i >= 0; i--) {
			if (pickers[ORDER[i]] && pickers[ORDER[i]].input.value) { return pickers[ORDER[i]].input.value; }
		}
		return '';
	}

	/** Pure rule, also exercised by tests: the turnover picker to open once `id` closes with a new value. */
	function turnoverToOpen(id, turnoverValues) {
		var open = null;
		$.each(cfg.follow || {}, function (turnover, main) {
			if (main === id && !turnoverValues[turnover]) { open = turnover; }
		});
		return open;
	}
	window.sibookingBookingEditTurnoverToOpen = turnoverToOpen;

	function mount(id) {
		var input = document.getElementById(id);
		if (!input) { return null; }
		var isEnd = id.indexOf('end') === 0;
		var def = hhmm(isEnd ? cfg.storeClose : cfg.storeOpen, isEnd ? [17, 0] : [9, 0]);
		var wrap = document.createElement('div');
		wrap.className = 'sib-be-picker';
		input.parentNode.insertBefore(wrap, input);
		wrap.appendChild(input);
		var picked = false;
		var inst = fp(input, {
			enableTime: true,
			time_24hr: !!cfg.time24,
			minuteIncrement: parseInt(cfg.minuteIncrement, 10) || 5,
			defaultHour: def[0],
			defaultMinute: def[1],
			dateFormat: DB,
			altInput: true,
			altFormat: (cfg.dateFormat || 'F j, Y') + ' ' + (cfg.timeFormat || 'h:i K'),
			altInputClass: 'sib-be-input',
			allowInput: true,
			disableMobile: true,
			monthSelectorType: 'static',
			appendTo: host,
			locale: cfg.locale || {},
			onReady: function (sel, str, i) {
				i.calendarContainer.classList.add('sib-fp', 'sib-fp--popup');
				// what the colours mean, under the calendar (MVP-10)
				i.calendarContainer.insertAdjacentHTML('beforeend', legend());
			},
			onDayCreate: decorate,
			onOpen: function (sel, str, i) {
				picked = false;
				if (i.input.value) { return; }
				// an empty field opens on the date and time chosen before it
				var anchor = anchorValue(id);
				if (!anchor) { return; }
				var d = i.parseDate(anchor, DB);
				if (!d) { return; }
				var t = hhmm(anchor.slice(11), def);
				i.set('defaultHour', t[0]);
				i.set('defaultMinute', t[1]);
				i.jumpToDate(d, true);
			},
			onChange: function () { picked = true; },
			onClose: function (sel, str, i) {
				if (!picked || !i.input.value) { return; }
				var v = {};
				$.each(pickers, function (k, p) { v[k] = p.input.value; });
				var next = turnoverToOpen(id, v);
				if (next && pickers[next]) {
					window.setTimeout(function () { pickers[next].open(); }, 60);
				}
			}
		});
		pickers[id] = inst;
		return inst;
	}

	$(function () {
		host = document.createElement('div');
		host.className = (cfg.wrapperClasses || '') + ' sib-be-cals';
		document.body.appendChild(host);
		$.each(ORDER, function (i, id) { mount(id); });
		loadDays();
		$(document).on('change', 'select[name="product_id"]', loadDays);
		$(document).on('input change', '#quantity', redrawAll);
		// over the stock, for someone who may not overbook (MVP-13): no confirm, and Save stays
		// off until a field changes (the server checks the new values again)
		if ($('.sib-be-overbook[data-denied]').length) {
			var $save = $('#form #submit').prop('disabled', true);
			$('#form').one('input change', ':input:not(#submit)', function () { $save.prop('disabled', false); });
		}
	});
})(jQuery);
