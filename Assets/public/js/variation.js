/**
 * A variable rental's calendar is the chosen variation's: each variation has its own stock
 * and bookings. The calendar template sits in a box (Includes\Calendar::open_options_gate())
 * whose data-sib-gate says what shows:
 *
 *   choose   no variation chosen: "First choose product options to load the booking
 *            calendar", and no calendar (until 1.0.13 the product's own calendar showed
 *            here, with none of the variation's bookings)
 *   loading  the chosen variation's availability is on its way
 *   ready    the calendar, with that variation's booked days and prices
 *   error    it could not be loaded: the calendar's note says so
 *
 * Choosing a variation (WooCommerce sets input.variation_id) loads its calendar data;
 * choosing another loads again; clearing the choice (WooCommerce empties the input) brings
 * the message back. Picked dates stay when the next variation is free on them, otherwise
 * they are cleared and the note says why. Works with any swatches plugin that drives
 * WooCommerce's own variation form.
 *
 * Public: window.SibookingVariation (.updateInventory(), .state).
 */
;( function ( $, window, document, undefined ) {

    var i18n = (window.wp && window.wp.i18n) ? window.wp.i18n : { __: function (s) { return s; }, _n: function (s, p, n) { return n === 1 ? s : p; }, sprintf: function (s) { return s; } };
    var __ = i18n.__;

    class SibookingVariation {

        constructor() {
            // only a variable rental's box: a composite's or bundle's (data-sib-for composite /
            // bundle) is sibooking-selection.js's, and a variable component inside it must not
            // drive it
            this.$gate = $('.sib-options-gate[data-sib-for="variation"]').first();
            this.state = this.$gate.attr('data-sib-gate') || '';
            this.loading = null; // the request in flight
            this.loadedFor = ''; // the variation whose data window.sibooking.data holds
            this.init();
        }

        $input() {
            var $form = this.$gate.closest('form.variations_form');
            return ($form.length ? $form : $('form.variations_form').first()).find('input[name="variation_id"], input.variation_id').first();
        }

        init = () => {
            var self = this;
            // only a variable rental's page has the box; a bundle or composite rental with a
            // variable item keeps the calendar its own script loads for the whole selection
            if (!this.$gate.length) return;
            // WooCommerce empties the input on every attribute change and sets it again when
            // the choice matches a variation; both arrive as a change event
            $(document).on('change', 'input.variation_id, input[name="variation_id"]', function () {
                var $form = $(this).closest('form');
                if ($form.length && !$form.find(self.$gate).length) return; // another product's form
                self.chosen(String($(this).val() || ''));
            });
            // a variation chosen before this ran (the form's default attributes)
            var now = String(this.$input().val() || '');
            if (now) this.chosen(now);
        }

        /** The gate's state (choose, loading, ready, error); the CSS shows what fits it. */
        setState(state) {
            this.state = state;
            if (this.$gate.length) this.$gate.attr('data-sib-gate', state);
            $(document.body).trigger('sibooking_variation_state', [state]);
        }

        chosen(id) {
            if (!id || id === '0') {
                this.abort();
                this.loadedFor = '';
                this.forgetQuote();
                this.setState('choose');
                return;
            }
            this.updateInventory();
        }

        abort() {
            if (this.loading && this.loading.abort) this.loading.abort();
            this.loading = null;
        }

        /** No variation: no total for one (the price quote would otherwise price the product itself). */
        forgetQuote() {
            var cal = window.SibookingCalendar;
            if (!cal) return;
            cal._priceKey = '';
            if (typeof cal.showCardTotal === 'function') cal.showCardTotal(null);
            if (typeof cal.hideQuote === 'function') cal.hideQuote();
        }

        updateInventory = () => {
            var self = this;
            if (!window.sibooking || !window.sibooking.data || !window.sibooking.data.ajaxurl) {
                return; // no calendar on this page
            }
            var id = String(this.$input().val() || '');
            if (!id) { this.chosen(''); return; }
            this.abort();
            this.setState('loading');
            var dataSend = { action: 'sibooking_calendar', variationid: id };
            // the calendar's nonce (review Q10); a page a cache kept too long renews it once
            var send = function (retry) {
                dataSend.nonce = window.sibooking.data.nonce;
                var req = $.ajax({ url: window.sibooking.data.ajaxurl, type: 'POST', data: dataSend });
                self.loading = req;
                req.done(function (response) {
                    if (self.loading !== req) return; // a newer choice replaced it
                    self.loading = null;
                    if (!response || !response.success || !response.data) { self.failed(); return; }
                    window.sibooking.data = response.data;
                    self.loadedFor = id;
                    self.applied();
                }).fail(function (xhr) {
                    if (self.loading !== req || (xhr && xhr.statusText === 'abort')) return;
                    self.loading = null;
                    if (retry && window.sibAjax && window.sibAjax.isNonceFailure(xhr)) {
                        window.sibAjax.renewNonce().then(function () { send(false); }, function () { self.failed(); });
                        return;
                    }
                    self.failed();
                });
            };
            send(true);
        }

        /** The variation's data is in place: the calendar redraws with it (once it has built itself). */
        applied() {
            this.setState('ready');
            var cal = window.SibookingCalendar;
            if (!cal || typeof cal.updateDisabledDatesAll !== 'function') {
                return; // the calendar builds itself on window load, from this data
            }
            if (typeof cal.say === 'function') cal.say('');
            var start = typeof cal.startDate === 'function' ? cal.startDate() : null;
            var end = typeof cal.endDate === 'function' ? cal.endDate() : null;
            cal.updateDisabledDatesAll();
            if (start && typeof cal.rangeStillFree === 'function' && !cal.rangeStillFree(start, end || start)) {
                // the dates picked for the last option are booked for this one
                cal.clearStartEndDate();
                cal.say(__('This option is not available on your dates. Please pick your dates again.', 'sales-igniter-rentals-bookings-lite'));
                return;
            }
            cal._priceKey = ''; // the quote is this variation's now
            cal.onCloseEnd();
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
                // FE-02: in the calendar's own note line, not a window.alert()
                window.SibookingCalendar.tell(msg);
            }
        }
    }

    if ( typeof wc_add_to_cart_variation_params !== 'undefined' ) {
        $(function () { window.SibookingVariation = new SibookingVariation(); });
    }

} )( jQuery, window, document );
