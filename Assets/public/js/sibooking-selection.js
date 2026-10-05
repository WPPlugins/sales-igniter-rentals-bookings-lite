/**
 * A composite (WooCommerce Composite Products) or bundle (WooCommerce Product Bundles)
 * rental's calendar is its chosen parts': each part has its own stock and bookings, and a
 * combination needs all of them. The calendar template sits in a box
 * (Includes\Calendar::open_options_gate(), data-sib-for="composite" | "bundle") whose
 * data-sib-gate says what shows, as for a variable rental (variation.js):
 *
 *   choose       a required choice is not made yet: "First choose product options to load
 *                the booking calendar", and no calendar (until 1.0.13 the composite's own
 *                calendar showed every day free here)
 *   loading      the chosen combination's availability is on its way
 *   ready        the calendar, with the days the combination is booked on
 *   unavailable  a chosen part has too little stock for one combination: the box names it
 *   error        it could not be loaded: the box says so
 *
 * Every change of choice or of a part's quantity loads the combination again (the same
 * combination is not asked for twice). Optional components left empty do not hold the
 * calendar back and are not counted. Picked dates stay when the new combination is free on
 * them, otherwise they are cleared and the note says why.
 *
 * The quantity box: the most combinations that can be rented -- before dates are picked, what
 * the parts' stock makes (min over the parts of stock / units per combination); with dates,
 * the fewest left on any of their days (sibookingCalendarRules.unitsCap()). A number above it
 * is brought down to it, with a note in the calendar's own line.
 *
 * composite.js and bundle.js hand this a source:
 *   { id: the composite or bundle product id,
 *     parts(): [ { product_id, variation_id, quantity, title } ] the chosen parts (quantity >= 1),
 *     pending(): [ titles of required choices not made yet ],
 *     $quantity(): the product's own quantity box }
 *
 * Public: window.SibookingSelection (class).
 */
(function ($, window) {
    'use strict';

    var i18n = (window.wp && window.wp.i18n) ? window.wp.i18n : { __: function (s) { return s; }, _n: function (s, p, n) { return n === 1 ? s : p; }, sprintf: function (s) { var a = arguments, i = 1; return String(s).replace(/%(\d+\$)?[sd]/g, function () { return a[i++]; }); } };
    var __ = i18n.__;

    function rules() { return window.SibookingCalendarRules || null; }

    class SibookingSelection {

        /**
         * @param {string} kind 'composite' | 'bundle'
         * @param {object} source see the file's header
         */
        constructor(kind, source) {
            this.kind = kind;
            this.source = source;
            this.$gate = $('.sib-options-gate[data-sib-for="' + kind + '"]').first();
            this.state = this.$gate.attr('data-sib-gate') || '';
            this.loading = null;
            this.loadingKey = '';
            this.loadedFor = '';
            this.parts = [];
            this._datesKey = null;
            var self = this;
            // dates picked or changed: the quantity box follows them
            $(document.body).on('sibooking:dates', function () { self.cap(); });
            var $q = source.$quantity();
            if ($q && $q.length) {
                $q.on('change input', function () { self.cap(true); });
            }
        }

        static data() { return window.sibooking && window.sibooking.data; }

        setState(state) {
            this.state = state;
            if (this.$gate.length) this.$gate.attr('data-sib-gate', state);
            $(document.body).trigger('sibooking_selection_state', [state, this.kind]);
        }

        /** A choice or a part's quantity changed: load what the combination can do. */
        update() {
            var d = SibookingSelection.data();
            if (!d || !d.ajaxurl) return; // no calendar on this page
            var pending = this.source.pending() || [];
            if (pending.length) {
                this.abort();
                this.loadedFor = '';
                this.forgetQuote();
                this.setState('choose');
                this.cap();
                return;
            }
            var parts = (this.source.parts() || []).filter(function (p) { return p && parseInt(p.product_id, 10) > 0 && parseInt(p.quantity, 10) > 0; });
            var key = JSON.stringify(parts.map(function (p) { return [String(p.product_id), String(p.variation_id || ''), String(p.quantity)]; }));
            if (key === this.loadingKey && this.loading) return; // already on its way
            if (key === this.loadedFor && (this.state === 'ready' || this.state === 'unavailable')) { this.cap(); return; }
            this.parts = parts;
            this.load(key, parts);
        }

        abort() {
            var req = this.loading;
            this.loading = null;
            this.loadingKey = '';
            if (req && req.abort) req.abort();
        }

        load(key, parts) {
            var self = this;
            var d = SibookingSelection.data();
            this.abort();
            this.setState('loading');
            var send = {
                action: 'sibooking_calendar',
                compositeid: this.source.id,
                composite: parts.map(function (p) { return { product_id: p.product_id, variation_id: p.variation_id || 0, quantity: p.quantity }; })
            };
            var attempt = function (retry) {
                send.nonce = SibookingSelection.data().nonce; // renewed by sibAjax.renewNonce() or the page's refresh
                var req = $.ajax({ url: d.ajaxurl, type: 'POST', data: send });
                self.loading = req;
                self.loadingKey = key;
                req.done(function (r) {
                    if (self.loading !== req) return; // a newer choice replaced it
                    self.loading = null;
                    self.loadingKey = '';
                    if (!r || !r.success || !r.data) { self.failed(); return; }
                    window.sibooking.data = r.data;
                    self.loadedFor = key;
                    self.applied();
                }).fail(function (xhr) {
                    if (self.loading !== req || (xhr && xhr.statusText === 'abort')) return;
                    self.loading = null;
                    self.loadingKey = '';
                    if (retry && window.sibAjax && window.sibAjax.isNonceFailure(xhr)) {
                        window.sibAjax.renewNonce().then(function () { attempt(false); }, function () { self.failed(); });
                        return;
                    }
                    self.failed();
                });
            };
            attempt(true);
        }

        /** The names of the chosen parts the server says have too little stock for one combination. */
        shortNames(d) {
            var ids = (d.unavailableParts || []).map(String);
            if (!ids.length) return [];
            return this.parts.filter(function (p) {
                return ids.indexOf(String(p.variation_id || '')) !== -1 || ids.indexOf(String(p.product_id)) !== -1;
            }).map(function (p) { return p.title || ''; }).filter(Boolean);
        }

        /** The combination's data is in place: the calendar redraws with it (once it has built itself). */
        applied() {
            var d = SibookingSelection.data();
            var cal = window.SibookingCalendar;
            var short = this.shortNames(d);
            if (short.length || (d.compositeUnits && parseInt(d.inventoryQuantity, 10) === 0)) {
                this.unavailable(short);
                if (cal && typeof cal.clearStartEndDate === 'function' && typeof cal.startDate === 'function' && cal.startDate()) cal.clearStartEndDate();
                this.forgetQuote();
                return;
            }
            this.setState('ready');
            if (!cal || typeof cal.updateDisabledDatesAll !== 'function') {
                this.cap();
                return; // the calendar builds itself on window load, from this data
            }
            if (typeof cal.say === 'function') cal.say('');
            var start = typeof cal.startDate === 'function' ? cal.startDate() : null;
            var end = typeof cal.endDate === 'function' ? cal.endDate() : null;
            cal.updateDisabledDatesAll();
            if (start && typeof cal.rangeStillFree === 'function' && !cal.rangeStillFree(start, end || start)) {
                // the dates picked for the last choice are booked for this one
                cal.clearStartEndDate();
                cal.say(__('This option is not available on your dates. Please pick your dates again.', 'sales-igniter-rentals-bookings-lite'));
                this.cap();
                return;
            }
            cal._priceKey = ''; // the quote is this combination's now
            if (typeof cal.onCloseEnd === 'function') cal.onCloseEnd();
            this.cap();
        }

        unavailable(names) {
            this.setState('unavailable');
            var text = names.length
                /* translators: %s: the name of a component or bundled product (several are joined with commas) */
                ? i18n.sprintf(__('%s is out of stock, so this choice cannot be booked. Please choose another option.', 'sales-igniter-rentals-bookings-lite'), names.join(', '))
                : __('These choices are out of stock, so they cannot be booked. Please choose other options.', 'sales-igniter-rentals-bookings-lite');
            this.$gate.find('.sib-options-unavailable').text(text);
        }

        failed() {
            this.setState('error');
            // JS-01: never leave the box waiting without a word
            var msg = __('The availability for this option could not be loaded. Please try again.', 'sales-igniter-rentals-bookings-lite');
            var $err = this.$gate.find('.sib-options-error');
            if (this.$gate.length) {
                if (!$err.length) {
                    $err = $('<p class="sib-options-error" role="alert"></p>');
                    this.$gate.find('.sib-options-loading').after($err);
                }
                $err.text(msg);
            } else if (window.SibookingCalendar && window.SibookingCalendar.tell) {
                window.SibookingCalendar.tell(msg);
            }
        }

        /** No combination: no total for one (the quote would price the composite on its own). */
        forgetQuote() {
            var cal = window.SibookingCalendar;
            if (!cal) return;
            cal._priceKey = '';
            if (typeof cal.showCardTotal === 'function') cal.showCardTotal(null);
            if (typeof cal.hideQuote === 'function') cal.hideQuote();
        }

        /**
         * The quantity box's limit: the most combinations the parts allow, on the picked dates
         * when there are some. A typed number above it is brought down, with a note.
         *
         * @param {boolean} typed the shopper changed the number (only then is a correction said)
         */
        cap(typed) {
            if (this._capping) return; // the box's own change event, from the correction below
            var $q = this.source.$quantity();
            var R = rules();
            if (!$q || !$q.length || !R || $q.attr('type') === 'hidden') return;
            if ($q.attr('data-sib-max') === undefined) $q.attr('data-sib-max', $q.attr('max') || '');
            var own = parseInt($q.attr('data-sib-max'), 10);
            var d = SibookingSelection.data();
            var cal = window.SibookingCalendar;
            var start = this.state === 'ready' && cal && typeof cal.startDate === 'function' ? cal.startDate() : null;
            var end = start && typeof cal.endDate === 'function' ? cal.endDate() : null;
            var limit = this.state === 'ready' && d ? R.unitsCap(d, start ? start.format(R.DAY) : '', end ? end.format(R.DAY) : '') : null;
            if (limit !== null && !isNaN(own) && own > 0) limit = Math.min(limit, own);
            if (limit === null || limit < 1) {
                // nothing to count (yet): the box's own limit
                if (isNaN(own) || own <= 0) { $q.removeAttr('max'); } else { $q.attr('max', own); }
                return;
            }
            $q.attr('max', limit);
            var n = parseInt($q.val(), 10);
            if (!isNaN(n) && n > limit) {
                var said = start
                    /* translators: %d: how many of the composite or bundle can be rented */
                    ? i18n.sprintf(i18n._n('Only %d can be rented with these choices on your dates.', 'Only %d can be rented with these choices on your dates.', limit, 'sales-igniter-rentals-bookings-lite'), limit)
                    /* translators: %d: how many of the composite or bundle can be rented */
                    : i18n.sprintf(i18n._n('Only %d can be rented with these choices.', 'Only %d can be rented with these choices.', limit, 'sales-igniter-rentals-bookings-lite'), limit);
                this._capSaid = said;
                this._capTo = limit;
                this._capping = true;
                try {
                    $q.val(limit).trigger('change'); // the calendar and the composite / bundle follow the number
                } finally {
                    this._capping = false;
                }
                if (cal && typeof cal.say === 'function') cal.say(said); // after the calendar's own handler, which clears its line
            } else if (typed === true && this._capSaid && n !== this._capTo && cal && typeof cal.say === 'function' && cal.$root && cal.$root.find('.sib-note').text() === this._capSaid) {
                // the shopper chose another number that fits: the correction is no longer news
                // (the box's change event on leaving it, still at the corrected number, keeps it)
                cal.say('');
                this._capSaid = '';
                this._capTo = null;
            }
        }
    }

    window.SibookingSelection = SibookingSelection;

})(jQuery, window);
