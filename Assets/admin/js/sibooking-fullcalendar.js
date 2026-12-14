/**
 * Bookings Calendar (FullCalendar 5, month view).
 *
 *  "counts" view (default): per day, units going out / coming back, and the marks of
 *                           any booking state that has one (sibooking.data.marks), from
 *                           Ajax\CalendarReport::sibooking_calendar_counts. Click a day
 *                           to list the orders behind the numbers.
 *  "orders" view:           the classic one-bar-per-booking rendering
 *                           (sibooking_full_calendar). Click a bar for the order.
 *
 * The chosen view is remembered per browser (localStorage).
 */
(function ($, FullCalendar) {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		const el = document.getElementById('sibooking-calendar');
		if (!el || typeof sibooking === 'undefined' || !sibooking.data) { return; }

		const { __ } = wp.i18n;
		const esc = window.sibAdmin.esc;
		const t = sibooking.data.i18n;
		// another plugin's booking states that mark a day: { key, label, word, symbol, css, due }
		const marks = Array.isArray(sibooking.data.marks) ? sibooking.data.marks : [];
		const markOf = (key) => marks.find(m => m.key === key);

		class SibookingFullcalendar {

			constructor() {
				this.fieldMap = {
					groupid: 'field_61e519a85132d',
					product_categories: 'field_61e51216dfebc',
					product_ids: 'field_61e5111adfebb',
					calendar_format: 'field_61e51270dfebd'
				};
				this.view = this.storedView();
				this.counts = {};
				this.dayReq = 0;
			}

			init() {
				this.loadCalendar();
				this.addEventHandlers();
				$('#sib-cal-view button').attr('aria-pressed', 'false').filter('[data-view="' + this.view + '"]').attr('aria-pressed', 'true');
				$('#sib-calendar-panel').toggleClass('sib-view-counts', this.view === 'counts');
				// a new feed link stops the old one: ask first (W-58)
				$('[data-sib-ics-reset]').on('click', (e) => {
					if (!window.confirm(t.resetAsk)) { e.preventDefault(); }
				});
				this.icsDialog();
			}

			/**
			 * The ICS feed's details in a modal dialog: the button opens it with the focus on the
			 * link, Escape, Close, the × and a click outside close it, and the focus goes back to
			 * the button.
			 */
			icsDialog() {
				const dialog = document.getElementById('sib-ics-dialog');
				const opener = document.getElementById('sib-ics-open');
				if (!dialog || !opener) { return; }
				const status = dialog.querySelector('.sib-ics-status');
				const input = dialog.querySelector('#icsurl');
				const native = typeof dialog.showModal === 'function';
				const focusLink = () => { if (input) { input.focus(); input.select(); } };
				const open = () => {
					if (status) { status.textContent = ''; }
					if (native) {
						dialog.showModal();
					} else {
						dialog.setAttribute('open', '');
					}
					opener.setAttribute('aria-expanded', 'true');
					focusLink();
				};
				const close = () => {
					if (native) {
						if (dialog.open) { dialog.close(); }
					} else {
						dialog.removeAttribute('open');
						dialog.dispatchEvent(new Event('close'));
					}
				};
				opener.setAttribute('aria-expanded', 'false');
				opener.addEventListener('click', open);
				dialog.addEventListener('close', () => {
					opener.setAttribute('aria-expanded', 'false');
					opener.focus();
				});
				dialog.querySelectorAll('[data-sib-dialog-close]').forEach((b) => b.addEventListener('click', close));
				// a click on the backdrop (the dialog itself, outside its content) closes it
				dialog.addEventListener('click', (e) => { if (e.target === dialog) { close(); } });
				if (!native) {
					dialog.addEventListener('keydown', (e) => { if (e.key === 'Escape') { e.preventDefault(); close(); } });
				}
				if (window.ClipboardJS) {
					const cb = new ClipboardJS('.icsurlbtn', { container: dialog });
					cb.on('success', (e) => {
						const btn = $(e.trigger);
						btn.text(t.copied);
						if (status) { status.textContent = t.copied; }
						e.clearSelection();
						e.trigger.focus();
						setTimeout(() => btn.text(t.copy), 1500);
					});
				}
			}

			storedView() {
				try {
					const v = window.localStorage.getItem('sibooking_calendar_view');
					if (v === 'counts' || v === 'orders') { return v; }
				} catch (e) { /* ignore */ }
				return 'counts';
			}

			/* ---------------------------------------------------------- calendar */

			loadCalendar() {
				const l10n = window.sibookingFullCalendarL10n || {};
				this.calendar = new FullCalendar.Calendar(el, {
					locale: l10n.locale || 'en',            // Includes\LoadAssets enqueues the matching locales/<code>.js
					firstDay: parseInt(l10n.firstDay || 0, 10),
					initialView: 'dayGridMonth',
					height: 'auto',            // rows size to their content (see .fc-daygrid-day-frame min-height) instead of the 1.35 aspect ratio
					headerToolbar: false,
					fixedWeekCount: false,
					displayEventTime: false,   // the bar reads "Order: 2170 …", not "12a Order: …"
					dayMaxEvents: 3,
					eventClick: (info) => this.showOrder(info),
					dayCellDidMount: (arg) => this.decorateDay(arg),
					datesSet: () => { this.updateRange(); this.fetch(); },
					eventClassNames: (arg) => (arg.event.extendedProps.alt ? ['sib-ev-alt'] : [])
				});
				this.calendar.render();
			}

			updateRange() {
				const d = this.calendar.getDate();
				$('#sib-cal-range').text(moment(d).format('MMMM YYYY'));
			}

			filterData() {
				const data = {};
				let frm = $('form#filters').serializeArray();
				frm = this.renameAcfFields(frm);
				$.each(frm, (k, v) => {
					if (v.name.slice(-2) === '[]') {
						(data[v.name] = data[v.name] || []).push(v.value);
					} else {
						data[v.name] = v.value;
					}
				});
				if (sibooking.data.vendorid !== undefined && sibooking.data.vendorid !== '') {
					data.vendorid = sibooking.data.vendorid;
				}
				data.nonce = sibooking.data.nonce;
				return data;
			}

			fetch() {
				if (this.view === 'counts') { this.fetchCounts(); } else { this.fetchEvents(); }
				this.renderChips();
			}

			fetchCounts() {
				const view = this.calendar.view;
				const data = Object.assign(this.filterData(), {
					action: 'sibooking_calendar_counts',
					start: moment(view.activeStart).format('YYYY-MM-DD'),
					end: moment(view.activeEnd).subtract(1, 'day').format('YYYY-MM-DD')
				});
				$(el).addClass('sib-loading');
				$.post(sibooking.data.ajax_url, data, (r) => {
					this.counts = (r && r.success) ? r.data : {};
					// a mark's legend entry only where the month has one
					marks.forEach(m => $('[data-sib-mark="' + m.key + '"]').toggle(Object.keys(this.counts).some(d => this.counts[d] && this.counts[d][m.key])));
					this.calendar.removeAllEvents();
					this.paintCounts();
					this.updateCount();
				}, 'json').always(() => $(el).removeClass('sib-loading'));
			}

			fetchEvents() {
				const view = this.calendar.view;
				const data = Object.assign(this.filterData(), {
					action: 'sibooking_full_calendar',
					start: view.activeStart.toISOString(),
					end: view.activeEnd.toISOString()
				});
				$(el).addClass('sib-loading');
				$.post(sibooking.data.ajax_url, data, (r) => {
					this.calendar.removeAllEvents();
					this.clearCounts();
					if (r && r.success && r.data.events) {
						r.data.events.forEach((ev, i) => { ev.alt = i % 2 === 1; });
						this.calendar.addEventSource(r.data.events);
					}
					$('#sib-cal-count').text('');
				}, 'json').always(() => $(el).removeClass('sib-loading'));
			}

			/* ------------------------------------------------------ counts view */

			decorateDay(arg) {
				const ymd = moment(arg.date).format('YYYY-MM-DD');
				$(arg.el).attr('data-sib-date', ymd);
				if (ymd === sibooking.data.today) { $(arg.el).addClass('sib-is-today'); }
				this.paintDay(arg.el, ymd);
			}

			paintCounts() {
				$(el).find('.fc-daygrid-day').each((i, cell) => this.paintDay(cell, $(cell).attr('data-sib-date')));
			}

			clearCounts() {
				$(el).find('.sib-cal-counts').remove();
				$(el).find('.fc-daygrid-day.sib-cal-clickable')
					.removeClass('sib-cal-clickable')
					.removeAttr('data-sib-popover-anchor')
					.find('.fc-daygrid-day-number')
					.removeAttr('tabindex role aria-label');
			}

			paintDay(cell, ymd) {
				const $cell = $(cell);
				$cell.find('.sib-cal-counts').remove();
				$cell.removeClass('sib-cal-clickable').removeAttr('data-sib-popover-anchor');
				$cell.find('.fc-daygrid-day-number').removeAttr('tabindex role aria-label');
				if (this.view !== 'counts' || !ymd) { return; }
				const c = this.counts[ymd];
				if (!c || (!c.out && !c.in && !marks.some(m => c[m.key]))) { return; }
				const summary = this.dayLabel(ymd);
				const dateTitle = moment(ymd).format('dddd D MMMM YYYY');
				$cell.addClass('sib-cal-clickable').attr('data-sib-popover-anchor', '');
				$cell.find('.fc-daygrid-day-number').attr({
					tabindex: 0,
					role: 'button',
					'aria-label': dateTitle + (summary ? ' — ' + summary : '') + (t.showAllDay ? ' (' + t.showAllDay + ')' : '')
				});
				const up = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7"/></svg>';
				const dn = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>';
				let html = '<div class="sib-cal-counts">';
				if (c.out) { html += '<button type="button" class="sib-m sib-out" data-sib-popover-anchor data-sib-dir="out" aria-label="' + c.out + ' ' + esc(t.out) + '">' + up + '<span class="sib-w">' + esc(t.outLabel) + '</span> ' + c.out + '</button>'; }
				if (c.in) { html += '<button type="button" class="sib-m sib-in" data-sib-popover-anchor data-sib-dir="in" aria-label="' + c.in + ' ' + esc(t.in) + '">' + dn + '<span class="sib-w">' + esc(t.inLabel) + '</span> ' + c.in + '</button>'; }
				marks.forEach(m => {
					if (c[m.key]) { html += '<button type="button" class="sib-m ' + esc(m.css) + '" data-sib-popover-anchor data-sib-dir="' + esc(m.key) + '" aria-label="' + c[m.key] + ' ' + esc(m.word) + '">' + (m.symbol ? esc(m.symbol) + ' ' : '') + '<span class="sib-w">' + esc(m.label) + '</span> ' + c[m.key] + '</button>'; }
				});
				html += '</div>';
				$cell.find('.fc-daygrid-day-frame').append(html);
			}

			updateCount() {
				let out = 0, inn = 0;
				Object.keys(this.counts).forEach(k => { out += this.counts[k].out || 0; inn += this.counts[k].in || 0; });
				$('#sib-cal-count').text(out + ' ' + t.out + ' · ' + inn + ' ' + t.in);
			}

			filterRows(rows, filter) {
				if (!filter || filter === 'all') { return rows; }
				if (filter === 'out') { return rows.filter(r => (r.is_out !== undefined ? Boolean(r.is_out) : r.dir === 'out')); }
				if (filter === 'in') { return rows.filter(r => (r.is_in !== undefined ? Boolean(r.is_in) : r.dir === 'in')); }
				return rows.filter(r => r.dir === filter);
			}

			popoverTabs(rows) {
				const cats = [];
				const outCount = this.filterRows(rows, 'out').length;
				const inCount = this.filterRows(rows, 'in').length;
				if (outCount) { cats.push({ key: 'out', label: t.outLabel, count: outCount, css: 'sib-out' }); }
				if (inCount) { cats.push({ key: 'in', label: t.inLabel, count: inCount, css: 'sib-in' }); }
				marks.forEach(m => {
					const n = this.filterRows(rows, m.key).length;
					if (n) { cats.push({ key: m.key, label: m.label, count: n, css: m.css || '' }); }
				});
				if (cats.length < 2) { return []; }
				return [{ key: 'all', label: t.allLabel || 'All', count: rows.length, css: '' }].concat(cats);
			}

			renderDayTable(rows, filter) {
				const list = this.filterRows(rows, filter);
				if (!list.length) {
					return '<div class="sib-empty">' + esc(t.none) + '</div>';
				}
				let html = '<div class="sib-pop-table"><table><thead><tr><th></th><th>' + esc(t.orders) + '</th><th>' + esc(t.customer) + '</th><th>' + esc(t.product) + '</th></tr></thead><tbody>';
				const pillLabel = (label, val) => esc(label) + (val ? ' ' + esc(val) : '');
				list.forEach((row) => {
					const mark = markOf(row.dir);
					let tag;
					if (filter === 'in' && !mark && row.is_in) {
						const inTime = row.in_time !== undefined ? row.in_time : row.time;
						tag = '<span class="sib-cal-key sib-in">' + pillLabel(t.inLabel, inTime) + '</span>';
					} else if (filter === 'out' && !mark && row.is_out) {
						tag = '<span class="sib-cal-key sib-out">' + pillLabel(t.outLabel, row.time) + '</span>';
					} else if (mark) {
						tag = '<span class="sib-cal-key ' + esc(mark.css) + '">' + esc(mark.label) + (mark.due ? ' · ' + esc(t.due) + ' ' + esc(row.due) : '') + '</span>';
					} else if (row.dir === 'out') {
						tag = '<span class="sib-cal-key sib-out">' + pillLabel(t.outLabel, row.time) + '</span>';
					} else {
						tag = '<span class="sib-cal-key sib-in">' + pillLabel(t.inLabel, row.time) + '</span>';
					}
					html += '<tr><td>' + tag + '</td>' +
						'<td>' + (row.order_id ? '<a class="sib-mono" href="' + esc(row.order_url) + '" target="_blank">#' + row.order_id + '</a>' : '<span class="sib-muted">' + esc(t.manual) + '</span>') + '</td>' +
						'<td>' + esc(row.customer) + '</td>' +
						'<td class="sib-muted">' + esc(row.product) + ' ×' + row.quantity + '</td></tr>';
				});
				html += '</tbody></table></div>';
				return html;
			}

			showDay(anchor, ymd, initialFilter, focusReturn) {
				const reqId = ++this.dayReq;
				const wanted = initialFilter || 'all';
				const data = Object.assign(this.filterData(), { action: 'sibooking_calendar_day', date: ymd });
				const summary = this.dayLabel(ymd);
				const pop = window.sibAdmin.openPopover(anchor,
					'<header class="sib-cal-pop-head">' +
						'<div class="sib-pop-title"><b>' + esc(moment(ymd).format('dddd D MMMM YYYY')) + '</b>' +
							(summary ? '<span class="sib-pop-sub">' + esc(summary) + '</span>' : '') +
						'</div>' +
						'<div class="sib-pop-tabs" hidden></div>' +
						'<button type="button" class="sib-x" aria-label="' + esc(t.close) + '">×</button>' +
					'</header><div class="sib-pop-body"><div class="sib-empty">…</div></div>',
					focusReturn || anchor);
				$.post(sibooking.data.ajax_url, data, (r) => {
					if (reqId !== this.dayReq || !pop.closest('body').length) { return; }
					const body = pop.find('.sib-pop-body');
					if (!r || !r.success) { body.html('<div class="sib-empty">' + esc(t.loadFailed) + '</div>'); return; }
					const rows = Array.isArray(r.data) ? r.data : [];
					if (!rows.length) { pop.find('.sib-pop-tabs').remove(); body.html('<div class="sib-empty">' + esc(t.none) + '</div>'); return; }
					const tabs = this.popoverTabs(rows);
					let active = wanted;
					if (tabs.length) {
						if (!tabs.some(tb => tb.key === active)) { active = 'all'; }
						let seg = '<div class="sib-seg sib-pop-seg" role="group" aria-label="' + esc(t.filterOrders || 'Filter orders') + '">';
						tabs.forEach((tb) => {
							const cls = tb.css ? ' class="' + esc(tb.css) + '"' : '';
							seg += '<button type="button"' + cls + ' data-sib-filter="' + esc(tb.key) + '" aria-pressed="' + (tb.key === active ? 'true' : 'false') + '">' + esc(tb.label) + ' <span class="sib-n">' + tb.count + '</span></button>';
						});
						seg += '</div>';
						pop.find('.sib-pop-tabs').html(seg).prop('hidden', false);
					} else {
						pop.find('.sib-pop-tabs').remove();
						if (active !== 'all' && !this.filterRows(rows, active).length) { active = 'all'; }
					}
					body.html(this.renderDayTable(rows, active));
					if (window.sibAdmin.positionPopover) { window.sibAdmin.positionPopover(pop, anchor); }
					pop.off('click.sibCalFilter').on('click.sibCalFilter', '.sib-pop-seg button', (e) => {
						const btn = $(e.currentTarget);
						const next = btn.attr('data-sib-filter') || 'all';
						pop.find('.sib-pop-seg button').attr('aria-pressed', 'false');
						btn.attr('aria-pressed', 'true');
						body.html(this.renderDayTable(rows, next));
						if (window.sibAdmin.positionPopover) { window.sibAdmin.positionPopover(pop, anchor); }
					});
				}, 'json').fail(() => {
					if (reqId !== this.dayReq || !pop.closest('body').length) { return; }
					pop.find('.sib-pop-tabs').remove();
					pop.find('.sib-pop-body').html('<div class="sib-empty">' + esc(t.loadFailed) + '</div>');
				});
			}

			dayLabel(ymd) {
				const c = this.counts[ymd] || {};
				const parts = [];
				if (c.out) { parts.push(c.out + ' ' + t.out); }
				if (c.in) { parts.push(c.in + ' ' + t.in); }
				if (!parts.length) {
					marks.forEach(m => {
						if (c[m.key]) { parts.push(c[m.key] + ' ' + m.word); }
					});
				}
				return parts.join(' · ');
			}

			/* ------------------------------------------------------- orders view */

			showOrder(info) {
				const orderid = info.event.extendedProps.orderid;
				if (!orderid) { return; }
				$(el).addClass('sib-loading');
				$.post(sibooking.data.ajax_url, { action: 'sibooking_full_calendar_order', orderid: orderid, nonce: sibooking.data.nonce }, (r) => {
					$(el).removeClass('sib-loading');
					if (r && r.success) { $(r.data).appendTo('body').modal(); }
				}, 'json').fail(() => $(el).removeClass('sib-loading'));
			}

			/* ------------------------------------------------------------ chips */

			renderChips() {
				const chips = $('#sib-cal-chips').empty();
				['product_categories', 'product_ids'].forEach(key => {
					const sel = $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap[key]);
					sel.find('option:selected').each((i, opt) => {
						const chip = $('<span class="sib-chip"></span>').text(opt.text);
						$('<button type="button" aria-label="' + esc(__('Remove filter', 'sales-igniter-rentals-bookings-lite')) + '">×</button>').on('click', () => {
							$(opt).prop('selected', false); sel.trigger('change'); this.fetch();
						}).appendTo(chip);
						chips.append(chip);
					});
				});
			}

			/* ----------------------------------------------------------- events */

			addEventHandlers() {
				$('#sib-cal-prev').on('click', () => this.calendar.prev());
				$('#sib-cal-next').on('click', () => this.calendar.next());
				$('#sib-cal-today').on('click', () => this.calendar.today());
				$('#sib-cal-apply').on('click', () => this.fetch());
				$('#sib-cal-clear').on('click', () => {
					['product_categories', 'product_ids'].forEach(key => $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap[key]).val(null).trigger('change'));
					this.fetch();
				});
				$('#sib-cal-view').on('click', 'button', (e) => {
					const v = $(e.currentTarget).data('view');
					if (v === this.view) { return; }
					this.view = v;
					$('#sib-calendar-panel').toggleClass('sib-view-counts', v === 'counts');
					try { window.localStorage.setItem('sibooking_calendar_view', v); } catch (err) { /* ignore */ }
					$('#sib-cal-view button').attr('aria-pressed', 'false');
					$(e.currentTarget).attr('aria-pressed', 'true');
					$('#sib-cal-legend').toggle(v === 'counts');
					this.fetch();
				});
				$('#sib-cal-legend').toggle(this.view === 'counts');
				// a pill opens the popover filtered to that direction; the day cell opens All.
				// Position against the day cell so the popover never covers sibling pills in the same cell;
				// keep focusReturn on the clicked button so Escape restores keyboard focus to it.
				$(el).on('click', '.sib-cal-counts .sib-m', (e) => {
					e.stopPropagation();
					const btn = $(e.currentTarget);
					const cell = btn.closest('.fc-daygrid-day');
					this.showDay(cell[0] || e.currentTarget, cell.attr('data-sib-date'), btn.attr('data-sib-dir') || 'all', e.currentTarget);
				});
				$(el).on('click', '.fc-daygrid-day.sib-cal-clickable', (e) => {
					if (this.view !== 'counts') { return; }
					if ($(e.target).closest('.sib-cal-counts .sib-m').length) { return; }
					e.preventDefault();
					const cell = $(e.currentTarget);
					this.showDay(e.currentTarget, cell.attr('data-sib-date'), 'all', e.target);
				});
				$(el).on('keydown', '.fc-daygrid-day.sib-cal-clickable .fc-daygrid-day-number', (e) => {
					if (this.view !== 'counts' || (e.key !== 'Enter' && e.key !== ' ')) { return; }
					e.preventDefault();
					e.stopPropagation();
					const cell = $(e.currentTarget).closest('.fc-daygrid-day');
					this.showDay(cell[0], cell.attr('data-sib-date'), 'all', e.currentTarget);
				});
			}

			renameAcfFields(frm_data) {
				const regexp1 = new RegExp('acf\\[' + this.fieldMap.groupid + '\\]\\[([^\\]]*)');
				frm_data.forEach((item, index) => {
					if (!item.name) { return; }
					const m = item.name.match(regexp1);
					if (m) {
						const to = Object.keys(this.fieldMap).find(k => this.fieldMap[k] === m[1]);
						frm_data.splice(index, 1, { name: to + (item.name.slice(-2) === '[]' ? '[]' : ''), value: item.value });
					}
				});
				return frm_data;
			}
		}

		window.SibookingCalendar = new SibookingFullcalendar();
		window.SibookingCalendar.init();
	});

})(jQuery, FullCalendar);
