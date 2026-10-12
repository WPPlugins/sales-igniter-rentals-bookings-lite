/**
 * "Swap item" on the admin order screen (MVP-08).
 *
 * Includes\AdminOrderDates prints a "Swap item" button next to "Edit dates" on every dated rental
 * line, and on each item of a composite or bundle (Includes\AdminOrderSwap). It opens a dialog:
 * a search box and the items the line could move to for the same dates, the ones free for those
 * dates first, then the suggestions (same component, same category) and the rest. A fully
 * booked item is marked as the date pickers mark a sold-out day (MVP-10: red, a red dot, never
 * struck through or faded) and stays selectable: picking it warns "Not available: swapping will
 * overbook." and Swap waits for one "Overbook: swap anyway" confirm.
 *
 * Units out with the customer: the add-on that records hand-overs says how many; the dialog
 * offers one confirm, "Mark <item> returned now and swap", or says to record the return first.
 *
 * `#sib-swap-<item id>` on the order's URL opens the dialog for that line (the Bookings Calendar's
 * order window and Rentals > Bookings link there).
 *
 * Delegated from #woocommerce-order-items, which WooCommerce re-renders after every item save.
 */
(function ($) {
	'use strict';

	var cfg = window.sibookingOrderSwap;
	if (!cfg) { return; }
	var t = cfg.i18n;
	var seq = 0;

	function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
	function post(action, data) {
		return $.post(cfg.ajax_url, $.extend({ action: action, nonce: cfg.nonce }, data));
	}
	function message(r) {
		return (r && r.data && r.data.message) ? r.data.message : t.failed;
	}

	function Dialog(order, item, $opener) {
		this.order = order;
		this.item = item;
		this.$opener = $opener && $opener.length ? $opener : null;
		this.target = 0;
		this.check = null;
		this.listXhr = null;
		this.checkXhr = null;
		this.timer = null;
		this.id = 'sib-sw-' + (++seq);
		this.build();
		this.load('');
	}

	Dialog.prototype.build = function () {
		var self = this;
		this.$el = $(
			'<div class="sib-sw-backdrop">' +
				'<div class="sib-sw" role="dialog" aria-modal="true" aria-labelledby="' + this.id + '-title">' +
					'<div class="sib-sw-head"><h2 id="' + this.id + '-title">' + esc(t.title) + '</h2>' +
						'<button type="button" class="sib-sw-x" aria-label="' + esc(t.close) + '">&times;</button></div>' +
					'<div class="sib-sw-body">' +
						'<p class="sib-sw-line">' + esc(t.loading) + '</p>' +
						'<label class="screen-reader-text" for="' + this.id + '-search">' + esc(t.search) + '</label>' +
						'<input type="search" id="' + this.id + '-search" class="sib-sw-search" autocomplete="off" placeholder="' + esc(t.search) + '">' +
						'<div class="sib-sw-list" role="group" aria-label="' + esc(t.pick) + '"></div>' +
						'<div class="sib-sw-result" aria-live="polite"></div>' +
					'</div>' +
					'<div class="sib-sw-actions">' +
						'<button type="button" class="button button-primary sib-sw-apply" disabled>' + esc(t.swap) + '</button>' +
						'<button type="button" class="button sib-sw-cancel">' + esc(t.cancel) + '</button>' +
						'<span class="sib-sw-status" role="status"></span>' +
					'</div>' +
				'</div>' +
			'</div>'
		).appendTo(document.body);
		this.$search = this.$el.find('.sib-sw-search');
		this.$list = this.$el.find('.sib-sw-list');
		this.$result = this.$el.find('.sib-sw-result');
		this.$apply = this.$el.find('.sib-sw-apply');
		this.$status = this.$el.find('.sib-sw-status');

		this.$el.on('click', function (e) { if (e.target === self.$el[0]) { self.close(); } });
		this.$el.on('click', '.sib-sw-x, .sib-sw-cancel', function () { self.close(); });
		this.$el.on('keydown', function (e) { self.keydown(e); });
		this.$search.on('input', function () {
			clearTimeout(self.timer);
			var q = $(this).val();
			self.timer = setTimeout(function () { self.load(q); }, 250);
		});
		this.$list.on('click', '.sib-sw-opt', function () { self.pick($(this)); });
		this.$el.on('change', '.sib-sw-override-cb, .sib-sw-return-cb', function () { self.updateApply(); });
		this.$apply.on('click', function () { self.apply(); });
		$('body').addClass('sib-sw-open-body');
		this.$search.trigger('focus');
	};

	Dialog.prototype.keydown = function (e) {
		if (e.key === 'Escape') {
			e.preventDefault();
			this.close();
			return;
		}
		if (e.key !== 'Tab') { return; }
		// keep the focus inside the dialog
		var $f = this.$el.find('button:not([disabled]), input:not([disabled])').filter(':visible');
		if (!$f.length) { return; }
		var first = $f[0], last = $f[$f.length - 1];
		if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
		else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
	};

	Dialog.prototype.close = function () {
		if (this.listXhr) { this.listXhr.abort(); }
		if (this.checkXhr) { this.checkXhr.abort(); }
		clearTimeout(this.timer);
		this.$el.remove();
		$('body').removeClass('sib-sw-open-body');
		if (Dialog.current === this) { Dialog.current = null; }
		if (this.$opener && document.body.contains(this.$opener[0])) { this.$opener.trigger('focus'); }
	};

	Dialog.prototype.load = function (search) {
		var self = this;
		if (this.listXhr) { this.listXhr.abort(); }
		this.$list.attr('aria-busy', 'true');
		this.listXhr = post('sibooking_order_swap_list', { order_id: this.order, item_id: this.item, search: search || '' })
			.done(function (r) {
				if (!r || !r.success) {
					self.$el.find('.sib-sw-line').text(message(r));
					self.$list.html('');
					return;
				}
				self.renderLine(r.data.line);
				self.renderList(r.data.groups || []);
			})
			.fail(function (x, status) {
				if (status !== 'abort') { self.$el.find('.sib-sw-line').text(message(x.responseJSON)); }
			})
			.always(function () { self.$list.removeAttr('aria-busy'); });
	};

	Dialog.prototype.renderLine = function (line) {
		this.line = line;
		this.$el.find('.sib-sw-line').html(
			'<b>' + esc(line.name) + '</b> · ' + esc(line.dates) + ' · ' + esc(t.qty) + ' ' + esc(line.quantity)
		);
	};

	Dialog.prototype.renderList = function (groups) {
		var self = this, html = '';
		groups.forEach(function (g) {
			html += '<div class="sib-sw-group" data-group="' + esc(g.key) + '"><div class="sib-sw-glabel">' + esc(g.label) + '</div>';
			(g.items || []).forEach(function (x) {
				var cls = 'sib-sw-opt' + (x.short ? ' sib-sw-opt--full' : (x.part ? ' sib-sw-opt--part' : ''));
				html += '<button type="button" class="' + cls + '" data-id="' + esc(x.id) + '" aria-pressed="' + (+x.id === self.target ? 'true' : 'false') + '">' +
					'<span class="sib-sw-name">' + esc(x.name) + '</span>' +
					(x.sku ? '<span class="sib-sw-sku">' + esc(x.sku) + '</span>' : '') +
					(x.reason ? '<span class="sib-sw-reason">' + esc(x.reason) + '</span>' : '') +
					'<span class="sib-sw-free">' + esc(x.label) + '</span>' +
				'</button>';
			});
			html += '</div>';
		});
		this.$list.html(html || '<p class="sib-sw-empty">' + esc(t.none) + '</p>');
	};

	Dialog.prototype.pick = function ($opt) {
		var self = this, id = parseInt($opt.data('id'), 10) || 0;
		if (!id) { return; }
		this.target = id;
		this.check = null;
		this.$list.find('.sib-sw-opt').attr('aria-pressed', 'false');
		$opt.attr('aria-pressed', 'true');
		this.$result.html('<p class="sib-sw-status">' + esc(t.checking) + '</p>');
		this.$apply.prop('disabled', true).text(t.swap);
		this.$status.text('').removeClass('sib-sw-status--err');
		if (this.checkXhr) { this.checkXhr.abort(); }
		this.checkXhr = post('sibooking_order_swap_check', { order_id: this.order, item_id: this.item, target: id })
			.done(function (r) {
				if (self.target !== id) { return; }
				if (!r || !r.success) {
					self.$result.html('<p class="sib-sw-status sib-sw-status--err">' + esc(message(r)) + '</p>');
					return;
				}
				self.check = r.data;
				self.renderCheck(r.data);
			})
			.fail(function (x, status) {
				if (status !== 'abort') { self.$result.html('<p class="sib-sw-status sib-sw-status--err">' + esc(message(x.responseJSON)) + '</p>'); }
			});
	};

	Dialog.prototype.renderCheck = function (c) {
		var html = '', short = c.shortfall, rules = c.rules || [];
		if (c.ok) {
			html += '<div class="sib-sw-ok">' + esc(t.free) + (c.target && c.target.label ? ': ' + esc(c.target.label) : '') + '</div>';
		} else {
			// what is in the way, and one confirm to swap anyway
			html += '<div class="sib-sw-warn" role="alert">';
			if (short) {
				html += '<p class="sib-sw-warn-title"><b>' + esc(t.overTitle) + '</b></p><ul class="sib-sw-warn-list"><li>' + esc(short.text) + '</li></ul>';
			}
			if (rules.length) {
				html += '<p><b>' + esc(t.ruleTitle) + '</b> ' + rules.map(function (x) { return esc(x); }).join(' ') + '</p>';
			}
			if (c.denied) {
				// someone who may not overbook (MVP-13): no confirm, the swap stays off
				html += '<p class="sib-sw-denied"><b>' + esc(c.denied) + '</b></p></div>';
			} else {
				if (short) { html += '<p>' + esc(t.overExplain) + '</p>'; }
				html += '<label class="sib-sw-confirm"><input type="checkbox" class="sib-sw-override-cb"> ' + esc(short ? t.overConfirm : t.ruleConfirm) + '</label></div>';
			}
		}
		if (c.out > 0) {
			html += '<div class="sib-sw-warn sib-sw-out"><p><b>' + esc(c.outText) + '</b></p>';
			html += c.canReturn
				? '<label class="sib-sw-confirm"><input type="checkbox" class="sib-sw-return-cb"> ' + esc(c.returnLabel) + '</label>'
				: '<p>' + esc(t.noReturn) + '</p>';
			html += '</div>';
		}
		if (c.price) {
			html += '<div class="sib-sw-price">' + esc(t.priceLabel) + ' <b>' + c.price.total_html + '</b>';
			if (Math.abs(c.price.diff) >= 0.005) {
				html += ' <span class="sib-muted">(' + esc(t.currently) + ' ' + c.price.line_total_html + ', ' + c.price.diff_html + ')</span>' +
					'<br><span class="sib-muted">' + esc(t.priceKept) + '</span>';
			}
			html += '</div>';
		} else {
			html += '<div class="sib-sw-price"><span class="sib-muted">' + esc(t.noOwnPrice) + '</span></div>';
		}
		html += '<div class="sib-sw-opts">';
		if (c.price && Math.abs(c.price.diff) >= 0.005) {
			html += '<label><input type="checkbox" class="sib-sw-reprice-cb"> ' + esc(t.reprice) + '</label>';
		}
		html += '<label><input type="checkbox" class="sib-sw-notify-cb"> ' + esc(t.notify) + '</label></div>';
		this.$result.html(html);
		this.updateApply();
	};

	Dialog.prototype.updateApply = function () {
		var c = this.check;
		if (!c) { this.$apply.prop('disabled', true).text(t.swap); return; }
		var ok = c.ok || (!c.denied && this.$result.find('.sib-sw-override-cb').is(':checked'));
		if (c.out > 0) { ok = ok && c.canReturn && this.$result.find('.sib-sw-return-cb').is(':checked'); }
		this.$apply.prop('disabled', !ok).text(c.ok || !c.shortfall || c.denied ? t.swap : t.swapOver);
	};

	Dialog.prototype.apply = function () {
		var self = this, c = this.check;
		if (!c || this.$apply.prop('disabled')) { return; }
		this.$apply.prop('disabled', true);
		this.$status.text(t.swapping).removeClass('sib-sw-status--err');
		post('sibooking_order_swap_apply', {
			order_id: this.order,
			item_id: this.item,
			target: this.target,
			override: this.$result.find('.sib-sw-override-cb').is(':checked') ? 1 : 0,
			'return': this.$result.find('.sib-sw-return-cb').is(':checked') ? 1 : 0,
			reprice: this.$result.find('.sib-sw-reprice-cb').is(':checked') ? 1 : 0,
			notify: this.$result.find('.sib-sw-notify-cb').is(':checked') ? 1 : 0
		}).done(function (r) {
			if (!r || !r.success) {
				self.$status.text(message(r)).addClass('sib-sw-status--err');
				self.updateApply();
				return;
			}
			self.$status.text(t.swapped);
			// WooCommerce redraws the items box (totals included); the order note shows on the next
			// load, as the date editor's does (a page reload would drop unsaved edits to the order)
			setTimeout(function () {
				self.$opener = null;
				self.close();
				$('#woocommerce-order-items').trigger('wc_order_items_reload');
			}, 350);
		}).fail(function (x) {
			self.$status.text(message(x.responseJSON)).addClass('sib-sw-status--err');
			self.updateApply();
		});
	};

	Dialog.open = function (order, item, $opener) {
		if (Dialog.current) { Dialog.current.close(); }
		Dialog.current = new Dialog(order, item, $opener);
		return Dialog.current;
	};

	$(function () {
		$('#woocommerce-order-items').on('click', '.sib-sw-open', function (e) {
			e.preventDefault();
			var $od = $(this).closest('.sib-od');
			Dialog.open(parseInt($od.data('order'), 10) || 0, parseInt($od.data('item'), 10) || 0, $(this));
		});
		// #sib-swap-<item id>: open the dialog for that line, once
		var m = /^#sib-swap-(\d+)$/.exec(window.location.hash || '');
		if (m) {
			var $od = $('#woocommerce-order-items .sib-od[data-item="' + m[1] + '"]').first();
			if (window.history && window.history.replaceState) {
				window.history.replaceState(null, '', window.location.pathname + window.location.search);
			}
			if ($od.length) {
				var $btn = $od.find('.sib-sw-open').first();
				if ($btn.length) {
					$od[0].scrollIntoView({ block: 'center' });
					Dialog.open(parseInt($od.data('order'), 10) || 0, parseInt(m[1], 10), $btn);
				}
			}
		}
	});

	window.sibookingOrderSwapDialog = Dialog;
})(jQuery);
