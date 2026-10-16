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
			}

			paintDay(cell, ymd) {
				const $cell = $(cell);
				$cell.find('.sib-cal-counts').remove();
				if (this.view !== 'counts' || !ymd) { return; }
				const c = this.counts[ymd];
				if (!c || (!c.out && !c.in && !marks.some(m => c[m.key]))) { return; }
				const up = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7"/></svg>';
				const dn = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>';
				let html = '<div class="sib-cal-counts">';
				if (c.out) { html += '<button type="button" class="sib-m sib-out" data-sib-popover-anchor aria-label="' + c.out + ' ' + esc(t.out) + '">' + up + '<span class="sib-w">' + esc(t.outLabel) + '</span> ' + c.out + '</button>'; }
				if (c.in) { html += '<button type="button" class="sib-m sib-in" data-sib-popover-anchor aria-label="' + c.in + ' ' + esc(t.in) + '">' + dn + '<span class="sib-w">' + esc(t.inLabel) + '</span> ' + c.in + '</button>'; }
				marks.forEach(m => {
					if (c[m.key]) { html += '<button type="button" class="sib-m ' + esc(m.css) + '" data-sib-popover-anchor aria-label="' + c[m.key] + ' ' + esc(m.word) + '">' + (m.symbol ? esc(m.symbol) + ' ' : '') + '<span class="sib-w">' + esc(m.label) + '</span> ' + c[m.key] + '</button>'; }
				});
				html += '</div>';
				$cell.find('.fc-daygrid-day-frame').append(html);
			}

			updateCount() {
				let out = 0, inn = 0;
				Object.keys(this.counts).forEach(k => { out += this.counts[k].out || 0; inn += this.counts[k].in || 0; });
				$('#sib-cal-count').text(out + ' ' + t.out + ' · ' + inn + ' ' + t.in);
			}

			showDay(anchor, ymd) {
				const data = Object.assign(this.filterData(), { action: 'sibooking_calendar_day', date: ymd });
				const pop = window.sibAdmin.openPopover(anchor,
					'<header><b>' + esc(moment(ymd).format('dddd D MMMM YYYY')) + '</b><span>' + esc(this.dayLabel(ymd)) + '</span><button type="button" class="sib-x" aria-label="' + esc(t.close) + '">×</button></header><div class="sib-empty">…</div>');
				$.post(sibooking.data.ajax_url, data, (r) => {
					if (!r || !r.success) { pop.find('.sib-empty').text(t.loadFailed); return; }
					if (!r.data.length) { pop.find('.sib-empty').text(t.none); return; }
					let html = '<div style="overflow-x:auto"><table><thead><tr><th></th><th>' + esc(t.orders) + '</th><th>' + esc(t.customer) + '</th><th>' + esc(t.product) + '</th></tr></thead><tbody>';
					r.data.forEach((row) => {
						const mark = markOf(row.dir);
						const tag = mark ? '<span class="sib-cal-key ' + esc(mark.css) + '">' + esc(mark.label) + (mark.due ? ' · ' + esc(t.due) + ' ' + esc(row.due) : '') + '</span>'
							: row.dir === 'out' ? '<span class="sib-cal-key sib-out">' + esc(t.outLabel) + ' ' + esc(row.time) + '</span>'
							: '<span class="sib-cal-key sib-in">' + esc(t.inLabel) + ' ' + esc(row.time) + '</span>';
						html += '<tr><td>' + tag + '</td>' +
							'<td>' + (row.order_id ? '<a class="sib-mono" href="' + esc(row.order_url) + '" target="_blank">#' + row.order_id + '</a>' : '<span class="sib-muted">' + esc(t.manual) + '</span>') + '</td>' +
							'<td>' + esc(row.customer) + '</td>' +
							'<td class="sib-muted">' + esc(row.product) + ' ×' + row.quantity + '</td></tr>';
					});
					html += '</tbody></table></div>';
					pop.find('.sib-empty').replaceWith(html);
				}, 'json').fail(() => pop.find('.sib-empty').text(t.loadFailed));
			}

			dayLabel(ymd) {
				const c = this.counts[ymd] || {};
				return [(c.out || 0) + ' ' + t.out, (c.in || 0) + ' ' + t.in].join(' · ');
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
				// a day's counts open the popover listing the orders
				$(el).on('click', '.sib-cal-counts .sib-m', (e) => {
					e.stopPropagation();
					const cell = $(e.currentTarget).closest('.fc-daygrid-day');
					this.showDay(e.currentTarget, cell.attr('data-sib-date'));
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
