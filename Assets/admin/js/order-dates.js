/**
 * Rental date editor on the admin order screen.
 *
 * Includes\AdminOrderDates prints a `.sib-od` summary under every rental line item
 * (woocommerce_after_order_itemmeta). "Edit dates" opens a full-width row under the
 * item with two inline flatpickr calendars (start / end, stock 4.6.13 captured as
 * window.sibookingFlatpickr413), time fields for time-of-day rentals, a live availability
 * + price check (Ajax\OrderDates::check) and Apply (Ajax\OrderDates::apply). A valid
 * selection is also mirrored into hidden sibooking_od[item][…] fields so the order's
 * Update button saves it too (AdminOrderDates::save_posted_dates).
 *
 * A composite or bundle has one editor, on its own line (data-kit): the server checks and
 * prices it with all its parts (AdminOrderDates::kit_check), and the parts' lines show their
 * dates read-only ("follows the composite") with no editor of their own.
 *
 * The order screen informs, it never blocks (MVP-03, the owner): days and times other orders have
 * sold out, and closed days, are marked as the storefront marks them but stay selectable; a
 * range the stock or the rules cannot cover shows a warning naming what is in the way, and one
 * confirm ("Overbook: save anyway") lets Apply (or the order's Update) write it. A
 * line added with dates the stock could not cover (data-proposed) opens on those dates.
 *
 * Everything is delegated from #woocommerce-order-items because WooCommerce
 * re-renders that box over AJAX after every item save.
 */
(function ($) {
	'use strict';

	var cfg = window.sibookingOrderDates;
	if (!cfg) { return; }
	var fp = window.sibookingFlatpickr413 || window.flatpickr;
	if (!fp) { return; }
	var t = cfg.i18n;
	// the storefront's calendar rules (busy times), loaded on the order screen with the add-item calendar
	var R = window.SibookingCalendarRules || null;

	function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
	function parseYmd(s) {
		var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
		return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
	}
	function timeOf(s) {
		var m = /\d{4}-\d{2}-\d{2}[ T](\d{2}:\d{2})/.exec(s || '');
		return m ? m[1] : '';
	}
	function inRanges(y, ranges) {
		for (var i = 0; i < ranges.length; i++) {
			var from = String(ranges[i].from || '').slice(0, 10), to = String(ranges[i].to || from).slice(0, 10);
			if (y >= from && y <= to) { return ranges[i]; }
		}
		return null;
	}
	/** 'HH:mm' in the store's time format: 12-hour when it shows am / pm. */
	function fmtTime(hm, format) {
		if (!/[aA]/.test(format || '')) { return hm; }
		var h = parseInt(hm.slice(0, 2), 10), m = hm.slice(3, 5);
		return ((h % 12) || 12) + ':' + m + ' ' + (h < 12 ? 'am' : 'pm');
	}
	/** t.fullCount etc.: '%1$s of %2$s free' with the numbers in. */
	function fmtN(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		return String(str || '').replace(/%(\d)\$s/g, function (m, n) { return args[n - 1] == null ? '' : String(args[n - 1]); });
	}
	function post(action, data) {
		return $.post(cfg.ajax_url, $.extend({ action: action, nonce: cfg.nonce }, data), null, 'json');
	}

	/* ------------------------------------------------------------------ editor */

	function Editor($od) {
		this.$od = $od;
		this.item = parseInt($od.data('item'), 10);
		this.order = parseInt($od.data('order'), 10);
		this.$tr = $od.closest('tr');
		this.data = null;
		this.start = null;   // 'Y-m-d'
		this.end = null;
		this.checkTimer = null;
		this.checkXhr = null;
		this.lastCheck = null;
		this.confirmed = false; // "Overbook" ticked for the dates checked last
		this.mount();
		this.load();
	}

	Editor.prototype.mount = function () {
		// span the item's own cells (the header has fewer <th>s than the row has <td>s)
		var cols = 0;
		this.$tr.children('td, th').each(function () { cols += parseInt($(this).attr('colspan'), 10) || 1; });
		cols = cols || 8;
		this.$row = $('<tr class="sib-od-row"><td colspan="' + cols + '"><div class="sib-od-panel-wrap"><div class="sib-od-loading">' + esc(t.loading) + '</div></div></td></tr>');
		this.$tr.after(this.$row);
		this.$wrap = this.$row.find('.sib-od-panel-wrap');
		this.$od.addClass('sib-od--open');
	};

	Editor.prototype.close = function () {
		if (this.fpStart) { this.fpStart.destroy(); }
		if (this.fpEnd) { this.fpEnd.destroy(); }
		this.$row.remove();
		this.$od.removeClass('sib-od--open sib-od--pending').removeData('sibEditor');
		this.$od.find('.sib-od-pending').remove();
	};

	Editor.prototype.load = function () {
		var self = this;
		post('sibooking_order_dates_calendar', { order_id: this.order, item_id: this.item }).done(function (r) {
			if (!r || !r.success) { self.$wrap.html('<div class="sib-od-err">' + esc((r && r.data && r.data.message) || t.failed) + '</div>'); return; }
			self.data = r.data;
			self.build();
		}).fail(function () { self.$wrap.html('<div class="sib-od-err">' + esc(t.failed) + '</div>'); });
	};

	Editor.prototype.build = function () {
		var d = this.data, self = this;
		this.full = {};
		(d.full || []).forEach(function (y) { self.full[y] = true; });
		this.curStart = d.from ? d.from.slice(0, 10) : null;
		this.curEnd = d.to ? d.to.slice(0, 10) : null;
		// a line added with dates the stock could not cover opens on them (AdminOrderDates proposed_*)
		var openFrom = d.from || d.proposed_from || '', openTo = d.to || d.proposed_to || '';

		var timeField = function (side, value) {
			if (!d.use_time) { return ''; }
			return '<label class="sib-od-timelabel">' + esc(side === 'start' ? t.start : t.end) + ' ' +
				'<input type="time" class="sib-od-time" data-side="' + side + '" step="' + ((parseInt(d.slot, 10) || 30) * 60) + '" value="' + esc(value) + '"></label>' +
				// the times of the picked day, busy ones marked as on the storefront but selectable
				(self.slotRules() ? '<div class="sib-od-slots" data-side="' + side + '" role="group" aria-label="' + esc(t.times) + '"></div>' : '');
		};
		// the line's party, when the product counts guests (Includes\AdminOrderDates::guest_editor_data)
		function guestsBlock() {
			if (!d.guests || !d.guests.rows || !d.guests.rows.length) { return ''; }
			var input = function (r) {
				return '<input type="number" class="sib-od-guest-in small-text" data-key="' + esc(r.key) + '" min="' + (parseInt(r.min, 10) || 0) + '"' +
					(r.max !== null && r.max !== undefined ? ' max="' + parseInt(r.max, 10) + '"' : '') + ' step="1" value="' + (parseInt(r.value, 10) || 0) + '">';
			};
			// one count (no guest types): its own label is the heading, not "Guests Guests [6]"
			if (d.guests.rows.length === 1) {
				var one = d.guests.rows[0];
				return '<div class="sib-od-guests"><label class="sib-od-guest"><strong>' + esc(one.label) + '</strong> ' + input(one) + '</label></div>';
			}
			return '<div class="sib-od-guests"><strong>' + esc(d.guests.label) + '</strong>' + d.guests.rows.map(function (r) {
				return '<label class="sib-od-guest">' + esc(r.label) + ' ' + input(r) + '</label>';
			}).join('') + '</div>';
		}
		function guestHidden() {
			if (!d.guests || !d.guests.rows) { return ''; }
			return d.guests.rows.map(function (r) {
				return '<input type="hidden" name="' + cfg.field + '[' + self.item + '][guests_' + esc(r.key) + ']" value="">';
			}).join('');
		}
		// a composite or bundle: its parts move with it; an older order's parts may be on other dates
		function kitBlock() {
			if (!d.kit) { return ''; }
			return (d.kit.moves ? '<div class="sib-od-kit">' + esc(d.kit.moves) + '</div>' : '') +
				(d.kit.drift ? '<div class="sib-od-kit-drift" role="note">' + esc(d.kit.drift) + '</div>' : '');
		}
		// MVP-10: what the colours mean, under the calendars
		var key = function (cls, label) { return '<span><i class="sib-od-sw sib-od-sw-' + cls + '" aria-hidden="true"></i>' + esc(label) + '</span>'; };
		var legend = '<div class="sib-od-legend">' + key('avail', t.legendAvail) + key('part', t.legendPart) + key('full', t.legendFull) +
			key('closed', t.legendClosed) + (this.curStart ? key('cur', t.legendOwn) : '') + '</div>';
		var html = '<div class="sib-od-panel-inner">' +
			'<div class="sib-od-head"><strong>' + esc(t.start) + ' ' + esc(t.arrow || '→') + ' ' + esc(t.end) + '</strong>' +
			'<span class="sib-od-hint"></span></div>' +
			kitBlock() +
			'<div class="sib-od-cals">' +
				'<div class="sib-od-cal" data-side="start"><div class="sib-od-callabel">' + esc(t.start) + ' <b class="sib-od-picked"></b></div><div class="sib-od-fp"></div>' + timeField('start', timeOf(openFrom) || d.store_open || '09:00') + '</div>' +
				'<div class="sib-od-cal" data-side="end"><div class="sib-od-callabel">' + esc(t.end) + ' <b class="sib-od-picked"></b></div><div class="sib-od-fp"></div>' + timeField('end', timeOf(openTo) || d.store_close || '17:00') + '</div>' +
			'</div>' +
			legend +
			guestsBlock() +
			'<div class="sib-od-result"></div>' +
			'<div class="sib-od-actions">' +
				'<button type="button" class="button button-primary sib-od-apply" disabled>' + esc(t.apply) + '</button>' +
				'<button type="button" class="button sib-od-cancel">' + esc(t.cancel) + '</button>' +
				'<label class="sib-od-reprice"><input type="checkbox" class="sib-od-reprice-cb"' + (d.reprice_default ? ' checked' : '') + '> ' + esc(t.reprice) + '</label>' +
				(d.paid ? '<span class="sib-od-paidnote">' + esc(t.paidNote) + '</span>' : '') +
				'<span class="sib-od-status"></span>' +
			'</div>' +
			'<input type="hidden" name="' + cfg.field + '[' + this.item + '][from]" value="">' +
			'<input type="hidden" name="' + cfg.field + '[' + this.item + '][to]" value="">' +
			'<input type="hidden" name="' + cfg.field + '[' + this.item + '][from_time]" value="">' +
			'<input type="hidden" name="' + cfg.field + '[' + this.item + '][to_time]" value="">' +
			'<input type="hidden" name="' + cfg.field + '[' + this.item + '][reprice]" value="">' +
			'<input type="hidden" name="' + cfg.field + '[' + this.item + '][override]" value="">' +
			guestHidden() +
		'</div>';
		this.$wrap.html(html);
		// the party is part of what was booked: changing it re-checks and re-prices like the dates
		this.$wrap.on('input change', '.sib-od-guest-in', function () { self.scheduleCheck(); });

		var closedBoth = d.closed || [], closedStart = d.closed_start || [], closedEnd = d.closed_end || [];
		var booked = d.booked || {}, stock = parseInt(d.stock, 10) || 0;
		// sold-out and closed days are marked, never disabled: the check warns and staff may confirm.
		// The state is in the class (colour and dot), the tooltip and the aria-label (MVP-10).
		var decorate = function (side) {
			return function (dObj, dStr, inst, el) {
				var y = ymd(el.dateObj);
				var closed = inRanges(y, closedBoth) || inRanges(y, side === 'start' ? closedStart : closedEnd);
				var known = Object.prototype.hasOwnProperty.call(booked, y) && stock > 0;
				var free = known ? Math.max(0, stock - (parseInt(booked[y], 10) || 0)) : null;
				var say = function (tip) { el.title = tip; el.setAttribute('aria-label', (el.getAttribute('aria-label') || y) + ', ' + tip); };
				if (self.full[y]) { el.classList.add('sib-od-full'); say(known ? fmtN(t.fullCount, free, stock) : t.fullPick); }
				else if (closed) { el.classList.add('sib-od-closed'); say(closed.reason || t.closed); }
				else if (known && free < stock) { el.classList.add('sib-od-part'); say(fmtN(t.partCount, free, stock)); }
				if (self.start && self.end && y > self.start && y < self.end) { el.classList.add('sib-od-inrange'); }
				if (self.curStart && self.curEnd && y >= self.curStart && y <= self.curEnd) { el.classList.add('sib-od-current'); }
			};
		};
		var startDate = parseYmd(openFrom), endDate = parseYmd(openTo);
		this.start = startDate ? ymd(startDate) : null;
		this.end = endDate ? ymd(endDate) : null;

		this.fpStart = fp(this.$wrap.find('[data-side="start"] .sib-od-fp')[0], {
			inline: true, monthSelectorType: 'static', defaultDate: startDate || null,
			onDayCreate: decorate('start'),
			onChange: function (sel) { self.setStart(sel[0] ? ymd(sel[0]) : null); }
		});
		this.fpEnd = fp(this.$wrap.find('[data-side="end"] .sib-od-fp')[0], {
			inline: true, monthSelectorType: 'static', defaultDate: endDate || null, allowInvalidPreload: true,
			onDayCreate: decorate('end'),
			onChange: function (sel) { self.setEnd(sel[0] ? ymd(sel[0]) : null); }
		});
		this.applyEndLimits();
		this.paint();
		this.checkedKey = null;
		this.scheduleCheck();
	};

	/**
	 * The end calendar cannot go before the start. Unlike the storefront it is not capped at the
	 * next sold-out day: staff may run over it and confirm the overbooking.
	 */
	Editor.prototype.applyEndLimits = function () {
		this.fpEnd.set('minDate', this.start ? parseYmd(this.start) : null);
	};

	Editor.prototype.setStart = function (y) {
		this.start = y;
		if (this.end && this.start && this.end < this.start) { this.end = null; this.fpEnd.clear(); }
		this.applyEndLimits();
		this.paint();
		this.scheduleCheck();
	};

	Editor.prototype.setEnd = function (y) {
		this.end = y;
		this.paint();
		this.scheduleCheck();
	};

	Editor.prototype.paint = function () {
		// a real change, not a hover: redrawing here is safe (see the front-end picker notes)
		this.fpStart.redraw();
		this.fpEnd.redraw();
		var fmt = function (y) { var d = parseYmd(y); return d ? d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' }) : '—'; };
		this.$wrap.find('[data-side="start"] .sib-od-picked').text(this.start ? fmt(this.start) : '—');
		this.$wrap.find('[data-side="end"] .sib-od-picked').text(this.end ? fmt(this.end) : '—');
		var hint = !this.start ? t.pickStart : (!this.end ? t.pickEnd : '');
		this.$wrap.find('.sib-od-hint').text(hint);
		this.renderSlots();
	};

	/** The pools of stock whose busy times the slot grid shows (AdminOrderDates::slot_rules()), or null. */
	Editor.prototype.slotRules = function () {
		var d = this.data;
		return d && d.use_time && R && typeof R.slotsFor === 'function' && d.rules && d.rules.length ? d.rules : null;
	};

	/**
	 * Each side's times on its picked day, as the storefront's slot grid has them
	 * (sibookingCalendarRules.js slotsFor(), with the other end once it is chosen): a time is busy
	 * when any pool of stock is short then. Busy times stay selectable (picking one overbooks);
	 * a return at or before the pick-up is not offered.
	 */
	Editor.prototype.renderSlots = function () {
		var self = this, rules = this.slotRules();
		if (!rules) { return; }
		var tm = this.times(), format = this.data.time_format;
		['start', 'end'].forEach(function (side) {
			var $box = self.$wrap.find('.sib-od-slots[data-side="' + side + '"]');
			var day = side === 'start' ? self.start : self.end;
			if (!$box.length) { return; }
			if (!day) { $box.empty(); return; }
			var ctx = side === 'start'
				? (self.end && tm.to_time ? { ret: self.end + ' ' + tm.to_time } : {})
				: (self.start && tm.from_time ? { pickup: self.start + ' ' + tm.from_time } : {});
			var merged = null;
			rules.forEach(function (r) {
				var av = R.slotsFor(r.data, day, r.qty, side === 'start' ? 'from' : 'to', ctx) || [];
				if (!merged) { merged = av.map(function (x) { return { time: x.time, reason: x.disabled ? x.reason : null }; }); return; }
				av.forEach(function (x, i) { if (merged[i] && x.disabled && !merged[i].reason) { merged[i].reason = x.reason; } });
			});
			var cur = side === 'start' ? tm.from_time : tm.to_time;
			$box.html((merged || []).map(function (x) {
				var busy = x.reason === 'booked', off = !!x.reason && !busy, picked = x.time === cur;
				var label = fmtTime(x.time, format);
				return '<button type="button" class="sib-od-slot' + (busy ? ' sib-od-slot--busy' : '') + (picked ? ' is-picked' : '') + '" data-time="' + esc(x.time) + '"' +
					(off ? ' disabled title="' + esc(t.slotOff) + '"' : (busy ? ' title="' + esc(t.slotBusy) + '" aria-label="' + esc(label + ', ' + t.slotBooked) + '"' : '')) +
					' aria-pressed="' + (picked ? 'true' : 'false') + '">' + esc(label) + '</button>';
			}).join(''));
		});
	};

	/** { guests_adults: '2', ... } from the editor's guest inputs, or {} without guests. */
	Editor.prototype.guestFields = function () {
		var out = {};
		this.$wrap.find('.sib-od-guest-in').each(function () { out['guests_' + $(this).attr('data-key')] = String(parseInt(this.value, 10) || 0); });
		return out;
	};

	Editor.prototype.times = function () {
		return {
			from_time: this.data.use_time ? this.$wrap.find('.sib-od-time[data-side="start"]').val() : '',
			to_time: this.data.use_time ? this.$wrap.find('.sib-od-time[data-side="end"]').val() : ''
		};
	};

	/** Mirror a selection the order's Update button may save; `override`: the confirmed warning goes with it. */
	Editor.prototype.setHidden = function (ok, override) {
		var tm = this.times();
		this.$wrap.find('[name$="[from]"]').val(ok ? this.start : '');
		this.$wrap.find('[name$="[to]"]').val(ok ? this.end : '');
		this.$wrap.find('[name$="[from_time]"]').val(ok ? tm.from_time : '');
		this.$wrap.find('[name$="[to_time]"]').val(ok ? tm.to_time : '');
		this.$wrap.find('[name$="[reprice]"]').val(ok && this.$wrap.find('.sib-od-reprice-cb').is(':checked') ? '1' : '0');
		this.$wrap.find('[name$="[override]"]').val(ok && override ? '1' : '');
		var self = this, g = this.guestFields();
		Object.keys(g).forEach(function (k) { self.$wrap.find('[name$="[' + k + ']"]').val(ok ? g[k] : ''); });
		this.$od.toggleClass('sib-od--pending', !!ok);
		this.$od.find('.sib-od-pending').remove();
		if (ok) { this.$od.find('.sib-od-summary').append('<span class="sib-od-pending">' + esc(t.pending) + '</span>'); }
	};

	/** What a check asks about: the dates, the times and the party. */
	Editor.prototype.checkKey = function () {
		return JSON.stringify([this.start, this.end, this.times(), this.guestFields()]);
	};

	Editor.prototype.scheduleCheck = function () {
		var self = this, key = this.checkKey();
		// nothing changed (a party field's "change" as it loses focus, e.g. to Apply's click):
		// the check asked or shown is still the right one
		if (key === this.checkedKey) { return; }
		this.checkedKey = key;
		clearTimeout(this.checkTimer);
		// the answer for the dates picked before must not arrive for these: it would show their
		// result (and turn Apply on) under the new dates until this check runs
		if (this.checkXhr) { this.checkXhr.abort(); this.checkXhr = null; }
		this.lastCheck = null;
		this.setHidden(false);
		this.$wrap.find('.sib-od-apply').prop('disabled', true);
		this.$wrap.find('.sib-od-result').html('<div class="sib-od-note sib-od-busy">' + esc(t.checking) + '</div>');
		this.checkTimer = setTimeout(function () { self.check(); }, 200);
	};

	Editor.prototype.check = function () {
		var self = this, $res = this.$wrap.find('.sib-od-result'), $apply = this.$wrap.find('.sib-od-apply');
		this.lastCheck = null;
		this.confirmed = false; // new dates, new warning: confirm again
		$apply.prop('disabled', true).text(t.apply);
		this.setHidden(false);
		if (!this.start || !this.end) { $res.empty(); return; }
		var tm = this.times();
		if (this.data.use_time && (!tm.from_time || !tm.to_time)) { $res.html('<div class="sib-od-note">' + esc(t.pickTimes) + '</div>'); return; }
		$res.html('<div class="sib-od-note sib-od-busy">' + esc(t.checking) + '</div>');
		if (this.checkXhr) { this.checkXhr.abort(); }
		this.checkXhr = post('sibooking_order_dates_check', $.extend({ order_id: this.order, item_id: this.item, from: this.start, to: this.end }, tm, this.guestFields()))
			.done(function (r) {
				if (!r || !r.success) { self.checkedKey = null; $res.html('<div class="sib-od-err">' + esc((r && r.data && r.data.message) || t.failed) + '</div>'); return; }
				self.lastCheck = r.data;
				self.renderCheck(r.data);
			}).fail(function (x) { if (x.statusText !== 'abort') { self.checkedKey = null; $res.html('<div class="sib-od-err">' + esc(t.failed) + '</div>'); } });
	};

	Editor.prototype.renderCheck = function (c) {
		var $res = this.$wrap.find('.sib-od-result'), $apply = this.$wrap.find('.sib-od-apply');
		// a shortfall someone who may not overbook picked (MVP-13): the banner, no confirm
		var denied = !c.ok && !c.override && c.denied ? String(c.denied) : '';
		if (!c.ok && !c.override && !denied) {
			// dates that cannot be read: nothing to confirm
			$res.html('<div class="sib-od-err"><b>' + esc(t.unavailable) + ':</b> ' + esc((c.errors || []).join(' ')) + '</div>');
			$apply.prop('disabled', true).text(t.apply);
			this.setHidden(false);
			return;
		}
		var html = '', shortfall = c.shortfall || [], rules = c.rules || [];
		if (!c.ok) {
			// what is in the way, and one confirm to save the dates anyway
			html += '<div class="sib-od-warn" role="alert">';
			if (shortfall.length) {
				// "Not available: saving this will overbook.", then one line per pool that is short
				html += '<p class="sib-od-warn-title"><b>' + esc(t.overTitle) + '</b></p><ul class="sib-od-warn-list">' +
					shortfall.map(function (x) { return '<li>' + esc(x.text) + '</li>'; }).join('') + '</ul>';
			}
			if (rules.length) {
				html += '<p><b>' + esc(t.ruleTitle) + '</b> ' + rules.map(function (x) { return esc(x); }).join(' ') + '</p>';
			}
			// what another plugin offers instead of overbooking: for staff who may not overbook too
			var actions = shortfall.length ? (c.shortfall_actions || []) : [];
			if (actions.length) {
				html += '<p class="sib-od-actions">' + actions.map(function (a) {
					return '<button type="button" class="button sib-od-shortfall-action" data-action="' + esc(a.id) + '">' + esc(a.label) + '</button>';
				}).join(' ') + '</p>';
			}
			if (denied) {
				html += '<p class="sib-od-denied"><b>' + esc(denied) + '</b></p></div>';
			} else {
				if (shortfall.length) { html += '<p class="sib-od-muted">' + esc(t.overExplain) + '</p>'; }
				html += '<label class="sib-od-override"><input type="checkbox" class="sib-od-override-cb"' + (this.confirmed ? ' checked' : '') + '> ' +
					esc(shortfall.length ? t.overConfirm : t.ruleConfirm) + '</label></div>';
			}
		}
		html += '<div class="' + (c.ok ? 'sib-od-ok' : 'sib-od-quote') + '">';
		if (c.price) {
			html += '<span class="sib-od-price">' + esc(t.priceFor) + ' <b>' + c.price.total_html + '</b></span>';
			if (Math.abs(c.price.diff) >= 0.005) {
				html += ' <span class="sib-od-muted">(' + esc(t.current) + ' ' + c.price.line_total_html + ', ' + c.price.diff_html + ')</span>';
			}
		}
		if (c.unchanged) { html += ' <span class="sib-od-muted">· ' + esc(t.unchanged) + '</span>'; }
		// a composite's or bundle's parts priced on their own: their share of that price
		if (c.kit && c.kit.parts) {
			var own = c.kit.parts.filter(function (p) { return p.priced && p.total_html; });
			if (own.length) {
				html += '<div class="sib-od-kit-prices">' + own.map(function (p) {
					return esc(p.name) + ' × ' + (parseInt(p.quantity, 10) || 1) + ': ' + p.total_html + ' <span class="sib-od-muted">(' + esc(t.pricedOwn) + ')</span>';
				}).join(' · ') + '</div>';
			}
		}
		html += '</div>';
		$res.html(html);
		var reprice = this.$wrap.find('.sib-od-reprice-cb').is(':checked');
		var priceDiff = c.price && Math.abs(c.price.diff) >= 0.005;
		var canApply = c.ok ? (!c.unchanged || (reprice && priceDiff)) : (!denied && this.confirmed);
		$apply.prop('disabled', !canApply).text(c.ok || denied ? t.apply : (shortfall.length ? t.applyOver : t.applyAnyway));
		this.setHidden(canApply, !c.ok);
	};

	// extra: what a plugin's shortfall action posts with the save (sibooking:shortfall-action);
	// the server asks that plugin to answer for the units, so no overbook confirm is needed
	Editor.prototype.apply = function (extra) {
		var self = this, $status = this.$wrap.find('.sib-od-status'), c = this.lastCheck;
		if (!c || !(c.ok || extra || (c.override && !c.denied && this.confirmed))) { return; }
		var data = $.extend({
			order_id: this.order, item_id: this.item, from: this.start, to: this.end,
			reprice: this.$wrap.find('.sib-od-reprice-cb').is(':checked') ? 1 : 0,
			override: c.ok || (extra && !this.confirmed) ? 0 : 1
		}, this.times(), this.guestFields(), extra || {});
		this.$wrap.find('.sib-od-apply').prop('disabled', true);
		$status.text(t.saving).attr('class', 'sib-od-status');
		post('sibooking_order_dates_apply', data).done(function (r) {
			if (!r || !r.success) {
				var msg = (r && r.data && (r.data.message || (r.data.errors || []).join(' '))) || t.failed;
				self.$wrap.find('.sib-od-result').html('<div class="sib-od-err"><b>' + esc(t.unavailable) + ':</b> ' + esc(msg) + '</div>');
				$status.text('');
				self.checkedKey = null; // the same dates picked again are checked again
				return;
			}
			$status.text(t.saved).addClass('sib-od-status--ok');
			self.$od.find('.sib-od-text').html(r.data.summary);
			self.$od.find('.sib-od-clash').remove();
			self.$od.find('.sib-od-hold--released').remove();
			// an overbooking saved: the red badge, until the items box is drawn again with it (MVP-10)
			if (!c.ok && (c.shortfall || []).length && !r.data.covered && !self.$od.find('.sib-od-over').length) {
				self.$od.find('.sib-od-text').after(' <span class="sib-od-over" title="' + esc(t.overbookedTip) + '">' + esc(t.overbooked) + '</span>');
			}
			self.$od.removeClass('sib-od--empty').removeAttr('data-proposed');
			self.setHidden(false);
			// WooCommerce redraws the items box (totals included); the summary is re-rendered server-side
			setTimeout(function () {
				self.close();
				$('#woocommerce-order-items').trigger('wc_order_items_reload');
			}, 350);
		}).fail(function () { $status.text(t.failed).addClass('sib-od-status--err'); self.$wrap.find('.sib-od-apply').prop('disabled', false); });
	};

	/* --------------------------------------------------------------- binding */

	$(function () {
		var $box = $('#woocommerce-order-items');
		$box.on('click', '.sib-od-edit', function (e) {
			e.preventDefault();
			var $od = $(this).closest('.sib-od');
			var ed = $od.data('sibEditor');
			if (ed) { ed.close(); return; }
			$od.data('sibEditor', new Editor($od));
		});
		$box.on('click', '.sib-od-cancel', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			if (ed) { ed.close(); }
		});
		$box.on('click', '.sib-od-apply', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			if (ed) { ed.apply(); }
		});
		// a button from `sibooking_shortfall_actions`: its plugin takes it from here, and calls
		// save() with what it wants posted when it is ready to save the dates
		$box.on('click', '.sib-od-shortfall-action', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			var id = $(this).attr('data-action');
			if (!ed || !ed.lastCheck) { return; }
			var action = (ed.lastCheck.shortfall_actions || []).filter(function (a) { return a.id === id; })[0] || { id: id, data: {} };
			$(document).trigger('sibooking:shortfall-action', [{
				action: action.id,
				data: action.data,
				order: ed.order,
				item: ed.item,
				from: ed.start,
				to: ed.end,
				check: ed.lastCheck,
				save: function (extra) { ed.apply(extra || {}); }
			}]);
		});
		$box.on('change', '.sib-od-time', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			if (ed) { ed.renderSlots(); ed.scheduleCheck(); }
		});
		// a time from the grid (a busy one too: the check then warns)
		$box.on('click', '.sib-od-slot', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			var side = $(this).closest('.sib-od-slots').attr('data-side');
			if (!ed || !side) { return; }
			ed.$wrap.find('.sib-od-time[data-side="' + side + '"]').val($(this).attr('data-time'));
			ed.renderSlots();
			ed.scheduleCheck();
		});
		// "Overbook: save anyway": Apply (and the order's Update) may write them
		$box.on('change', '.sib-od-override-cb', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			if (ed && ed.lastCheck) {
				ed.confirmed = this.checked;
				ed.renderCheck(ed.lastCheck);
				ed.$wrap.find('.sib-od-override-cb').trigger('focus');
			}
		});
		$box.on('change', '.sib-od-reprice-cb', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			if (ed && ed.lastCheck) { ed.renderCheck(ed.lastCheck); }
		});
		// Add item(s) gives a rental line the dates the "Dates for items you add" box shows (W-29):
		// they go with WooCommerce's own request (its order-item nonce vouches for them), so the
		// shop's remembered dates never stand in for what staff see. An empty box sends nothing.
		$.ajaxPrefilter(function (options) {
			if (typeof options.data !== 'string' || !/(^|&)action=woocommerce_add_order_item(&|$)/.test(options.data)) { return; }
			var $cal = $('#sibooking_booking_calendar');
			var from = $cal.find('input[name="sibooking-from"]').val();
			var to = $cal.find('input[name="sibooking-to"]').val();
			if (!from || !to) { return; }
			var extra = { 'sibooking-from': from, 'sibooking-to': to };
			['sibooking-from-time', 'sibooking-to-time', 'sibooking_nonce'].forEach(function (name) {
				var v = $cal.find('input[name="' + name + '"]').val();
				if (v) { extra[name] = v; }
			});
			options.data += '&' + $.param(extra);
		});
		// Add item(s) just added a rental line the stock could not cover on the chosen dates: its
		// editor opens on them, one confirm away from booking it anyway (or picking other dates)
		$(document).ajaxComplete(function (e, xhr, settings) {
			if (!settings || typeof settings.data !== 'string' || settings.data.indexOf('action=woocommerce_add_order_item') === -1) { return; }
			$('#woocommerce-order-items .sib-od[data-proposed="1"]').each(function () {
				var $od = $(this);
				if (!$od.data('sibEditor') && $od.find('.sib-od-edit').length) { $od.data('sibEditor', new Editor($od)); }
			});
		});
	});
})(jQuery);
