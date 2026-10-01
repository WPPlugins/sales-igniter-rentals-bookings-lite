/**
 * Inventory Report grid: products down, days across, one cell per product-day.
 *
 * Data: Ajax\InventoryReport::getInventoryReportData() (server-side DataTables).
 * Each row is [product, cell, cell, ...]; a cell is {qty, booked, total, rentals}
 * where qty is available (null when the product does not manage stock).
 */
document.addEventListener('DOMContentLoaded', function () {

    // this file is enqueued on every admin screen; only the report page defines sibooking.data
    if (!document.getElementById('sibooking-inventory') || typeof sibooking === 'undefined') { return; }

    const { __, _n, sprintf } = wp.i18n;
    const $ = jQuery;
    const esc = window.sibAdmin.esc;
    const t = sibooking.data.i18n;

    class InventoryReport {

        constructor() {
            // the ACF filter form (hidden behind the Filters button)
            this.fieldMap = {
                groupid: 'field_61ea299411ad8',
                search: 'field_61ea29941cc9b',
                product_categories: 'field_61ea29941909f',
                product_ids: 'field_61ea29941555a',
                startdate: 'field_61ea29ef504cf'
            };
            this.columns = [];
            this.columnDates = [];
            this.view = this.storedView();
            this.days = this.viewDays(this.view);
            // site-timezone "today" from the server, not the browser's moment()
            this.startdate = moment(sibooking.data.today);
            this.startdateHiddenelSelector = '#acf-' + this.fieldMap.groupid + '-' + this.fieldMap.startdate;
            this.startdateHiddenel = $(this.startdateHiddenelSelector);
            this.lastResponse = null;
        }

        init() {
            this.buildColumns();
            this.enableDatatables();
            this.trackHiddenElChanges($(this.startdateHiddenelSelector)[0]);
            this.addEventListeners();
            this.updateWindowLabel();
            $('#sib-inv-window button').attr('aria-pressed', 'false').filter('[data-view="' + this.view + '"]').attr('aria-pressed', 'true');
        }

        storedPageLength() {
            try {
                const v = parseInt(window.localStorage.getItem('sibooking_inventory_pagelen'), 10);
                if ([10, 25, 50, 100].indexOf(v) > -1) { return v; }
            } catch (e) { /* storage unavailable */ }
            return 25;
        }

        /** The view last picked on this browser, when it is still registered; else the default one. */
        storedView() {
            const views = sibooking.data.views || [];
            try {
                const v = window.localStorage.getItem('sibooking_inventory_view');
                if (views.some(x => x.key === v)) { return v; }
            } catch (e) { /* storage unavailable */ }
            return sibooking.data.view;
        }

        viewDays(key) {
            const views = sibooking.data.views || [];
            const view = views.find(x => x.key === key) || views.find(x => x.key === sibooking.data.view) || views[0];
            return view ? view.days : 1;
        }

        /* --------------------------------------------------------- datatables */

        enableDatatables() {
            // DataTable() (capital D) returns the API object. The legacy dataTable().api()
            // form resolves its selector from the options object in DataTables 3, so its
            // destroy(), page.info() and ajax.reload() silently act on no table at all.
            this.table = $('#sibooking-inventory').DataTable({
                serverSide: true,
                processing: false,
                searching: false,
                ordering: false,
                pageLength: this.storedPageLength(),
                lengthMenu: [10, 25, 50, 100],
                // stateSave is off on purpose: the saved column state of a window of one
                // length does not fit a table of another and DataTables raises a warning dialog
                stateSave: false,
                // the footer strip is ours; DataTables only renders the table itself
                dom: 't',
                language: { emptyTable: __('No bookable products match these filters', 'sales-igniter-rentals-bookings-lite') },
                ajax: {
                    url: sibooking.data.ajax_url,
                    type: 'POST',
                    data: this.loadInventoryData.bind(this),
                    dataSrc: (json) => { this.lastResponse = json; return json.data; }
                },
                columns: this.columns,
                preDrawCallback: () => { $('#sibooking-inventory').addClass('sib-loading'); },
                // the settings object identifies the instance that is drawing. On a window
                // change DataTables 3 runs the first draw synchronously, inside this very
                // dataTable() call, so `this.table` still points at the instance destroy()
                // just tore down and asking it for page.info() throws.
                drawCallback: (settings) => { this.afterDraw(new $.fn.dataTable.Api(settings)); }
            });
        }

        reloadTable() {
            this.table.destroy();
            // destroy() leaves the last drawn rows in place; DataTables would read them back
            // on re-init and raise "Incorrect column count" when the window length changed
            $('#sibooking-inventory thead, #sibooking-inventory tbody').empty();
            $('#sib-inv-totals').empty();
            this.buildColumns();
            this.enableDatatables();
            this.updateWindowLabel();
        }

        loadInventoryData(data) {
            data.action = 'sibooking_inventory_report';
            data.view = this.view;
            let frm_data = $('form#filters').serializeArray();
            frm_data = this.renameAcfFields(frm_data);
            $.each(frm_data, (key, val) => { data[val.name] = val.value; });
            // startdate always reflects the stepper, not just the ACF date field
            data.startdate = this.startdate.format('YYYY-MM-DD');
            if (sibooking.data.vendorid !== undefined && sibooking.data.vendorid !== '') {
                data.vendorid = sibooking.data.vendorid;
            }
            return data;
        }

        /* ------------------------------------------------------------ columns */

        buildColumns() {
            this.columns = [];
            this.columnDates = [];

            this.columns.push({
                title: t.product,
                className: 'sib-prodcol',
                render: (data, type) => {
                    if (type !== 'display' || !data || !data.id) { return data && data.name ? data.name : data; }
                    const meta = [];
                    if (data.sku) { meta.push('<span class="sib-mono">' + esc(data.sku) + '</span>'); }
                    if (data.type === 'variation') { meta.push(esc(__('Variation', 'sales-igniter-rentals-bookings-lite'))); }
                    meta.push(data.total === null ? esc(__('unlimited', 'sales-igniter-rentals-bookings-lite')) : esc(sprintf(_n('%d unit', '%d units', data.total, 'sales-igniter-rentals-bookings-lite'), data.total)));
                    return '<span class="sib-rowmenu"><button type="button" data-sib-popover-anchor data-productid="' + esc(data.id) + '" data-name="' + esc(data.name) + '" data-edit="' + esc(data.edit_url) + '" aria-label="' + esc(__('Product actions', 'sales-igniter-rentals-bookings-lite')) + '" title="' + esc(__('Product actions', 'sales-igniter-rentals-bookings-lite')) + '">' +
                        '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></button></span>' +
                        '<a class="sib-pname" href="' + esc(data.edit_url) + '">' + esc(data.name) + '</a>' +
                        '<span class="sib-pmeta">' + meta.join('<span class="sib-sep">·</span>') + '</span>';
                }
            });

            const startDate = moment(this.startdate);
            for (let i = 0; i < this.days; i++) {
                const ymd = startDate.format('YYYY-MM-DD');
                this.columnDates.push(ymd);
                this.columns.push({
                    title: '<span class="sib-dow">' + startDate.format('ddd') + '</span><span class="sib-dnum">' + startDate.format('D') + '</span>',
                    orderable: false,
                    className: 'sib-day',
                    render: (cell, type) => {
                        if (!cell || typeof cell !== 'object') { return cell; }
                        if (type !== 'display') { return cell.qty === null ? cell.booked : cell.qty; }
                        const rent = cell.rentals > 0 ? '<span class="sib-rent">' + cell.rentals + '</span>' : '';
                        if (cell.total === null) {
                            return rent + '<span class="sib-n" title="' + esc(t.unlimited) + '">∞</span>' +
                                (cell.booked > 0 ? '<span class="sib-of"> ' + sprintf(t.outCount, cell.booked) + '</span>' : '');
                        }
                        const used = cell.total - cell.qty;
                        const pct = cell.qty < 0 ? 100 : (cell.total > 0 ? Math.round(Math.min(1, used / cell.total) * 100) : 0);
                        // "3/4" is one number, not two. On a right-to-left page the
                        // "/" is a neutral between two runs of European digits, takes
                        // the paragraph direction (bidi rule N1) and the runs swap, so
                        // the cell reads "4/3" -- three units free of four becomes four
                        // of three, which is not even possible. The isolate is a no-op
                        // in English. The bar and the rental count stay outside it:
                        // they are positioned, not text.
                        return rent + '<bdi dir="ltr"><span class="sib-n">' + cell.qty + '</span><span class="sib-of">/' + cell.total + '</span></bdi>' +
                            (used > 0 ? '<span class="sib-bar" style="width:' + pct + '%"></span>' : '');
                    },
                    createdCell: (td, cell, rowData, rowIdx, colIdx) => {
                        const cls = [];
                        if (cell && typeof cell === 'object') {
                            if (cell.total === null) { cls.push(cell.booked > 0 ? 'sib-busy' : 'sib-free'); }
                            // zero stock is "nothing to rent", not "fully booked" — keep it quiet
                            else if (cell.total === 0 && cell.booked === 0) { cls.push('sib-free'); }
                            else if (cell.qty < 0) { cls.push('sib-over'); }
                            else if (cell.qty === 0) { cls.push('sib-full'); }
                            else if (cell.total - cell.qty > 0) { cls.push('sib-busy'); }
                            else { cls.push('sib-free'); }
                            if (cell.rentals > 0) {
                                $(td).attr({ tabindex: 0, role: 'button', 'data-sib-popover-anchor': '' }).attr('aria-label',
                                    rowData[0].name + ', ' + this.columnDates[colIdx - 1] + ': ' +
                                    (cell.total === null ? sprintf(t.outCount, cell.booked) : sprintf(t.availableOf, cell.qty, cell.total)) + ', ' +
                                    cell.rentals + ' ' + (cell.rentals === 1 ? t.rental : t.rentals));
                            }
                        }
                        $(td).addClass(cls.join(' '));
                    }
                });
                startDate.add(1, 'days');
            }
        }

        afterDraw(api) {
            $('#sibooking-inventory').removeClass('sib-loading');
            const r = this.lastResponse;
            if (!r) { return; }

            // header + cell shading for closed days and today
            const ths = $('#sibooking-inventory thead th');
            const rows = $('#sibooking-inventory tbody tr');
            (r.dates || []).forEach((d, i) => {
                const th = ths.eq(i + 1);
                th.toggleClass('sib-closed', !!d.closed).toggleClass('sib-today', !!d.today);
                rows.each(function () {
                    $(this).children('td').eq(i + 1).toggleClass('sib-closed', !!d.closed).toggleClass('sib-today', !!d.today);
                });
            });

            // totals row
            const foot = $('#sib-inv-totals').empty();
            foot.append('<td class="sib-prodcol">' + esc(t.unitsOut) + '</td>');
            (r.totals || []).forEach((v, i) => {
                foot.append('<td' + (r.dates[i] && r.dates[i].closed ? ' class="sib-closed"' : '') + '>' + v + '</td>');
            });

            // summary strip
            const s = r.summary || {};
            $('[data-stat="out"]').html(s.units_out_today + (s.units_total_today ? '<small>/ ' + s.units_total_today + '</small>' : ''));
            $('[data-stat="full"]').text(s.full_days);
            $('[data-stat="over"]').text(s.overbooked_products);
            $('[data-stat="due"]').text(s.due_back);

            // count + pager
            const info = api.page.info();
            $('#sib-inv-count').text(sprintf(_n('%d product', '%d products', info.recordsTotal, 'sales-igniter-rentals-bookings-lite'), info.recordsTotal));
            this.renderPager(info);
            this.renderChips();
            this.updateCsvLink();
        }

        renderPager(info) {
            const pager = $('#sib-inv-pager').empty();
            if (!info.recordsTotal) { return; }
            const from = info.start + 1, to = Math.min(info.end, info.recordsTotal);
            pager.append('<span>' + esc(sprintf(__('Rows %1$d–%2$d of %3$d', 'sales-igniter-rentals-bookings-lite'), from, to, info.recordsTotal)) + '</span>');
            const len = $('<label class="sib-field sib-field-select" style="height:26px"><select aria-label="' + esc(__('Rows per page', 'sales-igniter-rentals-bookings-lite')) + '"></select></label>');
            [10, 25, 50, 100].forEach(n => len.find('select').append('<option value="' + n + '"' + (n === info.length ? ' selected' : '') + '>' + n + '</option>'));
            len.find('select').on('change', (e) => {
                const n = parseInt(e.target.value, 10);
                try { window.localStorage.setItem('sibooking_inventory_pagelen', String(n)); } catch (err) { /* ignore */ }
                this.table.page.len(n).draw();
            });
            pager.append(len);
            const nav = $('<span class="sib-stepper"><button type="button" aria-label="' + esc(__('Previous page', 'sales-igniter-rentals-bookings-lite')) + '"' + (info.page === 0 ? ' disabled' : '') + '>‹</button><span class="sib-range">' + (info.page + 1) + ' / ' + info.pages + '</span><button type="button" aria-label="' + esc(__('Next page', 'sales-igniter-rentals-bookings-lite')) + '"' + (info.page >= info.pages - 1 ? ' disabled' : '') + '>›</button></span>');
            nav.find('button').first().on('click', () => this.table.page('previous').draw('page'));
            nav.find('button').last().on('click', () => this.table.page('next').draw('page'));
            pager.append(nav);
        }

        /** Active ACF filters as removable chips in the toolbar. */
        renderChips() {
            const chips = $('#sib-inv-chips').empty();
            const add = (label, onRemove) => {
                const chip = $('<span class="sib-chip"></span>').text(label);
                $('<button type="button" aria-label="' + esc(__('Remove filter', 'sales-igniter-rentals-bookings-lite')) + '">×</button>').on('click', () => { onRemove(); this.reloadTable(); }).appendTo(chip);
                chips.append(chip);
            };
            ['product_categories', 'product_ids'].forEach(key => {
                const sel = $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap[key]);
                sel.find('option:selected').each(function () {
                    const opt = this;
                    add(opt.text, () => { $(opt).prop('selected', false); sel.trigger('change'); });
                });
            });
            const search = $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap.search);
            if (search.val()) {
                add('“' + search.val() + '”', () => { search.val(''); $('#sib-inv-search').val(''); });
            }
        }

        updateWindowLabel() {
            const end = moment(this.startdate).add(this.days - 1, 'days');
            const sameMonth = this.startdate.month() === end.month();
            $('#sib-inv-range').text(
                this.startdate.format(sameMonth ? 'ddd D' : 'ddd D MMM') + ' – ' + end.format('ddd D MMM YYYY')
            );
        }

        updateCsvLink() {
            const data = this.loadInventoryData({});
            const params = new URLSearchParams();
            params.set('action', 'sibooking_inventory_report_csv');
            params.set('nonce', sibooking.data.nonce);
            ['startdate', 'view', 'search', 'vendorid'].forEach(k => { if (data[k]) { params.set(k, data[k]); } });
            ['product_ids', 'product_categories'].forEach(k => {
                const sel = $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap[k]);
                (sel.val() || []).forEach(v => params.append(k + '[]', v));
            });
            $('#sib-inv-csv').attr('href', sibooking.data.csv_url + '?' + params.toString());
        }

        /* ------------------------------------------------------------- events */

        addEventListeners() {
            $('#previous').on('click', () => { this.startdate.subtract(this.days, 'days'); this.setStartDate(); this.reloadTable(); });
            $('#next').on('click', () => { this.startdate.add(this.days, 'days'); this.setStartDate(); this.reloadTable(); });
            $('#sib-inv-today').on('click', () => { this.startdate = moment(sibooking.data.today); this.setStartDate(); this.reloadTable(); });
            $('#filter').on('click', () => {
                const d = this.startdateHiddenel.val();
                if (d) { this.startdate = moment(d); }
                this.reloadTable();
            });
            $('#sib-inv-clear').on('click', () => {
                ['product_categories', 'product_ids'].forEach(key => {
                    $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap[key]).val(null).trigger('change');
                });
                $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap.search).val('');
                $('#sib-inv-search').val('');
                this.reloadTable();
            });

            $('#sib-inv-window').on('click', 'button', (e) => {
                const view = String($(e.currentTarget).data('view'));
                if (view === this.view) { return; }
                this.view = view;
                this.days = this.viewDays(view);
                try { window.localStorage.setItem('sibooking_inventory_view', view); } catch (err) { /* ignore */ }
                $('#sib-inv-window button').attr('aria-pressed', 'false');
                $(e.currentTarget).attr('aria-pressed', 'true');
                this.reloadTable();
            });

            // toolbar search feeds the ACF search field so the server-side filter is unchanged
            let searchTimer;
            $('#sib-inv-search').on('input', (e) => {
                $('#acf-' + this.fieldMap.groupid + '-' + this.fieldMap.search).val(e.target.value);
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => this.reloadTable(), 350);
            });

            // row menu: edit product / rebuild cache
            $('#sibooking-inventory').on('click', '.sib-rowmenu button', (e) => {
                e.stopPropagation();
                const btn = e.currentTarget;
                const pid = $(btn).data('productid');
                const pop = window.sibAdmin.openPopover(btn,
                    '<header><b>' + esc($(btn).data('name')) + '</b><button type="button" class="sib-x" aria-label="' + esc(__('Close', 'sales-igniter-rentals-bookings-lite')) + '">×</button></header>' +
                    '<div style="padding:10px 14px;display:flex;flex-direction:column;gap:8px">' +
                    '<a class="sib-btn" href="' + esc($(btn).data('edit')) + '">' + esc(t.editProduct) + '</a>' +
                    '<button type="button" class="sib-btn sib-rebuild">' + esc(t.rebuild) + '</button>' +
                    '<span class="sib-muted" style="font-size:12px">' + esc(t.rebuildHelp) + '</span>' +
                    '</div>');
                pop.css('width', '320px');
                pop.find('.sib-rebuild').on('click', (ev) => {
                    const b = $(ev.currentTarget).prop('disabled', true).text('…');
                    $.post(sibooking.data.ajax_url, { action: 'sibooking_update_array', productid: pid, nonce: sibooking.data.nonceupdatearray }, (response) => {
                        if (response && response.success) {
                            b.text(t.rebuilt);
                            setTimeout(() => { window.sibAdmin.closePopover(); this.table.ajax.reload(null, false); }, 600);
                        } else {
                            b.prop('disabled', false).text(t.rebuildFail);
                        }
                    }, 'json').fail(() => { b.prop('disabled', false).text(t.rebuildFail); });
                });
            });

            // a day cell with rentals lists them; keyboard reachable
            $('#sibooking-inventory').on('click keydown', 'tbody td.sib-day[tabindex]', (e) => {
                if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') { return; }
                e.preventDefault();
                e.stopPropagation();
                const api = this.table;
                const idx = api.cell(e.currentTarget).index();
                if (!idx) { return; }
                const rowData = api.row(idx.row).data();
                const date = this.columnDates[idx.column - 1];
                if (!rowData || !rowData[0] || !date) { return; }
                this.showDayDetail(e.currentTarget, rowData[0], date);
            });

            $(this.startdateHiddenelSelector).on('change', () => {
                const v = this.startdateHiddenel.val();
                if (v) { this.startdate = moment(v); }
            });
        }

        setStartDate() {
            this.startdateHiddenel.next('.hasDatepicker').val(this.startdate.format('YYYY-MM-DD'));
            this.startdateHiddenel.val(this.startdate.format('YYYY-MM-DD'));
        }

        trackHiddenElChanges(el) {
            if (!el) { return; }
            new MutationObserver(() => { $(el).trigger('change'); }).observe(el, { attributes: true, attributeFilter: ['value'] });
        }

        /* ---------------------------------------------------------- day detail */

        showDayDetail(anchor, product, date) {
            const data = {
                action: 'sibooking_inventory_report_day',
                productid: product.id,
                date: date,
                nonce: $('form#filters input[name=nonce]').val()
            };
            if (sibooking.data.vendorid !== undefined && sibooking.data.vendorid !== '') { data.vendorid = sibooking.data.vendorid; }

            const pop = window.sibAdmin.openPopover(anchor,
                '<header><b>' + esc(product.name) + '</b><span>' + esc(moment(date).format('ddd D MMM YYYY')) + '</span><button type="button" class="sib-x" aria-label="' + esc(__('Close', 'sales-igniter-rentals-bookings-lite')) + '">×</button></header><div class="sib-empty">…</div>');

            $.post(sibooking.data.ajax_url, data, (response) => {
                if (!response || !response.success) { pop.find('.sib-empty').text(t.loadFailed); return; }
                const rows = response.data || [];
                if (!rows.length) { pop.find('.sib-empty').text(t.noRentals); return; }
                // the Subscription column only when one of the rentals is a subscription
                // (orders from a subscriptions plugin carry that on their lines)
                const withSub = rows.some((row) => row.is_subscription);
                let html = '<div style="overflow-x:auto"><table><thead><tr>' +
                    [t.customer, t.order].concat(withSub ? [t.subscription] : [], [t.qty, t.start, t.end]).map(h => '<th>' + esc(h) + '</th>').join('') +
                    '</tr></thead><tbody>';
                rows.forEach((row) => {
                    const sub = row.is_subscription ? (row.is_renewal ? t.yesRenewal : t.yes) : t.no;
                    html += '<tr><td>' + esc(row.customer) + '</td>' +
                        '<td>' + (row.order_id && row.order_url ? '<a class="sib-mono" target="_blank" href="' + esc(row.order_url) + '">#' + esc(row.order_id) + '</a>' : '—') + '</td>' +
                        (withSub ? '<td class="sib-muted">' + esc(sub) + '</td>' : '') +
                        '<td class="sib-mono">' + esc(row.quantity) + '</td>' +
                        '<td class="sib-mono">' + esc(row.start) + '<span class="sib-buf">' + esc(t.buffer) + ' ' + esc(row.start_with_buffer) + '</span></td>' +
                        '<td class="sib-mono">' + esc(row.end) + '<span class="sib-buf">' + esc(t.buffer) + ' ' + esc(row.end_with_buffer) + '</span></td></tr>';
                });
                html += '</tbody></table></div>';
                pop.find('.sib-empty').replaceWith(html);
            }, 'json').fail(() => { pop.find('.sib-empty').text(t.loadFailed); });
        }

        /* ------------------------------------------------------------ helpers */

        renameAcfFields(frm_data) {
            const regexp1 = new RegExp('acf\\[' + this.fieldMap.groupid + '\\]\\[([^\\]]*)');
            frm_data.forEach((item, index) => {
                if (item.name === undefined) { return; }
                const acfField = item.name.match(regexp1);
                if (acfField !== null) {
                    const renameFieldTo = Object.keys(this.fieldMap).find(key => this.fieldMap[key] === acfField[1]);
                    // multi-selects arrive as acf[group][field][]; keep the array suffix
                    frm_data.splice(index, 1, { name: renameFieldTo + (item.name.slice(-2) === '[]' ? '[]' : ''), value: item.value });
                }
            });
            return frm_data;
        }
    }

    if (document.getElementById('sibooking-inventory')) {
        window.sibookingInventoryReport = new InventoryReport();
        window.sibookingInventoryReport.init();
    }
});
