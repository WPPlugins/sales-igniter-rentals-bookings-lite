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
	function addDays(d, n) { var x = new Date(d.getTime()); x.setDate(x.getDate() + n); return x; }
	function inRanges(y, ranges) {
		for (var i = 0; i < ranges.length; i++) {
			var from = String(ranges[i].from || '').slice(0, 10), to = String(ranges[i].to || from).slice(0, 10);
			if (y >= from && y <= to) { return ranges[i]; }
		}
		return null;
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
		this.fullList = (d.full || []).slice().sort();
		this.curStart = d.from ? d.from.slice(0, 10) : null;
		this.curEnd = d.to ? d.to.slice(0, 10) : null;

		var timeField = function (side, value) {
			if (!d.use_time) { return ''; }
			return '<label class="sib-od-timelabel">' + esc(side === 'start' ? t.start : t.end) + ' ' +
				'<input type="time" class="sib-od-time" data-side="' + side + '" step="' + ((parseInt(d.slot, 10) || 30) * 60) + '" value="' + esc(value) + '"></label>';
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
		var html = '<div class="sib-od-panel-inner">' +
			'<div class="sib-od-head"><strong>' + esc(t.start) + ' ' + esc(t.arrow || '→') + ' ' + esc(t.end) + '</strong>' +
			'<span class="sib-od-hint"></span>' +
			'<span class="sib-od-legend">' +
				'<i class="sib-od-sw sib-od-sw-cur"></i>' + esc(t.legendOwn) +
				'<i class="sib-od-sw sib-od-sw-full"></i>' + esc(t.legendFull) +
				'<i class="sib-od-sw sib-od-sw-closed"></i>' + esc(t.legendClosed) +
			'</span></div>' +
			kitBlock() +
			'<div class="sib-od-cals">' +
				'<div class="sib-od-cal" data-side="start"><div class="sib-od-callabel">' + esc(t.start) + ' <b class="sib-od-picked"></b></div><div class="sib-od-fp"></div>' + timeField('start', timeOf(d.from) || d.store_open || '09:00') + '</div>' +
				'<div class="sib-od-cal" data-side="end"><div class="sib-od-callabel">' + esc(t.end) + ' <b class="sib-od-picked"></b></div><div class="sib-od-fp"></div>' + timeField('end', timeOf(d.to) || d.store_close || '17:00') + '</div>' +
			'</div>' +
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
			guestHidden() +
		'</div>';
		this.$wrap.html(html);
		// the party is part of what was booked: changing it re-checks and re-prices like the dates
		this.$wrap.on('input change', '.sib-od-guest-in', function () { self.scheduleCheck(); });

		var closedBoth = d.closed || [], closedStart = d.closed_start || [], closedEnd = d.closed_end || [];
		var isFull = function (date) { return !!self.full[ymd(date)]; };
		var decorate = function (side) {
			return function (dObj, dStr, inst, el) {
				var y = ymd(el.dateObj);
				var closed = inRanges(y, closedBoth) || inRanges(y, side === 'start' ? closedStart : closedEnd);
				if (self.full[y]) { el.classList.add('sib-od-full'); el.title = t.full; }
				else if (closed) { el.classList.add('sib-od-closed'); el.title = closed.reason || t.closed; }
				if (self.start && self.end && y > self.start && y < self.end) { el.classList.add('sib-od-inrange'); }
				if (self.curStart && self.curEnd && y >= self.curStart && y <= self.curEnd) { el.classList.add('sib-od-current'); }
			};
		};
		var startDate = parseYmd(d.from), endDate = parseYmd(d.to);
		this.start = startDate ? ymd(startDate) : null;
		this.end = endDate ? ymd(endDate) : null;

		this.fpStart = fp(this.$wrap.find('[data-side="start"] .sib-od-fp')[0], {
			inline: true, monthSelectorType: 'static', defaultDate: startDate || null,
			disable: [function (date) { return isFull(date) || !!inRanges(ymd(date), closedBoth) || !!inRanges(ymd(date), closedStart); }],
			onDayCreate: decorate('start'),
			onChange: function (sel) { self.setStart(sel[0] ? ymd(sel[0]) : null); }
		});
		this.fpEnd = fp(this.$wrap.find('[data-side="end"] .sib-od-fp')[0], {
			inline: true, monthSelectorType: 'static', defaultDate: endDate || null, allowInvalidPreload: true,
			disable: [function (date) { return isFull(date) || !!inRanges(ymd(date), closedBoth) || !!inRanges(ymd(date), closedEnd); }],
			onDayCreate: decorate('end'),
			onChange: function (sel) { self.setEnd(sel[0] ? ymd(sel[0]) : null); }
		});
		this.applyEndLimits();
		this.paint();
		this.scheduleCheck();
	};

	/** The end calendar cannot go before the start, nor past the first day another order has sold out. */
	Editor.prototype.applyEndLimits = function () {
		if (!this.start) { this.fpEnd.set('minDate', null); this.fpEnd.set('maxDate', null); return; }
		var startD = parseYmd(this.start);
		var max = null;
		for (var i = 0; i < this.fullList.length; i++) {
			if (this.fullList[i] > this.start) { max = parseYmd(this.fullList[i]); break; }
		}
		// a date-only rental holds its last day to 23:59, so it cannot end on a sold-out day;
		// a timed one may hand back before the other order starts -- the server check decides
		if (max && !this.data.use_time) { max = addDays(max, -1); }
		this.fpEnd.set('minDate', startD);
		this.fpEnd.set('maxDate', max);
	};

	Editor.prototype.setStart = function (y) {
		this.start = y;
		if (this.end && this.start && this.end < this.start) { this.end = null; this.fpEnd.clear(); }
		this.applyEndLimits();
		if (this.end && this.fpEnd.config.maxDate && parseYmd(this.end) > this.fpEnd.config.maxDate) { this.end = null; this.fpEnd.clear(); }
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

	Editor.prototype.setHidden = function (ok) {
		var tm = this.times();
		this.$wrap.find('[name$="[from]"]').val(ok ? this.start : '');
		this.$wrap.find('[name$="[to]"]').val(ok ? this.end : '');
		this.$wrap.find('[name$="[from_time]"]').val(ok ? tm.from_time : '');
		this.$wrap.find('[name$="[to_time]"]').val(ok ? tm.to_time : '');
		this.$wrap.find('[name$="[reprice]"]').val(ok && this.$wrap.find('.sib-od-reprice-cb').is(':checked') ? '1' : '0');
		var self = this, g = this.guestFields();
		Object.keys(g).forEach(function (k) { self.$wrap.find('[name$="[' + k + ']"]').val(ok ? g[k] : ''); });
		this.$od.toggleClass('sib-od--pending', !!ok);
		this.$od.find('.sib-od-pending').remove();
		if (ok) { this.$od.find('.sib-od-summary').append('<span class="sib-od-pending">' + esc(t.pending) + '</span>'); }
	};

	Editor.prototype.scheduleCheck = function () {
		var self = this;
		clearTimeout(this.checkTimer);
		this.checkTimer = setTimeout(function () { self.check(); }, 200);
	};

	Editor.prototype.check = function () {
		var self = this, $res = this.$wrap.find('.sib-od-result'), $apply = this.$wrap.find('.sib-od-apply');
		this.lastCheck = null;
		$apply.prop('disabled', true);
		this.setHidden(false);
		if (!this.start || !this.end) { $res.empty(); return; }
		var tm = this.times();
		if (this.data.use_time && (!tm.from_time || !tm.to_time)) { $res.html('<div class="sib-od-note">' + esc(t.pickTimes) + '</div>'); return; }
		$res.html('<div class="sib-od-note sib-od-busy">' + esc(t.checking) + '</div>');
		if (this.checkXhr) { this.checkXhr.abort(); }
		this.checkXhr = post('sibooking_order_dates_check', $.extend({ order_id: this.order, item_id: this.item, from: this.start, to: this.end }, tm, this.guestFields()))
			.done(function (r) {
				if (!r || !r.success) { $res.html('<div class="sib-od-err">' + esc((r && r.data && r.data.message) || t.failed) + '</div>'); return; }
				self.lastCheck = r.data;
				self.renderCheck(r.data);
			}).fail(function (x) { if (x.statusText !== 'abort') { $res.html('<div class="sib-od-err">' + esc(t.failed) + '</div>'); } });
	};

	Editor.prototype.renderCheck = function (c) {
		var $res = this.$wrap.find('.sib-od-result'), $apply = this.$wrap.find('.sib-od-apply');
		if (!c.ok) {
			$res.html('<div class="sib-od-err"><b>' + esc(t.unavailable) + ':</b> ' + esc(c.errors.join(' ')) + '</div>');
			$apply.prop('disabled', true);
			this.setHidden(false);
			return;
		}
		var html = '<div class="sib-od-ok">';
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
		var canApply = !c.unchanged || (reprice && priceDiff);
		$apply.prop('disabled', !canApply);
		this.setHidden(canApply);
	};

	Editor.prototype.apply = function () {
		var self = this, $status = this.$wrap.find('.sib-od-status');
		if (!this.lastCheck || !this.lastCheck.ok) { return; }
		var data = $.extend({
			order_id: this.order, item_id: this.item, from: this.start, to: this.end,
			reprice: this.$wrap.find('.sib-od-reprice-cb').is(':checked') ? 1 : 0
		}, this.times(), this.guestFields());
		this.$wrap.find('.sib-od-apply').prop('disabled', true);
		$status.text(t.saving).attr('class', 'sib-od-status');
		post('sibooking_order_dates_apply', data).done(function (r) {
			if (!r || !r.success) {
				var msg = (r && r.data && (r.data.message || (r.data.errors || []).join(' '))) || t.failed;
				self.$wrap.find('.sib-od-result').html('<div class="sib-od-err"><b>' + esc(t.unavailable) + ':</b> ' + esc(msg) + '</div>');
				$status.text('');
				return;
			}
			$status.text(t.saved).addClass('sib-od-status--ok');
			self.$od.find('.sib-od-text').html(r.data.summary);
			self.$od.removeClass('sib-od--empty');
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
		$box.on('change', '.sib-od-time', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			if (ed) { ed.scheduleCheck(); }
		});
		$box.on('change', '.sib-od-reprice-cb', function () {
			var ed = $(this).closest('tr.sib-od-row').prev('tr').find('.sib-od').data('sibEditor');
			if (ed && ed.lastCheck) { ed.renderCheck(ed.lastCheck); }
		});
	});
})(jQuery);
