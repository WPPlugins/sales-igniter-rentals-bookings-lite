/**
 * Sales Igniter Bookings -- one date picker for a grouped product whose children are
 * rentals (Includes/GroupedRentals.php). The page's calendar is the store's own picker
 * (its calendar style and layout); this extends it, as the last extension, so that:
 *
 *  - the dates apply to every rental child with a quantity in the list above;
 *  - once they are picked, each rental child's row says whether it is free on them and
 *    what it costs (sibooking_grouped_quote); a child that is not free is flagged and its
 *    quantity box switched off, so it cannot be added; a child with fewer free than asked
 *    for says how many are left, and Add to cart waits until the quantity fits;
 *  - the total of the chosen rental children shows where the store shows a rental total
 *    (under the price, or in the booking bar), with the notes a plugin adds about it;
 *  - children that are not rentals add as they always did: the dates are only asked for
 *    when a rental child is chosen.
 *
 * Runs only on such a page (sibooking.data.displayType 'grouped'). Pushed on DOMContentLoaded,
 * after every other extension (they push as their scripts run), so its class is the one the
 * page is built with; the picker builds itself on the window's load, which always comes after.
 * Not jQuery's ready: jQuery runs those callbacks a tick later, and on a page whose files are
 * all cached the load event can come first -- the picker was then built without this class.
 */
(function ($) {
    'use strict';

    var extend = function () {
        var page = window.sibooking && window.sibooking.data;
        if (!page || page.displayType !== 'grouped') return;

        (window.sibookingCalendarExtensions = window.sibookingCalendarExtensions || []).push(function (kit) {
            var R = kit.R;
            var i18n = kit.i18n;
            var __ = kit.__;
            var esc = kit.esc;
            var data = kit.data;

            return class SibookingGrouped extends kit.Calendar {

                constructor() {
                    super();
                    this._groupKey = '';
                    this._group = null; // the last answer, for this._groupKey
                }

                $form() {
                    var $f = this.$root.closest('form');
                    return $f.length ? $f : $('form.grouped_form').first();
                }

                /** The rental children the picker books, as id strings. */
                rentalIds() {
                    var g = data().grouped || {};
                    return (g.children || []).map(function (c) { return String(c.id); });
                }

                $qty(id) {
                    return this.$form().find('[name="quantity[' + id + ']"]');
                }

                /** The quantity in a child's row: a number box, or a checkbox (sold one at a time). */
                chosenQty(id) {
                    var $q = this.$qty(id);
                    if (!$q.length || $q.prop('disabled')) return 0;
                    if ($q.is(':checkbox')) return $q.is(':checked') ? 1 : 0;
                    var n = parseInt($q.val(), 10);
                    return n > 0 ? n : 0;
                }

                items() {
                    var self = this, out = {};
                    this.rentalIds().forEach(function (id) { out[id] = self.chosenQty(id); });
                    return out;
                }

                /** Is any rental child chosen? Only then are dates needed. */
                rentalChosen() {
                    var items = this.items();
                    return Object.keys(items).some(function (id) { return items[id] > 0; });
                }

                childName(id) {
                    var $row = this.$form().find('#product-' + id);
                    var name = $.trim($row.find('.woocommerce-grouped-product-list-item__label').text());
                    return name || $.trim($row.find('a').first().text());
                }

                addEventHandlers() {
                    super.addEventHandlers();
                    var self = this;
                    // a quantity changed: the total, the button and the rows follow
                    this.$form().on('change input', 'input[name^="quantity["]', function () {
                        if (self.$root.find('.sib-note').text() === self._missingSaid) self.say('');
                        self.render();
                    });
                    $(document).on('click', '.sib-grouped-retry', function (e) {
                        e.preventDefault();
                        self._groupKey = '';
                        self.refreshPrice();
                    });
                }

                /** The single-product quote has no product to price here: refreshPrice() asks about every child. */
                quotable() { return false; }

                missingSelection() {
                    if (!this.rentalChosen()) return '';
                    var missing = super.missingSelection();
                    if (missing) return missing;
                    var self = this, g = this._group;
                    if (!g || !g.children) return '';
                    var items = this.items(), said = '';
                    Object.keys(items).some(function (id) {
                        var row = g.children[id];
                        if (!items[id] || !row || row.status === 'ok') return false;
                        if (row.status === 'short' && items[id] <= row.available) return false;
                        /* translators: 1: a product name, 2: why it cannot be booked ("Only 2 left on your dates") */
                        said = i18n.sprintf(__('%1$s: %2$s', 'sales-igniter-rentals-bookings-lite'), self.childName(id), row.headline);
                        return true;
                    });
                    return said;
                }

                /** The booking bar's Reserve button (when the layout has one) waits for dates only when a rental child is chosen. */
                setButtonState(enabled) {
                    if (typeof super.setButtonState === 'function') super.setButtonState(enabled || !this.rentalChosen());
                }

                /** The dates are not complete: every row back as it was. */
                groupReset() {
                    var self = this;
                    this._groupKey = '';
                    this._group = null;
                    clearTimeout(this._groupTimer);
                    this.$form().find('.sib-grouped-status').attr('hidden', 'hidden').removeClass('is-ok is-short is-none is-checking').empty();
                    this.rentalIds().forEach(function (id) { self.release(id); self.uncap(id); });
                    this.hideQuote();
                    this.showNotes(null);
                }

                /**
                 * A child's quantity box limited to the units free on the picked dates (1.0.13;
                 * before, only its stock limited it and Add to cart waited). A number above it
                 * is brought down, and the note says how many are left. True when it was.
                 */
                capTo(id, available, headline) {
                    var $q = this.$qty(id);
                    if (!$q.length || $q.is(':checkbox') || $q.attr('type') === 'hidden' || $q.attr('data-sib-off')) return false;
                    if ($q.attr('data-sib-max') === undefined) $q.attr('data-sib-max', $q.attr('max') || '');
                    var own = parseInt($q.attr('data-sib-max'), 10);
                    var limit = !isNaN(own) && own > 0 ? Math.min(own, available) : available;
                    if (!(limit > 0)) return false;
                    $q.attr('max', limit);
                    var n = parseInt($q.val(), 10);
                    if (isNaN(n) || n <= limit) return false;
                    $q.val(limit);
                    /* translators: 1: a product name, 2: why it cannot be booked ("Only 2 left on your dates") */
                    this.say(i18n.sprintf(__('%1$s: %2$s', 'sales-igniter-rentals-bookings-lite'), this.childName(id), headline));
                    return true;
                }

                /** The child's quantity box back to its own limit (its stock). */
                uncap(id) {
                    var $q = this.$qty(id);
                    if (!$q.length || $q.attr('data-sib-max') === undefined) return;
                    var own = $q.attr('data-sib-max');
                    if (own) { $q.attr('max', own); } else { $q.removeAttr('max'); }
                }

                /**
                 * A child's quantity box back on, with the quantity it had before it was
                 * switched off. True when that brought a quantity back (the total then needs
                 * asking again).
                 */
                release(id) {
                    var $q = this.$qty(id);
                    var $row = this.$form().find('#product-' + id).removeClass('sib-grouped-unavailable');
                    if (!$q.length || !$q.attr('data-sib-off')) return false;
                    var was = $q.attr('data-sib-was') || '';
                    $q.prop('disabled', false).removeAttr('data-sib-off data-sib-was').removeAttr('aria-disabled');
                    if ($q.is(':checkbox')) { $q.prop('checked', was === '1'); } else if (was !== '') { $q.val(was); }
                    $row.find('.quantity').removeClass('is-off');
                    return parseInt(was, 10) > 0;
                }

                /** A child that is not free on the dates: its quantity box is switched off (and so not posted). */
                switchOff(id) {
                    var $q = this.$qty(id);
                    this.$form().find('#product-' + id).addClass('sib-grouped-unavailable');
                    if (!$q.length || $q.attr('data-sib-off')) return;
                    var was = $q.is(':checkbox') ? ($q.is(':checked') ? '1' : '') : String($q.val() || '');
                    $q.attr('data-sib-off', '1').attr('data-sib-was', was).attr('aria-disabled', 'true');
                    if ($q.is(':checkbox')) { $q.prop('checked', false); } else { $q.val(0); }
                    $q.prop('disabled', true);
                    $q.closest('.quantity').addClass('is-off');
                }

                /**
                 * Every rental child for the picked dates, from Includes\GroupedRentals::check():
                 * the rows, and the total of the chosen ones.
                 */
                refreshPrice() {
                    var self = this;
                    var d = data();
                    var start = this.startDate(), end = this.endDate();
                    if (!start || !end || !this.allDone() || !d.ajaxurl) { this.groupReset(); return; }
                    var send = {
                        action: 'sibooking_grouped_quote', nonce: d.nonce, group: d.productid,
                        from: start.format(R.DAY), to: end.format(R.DAY),
                        fromtime: this.times ? (this.times.getTime('from') || '') : '',
                        totime: this.times ? (this.times.getTime('to') || '') : '',
                        items: this.items()
                    };
                    var key = JSON.stringify($.extend({}, send, { nonce: '' }));
                    if (key === this._groupKey) {
                        if (this._group) this.applyGroup(this._group);
                        return;
                    }
                    this._groupKey = key;
                    clearTimeout(this._groupTimer);
                    this.notesBox(); // the live region is in the page before its first note
                    this.$form().find('.sib-grouped-status:not([hidden])').addClass('is-checking');
                    var failed = function () {
                        if (self._groupKey !== key) return;
                        self._group = null;
                        self.$form().find('.sib-grouped-status').removeClass('is-checking');
                        self.hideQuote();
                        self.showNotes(null);
                        self.showQuoteError('<span class="sib-ajax-error" role="alert">' + esc(__('The price for these dates could not be loaded.', 'sales-igniter-rentals-bookings-lite')) +
                            ' <a href="#" class="sib-grouped-retry">' + esc(__('Try again', 'sales-igniter-rentals-bookings-lite')) + '</a></span>');
                    };
                    var received = function (res) {
                        if (self._groupKey !== key) return; // a newer selection is in flight
                        if (!res || !res.success || !res.data) { failed(); return; }
                        self._group = res.data;
                        self.applyGroup(res.data);
                    };
                    var attempt = function (tries) {
                        send.nonce = data().nonce; // renewed by sibAjax.renewNonce() or the fresh refresh
                        var req = $.ajaxq ? $.ajaxq('sibookingGroupedQuote', { url: d.ajaxurl, type: 'POST', data: send }) : $.post(d.ajaxurl, send);
                        req.done(received).fail(function (xhr) {
                            if (self._groupKey !== key || (xhr && xhr.statusText === 'abort')) return;
                            if (tries < 1) { failed(); return; }
                            var again = function () { attempt(tries - 1); };
                            if (window.sibAjax && window.sibAjax.isNonceFailure(xhr)) { window.sibAjax.renewNonce().then(again, failed); } else { setTimeout(again, 800); }
                        });
                    };
                    this._groupTimer = setTimeout(function () { attempt(1); }, 120);
                }

                /** The answer on the page: each row's line, the switched-off children, the total. */
                applyGroup(g) {
                    var self = this;
                    var $form = this.$form();
                    var restored = false;
                    this.rentalIds().forEach(function (id) {
                        var row = g.children ? g.children[id] : null;
                        var $s = $form.find('.sib-grouped-status[data-sib-child="' + id + '"]');
                        if (!row) { $s.attr('hidden', 'hidden').empty(); restored = self.release(id) || restored; return; }
                        var html = '<span class="sib-grouped-head">' + esc(row.headline) + '</span>';
                        if (row.price_html) html += ' <span class="sib-grouped-price">' + row.price_html + '</span>';
                        if (row.message) html += ' <span class="sib-grouped-why">' + esc(row.message) + '</span>';
                        $s.html(html).removeAttr('hidden').removeClass('is-ok is-short is-none is-checking').addClass('is-' + row.status);
                        if (row.status === 'none') { self.uncap(id); self.switchOff(id); return; }
                        if (self.release(id)) { restored = true; }
                        // fewer free than asked for: the box comes down to what is free (and
                        // the total is asked for again with that quantity)
                        var short = row.status === 'short' ? (row.headline || '') : __('Available on your dates', 'sales-igniter-rentals-bookings-lite');
                        if (self.capTo(id, parseInt(row.available, 10) || 0, short)) { restored = true; }
                    });
                    // a child is free again on the new dates and has its quantity back: its
                    // price joins the total (render() asks again, with that quantity)
                    if (restored) { this.render(); return; }
                    var chosen = (g.lines || []).length > 0;
                    if (chosen) {
                        this.showQuote({ total: g.total, total_html: g.total_html, lines: g.lines, quantity: 1, extra_lines: [] });
                    } else {
                        this.hideQuote();
                    }
                    // what a plugin says about the chosen children's price (sibooking_price_quote_notes)
                    this.showNotes(chosen ? g.notes : null);
                }
            };
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', extend);
    } else {
        extend(); // loaded late (a script optimiser): the other extensions are in already
    }
})(jQuery);
