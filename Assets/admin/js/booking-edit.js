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
			},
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
	});
})(jQuery);
