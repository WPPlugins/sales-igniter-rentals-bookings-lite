/**
 * Sales Igniter Bookings -- the date picker: a guided panel (start date, start
 * time, end date, end time) opened from a "Select your dates" field. Runs on
 * stock flatpickr 4.6.13 and the rules engine in sibookingCalendarRules.js.
 *
 * Public surface, which variation.js, composite.js and bundle.js call into:
 *   window.SibookingCalendar  .siflatpickrstart / .siflatpickrend (flatpickr instances)
 *                             .updateDisabledDatesAll() .onCloseEnd() .clearStartEndDate()
 *                             .isdatepicker() .setInitialDates() .widgetUpdate()
 *   window.SibookingTimepicker .timepickerfrom / .timepickerto (jQuery, hidden inputs)
 *                             .setInitialTimes() .updateFromDisabledTimes() .updateToDisabledTimes()
 *
 * Extending it: a script that loads before the window's load event may push a
 * function onto `window.sibookingCalendarExtensions`. Each one receives a kit --
 * { Calendar, TimeSlots, R, i18n, __, esc, data, ui, lowStock, onward, bidiLtr,
 * STEP_LABELS, ICON_CAL, ICON_CLOCK } -- and may return a subclass of
 * kit.Calendar, which is then the class the page is built with (and the next
 * extension's kit.Calendar). quoteFields() is what a subclass adds to the price
 * request; showNotes() prints the answer's notes under the price (notesBox()).
 *
 * Form contract (unchanged, read by Includes/DatesCart.php):
 *   sibooking-from / sibooking-to            'YYYY-MM-DD'
 *   sibooking-from-time / sibooking-to-time  'HH:mm' (time-of-day products only)
 *
 * How "through" closed days work here: both calendars are single-date
 * pickers. The end calendar gets its own range highlight (onDayCreate), so a
 * closed day between start and end is simply not clickable while the rental
 * still runs across it -- no library patch needed. Fully booked days cap the
 * end calendar via maxDate, so those cannot be crossed.
 */
(function ($) {
    'use strict';

    /* ------------------------------------------------------------ onward arrow */
    /**
     * The arrow between a start date and an end date means "onward", not
     * "rightwards", so it has to point the other way when the page reads right
     * to left. U+2192 is NOT a bidi-mirrored character: the bidi algorithm puts
     * it in the right place in the line and still draws it pointing right, so
     * nothing fixes this for us.
     *
     * Read from the computed style rather than the dir attribute, so a theme
     * that sets `direction` in CSS alone is still honoured. Resolved once --
     * the document direction does not change within a page view.
     */
    var _rtl = null;
    function isRtl() {
        if (_rtl === null) {
            var dir = 'ltr';
            try {
                dir = window.getComputedStyle(document.body || document.documentElement).direction;
            } catch (e) { /* no layout yet: fall through to ltr */ }
            _rtl = dir === 'rtl';
        }
        return _rtl;
    }

    function onward() {
        return isRtl() ? '←' : '→';
    }

    /**
     * Isolate a left-to-right run -- a clock time, a date, a range -- so the bidi
     * algorithm cannot reorder its parts against the Arabic around it.
     *
     * "9:30 am" is a run of European digits followed by a Latin word. On a
     * right-to-left page rule N1 gives the space between them the paragraph
     * direction and the two are laid out in the other order, so the slot reads
     * "am 9:30". Same mechanism that turns "73 / 270" into "270 / 73", and it was
     * live on the customer-facing time picker.
     *
     * U+2066 LEFT-TO-RIGHT ISOLATE / U+2069 POP DIRECTIONAL ISOLATE are ordinary
     * characters, so this survives both `.text()` and HTML-escaping, and the same
     * helper works wherever the label ends up. Nesting is legal, which is what
     * lets a range isolate a pair of already-isolated times.
     *
     * **Returns the string untouched on a left-to-right page**, and it is only
     * ever applied to DISPLAY text -- `setTime()` writes the raw HH:mm to the
     * posted input, so no submitted value can pick these up.
     */
    function bidiLtr(s) {
        s = String(s == null ? '' : s);
        return (s === '' || !isRtl()) ? s : '⁦' + s + '⁩';
    }

    // the pricing card's "Rates" toggle: Assets/public/js/sibooking-pricing-card.js (it also
    // runs where only loop cards are, on the shop and category pages)

    $(window).on('load', function () {

        if (typeof sibooking === 'undefined' || !sibooking.data || typeof flatpickr === 'undefined') return;

        var R = window.SibookingCalendarRules;
        var i18n = (window.wp && window.wp.i18n) ? window.wp.i18n : {
            __: function (s) { return s; },
            _n: function (s, p, n) { return n === 1 ? s : p; },
            sprintf: function (fmt) {
                var args = [].slice.call(arguments, 1), i = 0;
                return String(fmt).replace(/%(?:(\d+)\$)?[sd]/g, function (_, idx) {
                    var v = idx ? args[parseInt(idx, 10) - 1] : args[i++];
                    return v === undefined || v === null ? '' : String(v);
                });
            }
        };
        var __ = i18n.__;

        /** Human-readable, singularized/pluralized length ("1 day", "2 days", "1 hour", "1.5 hours"). */
        function formatLength(len, nightly) {
            if (!R.hasLength(len)) return '';
            var q = parseFloat(len.quantity);
            if (isNaN(q) || q <= 0) return '';
            var qStr = String(len.quantity);
            var isInt = Math.abs(q - Math.round(q)) < 1e-9;
            var n = isInt ? Math.round(q) : 2;
            switch (String(len.type || '').toLowerCase()) {
                case 'minutes': case 'min': case 'mins':
                    /* translators: %s: number of minutes */
                    return i18n.sprintf(i18n._n('%s minute', '%s minutes', n, 'sales-igniter-rentals-bookings-lite'), qStr);
                case 'hours': case 'h':
                    /* translators: %s: number of hours */
                    return i18n.sprintf(i18n._n('%s hour', '%s hours', n, 'sales-igniter-rentals-bookings-lite'), qStr);
                case 'days': case 'd':
                    if (nightly) {
                        /* translators: %s: number of nights */
                        return i18n.sprintf(i18n._n('%s night', '%s nights', n, 'sales-igniter-rentals-bookings-lite'), qStr);
                    }
                    /* translators: %s: number of days */
                    return i18n.sprintf(i18n._n('%s day', '%s days', n, 'sales-igniter-rentals-bookings-lite'), qStr);
                case 'weeks': case 'w':
                    /* translators: %s: number of weeks */
                    return i18n.sprintf(i18n._n('%s week', '%s weeks', n, 'sales-igniter-rentals-bookings-lite'), qStr);
                case 'months': case 'm':
                    /* translators: %s: number of months */
                    return i18n.sprintf(i18n._n('%s month', '%s months', n, 'sales-igniter-rentals-bookings-lite'), qStr);
                case 'years': case 'y':
                    /* translators: %s: number of years */
                    return i18n.sprintf(i18n._n('%s year', '%s years', n, 'sales-igniter-rentals-bookings-lite'), qStr);
            }
            return qStr + (len.type ? ' ' + len.type : '');
        }

        // step labels: editable in Settings -> Calendar Styler (translated by WPML / Polylang server-side)
        var STEP_LABELS = $.extend({
            start: __('Start Date', 'sales-igniter-rentals-bookings-lite'),
            starttime: __('Start Time', 'sales-igniter-rentals-bookings-lite'),
            end: __('End Date', 'sales-igniter-rentals-bookings-lite'),
            endtime: __('End Time', 'sales-igniter-rentals-bookings-lite')
        }, (sibooking.data.ui && sibooking.data.ui.labels) || {});

        var ICON_CAL = '<svg class="sib-ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"></rect><path d="M3 10h18M8 3v4M16 3v4"></path></svg>';
        var ICON_CLOCK = '<svg class="sib-ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>';
        var ICON_CHEVRON = '<svg class="sib-chevron" viewBox="0 0 16 16" aria-hidden="true"><path d="M6 3.5L10.5 8L6 12.5"></path></svg>';

        function data() { return window.sibooking.data; }
        function ui() { return data().ui || {}; }
        /** Units left at or below which the "N left" badge turns amber (Calendar Styler, default 2). */
        function lowStock() { var n = parseInt(ui().lowStock, 10); return n > 0 ? n : 2; }
        function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
        /**
         * The dates the visitor's cart holds this picker on (Model\\SameDates), or null. Staff on
         * the order screen are never held: their own cart has nothing to do with the order.
         */
        function cartDates() {
            return data().sameDates && !document.body.classList.contains('wp-admin') ? data().sameDates : null;
        }
        /** The dates the picker opens on: the cart's while it holds them, else the remembered ones. */
        function openingDates() {
            var d = data(), held = cartDates();
            return held ? { from: held.from, to: held.to } : { from: d.sessionFromDate, to: d.sessionToDate };
        }

        /* ================================================================ times */

        /**
         * Time slot grid. Writes the chosen time into the hidden
         * #timepicker / #timepicker2 inputs as 'HH:mm'.
         */
        class SibookingTimeSlots {

            constructor(calendar) {
                this.calendar = calendar;
                this.timepickerfrom = $('#timepicker');
                this.timepickerto = $('#timepicker2');
                this.side = 'from';
                this.$grid = $('.sib-cal .sib-slots');
                this.$head = $('.sib-cal .sib-pane--time .sib-pane-head');
                this.onChange = null;
            }

            enabled() {
                return this.timepickerfrom.length > 0;
            }

            /** 'HH:mm' or '' */
            getTime(side) {
                var $i = side === 'to' ? this.timepickerto : this.timepickerfrom;
                return $i.length ? ($i.val() || '') : '';
            }

            setTime(side, hhmm, silent) {
                var $i = side === 'to' ? this.timepickerto : this.timepickerfrom;
                if (!$i.length) return;
                $i.val(hhmm || '');
                this.calendar.updateVisibleTime(side);
                if (!silent) $i.trigger('change');
            }

            dayFor(side) {
                var fp = side === 'to' ? this.calendar.siflatpickrend : this.calendar.siflatpickrstart;
                if (!fp || !fp.selectedDates.length) return null;
                return moment(fp.selectedDates[0]);
            }

            /** The chosen moment of one side, 'YYYY-MM-DD HH:mm', or null while its day or time is missing. */
            momentFor(side) {
                var day = this.dayFor(side), t = this.getTime(side);
                return day && t ? day.format(R.DAY) + ' ' + t : null;
            }

            /**
             * The slot grid of one side (R.slotsFor()): the reservations, widened by the new
             * rental's own turnover exactly as add-to-cart widens it, given the other end
             * when it is already chosen. When the end follows the start by a fixed length
             * (the calendar's fixedSpan(): an add-on's fixed rental lengths), each start is
             * checked with the whole rental instead (Lite 1.0.22).
             */
            availability(side) {
                var day = this.dayFor(side);
                if (!day) return [];
                var span = side === 'from' && typeof this.calendar.fixedSpan === 'function' ? this.calendar.fixedSpan() : null;
                return R.slotsFor(data(), day, this.calendar.inputQuantity, side, {
                    pickup: side === 'to' ? this.momentFor('from') : null,
                    ret: side === 'from' && !span ? this.momentFor('to') : null,
                    length: span
                });
            }

            /** Old API: recompute what is blocked for the chosen start / end day. */
            updateFromDisabledTimes() { this.ensureValid('from'); if (this.side === 'from') this.render('from'); }
            updateToDisabledTimes() { this.ensureValid('to'); if (this.side === 'to') this.render('to'); }

            /** Drop a chosen time that has become unavailable (quantity or date changed). */
            ensureValid(side) {
                var t = this.getTime(side);
                if (!t) return;
                var av = this.availability(side);
                if (!av.length) return;
                var ok = av.some(function (s) { return s.time === t && !s.disabled; });
                if (!ok) this.setTime(side, '', true);
            }

            groupOf(hhmm) {
                var h = parseInt(hhmm.split(':')[0], 10);
                if (h < 12) return __('Morning', 'sales-igniter-rentals-bookings-lite');
                if (h < 17) return __('Afternoon', 'sales-igniter-rentals-bookings-lite');
                return __('Evening', 'sales-igniter-rentals-bookings-lite');
            }

            /**
             * A clock time for display. Isolated, because "9:30 am" is a digit run
             * and a Latin word and a right-to-left page swaps them into "am 9:30".
             * This is the single source of every time the customer sees -- the slot
             * buttons, the trigger, the summary bar and the confirmation row -- so
             * isolating here fixes all of them and cannot be forgotten at a call site.
             */
            label(hhmm) {
                var fmt = data().inputTimeFormat || 'HH:mm';
                return bidiLtr(moment(hhmm, 'HH:mm').format(fmt));
            }

            /** Crisp duration text for a Quick Duration Chip ("1 hr", "2 hrs", "90 min", "1.5 hrs"). */
            formatChipDuration(mins) {
                if (mins < 60) {
                    /* translators: %d: number of minutes, e.g. 45 */
                    return i18n.sprintf(__('%d min', 'sales-igniter-rentals-bookings-lite'), mins);
                }
                if (mins % 60 === 0) {
                    var h = mins / 60;
                    return h === 1
                        ? __('1 hr', 'sales-igniter-rentals-bookings-lite')
                        /* translators: %d: whole number of hours, e.g. 2 */
                        : i18n.sprintf(__('%d hrs', 'sales-igniter-rentals-bookings-lite'), h);
                }
                var dec = Math.round((mins / 60) * 10) / 10;
                /* translators: %s: decimal number of hours, e.g. 1.5 */
                return i18n.sprintf(__('%s hrs', 'sales-igniter-rentals-bookings-lite'), String(dec));
            }

            render(side) {
                this.side = side;
                var day = this.dayFor(side);
                var $g = this.$grid;
                $g.empty();
                var $head = this.$head;
                var d = data();
                if (!day) {
                    $head.html('<span class="sib-h">' + esc(side === 'to' ? STEP_LABELS.endtime : STEP_LABELS.starttime) + '</span>');
                    $g.append('<div class="sib-placeholder">' + esc(__('Pick a date first', 'sales-igniter-rentals-bookings-lite')) + '</div>');
                    return;
                }
                var dayLabel = day.format(d.inputDateFormatMoment || 'ddd D MMM');
                $head.html('<span class="sib-h">' + esc((side === 'to' ? STEP_LABELS.endtime : STEP_LABELS.starttime) + ' · ' + dayLabel) + '</span>' +
                    // "Open 8:00 am – 11:00 pm" is a RANGE, and isolating each time
                    // separately is not enough: that fixes each clock and still lets
                    // the pair swap around the dash, so the shop reads as opening at
                    // 11pm and closing at 8am. The isolate has to span both times and
                    // the dash between them, so it is opened on the first argument and
                    // closed on the second -- which leaves the translated format string
                    // untouched, and so costs no locale a re-translation. (The inner
                    // isolates label() adds are nested inside it, which is legal.)
                    '<span class="sib-hours">' + esc(i18n.sprintf(
                        __('Open %1$s – %2$s', 'sales-igniter-rentals-bookings-lite'),
                        (isRtl() ? '⁦' : '') + this.label(d.storeopen),
                        this.label(d.storeclose) + (isRtl() ? '⁩' : '')
                    )) + '</span>');
                var av = this.availability(side);
                var current = this.getTime(side);
                var suggested = (side === 'to' && !current) ? this.getTime('from') : null;
                var self = this;

                // Same-day return bar (Version A) and Quick Duration Chips (Version B)
                var start = this.calendar.startDate();
                var isSameDayReturn = side === 'to' && start && day.isSame(start, 'day') && this.calendar.isSameDayEligible();
                if (isSameDayReturn) {
                    var shortDay = bidiLtr(day.format('ddd D MMM'));
                    /* translators: %s: short date such as Sat 20 Dec */
                    var returningHtml = esc(i18n.sprintf(__('Returning %s', 'sales-igniter-rentals-bookings-lite'), '__SIB_DAY__'))
                        .replace('__SIB_DAY__', '<strong>' + esc(shortDay) + '</strong>');
                    var diffBtn = this.calendar.canPickDifferentDay()
                        ? '<button type="button" class="sib-sameday-diff"><span dir="auto">' + esc(__('Different day', 'sales-igniter-rentals-bookings-lite')) + '</span>' + ICON_CHEVRON + '</button>'
                        : '';
                    $g.append('<div class="sib-sameday-bar"><span class="sib-sameday-label">' + ICON_CAL + '<span dir="auto">' + returningHtml + '</span></span>' + diffBtn + '</div>');

                    var flow = (ui().sameDayFlow || 'auto');
                    if (flow === 'auto' && ui().durationChips !== false && typeof R.computeDurationChips === 'function') {
                        var chips = R.computeDurationChips(av, d.durationTiers, d.storeopen, d.storeclose, d.maxLength, this.getTime('from'));
                        if (chips.length >= 2) {
                            var $wrap = $('<div class="sib-duration-wrap"><span class="sib-h">' + esc(__('Quick duration', 'sales-igniter-rentals-bookings-lite')) + '</span></div>');
                            var $strip = $('<div class="sib-duration-chips" role="group" aria-label="' + esc(__('Rental length', 'sales-igniter-rentals-bookings-lite')) + '"></div>');
                            chips.forEach(function (chip) {
                                var isSel = chip.endTime === current;
                                var cls = 'sib-chip' + (isSel ? ' is-sel' : '')
                                    + (chip.kind === 'until_close' ? ' is-close' : '')
                                    + (chip.kind === 'longest_available' ? ' is-longest' : '');
                                var mainText, subText;
                                if (chip.kind === 'until_close') {
                                    mainText = __('Until close', 'sales-igniter-rentals-bookings-lite');
                                    subText = self.label(chip.endTime);
                                } else if (chip.kind === 'longest_available') {
                                    /* translators: %s: return clock time, e.g. 2:30 pm */
                                    mainText = i18n.sprintf(__('Until %s', 'sales-igniter-rentals-bookings-lite'), self.label(chip.endTime));
                                    subText = __('longest available', 'sales-igniter-rentals-bookings-lite');
                                } else {
                                    mainText = self.formatChipDuration(chip.minutes);
                                    /* translators: %s: return clock time, e.g. 12:00 pm */
                                    subText = i18n.sprintf(__('until %s', 'sales-igniter-rentals-bookings-lite'), self.label(chip.endTime));
                                }
                                var $chip = $('<button type="button" class="' + cls + '" data-end-time="' + esc(chip.endTime) + '" data-chip-kind="' + esc(chip.kind) + '" aria-pressed="' + (isSel ? 'true' : 'false') + '">'
                                    + '<span class="sib-chip-head"><span class="sib-chip-main" dir="auto">' + esc(mainText) + '</span><span class="sib-chip-price" dir="ltr" aria-hidden="true"></span></span>'
                                    + '<span class="sib-chip-sub" dir="auto">' + esc(subText) + '</span>'
                                    + '</button>');
                                $strip.append($chip);
                            });
                            $wrap.append($strip);
                            $g.append($wrap);
                        }
                    }
                }

                var dayKey = day.format(R.DAY);
                var earlyTime = (side !== 'to' && R.earliestPickupTime) ? R.earliestPickupTime(d, dayKey) : null;
                var hasTurnover = (parseInt(d.turnoverBeforeMinutes, 10) || 0) > 0 || (parseInt(d.turnoverAfterMinutes, 10) || 0) > 0;
                var minLenLabel = formatLength(d.minLength, !!d.nightly);
                var maxLenLabel = formatLength(d.maxLength, !!d.nightly);
                var disabledReasons = {};
                var groups = {};
                var order = [];
                av.forEach(function (s) {
                    var g = this.groupOf(s.time);
                    if (!groups[g]) { groups[g] = []; order.push(g); }
                    groups[g].push(s);
                }.bind(this));
                order.forEach(function (g) {
                    var $group = $('<div class="sib-slot-group"><span class="sib-h">' + esc(g) + '</span></div>');
                    var $row = $('<div class="sib-slot-row"></div>');
                    groups[g].forEach(function (s) {
                        var cls = 'sib-slot';
                        if (s.disabled) {
                            cls += ' is-off is-' + s.reason;
                            if (s.reason) disabledReasons[s.reason] = true;
                        }
                        if (s.time === current) cls += ' is-sel';
                        if (!s.disabled && s.time === suggested) cls += ' is-suggested';
                        var $b = $('<button type="button" class="' + cls + '"></button>').text(self.label(s.time)).attr('data-time', s.time);
                        if (s.disabled) $b.attr('disabled', 'disabled').attr('aria-disabled', 'true');
                        if (s.reason === 'before-pickup') {
                            $b.append('<span class="sib-slot-sub">' + esc(__('before pick-up', 'sales-igniter-rentals-bookings-lite')) + '</span>');
                            $b.attr('title', __('Before your pick-up time', 'sales-igniter-rentals-bookings-lite'));
                        } else if (s.reason === 'after-return') {
                            $b.attr('title', __('After your return time', 'sales-igniter-rentals-bookings-lite'));
                        } else if (s.reason === 'too-early') {
                            $b.attr('title', earlyTime
                                /* translators: %s: earliest pick-up time, e.g. 12:00 pm */
                                ? i18n.sprintf(__('Too early — earliest pick-up is %s', 'sales-igniter-rentals-bookings-lite'), self.label(earlyTime))
                                : __('Too early to book', 'sales-igniter-rentals-bookings-lite'));
                        } else if (s.reason === 'too-short') {
                            $b.attr('title', minLenLabel
                                /* translators: %s: minimum rental length, e.g. 2 hours */
                                ? i18n.sprintf(__('Shorter than the minimum rental length (%s)', 'sales-igniter-rentals-bookings-lite'), minLenLabel)
                                : __('Shorter than the minimum rental length', 'sales-igniter-rentals-bookings-lite'));
                        } else if (s.reason === 'too-long') {
                            // free at that time, but the rental from it runs into a booking (a fixed length) or exceeds maxLength
                            $b.attr('title', side === 'to'
                                ? (maxLenLabel
                                    /* translators: %s: maximum rental length, e.g. 4 hours */
                                    ? i18n.sprintf(__('Longer than the maximum rental length (%s)', 'sales-igniter-rentals-bookings-lite'), maxLenLabel)
                                    : __('Longer than the maximum rental length', 'sales-igniter-rentals-bookings-lite'))
                                : __('The rental from this time runs into a booking', 'sales-igniter-rentals-bookings-lite'));
                        } else if (s.reason === 'booked') {
                            $b.attr('title', hasTurnover
                                ? __('Booked or inside the turnover buffer', 'sales-igniter-rentals-bookings-lite')
                                : __('Booked', 'sales-igniter-rentals-bookings-lite'));
                        } else if (s.reason === 'outside') {
                            $b.attr('title', __('Outside available hours', 'sales-igniter-rentals-bookings-lite'));
                        }
                        if (!s.disabled && s.time === suggested) $b.append('<span class="sib-slot-sub">' + esc(__('same as pick-up', 'sales-igniter-rentals-bookings-lite')) + '</span>');
                        $row.append($b);
                    });
                    $group.append($row);
                    $g.append($group);
                });
                if (!av.some(function (s) { return !s.disabled; })) {
                    $g.append('<div class="sib-placeholder">' + esc(__('No times left on this day', 'sales-igniter-rentals-bookings-lite')) + '</div>');
                }
                var slotHint = this.hintForSlots(disabledReasons, side, earlyTime, hasTurnover, minLenLabel, maxLenLabel);
                if (slotHint) {
                    $g.append('<div class="sib-hint">' + esc(slotHint) + '</div>');
                }
                $g.off('click.sib').on('click.sib', '.sib-slot:not([disabled])', function () {
                    var t = $(this).attr('data-time');
                    $g.find('.sib-slot').removeClass('is-sel');
                    $(this).addClass('is-sel');
                    $g.find('.sib-chip').each(function () {
                        var on = $(this).attr('data-end-time') === t;
                        $(this).toggleClass('is-sel', on).attr('aria-pressed', on ? 'true' : 'false');
                        if (!on) $(this).removeClass('has-price').find('.sib-chip-price').empty();
                    });
                    self.setTime(self.side, t);
                    if (self.onChange) self.onChange(self.side, t);
                }).on('click.sib', '.sib-chip', function () {
                    var t = $(this).attr('data-end-time');
                    // Immediate pressed state so Popup's 350ms auto-close feels deliberate
                    $g.find('.sib-chip').removeClass('is-sel has-price').attr('aria-pressed', 'false').find('.sib-chip-price').empty();
                    $(this).addClass('is-sel').attr('aria-pressed', 'true');
                    $g.find('.sib-slot').removeClass('is-sel').filter('[data-time="' + t + '"]').addClass('is-sel');
                    self.setTime(self.side, t);
                    if (self.onChange) self.onChange(self.side, t);
                }).on('click.sib', '.sib-sameday-diff', function (e) {
                    e.preventDefault();
                    self.calendar.openReturnDate();
                });
                if (isSameDayReturn) {
                    this.calendar.updateChipPrice(this.calendar.currentQuote());
                }
            }

            /** Accurate hint explaining only the reasons that actually disabled time slots on this pane. */
            hintForSlots(reasons, side, earlyTime, hasTurnover, minLenLabel, maxLenLabel) {
                var parts = [];
                if (reasons['too-early']) {
                    parts.push(earlyTime
                        /* translators: %s: earliest pick-up time, e.g. 12:00 pm */
                        ? i18n.sprintf(__('before the earliest pick-up (%s)', 'sales-igniter-rentals-bookings-lite'), this.label(earlyTime))
                        : __('too early to book', 'sales-igniter-rentals-bookings-lite'));
                }
                if (reasons['too-short']) {
                    parts.push(minLenLabel
                        /* translators: %s: minimum rental length, e.g. 2 hours */
                        ? i18n.sprintf(__('under the %s minimum', 'sales-igniter-rentals-bookings-lite'), minLenLabel)
                        : __('under the minimum length', 'sales-igniter-rentals-bookings-lite'));
                }
                if (reasons['too-long']) {
                    if (side === 'to') {
                        parts.push(maxLenLabel
                            /* translators: %s: maximum rental length, e.g. 4 hours */
                            ? i18n.sprintf(__('over the %s maximum', 'sales-igniter-rentals-bookings-lite'), maxLenLabel)
                            : __('over the maximum length', 'sales-igniter-rentals-bookings-lite'));
                    } else {
                        parts.push(__('would overlap a later booking', 'sales-igniter-rentals-bookings-lite'));
                    }
                }
                if (reasons.booked) {
                    parts.push(hasTurnover
                        ? __('booked (including turnover buffer)', 'sales-igniter-rentals-bookings-lite')
                        : __('booked', 'sales-igniter-rentals-bookings-lite'));
                }
                if (reasons.outside) {
                    parts.push(__('outside available hours', 'sales-igniter-rentals-bookings-lite'));
                }
                if (reasons['after-return']) {
                    parts.push(__('after your return time', 'sales-igniter-rentals-bookings-lite'));
                }
                if (!parts.length) return '';
                if (parts.length === 1) {
                    /* translators: %s: reason time slots are unavailable */
                    return i18n.sprintf(__('Greyed times are %s.', 'sales-igniter-rentals-bookings-lite'), parts[0]);
                }
                if (parts.length === 2) {
                    /* translators: 1: first reason, 2: second reason */
                    return i18n.sprintf(__('Greyed times are %1$s or %2$s.', 'sales-igniter-rentals-bookings-lite'), parts[0], parts[1]);
                }
                /* translators: 1: comma-separated reasons, 2: final reason */
                return i18n.sprintf(__('Greyed times are %1$s, or %2$s.', 'sales-igniter-rentals-bookings-lite'), parts.slice(0, -1).join(', '), parts[parts.length - 1]);
            }

            /** Old API: restore times from the global (session) dates. */
            setInitialTimes() {
                var d = data();
                if (!this.enabled()) return;
                var opening = openingDates();
                if (opening.from && opening.to) {
                    // a time inside the store's hours is kept; dates searched without times pick
                    // up and return at the opening time, the length a search card priced (W01)
                    var t = R.initialTimes(opening.from, opening.to, d.storeopen, d.storeclose);
                    this.setTime('from', t.from, true);
                    this.setTime('to', t.to, true);
                }
            }

            withinStoreHours(m) {
                var d = data();
                var mins = m.hours() * 60 + m.minutes();
                return mins >= R.toMinutes(d.storeopen) && mins <= R.toMinutes(d.storeclose);
            }
        }

        /* ============================================================= calendar */

        class SibookingCalendarUi {

            constructor() {
                this.$root = $('.sib-cal');
                this.sibookingDateContainer = $('.sibooking-datecontainer');
                this.inputQuantity = R.normalizeQuantity($('input[name="quantity"]').val());
                this.lists = { booked: [], both: [], start: [], end: [] };
                this.steps = [];
                this.stepIndex = 0;
                this.hoverEnd = null;
                this.endAutoSameDay = false;
                this._autoSameDayJumped = false;
            }

            /* ---- public API ---------------------------------------------- */

            get calendarType() { return data().calendarType; }
            get dateFormat() { return data().inputDateFormat; }
            get dateFormatMoment() { return data().inputDateFormatMoment; }
            get timeFormat() { return data().inputTimeFormat; }

            isdatepicker() {
                return $('#flatpickr').length > 0 || $('#flatpickr2').length > 0;
            }

            /* ---- boot ------------------------------------------------------ */

            init() {
                if (!this.isdatepicker() || !this.$root.length) return;
                this.times = new SibookingTimeSlots(this);
                this.times.onChange = this.onTimePicked.bind(this);
                this.buildSteps();
                this.updateDisabledDatesAll();
                this.loadCalendar();
                this.addEventHandlers();
                this.render();
                this.goTo(0);
            }

            $summary() { return this.$root.find('.sib-summary').first(); }

            /** The steps of this calendar, in order (R.buildSteps()). */
            stepsFor() {
                return R.buildSteps(this.calendarType);
            }

            buildSteps() {
                var useTimes = this.times && this.times.enabled();
                this.steps = this.stepsFor().filter(function (s) {
                    return useTimes || (s !== 'starttime' && s !== 'endtime');
                });
                this.$root.toggleClass('has-time', this.steps.indexOf('starttime') !== -1);
            }

            startDate() {
                return this.siflatpickrstart && this.siflatpickrstart.selectedDates.length ? moment(this.siflatpickrstart.selectedDates[0]) : null;
            }
            endDate() {
                return this.siflatpickrend && this.siflatpickrend.selectedDates.length ? moment(this.siflatpickrend.selectedDates[0]) : null;
            }

            /**
             * The options both flatpickr calendars share: single-date calendars drawn into
             * the panel's .sib-cal-mount.
             */
            calendarOptions() {
                return {
                    disableMobile: true,
                    mode: 'single',
                    dateFormat: 'Y-m-d',
                    allowInput: false,
                    monthSelectorType: 'static',
                    showMonths: 1,
                    // month / weekday names and the first weekday come from WordPress
                    // (CalendarStyle::getPickerLocale), so the grid follows the site language
                    locale: $.extend({ firstDayOfWeek: parseInt(ui().firstDay || 0, 10) }, ui().locale || {}),
                    inline: true,
                    appendTo: this.$root.find('.sib-cal-mount')[0]
                };
            }

            loadCalendar() {
                var self = this;
                var common = this.calendarOptions();
                this.siflatpickrstart = flatpickr('#flatpickr', $.extend({}, common, {
                    onDayCreate: this.onDayCreate.bind(this, 'start'),
                    onOpen: this.onStartOpen.bind(this),
                    onChange: this.onChangeStart.bind(this),
                    minDate: data().minDate,
                    maxDate: this.getMaxDate()
                }));
                this.siflatpickrend = flatpickr('#flatpickr2', $.extend({}, common, {
                    // An end date set programmatically (setDate()) is kept even when it is
                    // beyond maxDate or on a disabled day; without this flatpickr drops it
                    // silently, sibooking-to stays empty and add-to-cart is rejected
                    // without a message.
                    allowInvalidPreload: true,
                    onDayCreate: this.onDayCreate.bind(this, 'end'),
                    onOpen: this.onOpenEnd.bind(this),
                    onChange: this.onChangeEnd.bind(this),
                    onClose: this.onCloseEnd.bind(this)
                }));
                this.siflatpickrstart.calendarContainer.classList.add('sib-fp', 'sib-fp--start');
                this.siflatpickrend.calendarContainer.classList.add('sib-fp', 'sib-fp--end');
                this.keyboardDays(this.siflatpickrstart);
                this.keyboardDays(this.siflatpickrend);
                this.leaveForm();
                // for add-ons that dress the calendars (data-sib-day-state, see onDayCreate)
                $(document).trigger('sibooking:calendars', [this.siflatpickrstart, this.siflatpickrend]);
                // A hovered day previews the range on the end calendar. This must
                // repaint the existing day elements in place -- calling redraw()
                // here replaces the element under the pointer between mousedown
                // and mouseup, so a real click never fires (scripted .click()
                // still works, which is how it slipped through the first probe).
                $(this.siflatpickrend.calendarContainer).on('mouseover', '.flatpickr-day', function () {
                    if (this.classList.contains('flatpickr-disabled')) {
                        if (self.hoverEnd) { self.hoverEnd = null; self.paintRange(); }
                        return;
                    }
                    if (self.hoverEnd && self.hoverEnd.getTime() === this.dateObj.getTime()) return;
                    self.hoverEnd = this.dateObj; self.paintRange();
                }).on('mouseleave', function () { self.hoverEnd = null; self.paintRange(); });
                this.applyDisable();
            }

            /**
             * W-02: a calendar without a mouse. One day per calendar is in the tab order (a
             * roving tabindex: the focused day, else the picked one, else today, else the
             * month's first free day); from it flatpickr's own keys work (the arrows move a
             * day or a week, across months, Enter picks, Ctrl + arrow changes the month), and
             * the month arrows are buttons.
             */
            keyboardDays(fp) {
                var self = this;
                $(fp.calendarContainer).on('focusin', '.flatpickr-day', function () { self.rove(fp, this); });
                // flatpickr picks on its calendar's keydown and moves the focus to its own input
                // before the pick reaches goTo(): remember (capturing, so before flatpickr) that
                // the keyboard picked
                fp.calendarContainer.addEventListener('keydown', function (e) {
                    if (e.key !== 'Enter' || !e.target.classList || !e.target.classList.contains('flatpickr-day')) return;
                    self._kbPick = true;
                    setTimeout(function () { self._kbPick = false; }, 0);
                }, true);
                $(fp.calendarContainer).find('.flatpickr-prev-month, .flatpickr-next-month').each(function () {
                    var prev = $(this).hasClass('flatpickr-prev-month');
                    $(this).attr({ role: 'button', tabindex: '0', 'aria-label': prev ? __('Previous month', 'sales-igniter-rentals-bookings-lite') : __('Next month', 'sales-igniter-rentals-bookings-lite') });
                }).on('keydown', function (e) {
                    if (e.key !== 'Enter' && e.key !== ' ') return;
                    e.preventDefault();
                    fp.changeMonth($(this).hasClass('flatpickr-prev-month') ? -1 : 1);
                });
                this.rove(fp);
            }

            /** flatpickr (re)drew a calendar's days (onDayCreate, one call per day): rove once, after the batch. */
            queueRove(fp) {
                var self = this;
                if (!fp || fp._sibRove) return;
                fp._sibRove = setTimeout(function () { fp._sibRove = 0; self.rove(fp); }, 0);
            }

            /** Make `day` (or the best day: see keyboardDays()) the one day of the calendar Tab stops on. */
            rove(fp, day) {
                if (!fp || !fp.daysContainer) return;
                var days = [].slice.call(fp.daysContainer.querySelectorAll('.flatpickr-day'));
                if (!days.length) return;
                var inMonth = function (el) { return !el.classList.contains('prevMonthDay') && !el.classList.contains('nextMonthDay'); };
                var free = function (el) { return inMonth(el) && !el.classList.contains('flatpickr-disabled'); };
                var first = function (test) { return days.filter(test)[0]; };
                var active = document.activeElement;
                var pick = day || (active && days.indexOf(active) !== -1 ? active : null)
                    || first(function (el) { return el.classList.contains('selected') && inMonth(el); })
                    || first(function (el) { return el.classList.contains('today') && free(el); })
                    || first(free) || first(inMonth);
                days.forEach(function (el) {
                    if (el === pick) el.tabIndex = 0;
                    else if (el.classList.contains('flatpickr-disabled')) el.removeAttribute('tabindex');
                    else el.tabIndex = -1;
                });
            }

            /**
             * A day was picked with Enter, or the focus is on a time of this calendar and was put
             * there from the keyboard (`:focus-visible`): a mouse pick moves nothing, nor scrolls
             * the page.
             */
            keyboardPick() {
                if (this._kbPick) return true;
                var el = document.activeElement;
                if (!el || !this.$root[0].contains(el) || !$(el).is('.flatpickr-day, .sib-slot, .sib-chip, .sib-sameday-diff, .sib-sameday-shortcut')) return false;
                try {
                    return el.matches(':focus-visible');
                } catch (e) {
                    return true;
                }
            }

            /** The keyboard goes to the shown calendar's tab-order day (the popup opened, the start was picked). */
            focusDay() {
                var fp = [this.siflatpickrend, this.siflatpickrstart].filter(function (f) { return f && $(f.calendarContainer).is(':visible'); })[0];
                if (!fp) return;
                this.rove(fp);
                var el = fp.daysContainer && fp.daysContainer.querySelector('.flatpickr-day[tabindex="0"]');
                if (el) el.focus();
            }

            addEventHandlers() {
                var self = this;
                $('input[name="quantity"]').on('change', function () {
                    // A change that does not change anything is ignored: typing a quantity and
                    // then clicking a day fires the browser's own change on blur (same value as
                    // the one already applied); resetting here would redraw the calendar between
                    // that click's mousedown and mouseup and swallow it -- the first day picked
                    // after a quantity change silently did nothing.
                    if (R.normalizeQuantity($(this).val()) === self.inputQuantity) return;
                    self.onQuantityChanged();
                });

                // a guest stepper changed the party (sibooking-guests.js): the price follows
                $(document).on('sib:guests:change', function (e, values, node) {
                    if (node && !$(node).closest('form').is(self.$root.closest('form'))) return;
                    self.refreshPrice();
                });

                // validation on reserve
                $('.single_add_to_cart_button').not('#sibookingpurchase').on('click', function (event) {
                    // the browser checks the form after this click: a calendar drawn again since
                    // the page loaded must not take part in that check either
                    self.leaveForm();
                    var missing = self.missingSelection();
                    if (missing) {
                        event.preventDefault();
                        self._missingSaid = missing;
                        self.tell(missing);
                    } else if (self._missingSaid) {
                        // the selection is complete now: the old reminder goes
                        if (self.$root.find('.sib-note').text() === self._missingSaid) self.say('');
                        self._missingSaid = '';
                    }
                });

                $('#sibookingpurchase').on('click', function () { $('input[name="isbookingpurchase"]').val(true); });

                this.watchHiddenInvalid();

                $('#siwidget-update').on('click', function (e) { e.preventDefault(); self.widgetUpdate(); });

                // one set of dates for the order: the line under the date field (renderCartDates())
                this.$root.on('click', '.sib-cart-dates-change', function () { self.changeAll(); });
                this.$root.on('click', '.sib-cart-dates-cancel', function () { self.cancelChangeAll(); });
                this.$root.on('click', '.sib-cart-dates-apply', function () { self.applyToAll(); });
                // a cached page learns the visitor's cart from sibooking-fresh.js
                $(document.body).on('sibooking_data_refreshed', function () { self.renderCartDates(); });

                // the guided panel opens from the "Select your dates" field
                if (this.$root.find('.sib-panel').length) {
                    this.$root.on('click', '.sib-trigger', function () { self.togglePanel(); });
                    this.$root.on('click', '.sib-panel-close, .sib-backdrop', function () { self.closePanel(); });
                    $(document).on('keydown.sibpanel', function (e) { if (e.key === 'Escape' && self.$root.hasClass('is-open')) self.closePanel(); });
                    // mousedown, not click: a slot button or calendar day is re-rendered
                    // by its own click handler, so by the time the click bubbles to the
                    // document the target is detached and no longer "inside" the panel
                    $(document).on('mousedown.sibpanel touchstart.sibpanel', function (e) {
                        if (self.$root.hasClass('is-open') && !$(e.target).closest('#sib-cal').length) self.closePanel();
                    });
                }

                // legend navigation
                this.$root.on('click keydown', '.sib-step[data-index]', function (e) {
                    if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
                    if ($(this).attr('aria-disabled') === 'true') return;
                    e.preventDefault();
                    var idx = parseInt($(this).attr('data-index'), 10);
                    if (isNaN(idx) || idx > self.furthestStep()) return;
                    self.changeStep(idx);
                    // W-02: chosen with the keyboard, the keyboard goes to that step's calendar or times
                    if (e.type === 'keydown') self.focusAfterStep(self.steps[idx]);
                });

                // "Return same day" shortcut above the Return Date grid
                this.$root.on('click', '.sib-sameday-shortcut', function (e) {
                    e.preventDefault();
                    self.pickSameDayReturn();
                });

                // "Start over" in the summary bar
                this.$root.on('click', '.sib-reset', function (e) { e.preventDefault(); self.clearStartEndDate(); });
            }

            /**
             * What is still missing before the rental can go in the cart, as the message
             * to show; '' when nothing is.
             */
            missingSelection() {
                if (this._changingAll) {
                    return __('Use these dates for all first, or choose Cancel.', 'sales-igniter-rentals-bookings-lite');
                }
                if (!this.startDate() || !this.endDate()) {
                    return __('Please first select your booking dates', 'sales-igniter-rentals-bookings-lite');
                }
                if (this.steps.indexOf('endtime') !== -1 && (!this.times.getTime('from') || !this.times.getTime('to'))) {
                    return __('Please select your pick-up and return times', 'sales-igniter-rentals-bookings-lite');
                }
                // a start time whose end follows it (an add-on's fixed length): the start time is the pick
                if (this.steps.indexOf('starttime') !== -1 && this.times && !this.times.getTime('from')) {
                    return __('Please select your pick-up time', 'sales-igniter-rentals-bookings-lite');
                }
                return '';
            }

            /**
             * The quantity (or, for seats, the party) changed. The dates stay while the
             * range still has that many units free; only when it does not are they
             * cleared, and the bar says why. Clearing on every change -- as before --
             * made each room or seat a customer added throw their dates away.
             */
            onQuantityChanged() {
                var start = this.startDate(), end = this.endDate();
                this.updateDisabledDatesAll();
                this.say('');
                if (!start) { this.render(); return; }
                if (this.rangeStillFree(start, end || start)) {
                    if (this.endAutoSameDay && !this.canReturnSameDay()) {
                        if (this.siflatpickrend) this.siflatpickrend.clear(false, false);
                        this.endAutoSameDay = false;
                        if (this.times) this.times.setTime('to', '', true);
                        this.updateInputValues();
                        this.paintRange();
                        this.render();
                        this.goTo(this.furthestStep());
                        return;
                    }
                    this.render();
                    var activeStep = this.steps[this.stepIndex];
                    if (this.times && this.times.enabled() && (activeStep === 'starttime' || activeStep === 'endtime')) {
                        this.times.render(activeStep === 'endtime' ? 'to' : 'from');
                    }
                    // the days still fit, but a time the new quantity does not was dropped
                    // (TimeSlots.ensureValid()): the flow goes back to that step, not "done"
                    if (this.stepIndex >= this.steps.length && !this.allDone()) this.goTo(this.furthestStep());
                    return;
                }
                this.clearStartEndDate();
                this.say(i18n.sprintf(i18n._n('There is not %d free on those dates. Please pick your dates again.', 'There are not %d free on those dates. Please pick your dates again.', this.inputQuantity, 'sales-igniter-rentals-bookings-lite'), this.inputQuantity));
            }

            /** No day of the range (its last day excepted -- a date rental hands back that morning) is fully booked for the quantity. */
            rangeStillFree(start, end) {
                var booked = {};
                (this.lists.booked || []).forEach(function (d) { booked[d] = true; });
                var cur = start.clone().startOf('day');
                var last = end.clone().startOf('day');
                if (booked[cur.format(R.DAY)]) return false;
                cur.add(1, 'd');
                while (cur.isBefore(last, 'day')) {
                    if (booked[cur.format(R.DAY)]) return false;
                    cur.add(1, 'd');
                }
                return true;
            }

            /**
             * flatpickr draws inputs of its own into each calendar: the year box (and a time
             * picker's hour and minute boxes). They have no name and are no fields of the cart
             * form, but the calendars sit inside it, so the browser checked them before sending
             * it. The year box carries the calendar's min and max years: an end set past the end
             * calendar's max (the end of a long fixed term, in a later year) left it showing a year above
             * its max, and with the box hidden the browser refused to send the form and could not
             * say why. A form attribute naming no form takes them out of the form and out of its
             * check; flatpickr still reads them as before.
             */
            leaveForm() {
                var $boxes = $([this.siflatpickrstart, this.siflatpickrend].filter(function (fp) { return fp && fp.calendarContainer; })
                    .map(function (fp) { return fp.calendarContainer; }));
                $boxes.add(this.$root.closest('form').find('.flatpickr-calendar'))
                    .find('input:not([name]), select:not([name])').attr('form', 'sib-calendar-controls');
            }

            /**
             * Another field of the form that the shopper cannot see is invalid (a hidden field an
             * add-on or the theme put there): the browser refuses to send the form and, with
             * nothing on screen to point at, says nothing. The shopper is told instead. The
             * browser checks the fields in order and shows its own message on the first one only,
             * so this speaks only when that first one is hidden.
             */
            watchHiddenInvalid() {
                var self = this;
                var form = this.$root.closest('form').get(0);
                if (!form || form._sibInvalidWatched) return;
                form._sibInvalidWatched = true;
                var checking = false;
                form.addEventListener('invalid', function (e) {
                    if (checking) return;
                    checking = true;
                    setTimeout(function () { checking = false; }, 0);
                    var el = e.target;
                    if (el.offsetWidth || el.offsetHeight || el.getClientRects().length) return;
                    self.tell(__('This could not be added to the cart: a field on this page that is not shown is not filled in correctly. Please reload the page and try again, or contact us if it keeps happening.', 'sales-igniter-rentals-bookings-lite'));
                }, true);
            }

            /** A short, polite line above the bar ("There are not 3 free on those dates..."). */
            say(text) {
                var $n = this.$root.find('.sib-note');
                if (!$n.length) {
                    if (!text) return;
                    $n = $('<p class="sib-note" aria-live="polite"></p>');
                    var $bar = this.$summary();
                    if ($bar.length) $bar.before($n); else this.$root.append($n);
                }
                $n.text(text || '').prop('hidden', !text);
            }

            /**
             * The same line, for something the shopper has to act on (FE-02: it used to be a
             * window.alert()): said, and scrolled into view so it is seen.
             */
            tell(text) {
                this.say(text);
                var n = this.$root.find('.sib-note').get(0);
                if (n && n.scrollIntoView) n.scrollIntoView({ block: 'nearest' });
            }

            /** "2 adults, 1 child", or '' when the product counts no guests. */
            guestsText() {
                var el = this.$root.closest('form').find('.sib-guests').get(0);
                return el && el.sibGuests ? el.sibGuests.summary() : '';
            }

            /** The party's form fields (sibooking-guests, -adults, ...) for the quote. */
            guestFields() {
                var out = {};
                this.$root.closest('form').find('.sib-guests-input[name], .sib-guests-total[name]').each(function () {
                    if (this.value !== '') out[this.name] = this.value;
                });
                return out;
            }

            /* ---- disabled dates ------------------------------------------- */

            /** Days that cannot start a rental on top of the booked and closed ones: none here. */
            blockedStarts() { return []; }

            /**
             * The length a start time runs for when the end follows the start ({quantity, type},
             * R.addLength()), or null: then the start grid checks each start with the whole rental
             * (TimeSlots.availability()). None here; an add-on's fixed rental lengths answer.
             */
            fixedSpan() { return null; }

            updateDisabledDatesAll() {
                this.inputQuantity = R.normalizeQuantity($('input[name="quantity"]').val());
                this.lists = R.disabledLists(data(), this.inputQuantity, this.startDate(), this.blockedStarts());
                this.applyDisable();
                if (this.times) { this.times.ensureValid('from'); this.times.ensureValid('to'); }
            }

            /**
             * Push the disable lists and bounds into flatpickr. One set() call per
             * calendar (flatpickr accepts an options object) so each redraws once,
             * not three times; a redraw runs onDayCreate for every visible day.
             */
            applyDisable() {
                var d = data();
                // closed-day lookups used by onDayCreate, rebuilt only when the data object (or an
                // extension's answer, R.extensionKey()) changes: the closed days as the rules'
                // extensions leave them, and their own days, whose reason is the day's title
                var closedKey = R.extensionKey ? R.extensionKey(d) : '';
                if (this._closedFor !== d || this._closedKey !== closedKey) {
                    this._closedFor = d;
                    this._closedKey = closedKey;
                    var parts = R.listParts ? R.listParts(d) : {
                        closed: d.disabled_dates || [], closedStart: d.disabled_dates_start || [], closedEnd: d.disabled_dates_end || [], start: [], end: []
                    };
                    this._closedStart = parts.closed.concat(parts.closedStart).concat(parts.start);
                    this._closedEnd = parts.closed.concat(parts.closedEnd).concat(parts.end);
                }
                var start = this.startDate();
                var max = this.getMaxDate();
                // held on the cart's dates, the other days cannot be picked
                var held = this.heldDates();
                var only = function (day) { return [function (date) { return moment(date).format(R.DAY) !== day; }]; };
                if (this.siflatpickrstart) {
                    this.siflatpickrstart.set({ disable: held ? this.lists.start.concat(only(held.fromDay)) : this.lists.start, maxDate: start ? null : max });
                }
                if (this.siflatpickrend) {
                    this.siflatpickrend.set({ disable: held ? this.lists.end.concat(only(held.toDay)) : this.lists.end, minDate: start ? start.format(R.DAY) : null, maxDate: max });
                }
            }

            updateDisabledDatesEnd() { this.updateDisabledDatesAll(); }

            getMaxDate() {
                // with the pick-up time chosen, a time-of-day rental ends before the next
                // reservation it would reach, its own turnover included (R.lastReturnDay())
                var pickupTime = this.times && this.times.enabled() ? this.times.getTime('from') : '';
                return R.maxDate(data(), this.startDate(), this.lists.booked, pickupTime, this.inputQuantity);
            }

            /** Old API name: max date for the end calendar. */
            getMinDateForEndDate() {
                return this.startDate() ? R.minEndDate(this.startDate(), data().minLength, !!data().nightly) : null;
            }

            /* ---- flatpickr hooks ------------------------------------------ */

            onDayCreate(which, dObj, dStr, fp, dayElem) {
                var d = data();
                var dayStr = moment(dayElem.dateObj).format(R.DAY);
                // a stay of nights (data.nightly): a day is only "fully booked" when the nights
                // on both sides of it are sold; a day someone checks out of can start a stay and
                // a day someone checks into can end one. The state is left on the element for
                // an add-on to draw (split cells) and to label.
                var dayState = null;
                if (d.nightly) {
                    dayState = R.dayState(d, this.inputQuantity, dayStr);
                    dayElem.setAttribute('data-sib-day-state', dayState);
                }
                var setReason = function (text) {
                    if (!text) return;
                    dayElem.title = text;
                    dayElem.setAttribute('data-sib-reason', text);
                };
                // booked vs closed styling
                var hit = R.disabledBy(dayStr, which === 'start' ? (this._closedStart || []) : (this._closedEnd || []));
                var closedTitle = function () {
                    dayElem.classList.add('sib-closed');
                    // admin "Reason" column, if filled in
                    var reasons = hit.map(function (r) { return r.reason; }).filter(function (x, i, a) { return x && a.indexOf(x) === i; });
                    // no reason given: the customer sees "Closed"
                    setReason(reasons.length ? reasons.join(' · ') : __('Closed', 'sales-igniter-rentals-bookings-lite'));
                };
                if (d.nightly ? (dayState === 'booked' || dayState === 'turnover') : this.lists.booked.indexOf(dayStr) !== -1) {
                    dayElem.classList.add('sib-booked');
                    if (hit.length) {
                        // a closed day keeps its own reason, booked or not (filming triage W25)
                        closedTitle();
                    } else if (!d.nightly && R.bufferDay(d, this.inputQuantity, dayStr)) {
                        // W-26: a day only a turnover buffer fills is not "fully booked": the unit
                        // is being got ready before a rental or turned round after one
                        dayElem.classList.add('sib-buffer-day');
                        setReason(__('Preparation day', 'sales-igniter-rentals-bookings-lite'));
                    } else {
                        setReason(__('Fully booked', 'sales-igniter-rentals-bookings-lite'));
                    }
                } else {
                    if (hit.length) {
                        closedTitle();
                    } else if (which === 'start' && (this.lists.noStart || []).indexOf(dayStr) !== -1) {
                        // free, but a rental from it would need its own preparation time where
                        // the next booking already is (W-26: it was grey with no word)
                        dayElem.classList.add('sib-no-start');
                        setReason(__('Too close to the next booking to start', 'sales-igniter-rentals-bookings-lite'));
                    } else if (dayElem.classList.contains('flatpickr-disabled')) {
                        setReason(this.disabledDayReason(which, dayStr));
                    }
                }
                // price per day badge
                if (ui().showPrices && d.dayPrices && d.dayPrices[dayStr] && !dayElem.classList.contains('flatpickr-disabled')) {
                    var price = document.createElement('span');
                    price.className = 'sib-price';
                    price.textContent = d.dayPrices[dayStr];
                    dayElem.appendChild(price);
                }
                // the months ahead of this one load before the visitor gets there (loadDayPrices())
                if (d.dayPricesWindow && ui().showPrices) this.queueDayPrices(fp);
                // units left badge
                if (ui().showUnitsLeft && !dayElem.classList.contains('flatpickr-disabled')) {
                    var left = R.unitsLeft(d, dayStr);
                    if (left !== null) {
                        var badge = document.createElement('span');
                        badge.className = 'sib-left' + (left <= lowStock() ? ' is-low' : '');
                        badge.textContent = i18n.sprintf(__('%d left', 'sales-igniter-rentals-bookings-lite'), left);
                        dayElem.appendChild(badge);
                    }
                }
                // range highlight (the end calendar also previews the hovered end)
                this.paintDay(dayElem, which === 'end');
                this.queueRove(fp);
                $(document).trigger('sibooking:daycreate', [dayElem, dayStr, which, dayState]);
            }

            /**
             * Plain-English tooltip for a disabled calendar day that is not directly booked,
             * closed, or a turnover-adjacent no-start day: minDate (lead time/padding),
             * maxFutureDaysDate (booking horizon), minLength, maxLength, or past the next booking.
             */
            disabledDayReason(which, dayStr) {
                var d = data();
                var fmt = this.dateFormatMoment || 'MMM D, YYYY';
                var horizonDay = d.maxFutureDaysDate ? String(d.maxFutureDaysDate).slice(0, 10) : '';
                if (which === 'start') {
                    var minDay = d.minDate ? String(d.minDate).slice(0, 10) : '';
                    if (minDay && dayStr < minDay) {
                        var minM = moment(minDay, R.DAY);
                        if (minM.isValid()) {
                            /* translators: %s: earliest start date */
                            return i18n.sprintf(__('Earliest available start is %s', 'sales-igniter-rentals-bookings-lite'), minM.format(fmt));
                        }
                    }
                    if (horizonDay && dayStr > horizonDay) {
                        var hStart = moment(horizonDay, R.DAY);
                        if (hStart.isValid()) {
                            /* translators: %s: latest bookable date */
                            return i18n.sprintf(__('Bookings are open through %s', 'sales-igniter-rentals-bookings-lite'), hStart.format(fmt));
                        }
                    }
                    return '';
                }
                var start = this.startDate();
                if (!start) {
                    if (horizonDay && dayStr > horizonDay) {
                        var hEnd = moment(horizonDay, R.DAY);
                        if (hEnd.isValid()) {
                            /* translators: %s: latest bookable date */
                            return i18n.sprintf(__('Bookings are open through %s', 'sales-igniter-rentals-bookings-lite'), hEnd.format(fmt));
                        }
                    }
                    return '';
                }
                var startDay = start.format(R.DAY);
                if (dayStr < startDay) {
                    return __('Before your pick-up date', 'sales-igniter-rentals-bookings-lite');
                }
                var nightly = !!d.nightly;
                // Upper caps on the end calendar (horizon, maxLength, booked), earliest first.
                // Hard external ceilings (horizon, next booking) take precedence over minLength
                // because extending further will never make days past them selectable.
                var caps = this.endCaps(start);
                var violated = caps.filter(function (c) { return c.day && dayStr > c.day; });
                violated.sort(function (a, b) { return a.day < b.day ? -1 : (a.day > b.day ? 1 : 0); });
                var capReason = function (win) {
                    if (win.kind === 'maxLength') {
                        var maxLen = formatLength(d.maxLength, nightly);
                        /* translators: %s: maximum rental length, e.g. "3 days" */
                        return i18n.sprintf(nightly ? __('Maximum stay is %s', 'sales-igniter-rentals-bookings-lite') : __('Maximum rental length is %s', 'sales-igniter-rentals-bookings-lite'), maxLen);
                    }
                    if (win.kind === 'horizon') {
                        var hm = moment(horizonDay, R.DAY);
                        /* translators: %s: latest bookable date */
                        return hm.isValid() ? i18n.sprintf(__('Bookings are open through %s', 'sales-igniter-rentals-bookings-lite'), hm.format(fmt)) : '';
                    }
                    return __('Unavailable past the next booking', 'sales-igniter-rentals-bookings-lite');
                };
                if (violated.length && violated[0].kind !== 'maxLength') {
                    return capReason(violated[0]);
                }
                if (nightly && dayStr === startDay && !R.hasLength(d.minLength)) {
                    return __('Choose at least 1 night', 'sales-igniter-rentals-bookings-lite');
                }
                if (R.hasLength(d.minLength)) {
                    var tooSoon = nightly
                        ? (dayStr >= startDay && dayStr < R.minEndDate(start, d.minLength, true))
                        : R.daysFromStartUntilMinDate(start, d.minLength).indexOf(dayStr) !== -1;
                    if (tooSoon) {
                        var minLen = formatLength(d.minLength, nightly);
                        /* translators: %s: minimum rental length, e.g. "2 days" */
                        return i18n.sprintf(nightly ? __('Minimum stay is %s', 'sales-igniter-rentals-bookings-lite') : __('Minimum rental length is %s', 'sales-igniter-rentals-bookings-lite'), minLen);
                    }
                }
                if (violated.length) {
                    return capReason(violated[0]);
                }
                return '';
            }

            /**
             * Upper-bound caps on the end calendar for a given start (horizon, maxLength, booked),
             * cached per (data, startDay, pickupTime, quantity, booked list) so onDayCreate stays O(1).
             */
            endCaps(start) {
                var d = data();
                var startDay = start.format(R.DAY);
                var pickupTime = this.times && this.times.enabled() ? this.times.getTime('from') : '';
                var booked = this.lists.booked || [];
                var key = startDay + '|' + pickupTime + '|' + this.inputQuantity + '|' + booked.length + '|' + (booked[0] || '') + '|' + (d.maxFutureDaysDate || '') + '|' + (d.maxLength ? d.maxLength.quantity + d.maxLength.type : '');
                if (this._endCapsCache && this._endCapsCache.d === d && this._endCapsCache.key === key) {
                    return this._endCapsCache.caps;
                }
                var caps = [];
                var horizonDay = d.maxFutureDaysDate ? String(d.maxFutureDaysDate).slice(0, 10) : '';
                if (horizonDay) caps.push({ kind: 'horizon', day: horizonDay });
                if (R.hasLength(d.maxLength)) {
                    var maxLenCap = R.maxDate($.extend({}, d, { maxFutureDaysDate: null, fullybooked_dates: [], inventoryArray: [] }), start, [], pickupTime, this.inputQuantity);
                    if (maxLenCap) caps.push({ kind: 'maxLength', day: maxLenCap });
                }
                var bookedCap = R.maxDate($.extend({}, d, { maxFutureDaysDate: null, maxLength: '' }), start, booked, pickupTime, this.inputQuantity);
                if (bookedCap) caps.push({ kind: 'booked', day: bookedCap });
                this._endCapsCache = { d: d, key: key, caps: caps };
                return caps;
            }

            /** flatpickr drew a month: load the day prices it and the two after it need (loadDayPrices()), once per batch. */
            queueDayPrices(fp) {
                var self = this;
                if (!fp || fp._sibPrices) return;
                fp._sibPrices = setTimeout(function () { fp._sibPrices = 0; self.loadDayPrices(fp); }, 0);
            }

            /**
             * Day prices on demand (Ajax\\Calendar::forPage()): the product page prints the prices of
             * the months the picker opens on (sibooking.data.dayPricesWindow), and the month on show
             * and the two after it are loaded from sibooking_day_prices before the visitor gets
             * there, so a month change never shows a month without its prices. A failed load is
             * asked again once after a pause (not when it was over the rate limit); if that fails
             * too, those days show no price -- never an error -- as a
             * day the page has no price for always did -- the picker, the total and add to cart
             * work as before, and the next month change asks again (three failures and it stops).
             * A payload without a window (a variation's) carries the whole year, and so do day
             * prices swapped in under the page's window by a later build (a refresh that keeps the
             * whole year's): neither loads anything.
             */
            loadDayPrices(fp) {
                var self = this, d = data(), w = d.dayPricesWindow;
                if (!w || !ui().showPrices || !d.ajaxurl || !d.productid || !fp) return;
                var st = this._dayPrices;
                if (!st || st.window !== w) {
                    // a payload with a window of its own: nothing loaded yet
                    if (!d.dayPrices || Array.isArray(d.dayPrices)) d.dayPrices = {};
                    st = this._dayPrices = { prices: d.dayPrices, window: w, loaded: [], failures: 0, done: false };
                } else if (st.prices !== d.dayPrices) {
                    // the window stayed but the day prices were swapped for another build's: not the page's months
                    st.done = true;
                }
                if (st.done || st.failures >= 3) return;
                var month = moment([fp.currentYear, fp.currentMonth, 1]);
                var gap = R.dayPricesToLoad(st.window, st.loaded, month.format(R.DAY), 2);
                if (!gap) return;
                st.loaded.push([gap.from, gap.to]); // asked for: not asked again while it is on its way
                var send = { action: 'sibooking_day_prices', productid: d.productid, from: gap.from, to: gap.to };
                var tries = 0;
                var failed = function (xhr) {
                    if (self._dayPrices !== st || st.done) return;
                    // over the rate limit (429): asking again at once would be refused too
                    if (tries < 2 && !(xhr && xhr.status === 429)) { setTimeout(ask, 1500); return; }
                    st.failures++;
                    st.loaded = st.loaded.filter(function (r) { return r[0] !== gap.from || r[1] !== gap.to; });
                };
                var ask = function () {
                    tries++;
                    $.ajax({ url: d.ajaxurl, type: 'GET', cache: false, dataType: 'json', data: send }).done(function (r) {
                        if (self._dayPrices !== st || st.done) return; // another payload arrived meanwhile
                        if (!r || !r.success || !r.data) { failed(); return; }
                        $.extend(st.prices, r.data.dayPrices || {});
                        self.paintDayPrices(gap.from, gap.to);
                    }).fail(failed);
                };
                // the month on show at once, the months ahead of it once the page has settled
                if (gap.from <= month.clone().endOf('month').format(R.DAY)) ask(); else setTimeout(ask, 300);
            }

            /** The loaded day prices onto the days already drawn (onDayCreate() draws the others). */
            paintDayPrices(from, to) {
                var prices = data().dayPrices || {};
                [this.siflatpickrstart, this.siflatpickrend].forEach(function (fp) {
                    if (!fp || !fp.daysContainer) return;
                    $(fp.daysContainer).find('.flatpickr-day').each(function () {
                        if (!this.dateObj || this.classList.contains('flatpickr-disabled') || this.querySelector('.sib-price')) return;
                        var dayStr = moment(this.dateObj).format(R.DAY);
                        if (dayStr < from || dayStr > to || !prices[dayStr]) return;
                        var price = document.createElement('span');
                        price.className = 'sib-price';
                        price.textContent = prices[dayStr];
                        var left = this.querySelector('.sib-left');
                        if (left) this.insertBefore(price, left); else this.appendChild(price);
                    });
                });
            }

            /** Range classes for one day element: start .. selected end (or, on the end calendar, the hovered end). */
            paintDay(dayElem, withHover) {
                var start = this.startDate();
                var end = this.endDate() || (withHover && this.hoverEnd ? moment(this.hoverEnd) : null);
                dayElem.classList.remove('sib-range-start', 'sib-inrange', 'sib-range-end');
                if (!start) return;
                var cur = moment(dayElem.dateObj);
                if (cur.isSame(start, 'day')) dayElem.classList.add('sib-range-start');
                if (end && end.isAfter(start, 'day') && cur.isAfter(start, 'day') && cur.isBefore(end, 'day')) dayElem.classList.add('sib-inrange');
                if (end && cur.isSame(end, 'day') && !cur.isSame(start, 'day')) dayElem.classList.add('sib-range-end');
            }

            /** Repaint every day of both calendars in place (no redraw). */
            paintRange() {
                var self = this;
                [[this.siflatpickrend, true], [this.siflatpickrstart, false]].forEach(function (pair) {
                    var fp = pair[0];
                    if (!fp || !fp.days) return;
                    var days = fp.days.querySelectorAll('.flatpickr-day');
                    for (var i = 0; i < days.length; i++) self.paintDay(days[i], pair[1]);
                });
            }

            onStartOpen() { this.updateDisabledDatesAll(); }

            onChangeStart() {
                this.say('');
                this.endAutoSameDay = false;
                var start = this.startDate();
                var startKey = start ? start.format(R.DAY) : '';
                if (startKey && this._lastStart && startKey !== this._lastStart) {
                    // a new pick-up date: the return date and both times no longer apply
                    if (this.siflatpickrend) this.siflatpickrend.clear();
                    if (this.times) { this.times.setTime('from', '', true); this.times.setTime('to', '', true); }
                    this.hoverEnd = null;
                }
                this._lastStart = startKey;
                this.updateDisabledDatesAll();
                if (this.startDate()) {
                    // an end before the new start, or now beyond the cap, is dropped
                    var end = this.endDate();
                    var max = this.getMaxDate();
                    if (end && (end.isBefore(this.startDate(), 'day') || (max && end.isAfter(moment(max, R.DAY), 'day')))) {
                        this.siflatpickrend.clear();
                    }
                }
                this.times && this.times.updateFromDisabledTimes();
                this.completeStep('start');
            }

            onOpenEnd() {
                if (!this.startDate()) { this.siflatpickrend.close(); return; }
                this.applyDisable();
                this.siflatpickrend.jumpToDate(this.startDate().toDate());
            }

            onChangeEnd() {
                this.endAutoSameDay = false;
                this.updateInputValues();
                this.paintRange();
                this.times && this.times.updateToDisabledTimes();
                this.completeStep('end');
            }

            onCloseEnd() { this.updateInputValues(); this.render(); }

            updateInputValues() {
                var $hidden = $('#flatpickr2');
                var end = this.endDate();
                $hidden.val(end ? end.format(R.DAY) : '');
                if (this.siflatpickrend && this.siflatpickrend.altInput) {
                    this.siflatpickrend.altInput.value = end ? this.siflatpickrend.formatDate(end.toDate(), this.dateFormat) : '';
                }
            }

            clearStartEndDate() {
                this._lastStart = '';
                this.endAutoSameDay = false;
                this._autoSameDayJumped = false;
                if (this.siflatpickrstart) this.siflatpickrstart.clear();
                if (this.siflatpickrend) this.siflatpickrend.clear();
                if (this.times) { this.times.setTime('from', '', true); this.times.setTime('to', '', true); }
                this.hoverEnd = null;
                this.render();
                this.goTo(0);
            }

            /* ---- session / global widget ---------------------------------- */

            setInitialDates() {
                var d = data(), opening = openingDates(), held = this.heldDates();
                if (!opening.from || !opening.to || opening.from === 'Invalid Date' || opening.to === 'Invalid Date') return;
                var from = moment(opening.from), to = moment(opening.to);
                if (!from.isValid() || !to.isValid()) return;
                // a remembered date that is now in the past (or before the padding) is stale:
                // pre-filling it showed a start date the customer never chose
                if (d.minDate && from.isBefore(moment(d.minDate), 'day')) {
                    if (held) this.say(this.notOnCartDates(held));
                    return;
                }
                this.siflatpickrstart.setDate(from.format(R.DAY), false);
                var fits = !!this.startDate() && this.startDate().isSame(from, 'day');
                if (fits) {
                    this.updateDisabledDatesAll();
                    this.siflatpickrend.setDate(to.format(R.DAY), false);
                    fits = !!this.endDate() && this.endDate().isSame(to, 'day') && this.rangeStillFree(from, to)
                        && !(d.dated && R.dateRentalRefused(d, this.inputQuantity, from.format(R.DAY), to.format(R.DAY)));
                }
                if (!fits) {
                    // filming triage W30: the searched dates do not fit this product (a day of them
                    // is booked, closed, or outside this product's limits). flatpickr refuses a disabled
                    // start, so the end and the times went in without it; now none of them do, and the
                    // shopper is told why.
                    var mismatch = held ? '' : this.rememberedMismatchReason(from, to);
                    this.clearStartEndDate();
                    var fp = this.siflatpickrstart, fmt = this.dateFormat;
                    var fStr = fp.formatDate(from.toDate(), fmt), tStr = fp.formatDate(to.toDate(), fmt);
                    this.say(held ? this.notOnCartDates(held) : (mismatch
                        /* translators: 1: first day searched, 2: last day searched, 3: specific reason the dates do not fit */
                        ? i18n.sprintf(__('Not available on your dates, %1$s to %2$s — %3$s. Please choose other dates.', 'sales-igniter-rentals-bookings-lite'), fStr, tStr, mismatch)
                        /* translators: 1: the first day searched, 2: the last day searched */
                        : i18n.sprintf(__('Not available on your dates, %1$s to %2$s. Please choose other dates.', 'sales-igniter-rentals-bookings-lite'), fStr, tStr)));
                    this.siflatpickrstart.jumpToDate(from.toDate());
                    return;
                }
                this.updateInputValues();
                if (this.times) this.times.setInitialTimes();
                this.afterInitialDates(from, to);
                this._lastStart = from.format(R.DAY);
                this.endAutoSameDay = false;
                // Validate remembered timed range against this product's minLength / maxLength
                // (e.g. a remembered 4-hour kayak range opening on a 1-day-minimum campervan
                // must never land in a broken "done" state that add-to-cart will reject).
                if (d.timed && this.times && this.times.enabled() && !(typeof this.isFixed === 'function' && this.isFixed())) {
                    var initFromT = this.times.getTime('from'), initToT = this.times.getTime('to');
                    var tooShort = R.meetsMinLength && !R.meetsMinLength(from, initFromT, to, initToT, d.minLength);
                    var tooLong = R.withinMaxLength && !R.withinMaxLength(from, initFromT, to, initToT, d.maxLength);
                    if (tooShort || tooLong) {
                        if (held) {
                            this.clearStartEndDate();
                            this.say(this.notOnCartDates(held));
                            this.siflatpickrstart.jumpToDate(from.toDate());
                            return;
                        }
                        if (this.siflatpickrend) this.siflatpickrend.clear(false, false);
                        this.times.setTime('from', '', true);
                        this.times.setTime('to', '', true);
                        this.updateInputValues();
                        this._rememberedKey = '';
                        this.siflatpickrstart.jumpToDate(from.toDate());
                        this.render();
                        this.goTo(this.furthestStep());
                        this.paintRange();
                        this.say(tooShort
                            /* translators: %s: minimum rental length, e.g. "1 day" or "2 hours" */
                            ? i18n.sprintf(__('Your previous times were shorter than this product\'s minimum length (%s). Please choose new times.', 'sales-igniter-rentals-bookings-lite'), formatLength(d.minLength, !!d.nightly))
                            /* translators: %s: maximum rental length, e.g. "4 hours" or "3 days" */
                            : i18n.sprintf(__('Your previous times were longer than this product\'s maximum length (%s). Please choose new times.', 'sales-igniter-rentals-bookings-lite'), formatLength(d.maxLength, !!d.nightly)));
                        return;
                    }
                    var hadFromT = this.times.getTime('from'), hadToT = this.times.getTime('to');
                    this.times.ensureValid('from');
                    this.times.ensureValid('to');
                    if (!held && ((hadFromT && !this.times.getTime('from')) || (hadToT && !this.times.getTime('to')))) {
                        this.say(__('Your previous times are not available on this product. Please choose new times.', 'sales-igniter-rentals-bookings-lite'));
                    }
                }
                // the session already holds this range: do not post it straight back
                this._rememberedKey = this.startDate() && this.endDate()
                    ? this.startDate().format(R.DAY) + ' ' + (this.times ? (this.times.getTime('from') || '') : '') + '|' + this.endDate().format(R.DAY) + ' ' + (this.times ? (this.times.getTime('to') || '') : '')
                    : '';
                this.siflatpickrstart.jumpToDate(from.toDate());
                this.siflatpickrend.jumpToDate(from.toDate());
                this.render();
                this.goTo(this.allDone() ? this.steps.length : this.furthestStep());
                this.paintRange();
            }

            /** Remembered dates were just put in place (setInitialDates()): nothing more to do here. */
            afterInitialDates(from, to) {}

            /** Specific plain-English reason why remembered [from, to] did not fit this product. */
            rememberedMismatchReason(from, to) {
                var d = data(), fromDay = from.format(R.DAY), toDay = to.format(R.DAY);
                var fmt = this.dateFormatMoment || 'MMM D, YYYY';
                var horizonDay = d.maxFutureDaysDate ? String(d.maxFutureDaysDate).slice(0, 10) : '';
                if (horizonDay && (fromDay > horizonDay || toDay > horizonDay)) {
                    var hm = moment(horizonDay, R.DAY);
                    /* translators: %s: latest bookable date */
                    return hm.isValid() ? i18n.sprintf(__('bookings are open through %s', 'sales-igniter-rentals-bookings-lite'), hm.format(fmt)) : '';
                }
                var closedStart = R.disabledBy(fromDay, this._closedStart || []);
                var closedEnd = R.disabledBy(toDay, this._closedEnd || []);
                var closedHits = closedStart.concat(closedEnd);
                if (closedHits.length) {
                    var reasons = closedHits.map(function (r) { return r && r.reason; }).filter(function (x, i, a) { return x && a.indexOf(x) === i; });
                    if (reasons.length) {
                        /* translators: %s: closed-day reason, e.g. "Public holiday" */
                        return i18n.sprintf(__('closed (%s)', 'sales-igniter-rentals-bookings-lite'), reasons.join(' · '));
                    }
                    return closedStart.length && !closedEnd.length
                        ? __('pick-up date is closed', 'sales-igniter-rentals-bookings-lite')
                        : (!closedStart.length && closedEnd.length
                            ? __('return date is closed', 'sales-igniter-rentals-bookings-lite')
                            : __('closed on those dates', 'sales-igniter-rentals-bookings-lite'));
                }
                var nightly = !!d.nightly;
                if (nightly && toDay <= fromDay) {
                    return __('choose at least 1 night', 'sales-igniter-rentals-bookings-lite');
                }
                if (R.hasLength(d.minLength)) {
                    var tooShort = nightly
                        ? (toDay < R.minEndDate(from, d.minLength, true))
                        : R.daysFromStartUntilMinDate(from, d.minLength).indexOf(toDay) !== -1;
                    if (tooShort) {
                        /* translators: %s: minimum rental length */
                        return i18n.sprintf(nightly ? __('minimum stay is %s', 'sales-igniter-rentals-bookings-lite') : __('minimum rental length is %s', 'sales-igniter-rentals-bookings-lite'), formatLength(d.minLength, nightly));
                    }
                }
                if (R.hasLength(d.maxLength)) {
                    var maxLenDay = R.addLength(from.clone().startOf('day'), d.maxLength).format(R.DAY);
                    if (toDay > maxLenDay) {
                        /* translators: %s: maximum rental length */
                        return i18n.sprintf(nightly ? __('maximum stay is %s', 'sales-igniter-rentals-bookings-lite') : __('maximum rental length is %s', 'sales-igniter-rentals-bookings-lite'), formatLength(d.maxLength, nightly));
                    }
                }
                if ((this.lists.noStart || []).indexOf(fromDay) !== -1 || (d.dated && R.dateRentalRefused(d, this.inputQuantity, fromDay, toDay) && this.lists.booked.indexOf(fromDay) === -1 && this.lists.booked.indexOf(toDay) === -1)) {
                    return __('too close to another booking for preparation time', 'sales-igniter-rentals-bookings-lite');
                }
                if (!this.rangeStillFree(from, to) || this.lists.booked.indexOf(fromDay) !== -1 || this.lists.booked.indexOf(toDay) !== -1) {
                    return __('fully booked', 'sales-igniter-rentals-bookings-lite');
                }
                return '';
            }

            widgetUpdate() {
                if (!this.startDate() || !this.endDate()) { this.tell(__('Please first select your booking dates', 'sales-igniter-rentals-bookings-lite')); return; }
                var self = this;
                var $cal = $('#sibooking-calendar');
                $cal.LoadingOverlay && $cal.LoadingOverlay('show');
                var send = {
                    fromDate: this.startDate().format(R.DAY),
                    toDate: this.endDate().format(R.DAY),
                    fromTime: this.times ? this.times.getTime('from') : '',
                    toTime: this.times ? this.times.getTime('to') : '',
                    action: 'sibooking_calendar_global',
                    // the shopper's own choice: kept even when the store does not remember dates
                    // between products (Model\RememberDates)
                    scope: 'widget',
                    nonce: data().nonce
                };
                // JS-01: a failure used to leave the loading overlay up for good and say nothing
                var done = function () { $cal.LoadingOverlay && $cal.LoadingOverlay('hide'); self.tell(__('Booking dates updated', 'sales-igniter-rentals-bookings-lite')); };
                var failed = function (xhr) {
                    if (xhr && xhr.statusText === 'abort') return; // replaced by a newer update
                    $cal.LoadingOverlay && $cal.LoadingOverlay('hide');
                    self.tell(__('Your dates could not be saved. Check your connection and try again.', 'sales-igniter-rentals-bookings-lite'));
                };
                if ($.ajaxq && $.ajaxq.isRunning('sibookingGlobalCalendar')) $.ajaxq.abort('sibookingGlobalCalendar');
                this.postDates(send, 'sibookingGlobalCalendar').done(done).fail(failed);
            }

            /**
             * POST the dates to sibooking_calendar_global with the calendar's nonce. A page a
             * cache kept longer than a nonce lives (12-24 hours) is refused (HTTP 403): the
             * nonce is renewed once (sibAjax.renewNonce(), sibooking-fresh.js) and the dates
             * sent again (1.0.13; until then the widget said they could not be saved and a
             * product page silently forgot them).
             *
             * @return {jQuery.Promise}
             */
            postDates(send, queue) {
                var url = data().ajaxurl;
                var post = function () {
                    send.nonce = data().nonce;
                    return queue && $.ajaxq ? $.ajaxq(queue, { url: url, type: 'POST', data: send }) : $.post(url, send);
                };
                var out = $.Deferred();
                post().done(out.resolve).fail(function (xhr) {
                    if (xhr && xhr.statusText !== 'abort' && window.sibAjax && window.sibAjax.isNonceFailure(xhr)) {
                        window.sibAjax.renewNonce().then(function () { post().done(out.resolve).fail(out.reject); }, function () { out.reject(xhr); });
                        return;
                    }
                    out.reject(xhr);
                });
                return out.promise();
            }

            /* ---- guided flow ---------------------------------------------- */

            /** Index of the furthest step the customer may jump to (completed + the next one). */
            furthestStep() {
                var i = 0;
                for (; i < this.steps.length; i++) if (!this.isStepDone(this.steps[i])) break;
                return Math.min(i, this.steps.length - 1);
            }

            isStepDone(step) {
                switch (step) {
                    case 'start': return !!this.startDate();
                    case 'starttime': return !!(this.times && this.times.getTime('from'));
                    case 'end': return !!this.endDate();
                    case 'endtime': return !!(this.times && this.times.getTime('to'));
                }
                return false;
            }

            allDone() {
                var self = this;
                return this.steps.every(function (s) { return self.isStepDone(s); });
            }

            stepValue(step) {
                var fmt = 'ddd D MMM';
                switch (step) {
                    case 'start': return this.startDate() ? this.startDate().format(fmt) : '';
                    case 'end':
                        if (this.endDate() && this.startDate() && this.endDate().isSame(this.startDate(), 'day') && this.endAutoSameDay && this.isSameDayEligible()) {
                            return __('Same day', 'sales-igniter-rentals-bookings-lite');
                        }
                        return this.endDate() ? this.endDate().format(fmt) : '';
                    case 'starttime': return this.times && this.times.getTime('from') ? this.times.label(this.times.getTime('from')) : '';
                    case 'endtime': return this.times && this.times.getTime('to') ? this.times.label(this.times.getTime('to')) : '';
                }
                return '';
            }

            /* ---- same-day return flow & Quick Duration Chips -------------- */

            /**
             * Is this picker an eligible Date & Time product context for same-day UX?
             * Hard-off on global/catalogue search widgets, fixed lengths, fixed departures,
             * subscriptions and stays of nights.
             */
            isSameDayEligible() {
                var d = data();
                if (this.calendarType !== 'datetime') return false;
                if (d.displayType === 'global') return false;
                if (d.nightly) return false;
                if (typeof this.isFixed === 'function' && this.isFixed()) return false;
                return !!(this.times && this.times.enabled() && this.steps.indexOf('end') !== -1 && this.steps.indexOf('endtime') !== -1);
            }

            /**
             * Checks (b) & (c) of the 4-check gate against the shared rules engine:
             * the start day is allowed as a return day, and dry-run slotsFor('to') has >= 1 enabled slot.
             */
            canReturnSameDay() {
                var start = this.startDate();
                if (!start || !this.times) return false;
                var fromT = this.times.getTime('from');
                if (!fromT) return false;
                var startDay = start.format(R.DAY);
                var held = this.heldDates();
                if (held && held.toDay !== startDay) return false;
                if (R.isDayDisabled(startDay, this.lists.end)) return false;
                var dry = R.slotsFor(data(), startDay, this.inputQuantity, 'to', { pickup: startDay + ' ' + fromT });
                return dry.some(function (s) { return !s.disabled; });
            }

            /**
             * May the customer choose a return date after the start day?
             * Hide "Different day" ONLY when endMax() === start (never by testing maxLength <= 24h,
             * because an 18h cap still permits an overnight booking such as 6 PM -> 10 AM next day).
             */
            canPickDifferentDay() {
                var start = this.startDate();
                if (!start) return false;
                var startDay = start.format(R.DAY);
                var held = this.heldDates();
                if (held && held.toDay === startDay) return false;
                var max = this.getMaxDate();
                return !(max && max === startDay);
            }

            /**
             * Full eligibility check for automatic same-day return on start-time selection:
             * eligible context + flow === 'auto' + minLength < 24h + (sub-day rate OR endMax === start) + canReturnSameDay().
             */
            shouldAutoSameDayOnPickup() {
                if (!this.isSameDayEligible()) return false;
                var flow = (ui().sameDayFlow || 'auto');
                if (flow !== 'auto') return false;
                var d = data();
                if (R.hasLength(d.minLength) && R.lengthMinutes && R.lengthMinutes(d.minLength) >= 1440) return false;
                var hasSubDay = R.hasSubDayRate ? R.hasSubDayRate(d) : false;
                if (!hasSubDay && this.canPickDifferentDay()) return false;
                return this.canReturnSameDay();
            }

            /**
             * Programmatically set end = start with triggerChange = false, verify flatpickr
             * accepted it (flatpickr silently refuses disabled dates), and sync hidden inputs + range.
             */
            setAutoSameDayEnd(markAuto) {
                var start = this.startDate();
                if (!start || !this.siflatpickrend) return false;
                var startDay = start.format(R.DAY);
                this.siflatpickrend.setDate(startDay, false);
                var readBack = this.endDate();
                if (!readBack || readBack.format(R.DAY) !== startDay) {
                    this.siflatpickrend.clear(false, false);
                    this.updateInputValues();
                    this.endAutoSameDay = false;
                    return false;
                }
                this.endAutoSameDay = !!markAuto;
                this.updateInputValues();
                this.paintRange();
                return true;
            }

            /** Clear an automatic/same-day end and open the Return Date grid so hover preview paints cleanly. */
            openReturnDate() {
                var idx = this.steps.indexOf('end');
                if (idx === -1) return;
                this.endAutoSameDay = false;
                if (this.siflatpickrend) this.siflatpickrend.clear(false, false);
                if (this.times) this.times.setTime('to', '', true);
                this.hoverEnd = null;
                this.updateInputValues();
                this.paintRange();
                this.render();
                this.goTo(idx);
                if (this.mode === 'separate') {
                    if (typeof this.closeTimePopover === 'function') this.closeTimePopover();
                    if (this.siflatpickrend && !this.siflatpickrend.isOpen) {
                        var self = this;
                        setTimeout(function () { if (!self.siflatpickrend.isOpen) self.siflatpickrend.open(); }, 60);
                    }
                }
            }

            /** "Return same day (<day>)" shortcut clicked above the Return Date grid. */
            pickSameDayReturn() {
                if (!this.canReturnSameDay()) return;
                if (!this.setAutoSameDayEnd(false)) return;
                if (this.times) this.times.updateToDisabledTimes();
                this.completeStep('end');
            }

            /** Visually hidden polite live region for screen-reader announcements (e.g. automatic same-day jump). */
            announce(text) {
                var $live = this.$root.find('.sib-sr-live');
                if (!$live.length) {
                    $live = $('<span class="sib-sr-live sib-sr-only" role="status" aria-live="polite" aria-atomic="true"></span>');
                    this.$root.append($live);
                }
                $live.text('');
                if (text) {
                    setTimeout(function () { $live.text(text); }, 20);
                }
            }

            /** Render or remove the "Return same day (<day>)" shortcut above the Return Date month grid. */
            renderSameDayShortcut(step) {
                var $pane = this.$root.find('.sib-pane--date');
                if (!$pane.length) return;
                $pane.find('.sib-sameday-shortcut-wrap').remove();
                if (step !== 'end' || !this.isSameDayEligible() || !this.canReturnSameDay()) return;
                var start = this.startDate();
                if (!start) return;
                /* translators: %s: short date such as Sat 20 Dec */
                var label = i18n.sprintf(__('Return same day (%s)', 'sales-igniter-rentals-bookings-lite'), bidiLtr(start.format('ddd D MMM')));
                var $wrap = $('<div class="sib-sameday-shortcut-wrap"><button type="button" class="sib-sameday-shortcut"><span class="sib-sameday-shortcut-text" dir="auto">' + esc(label) + '</span>' + ICON_CHEVRON + '</button></div>');
                var $mount = $pane.find('.sib-cal-mount');
                if ($mount.length) $mount.before($wrap); else $pane.append($wrap);
            }

            /** Stamp the authoritative live quote price onto the currently selected duration chip (Option P1). */
            updateChipPrice(q) {
                var $chips = this.$root.find('.sib-duration-chips .sib-chip');
                if (!$chips.length) return;
                $chips.removeClass('has-price').find('.sib-chip-price').empty();
                if (!q || !q.total_html) return;
                var $sel = $chips.filter('.is-sel').first();
                if (!$sel.length) return;
                $sel.addClass('has-price').find('.sib-chip-price').html(q.total_html);
            }

            /** Live update hook for the Calendar Styler preview (no iframe reload needed). */
            onStylerFlowChanged() {
                var step = this.steps[this.stepIndex];
                if (this.times && this.times.enabled() && this.times.side === 'to') {
                    this.times.render('to');
                }
                this.renderSameDayShortcut(step);
                this.renderSteps();
            }

            completeStep(step) {
                var idx = this.steps.indexOf(step);
                this.render();
                if (idx === -1) return;
                // auto-advance to the next unfinished step
                var next = idx + 1;
                while (next < this.steps.length && this.isStepDone(this.steps[next])) next++;
                this.goTo(next);
                if (this.allDone() && this.$root.hasClass('is-open')) {
                    var self = this;
                    setTimeout(function () { self.closePanel(); }, 350);
                }
            }

            onTimePicked(side) {
                if (side === 'from' && this.times) {
                    // the pick-up time decides how far the rental may run (getMaxDate()):
                    // re-cap the end calendar and drop a return date it no longer allows
                    this.updateDisabledDatesAll();
                    var end = this.endDate(), max = this.getMaxDate();
                    if (this.endAutoSameDay) {
                        // Start time changed after an automatic same-day fill: re-verify checks (b) & (c)
                        // so a late pick-up time clears `end` and falls back to Return Date instead of
                        // stranding the shopper on an empty Return Time pane.
                        if (this.shouldAutoSameDayOnPickup() && this.setAutoSameDayEnd(true)) {
                            this.times.ensureValid('to');
                            this._autoSameDayJumped = true;
                        } else {
                            if (this.siflatpickrend) this.siflatpickrend.clear(false, false);
                            this.endAutoSameDay = false;
                            this.times.setTime('to', '', true);
                            this.updateInputValues();
                            this.paintRange();
                        }
                    } else if (end) {
                        // Explicit return date chosen by shopper / cart edit / remembered dates: preserve it
                        if (max && end.isAfter(moment(max, R.DAY), 'day')) {
                            this.siflatpickrend.clear();
                            this.times.setTime('to', '', true);
                            this.updateInputValues();
                        }
                        this.times.ensureValid('to');
                    } else if (this.shouldAutoSameDayOnPickup()) {
                        // 4-check gate passed: set end = start before completeStep('starttime') so
                        // completeStep() naturally skips finished 'end' and lands on 'endtime'.
                        if (this.setAutoSameDayEnd(true)) {
                            this._autoSameDayJumped = true;
                        }
                    }
                }
                this.completeStep(side === 'to' ? 'endtime' : 'starttime');
            }

            /**
             * Go back to a step to change it. Everything that depended on it is
             * reset: changing the pick-up date clears the return date and both
             * times; changing the pick-up time clears the return time; changing
             * the return date clears the return time.
             */
            changeStep(index) {
                var step = this.steps[index];
                var t = this.times;
                if (step === 'start') {
                    this.endAutoSameDay = false;
                    if (this.siflatpickrend && this.steps.indexOf('end') !== -1) this.siflatpickrend.clear();
                    if (t) { t.setTime('from', '', true); t.setTime('to', '', true); }
                    this.hoverEnd = null;
                    this.updateInputValues();
                } else if (step === 'starttime') {
                    if (t) t.setTime('to', '', true);
                } else if (step === 'end') {
                    if (this.endAutoSameDay && !this.canPickDifferentDay()) return;
                    if (this.endAutoSameDay) {
                        this.openReturnDate();
                        return;
                    }
                    if (t) t.setTime('to', '', true);
                    this.hoverEnd = null;
                }
                this.render();
                this.goTo(index);
            }

            /** Show step `index` (steps.length = the summary / done state). */
            goTo(index) {
                // W-02: a day or a time picked with the keyboard: the keyboard follows the step
                var onDay = this.keyboardPick();
                this.stepIndex = Math.max(0, Math.min(index, this.steps.length));
                var step = this.steps[this.stepIndex];
                var $stage = this.$root.find('.sib-stage');
                var showStart = step === 'start' || (!step && !this.steps.length);
                // done: back to the start calendar, so a re-pick begins with the pick-up date
                var dateSide = (step === 'end' || step === 'endtime') ? 'end' : 'start';
                if (showStart) dateSide = 'start';
                $(this.siflatpickrstart.calendarContainer).toggle(dateSide === 'start');
                $(this.siflatpickrend.calendarContainer).toggle(dateSide === 'end');
                if (dateSide === 'end' && this.startDate()) {
                    // applyDisable() already ran in updateDisabledDatesAll(); jumpToDate redraws
                    this.siflatpickrend.jumpToDate((this.endDate() || this.startDate()).toDate());
                }
                // Keep the Return Time pane (and selected duration chip) visible during the Popup's 350ms
                // auto-close and on non-collapsing wide inline layouts instead of flashing back to Start Time.
                var keepReturnTime = step === undefined && this.times && this.times.side === 'to' && !!this.times.getTime('to');
                var timeSide = (step === 'endtime' || keepReturnTime) ? 'to' : 'from';
                if (this.times && this.times.enabled()) this.times.render(timeSide);
                var active = (step === 'starttime' || step === 'endtime') ? 'time' : 'date';
                if (step === undefined) active = (keepReturnTime && this.$root.hasClass('is-open')) ? 'time' : 'done';
                $stage.attr('data-active', active);
                var head = step ? STEP_LABELS[step] : __('Your booking', 'sales-igniter-rentals-bookings-lite');
                var ctx = '';
                if (dateSide === 'end' && this.startDate()) {
                    var fromLabel = this.startDate().format('ddd D MMM') + (this.times && this.times.getTime('from') ? ' · ' + this.times.label(this.times.getTime('from')) : '');
                    // a stay of nights names its own first step ("Check-in Tue 10 Nov"), no new wording here
                    ctx = '<span class="sib-pane-ctx">' + esc(data().nightly ? STEP_LABELS.start + ' ' + fromLabel : i18n.sprintf(__('Pick-up %s', 'sales-igniter-rentals-bookings-lite'), fromLabel)) + '</span>';
                }
                this.$root.find('.sib-pane--date .sib-pane-head').html('<span class="sib-h">' + esc(dateSide === 'end' ? STEP_LABELS.end : STEP_LABELS.start) + '</span>' + ctx);
                this.$root.attr('data-step', step || 'done');
                this.renderSameDayShortcut(step);
                this.renderSteps(); // "Change" labels depend on which step is current
                var $hint = this.$root.find('.sib-stage-hint');
                $hint.text(step ? (this.stepHints()[step] || '') : '');
                if (step === 'end' && this.startDate() && !this.endDate()) {
                    // pre-select the earliest allowed return day so one tap confirms it
                    var min = R.minEndDate(this.startDate(), data().minLength, !!data().nightly);
                    if (!R.isDayDisabled(min, this.lists.end)) {
                        this.hoverEnd = moment(min, R.DAY).toDate();
                        this.paintRange();
                    }
                }
                this.renderSummary();
                var autoJumped = !!this._autoSameDayJumped;
                this._autoSameDayJumped = false;
                if (step === 'endtime' && autoJumped && this.startDate()) {
                    /* translators: %s: short date such as Sat 20 Dec */
                    this.announce(i18n.sprintf(__('Returning %s. Choose a return time.', 'sales-igniter-rentals-bookings-lite'), this.startDate().format('ddd D MMM')));
                    this.focusAfterStep('endtime', !onDay);
                } else if (onDay) {
                    this.focusAfterStep(step, false);
                }
                $(document).trigger('sibooking:step', [step || 'done', this.$root]);
            }

            /**
             * W-02: where the keyboard goes after a day was picked: the next calendar shown
             * (the end, or the start again), or once the dates are chosen, Reserve.
             */
            focusAfterStep(step, preventScroll) {
                var focusEl = function ($el) {
                    var el = $el && $el.get(0);
                    if (!el) return;
                    if (preventScroll) {
                        try { el.focus({ preventScroll: true }); return; } catch (e) {}
                    }
                    el.focus();
                };
                if (step === 'start' || step === 'end') {
                    this.focusDay();
                    return;
                }
                if (step === 'endtime') {
                    var $chips = this.$root.find('.sib-pane--time .sib-chip').filter(':visible');
                    if ($chips.length) {
                        var $selChip = $chips.filter('.is-sel');
                        focusEl(($selChip.length ? $selChip : $chips).first());
                        return;
                    }
                }
                if (step === 'starttime' || step === 'endtime') {
                    var $slot = this.$root.find('.sib-pane--time .sib-slot:not([disabled])').filter(':visible');
                    var $sel = $slot.filter('.is-sel');
                    focusEl(($sel.length ? $sel : $slot).first());
                    return;
                }
                if (!step) {
                    var $btn = this.$root.closest('form').find('.single_add_to_cart_button').not('#sibookingpurchase').filter(':visible').first();
                    if ($btn.length) focusEl($btn);
                }
            }

            /** The hint under the calendar for each step. */
            stepHints() {
                var d = data();
                var autoSame = this.isSameDayEligible() && (ui().sameDayFlow || 'auto') === 'auto'
                    && ((R.hasSubDayRate && R.hasSubDayRate(d)) || !this.canPickDifferentDay());
                var nightly = !!d.nightly;
                var fmt = this.dateFormatMoment || 'MMM D, YYYY';
                var horizon = d.maxFutureDaysDate ? moment(String(d.maxFutureDaysDate).slice(0, 10), R.DAY) : null;
                var horizonLabel = horizon && horizon.isValid() ? horizon.format(fmt) : '';
                var minLen = R.hasLength(d.minLength) ? formatLength(d.minLength, nightly) : '';
                var maxLen = R.hasLength(d.maxLength) ? formatLength(d.maxLength, nightly) : '';

                // Start calendar hint: reflect active rules instead of blaming bookings unconditionally
                var startReasons = [];
                if ((this.lists.booked || []).length) startReasons.push(__('booked', 'sales-igniter-rentals-bookings-lite'));
                if ((this._closedStart || []).length) startReasons.push(__('closed', 'sales-igniter-rentals-bookings-lite'));
                if ((this.lists.noStart || []).length) startReasons.push(__('too close to the next booking', 'sales-igniter-rentals-bookings-lite'));
                var startHint;
                if (startReasons.length === 1) {
                    /* translators: %s: reason days are greyed out */
                    startHint = i18n.sprintf(__('Tap a day to continue. Greyed days are %s.', 'sales-igniter-rentals-bookings-lite'), startReasons[0]);
                } else if (startReasons.length === 2) {
                    /* translators: 1: first reason, 2: second reason */
                    startHint = i18n.sprintf(__('Tap a day to continue. Greyed days are %1$s or %2$s.', 'sales-igniter-rentals-bookings-lite'), startReasons[0], startReasons[1]);
                } else if (startReasons.length >= 3) {
                    /* translators: 1: comma-separated reasons, 2: final reason */
                    startHint = i18n.sprintf(__('Tap a day to continue. Greyed days are %1$s, or %2$s.', 'sales-igniter-rentals-bookings-lite'), startReasons.slice(0, -1).join(', '), startReasons[startReasons.length - 1]);
                } else {
                    startHint = __('Tap a day to continue.', 'sales-igniter-rentals-bookings-lite');
                }
                if (horizonLabel) {
                    /* translators: %s: latest bookable date */
                    startHint += ' ' + i18n.sprintf(__('Bookings open through %s.', 'sales-igniter-rentals-bookings-lite'), horizonLabel);
                }

                // End calendar hint: name active minLength / maxLength / horizon / booking cap accurately
                var endParts = [];
                if (minLen) {
                    /* translators: %s: minimum rental length */
                    endParts.push(i18n.sprintf(nightly ? __('Minimum stay: %s.', 'sales-igniter-rentals-bookings-lite') : __('Minimum: %s.', 'sales-igniter-rentals-bookings-lite'), minLen));
                }
                if (maxLen) {
                    /* translators: %s: maximum rental length */
                    endParts.push(i18n.sprintf(nightly ? __('Maximum stay: %s.', 'sales-igniter-rentals-bookings-lite') : __('Maximum: %s.', 'sales-igniter-rentals-bookings-lite'), maxLen));
                }
                if (horizonLabel) {
                    /* translators: %s: latest bookable date */
                    endParts.push(i18n.sprintf(__('Bookings open through %s.', 'sales-igniter-rentals-bookings-lite'), horizonLabel));
                }
                var start = this.startDate();
                var hasNextBooking = !!(start && R.firstFullyBookedFrom(start, this.lists.booked));
                var hasClosedEnd = (this._closedEnd || []).length > 0;
                if (endParts.length) {
                    if (hasNextBooking) {
                        endParts.push(__('Days past the next booking cannot be picked.', 'sales-igniter-rentals-bookings-lite'));
                    } else if (hasClosedEnd) {
                        endParts.push(__('Closed return days cannot be picked.', 'sales-igniter-rentals-bookings-lite'));
                    }
                } else if (hasNextBooking) {
                    endParts.push(__('Days before pick-up and past the next booking cannot be picked.', 'sales-igniter-rentals-bookings-lite'));
                } else if (hasClosedEnd) {
                    endParts.push(__('Days before pick-up and closed return days cannot be picked.', 'sales-igniter-rentals-bookings-lite'));
                } else {
                    endParts.push(nightly
                        ? __('Choose a check-out day after your check-in date.', 'sales-igniter-rentals-bookings-lite')
                        : __('Choose a return day on or after your pick-up date.', 'sales-igniter-rentals-bookings-lite'));
                }

                return {
                    start: startHint,
                    end: endParts.join(' '),
                    starttime: autoSame
                        ? __('Choosing a time moves straight to return times for the same day.', 'sales-igniter-rentals-bookings-lite')
                        : __('Choosing a time moves straight to the return date.', 'sales-igniter-rentals-bookings-lite'),
                    endtime: ''
                };
            }

            /* ---- rendering ------------------------------------------------ */

            render() {
                this.renderSteps();
                this.renderTrigger();
                this.renderSummary();
                this.renderCartDates();
                this.rememberDates();
                this.announceDates();
            }

            /**
             * 'sibooking:dates' on document.body when the picked start or end day changes
             * (start and end as moments or null): a composite's or bundle's quantity box follows
             * the units left on them (sibooking-selection.js).
             */
            announceDates() {
                var start = this.startDate(), end = this.endDate();
                var key = (start ? start.format(R.DAY) : '') + '|' + (end ? end.format(R.DAY) : '');
                if (key === this._datesKey) return;
                this._datesKey = key;
                $(document.body).trigger('sibooking:dates', [start, end]);
            }

            /**
             * A finished range on a product page becomes the shop's dates (the
             * WooCommerce session's fromdate / todate), so the next product opens
             * on it and a date-filtered listing judges against it. Before this only
             * an add-to-cart wrote them, so changing the return on one product
             * left every other product on the old one.
             *
             * Only a range whose end the customer picked: an end that is worked out
             * from the start is not a date to carry to other products. Sent once per
             * distinct range; the pre-fill marks its own range as already sent.
             *
             * With "Remember dates between products" off (data.rememberDates false) a
             * product page sends nothing; the shop-wide widget's range is the shopper's
             * own choice and is always sent (scope 'widget').
             */
            rememberDates() {
                var d = data();
                var widget = d.displayType === 'global';
                if (!d.ajaxurl || d.isComposite) return;
                if (!widget && d.rememberDates === false) return;
                if (this.steps.indexOf('end') === -1 || !this.allDone()) return;
                var start = this.startDate(), end = this.endDate();
                if (!start || !end || end.isBefore(start, 'day')) return;
                var from = this.times ? (this.times.getTime('from') || '') : '';
                var to = this.times ? (this.times.getTime('to') || '') : '';
                var key = start.format(R.DAY) + ' ' + from + '|' + end.format(R.DAY) + ' ' + to;
                if (key === this._rememberedKey) return;
                this._rememberedKey = key;
                this.postDates({
                    action: 'sibooking_calendar_global',
                    scope: widget ? 'widget' : 'product',
                    fromDate: start.format(R.DAY), toDate: end.format(R.DAY),
                    fromTime: from, toTime: to
                });
            }

            renderSteps() {
                var $s = this.$root.find('.sib-steps');
                // the step bar names the date or time being picked and shows the ones already
                // picked, so a pane's own heading row gives way to it (the CSS keeps its words
                // for screen readers); without the bar the heading shows
                this.$root.toggleClass('sib-cal--steps', $s.length > 0 && ui().showSteps !== false && this.steps.length > 0);
                if (!$s.length) return;
                if (ui().showSteps === false) { $s.empty().hide(); return; }
                $s.show();
                var self = this;
                var furthest = this.furthestStep();
                $s.empty();
                this.steps.forEach(function (step, i) {
                    var done = self.isStepDone(step);
                    var locked = step === 'end' && self.endAutoSameDay && !self.canPickDifferentDay();
                    var reachable = !locked && i <= furthest;
                    var cls = 'sib-step' + (done ? ' is-done' : '') + (i === self.stepIndex ? ' is-on' : '') + (reachable ? ' is-reachable' : '');
                    var val = done ? self.stepValue(step) : (i === self.stepIndex ? __('Choose', 'sales-igniter-rentals-bookings-lite') : '');
                    // no "Change" text: the cells are too narrow for it; a completed step is
                    // clickable (pointer cursor, underlined value on hover) and the summary bar
                    // carries "Start over"
                    var title = done && reachable && i !== self.stepIndex ? ' title="' + esc(__('Change', 'sales-igniter-rentals-bookings-lite')) + '"' : '';
                    $s.append('<div class="' + cls + '" data-index="' + i + '" role="button" tabindex="' + (reachable ? '0' : '-1" aria-disabled="true') + '"' + title + ' aria-label="' + esc(STEP_LABELS[step] + (done ? ': ' + val : '')) + '"><div class="sib-step-bar"></div><span class="sib-step-t">' + esc(STEP_LABELS[step]) + '</span><span class="sib-step-v">' + esc(val) + '</span></div>');
                });
            }

            /** A time was set: nothing else shows it here (the steps and the summary do). */
            updateVisibleTime(side) {}

            /** Can the picked rental be priced? Every step done, a single product (not a composite), and an endpoint to ask. */
            quotable() {
                var d = data();
                return !!(this.startDate() && this.endDate() && this.allDone() && !d.isComposite && d.ajaxurl);
            }

            /**
             * The element the total is shown in: right above the quantity and Reserve, where
             * the customer decides (W-18: it sat under the price card, away from both). On a
             * page with no Reserve button of its own: under the product's price, or in the
             * summary bar.
             */
            totalBox() {
                var $t = $('.sib-rental-total');
                if (!$t.length) {
                    $t = $('<div class="sib-rental-total" aria-live="polite"></div>');
                    var $row = this.reserveRow();
                    if ($row.length) {
                        $row.before($t);
                        return $t;
                    }
                    // under the pricing details: this product's pricing card, or its price --
                    // never one inside a product grid (a block theme has no .summary, and the
                    // .product scope then holds the related products and their loop cards)
                    var $scope = this.$root.closest('.summary, .product');
                    var grid = '.products, .related, .upsells, .up-sells, .cross-sells, .wc-block-product-template, .wp-block-woocommerce-product-collection, .wp-block-woocommerce-related-products';
                    var own = function ($els) { return $els.filter(function () { return !$(this).closest(grid).length; }); };
                    var $price = own($scope.find('.sib-pricing').not('.sib-pricing--loop')).first();
                    if (!$price.length) $price = own($scope.find('p.price')).first();
                    if (!$price.length) $price = own($scope.find('.price')).first();
                    if (!$price.length) $price = $('.single-product .summary p.price').first();
                    if ($price.length) $price.after($t); else this.$root.find('.sib-summary').append($t);
                }
                return $t;
            }

            /**
             * The first of this form's quantity box and Reserve button (a variable product's
             * wrapper around both): the total goes right above it. None when the button is not
             * WooCommerce's own (a booking bar holds it) or there is no button.
             */
            reserveRow() {
                var $form = this.$root.closest('form');
                if (!$form.length) $form = $('form.cart').first();
                var $btn = $form.find('.single_add_to_cart_button').not('#sibookingpurchase').first();
                if (!$btn.length || $btn.closest('#sib-cal, .sib-summary').length) return $();
                var $wrap = $btn.closest('.woocommerce-variation-add-to-cart');
                if ($wrap.length) return $wrap.first();
                var $qty = $btn.prevAll('.quantity').first();
                return $qty.length ? $qty : $btn;
            }

            /**
             * A quote arrived: "Total for your dates" with how long that is ("3 days"), faded in
             * above Reserve. The only place the product page shows the total: the pricing card
             * keeps its "From" price (W-18: it showed the same total right above this box).
             */
            showQuote(q) {
                var $t = this.totalBox();
                var qty = q.quantity > 1 ? ' <span class="sib-rental-total-qty">× ' + q.quantity + '</span>' : '';
                var len = this.quoteLength(q);
                // the booking fee and the line's fees, each on a line of its own above the total
                // (the total includes them; the rates above it do not)
                var rows = (q.total_lines || []).map(function (l) {
                    return '<span class="sib-rental-total-line sib-rental-total-line--' + esc(l.kind === 'discount' ? 'discount' : 'fee') + '"><span>' + esc(l.label) + '</span><span>' + l.amount_html + '</span></span>';
                }).join('');
                $t.html((rows ? '<span class="sib-rental-total-lines">' + rows + '</span>' : '') +
                    '<span class="sib-rental-total-label">' + esc(__('Total for your dates', 'sales-igniter-rentals-bookings-lite')) + qty +
                    (len ? '<span class="sib-rental-total-len">' + esc(len) + '</span>' : '') + '</span><span class="sib-rental-total-amount">' + q.total_html + '</span>');
                // reflow, then fade in
                $t.removeClass('is-in');
                void $t[0].offsetWidth;
                $t.addClass('is-in');
            }

            /** No quote to show (dates incomplete, or the request failed). */
            hideQuote() {
                this.totalBox().removeClass('is-in');
            }

            /**
             * Where the price's notes go (showNotes()): right under the total, made once, before
             * the first answer arrives. A live region that stays in the page (empty, it takes no
             * room), so a note that arrives or changes with new dates is read out.
             */
            notesBox() {
                var $n = $('.sib-quote-notes');
                if (!$n.length) {
                    $n = $('<div class="sib-quote-notes" aria-live="polite"></div>');
                    this.totalBox().after($n);
                }
                return $n;
            }

            /**
             * The quote's notes ({key, text}, plain text), from Ajax\Price::notes(): what a
             * plugin says about this price, under it. null or [] takes them away.
             */
            showNotes(notes) {
                var list = Array.isArray(notes) ? notes.filter(function (n) { return n && n.text; }) : [];
                var $n = $('.sib-quote-notes');
                if (!list.length && !$n.length) return;
                $n = this.notesBox();
                var html = list.map(function (n) {
                    var key = String(n.key || '').replace(/[^A-Za-z0-9_-]/g, '');
                    return '<p class="sib-quote-note' + (key ? ' sib-quote-note--' + key : '') + '">' + esc(n.text) + '</p>';
                }).join('');
                // the same notes again (a re-render) are not announced twice
                if ($n.html() !== html) $n.html(html);
            }

            /**
             * The fields sent with the price request besides the product, dates and quantity:
             * the party (sibooking-guests.js), whose fees are part of the line's price. An
             * extension adds the form values its own part of the answer depends on.
             */
            quoteFields() {
                return this.guestFields();
            }

            /** The quote could not be loaded: say so, with a way to try again (html is escaped markup). */
            showQuoteError(html) {
                this.totalBox().html(html).addClass('is-in');
            }

            /** The same selection was rendered again: the quote on show stays as it is. */
            quoteAgain(q) {}

            /**
             * The rental total for the picked dates, fetched from Ajax\Price and shown once, by
             * showQuote(); the answer's notes go under it (showNotes()).
             */
            refreshPrice() {
                var self = this;
                var d = data();
                var start = this.startDate(), end = this.endDate();
                var hide = function () {
                    self._priceKey = '';
                    self.showCardTotal(null);
                    self.hideQuote();
                    self.updateChipPrice(null);
                    self.showNotes(null);
                };
                if (!this.quotable()) { hide(); return; }
                var pid = $('input[name="variation_id"]').val() || $('button[name="add-to-cart"]').val() || $('input[name="add-to-cart"]').val() || $('.single_add_to_cart_button').val() || '';
                if (!pid) { hide(); return; }
                var send = {
                    action: 'sibooking_rental_price', nonce: d.nonce, productid: pid,
                    variationid: $('input[name="variation_id"]').val() || 0,
                    from: start.format(R.DAY), to: end.format(R.DAY),
                    fromtime: this.times ? this.times.getTime('from') : '', totime: this.times ? this.times.getTime('to') : '',
                    quantity: this.inputQuantity
                };
                // the party (sibooking-guests.js), whose fees are part of the line's price, and
                // whatever an extension's part of the answer depends on
                $.extend(send, this.quoteFields());
                var key = JSON.stringify(send);
                if (key === this._priceKey) {
                    // same selection re-rendered (e.g. "Change" reopened the panes)
                    if (this._lastQuote && this._lastQuoteKey === key) {
                        this.quoteAgain(this._lastQuote);
                        this.updateChipPrice(this._lastQuote);
                    }
                    return;
                }
                this._priceKey = key;
                clearTimeout(this._priceTimer);
                this.notesBox(); // the live region is in the page before its first note
                // JS-01: a quote that failed to arrive used to just hide the total, so the
                // price silently never appeared. Now: a stale nonce is renewed and the quote
                // sent again, any other failure is retried once, and if it still fails the
                // customer is told, with a way to try again.
                var failed = function () {
                    if (self._priceKey !== key) return;
                    hide();
                    self.showQuoteError('<span class="sib-ajax-error" role="alert">' + esc(__('The price for these dates could not be loaded.', 'sales-igniter-rentals-bookings-lite')) +
                        ' <a href="#" class="sib-ajax-retry">' + esc(__('Try again', 'sales-igniter-rentals-bookings-lite')) + '</a></span>');
                };
                if (!this._retryBound) {
                    this._retryBound = true;
                    $(document).on('click', '.sib-ajax-retry', function (e) { e.preventDefault(); self._priceKey = ''; self.refreshPrice(); });
                }
                var received = function (res) {
                    if (self._priceKey !== key) return; // a newer selection is in flight
                    if (!res || !res.success) { hide(); return; }
                    self._lastQuote = res.data; self._lastQuoteKey = key;
                    self.showQuote(res.data);
                    self.updateChipPrice(res.data);
                    self.showNotes(res.data.notes);
                    // B07: the summary counted the days before the price was in; when the price
                    // charged other days, the summary says those (summaryParts(), R.summaryDays())
                    var s0 = self.startDate(), e0 = self.endDate();
                    if (s0 && e0 && R.summaryDays(s0, e0, !!data().nightly, !!data().chargeReturnDay, res.data) !== R.dayCount(s0, e0, !!data().nightly, !!data().chargeReturnDay)) self.render();
                };
                // the first try goes to the storefront endpoint (sibAjax.url(), sibooking-fresh.js);
                // when that fails, the quote runs on admin-ajax.php exactly as before
                var attempt = function (tries, fallback) {
                    send.nonce = data().nonce; // renewed by sibAjax.renewNonce() or the fresh refresh
                    var url = window.sibAjax && window.sibAjax.url ? window.sibAjax.url(send.action, fallback) || d.ajaxurl : d.ajaxurl;
                    var fast = url !== d.ajaxurl;
                    var req = $.ajaxq ? $.ajaxq('sibookingPrice', { url: url, type: 'POST', data: send }) : $.post(url, send);
                    req.done(received).fail(function (xhr) {
                        if (self._priceKey !== key || (xhr && xhr.statusText === 'abort')) return;
                        if (fast) { attempt(tries, true); return; }
                        if (tries < 1) { failed(); return; }
                        var again = function () { attempt(tries - 1, true); };
                        if (window.sibAjax && window.sibAjax.isNonceFailure(xhr)) { window.sibAjax.renewNonce().then(again, failed); } else { setTimeout(again, 800); }
                    });
                };
                this._priceTimer = setTimeout(function () { attempt(1, false); }, 120);
            }

            /**
             * The pricing card's head with the dates' total: "$630 for 3 nights" in place of
             * "From $210 / night" (the rates below stay); null puts the "From" price back.
             * The product page no longer calls it with a quote (W-18: the total shows once,
             * above Reserve, see showQuote()); kept for an add-on that still does.
             */
            showCardTotal(q) {
                var $card = this.$root.closest('.product, .type-product, body').find('.sib-pricing').not('.sib-pricing--loop, .sib-pricing--custom').first();
                if (!$card.length) return;
                var $head = $card.find('.sib-pricing-head');
                $head.find('.sib-pricing-total--live').remove();
                if (!q || !q.total_html) { $card.removeClass('has-total has-live-total'); return; }
                var hours = parseFloat(q.hours || 0), days = parseInt(q.days || 0, 10), label;
                var timed = this.times && this.times.enabled() && this.times.getTime('from') && this.times.getTime('to');
                var wholeDays = Math.floor(hours / 24), restHours = Math.ceil(Math.round((hours - wholeDays * 24) * 100) / 100);
                if (timed && hours > 0 && hours < 24) {
                    var h = Math.ceil(hours);
                    label = i18n.sprintf(i18n._n('for %d hour', 'for %d hours', h, 'sales-igniter-rentals-bookings-lite'), h);
                } else if (timed && wholeDays > 0 && restHours > 0 && (q.length_unit || data().lengthUnit) !== 'night') {
                    // 25 hours is a day and an hour, not two days
                    label = i18n.sprintf(
                        /* translators: 1: "1 day", 2: "3 hours" */
                        __('for %1$s %2$s', 'sales-igniter-rentals-bookings-lite'),
                        i18n.sprintf(i18n._n('%d day', '%d days', wholeDays, 'sales-igniter-rentals-bookings-lite'), wholeDays),
                        i18n.sprintf(i18n._n('%d hour', '%d hours', restHours, 'sales-igniter-rentals-bookings-lite'), restHours)
                    );
                } else if ((q.length_unit || data().lengthUnit) === 'night') {
                    label = i18n.sprintf(i18n._n('for %d night', 'for %d nights', Math.max(1, days), 'sales-igniter-rentals-bookings-lite'), Math.max(1, days));
                } else {
                    label = i18n.sprintf(i18n._n('for %d day', 'for %d days', Math.max(1, days), 'sales-igniter-rentals-bookings-lite'), Math.max(1, days));
                }
                $('<span class="sib-pricing-total sib-pricing-total--live"><b class="sib-pricing-amt"></b> <span class="sib-pricing-total-label"></span></span>')
                    .find('b').html(q.total_html).end()
                    .find('.sib-pricing-total-label').text(label).end()
                    .insertAfter($head.find('.sib-pricing-from'));
                $card.addClass('has-total has-live-total');
            }

            /** The quote for the selection on show, or null while it is on its way (or there is none). */
            currentQuote() {
                return (this._lastQuote && this._priceKey && this._lastQuoteKey === this._priceKey) ? this._lastQuote : null;
            }

            /**
             * How long the quoted rental is: "3 days", "3 nights" (a shop that prices per
             * night), "5 hours", "1 day 3 hours" (timed). Empty when the quote does not say
             * (a grouped page's sum).
             */
            quoteLength(q) {
                if (!q || (q.days === undefined && q.hours === undefined)) return '';
                var hours = parseFloat(q.hours || 0), days = Math.max(1, parseInt(q.days || 0, 10));
                var timed = this.times && this.times.enabled() && this.times.getTime('from') && this.times.getTime('to');
                var wholeDays = Math.floor(hours / 24), restHours = Math.ceil(Math.round((hours - wholeDays * 24) * 100) / 100);
                var night = (q.length_unit || data().lengthUnit) === 'night';
                if (timed && hours > 0 && hours < 24) {
                    var h = Math.ceil(hours);
                    return i18n.sprintf(i18n._n('%d hour', '%d hours', h, 'sales-igniter-rentals-bookings-lite'), h);
                }
                if (timed && wholeDays > 0 && restHours > 0 && !night) {
                    // 25 hours is a day and an hour, not two days
                    return i18n.sprintf(i18n._n('%d day', '%d days', wholeDays, 'sales-igniter-rentals-bookings-lite'), wholeDays) + ' ' +
                        i18n.sprintf(i18n._n('%d hour', '%d hours', restHours, 'sales-igniter-rentals-bookings-lite'), restHours);
                }
                if (night) return i18n.sprintf(i18n._n('%d night', '%d nights', days, 'sales-igniter-rentals-bookings-lite'), days);
                return i18n.sprintf(i18n._n('%d day', '%d days', days, 'sales-igniter-rentals-bookings-lite'), days);
            }

            /** "3 days" or, for a shop that prices per night, "3 nights". */
            lengthText(n) {
                if (data().lengthUnit === 'night') {
                    return i18n.sprintf(i18n._n('%d night', '%d nights', n, 'sales-igniter-rentals-bookings-lite'), n);
                }
                return n === 1 ? __('1 day', 'sales-igniter-rentals-bookings-lite') : i18n.sprintf(__('%d days', 'sales-igniter-rentals-bookings-lite'), n);
            }

            /** The date format of the summary texts: the store's Date Formatting setting. */
            summaryDateFormat() {
                return this.dateFormatMoment || 'ddd D MMM';
            }

            /**
             * The two texts of a finished booking -- {main: "2 days", sub: "Mon 14 Sep → Wed 16 Sep"}.
             * null while a step is missing.
             */
            summaryParts() {
                var start = this.startDate(), end = this.endDate();
                if (!start || !end || !this.allDone()) return null;
                var fmt = this.summaryDateFormat();
                var useTime = this.times && this.times.enabled();
                var from = start.format(fmt) + (useTime && this.times.getTime('from') ? ' ' + this.times.label(this.times.getTime('from')) : '');
                var to = end.format(fmt) + (useTime && this.times.getTime('to') ? ' ' + this.times.label(this.times.getTime('to')) : '');
                // the days the price for these dates charged, once it is in (B07): one answer
                var days = R.summaryDays(start, end, !!data().nightly, !!data().chargeReturnDay, this.currentQuote());
                var length;
                var fromT = useTime ? this.times.getTime('from') : '', toT = useTime ? this.times.getTime('to') : '';
                var wholeDays = !useTime || !fromT || !toT || ((fromT === '00:00') && (toT === '00:00' || toT === '23:59'));
                var self = this;
                var nDays = function (n) { return self.lengthText(n); };
                if (!wholeDays) {
                    // wall-clock hours, as the store prices them: a clock change in the visitor's
                    // own time zone must not add a day to the label (W05)
                    var hours = R.wallHours(start, fromT, end, toT);
                    if (hours < 24) {
                        var h = Math.round(hours * 10) / 10;
                        length = h === 1 ? __('1 hour', 'sales-igniter-rentals-bookings-lite') : i18n.sprintf(__('%s hours', 'sales-igniter-rentals-bookings-lite'), h);
                    } else {
                        length = nDays(Math.ceil(hours / 24));
                    }
                } else {
                    length = nDays(days);
                    // whole-day rentals: don't show 12:00 am on the summary
                    from = start.format(fmt);
                    to = end.format(fmt);
                }
                return { main: length, sub: from + ' ' + onward() + ' ' + to };
            }

            /** The "Start over" button, made once and placed after the summary text. */
            resetButton($s) {
                var $reset = this.$root.find('.sib-reset');
                if (!$reset.length) {
                    $reset = $('<button type="button" class="sib-reset" title="' + esc(__('Start over', 'sales-igniter-rentals-bookings-lite')) + '"><svg class="sib-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"></path><path d="M3 4v5h5"></path></svg><span>' + esc(__('Start over', 'sales-igniter-rentals-bookings-lite')) + '</span></button>');
                    $s.after($reset);
                }
                return $reset;
            }

            renderSummary() {
                this.refreshPrice();
                var $s = this.$root.find('.sib-summary-text');
                if (!$s.length) return;
                this.resetButton($s).toggle(!!this.startDate() && !this.heldDates());
                var parts = this.summaryParts();
                if (!parts) {
                    $s.html('<span class="sib-summary-muted">' + esc(__('Select your dates to see the booking summary', 'sales-igniter-rentals-bookings-lite')) + '</span>');
                    this.$root.removeClass('is-complete');
                    return;
                }
                $s.html('<b>' + esc(parts.main) + '</b><small>' + esc(parts.sub) + '</small>');
                this.$root.addClass('is-complete');
            }

            /* ---- one set of dates for the order ---------------------------- */

            /** The cart's dates while they hold this picker; null while "Change dates for all" is open. */
            heldDates() { return this._changingAll ? null : cartDates(); }

            notOnCartDates(held) {
                return i18n.sprintf(
                    /* translators: %s: the dates of the order, e.g. "November 10, 2026 to November 12, 2026" */
                    __('This rental is not available on your order\'s dates, %s. Use Change dates for all to choose other dates.', 'sales-igniter-rentals-bookings-lite'),
                    held.label);
            }

            /** The line under the date field: the cart's dates and the way to move them. */
            renderCartDates() {
                var held = cartDates(), changing = !!(held && this._changingAll);
                var $box = this.$root.find('.sib-cart-dates');
                this.$root.toggleClass('is-cart-dates', !!held && !changing);
                if (!held) {
                    this._changingAll = false;
                    $box.remove();
                    return;
                }
                if (!$box.length) {
                    $box = $('<div class="sib-cart-dates"></div>');
                    var $trigger = this.$root.find('.sib-trigger').first();
                    if ($trigger.length) $trigger.after($box); else this.$root.prepend($box);
                }
                var mode = (changing ? 'changing|' : 'held|') + held.label;
                if ($box.attr('data-mode') !== mode) {
                    $box.attr('data-mode', mode).html(changing
                        ? '<p>' + esc(__('Choose the new dates for every rental in this order.', 'sales-igniter-rentals-bookings-lite')) + '</p>'
                            + '<button type="button" class="sib-cart-dates-apply">' + esc(__('Use these dates for all', 'sales-igniter-rentals-bookings-lite')) + '</button>'
                            + '<button type="button" class="sib-cart-dates-cancel">' + esc(__('Cancel', 'sales-igniter-rentals-bookings-lite')) + '</button>'
                        : '<p>' + esc(i18n.sprintf(
                            /* translators: %s: the dates of the order, e.g. "November 10, 2026 to November 12, 2026" */
                            __('Every rental in this order uses the same dates: %s.', 'sales-igniter-rentals-bookings-lite'), held.label)) + '</p>'
                            + '<button type="button" class="sib-cart-dates-change">' + esc(__('Change dates for all', 'sales-igniter-rentals-bookings-lite')) + '</button>');
                }
                if (changing) $box.find('.sib-cart-dates-apply').prop('disabled', !this.allDone());
            }

            /** "Change dates for all": the picker is free until the new dates are used or dropped. */
            changeAll() {
                this._changingAll = true;
                this.say('');
                this.clearStartEndDate();
                this.updateDisabledDatesAll();
                if (this.$root.find('.sib-panel').length) this.openPanel();
                this.focusDay();
            }

            cancelChangeAll() {
                this._changingAll = false;
                this.say('');
                this.clearStartEndDate();
                this.updateDisabledDatesAll();
                this.setInitialDates();
                this.render();
                this.$root.find('.sib-cart-dates-change').trigger('focus');
            }

            /** The server moves every line or none (Includes\\SameDatesCart); the page then opens on the new dates. */
            applyToAll() {
                var self = this, $apply = this.$root.find('.sib-cart-dates-apply');
                var start = this.startDate(), end = this.endDate();
                if (!start || !end) return;
                var refused = function (r) {
                    $apply.prop('disabled', false);
                    self.tell((r && r.data && r.data.message) || __('Those dates could not be saved. Please try again.', 'sales-igniter-rentals-bookings-lite'));
                };
                $apply.prop('disabled', true);
                $.ajax({
                    url: data().ajaxurl,
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        action: 'sibooking_same_dates_move',
                        nonce: data().nonce,
                        from: start.format(R.DAY),
                        to: end.format(R.DAY),
                        from_time: this.times ? (this.times.getTime('from') || '') : '',
                        to_time: this.times ? (this.times.getTime('to') || '') : ''
                    }
                }).done(function (r) {
                    if (!r || !r.success) { refused(r); return; }
                    // a plain GET of this page: a reload would post an add to cart again
                    var url = new URL(window.location.href);
                    url.searchParams.delete('add-to-cart');
                    url.hash = '';
                    window.location.assign(url.toString());
                }).fail(function (xhr) { refused(xhr.responseJSON); });
            }

            /* ---- popup panel ---------------------------------------------- */

            togglePanel() { this.$root.hasClass('is-open') ? this.closePanel() : this.openPanel(); }

            openPanel() {
                // held on the cart's dates, a date-only rental that has them has nothing left to choose
                if (this.heldDates() && this.allDone() && !(this.times && this.times.enabled())) return;
                var fromTrigger = !!(document.activeElement && $(document.activeElement).is('.sib-trigger'));
                this.$root.addClass('is-open').find('.sib-trigger').attr('aria-expanded', 'true');
                // the first unfinished step; when everything is already chosen, the start date
                this.goTo(this.allDone() ? 0 : this.furthestStep());
                $('body').addClass('sib-panel-open');
                // W-02: opened from its button (Enter, Space, a click): the keyboard goes into the calendar
                if (fromTrigger) this.focusDay();
            }

            closePanel() {
                var panel = this.$root.find('.sib-panel')[0];
                var inside = !!(panel && document.activeElement && panel.contains(document.activeElement));
                this.$root.removeClass('is-open').find('.sib-trigger').attr('aria-expanded', 'false');
                $('body').removeClass('sib-panel-open');
                this.renderTrigger();
                // the focus was in the panel that just closed: back to the button that opens it
                if (inside) this.$root.find('.sib-trigger').trigger('focus');
            }

            renderTrigger() {
                var $t = this.$root.find('.sib-trigger-text');
                if (!$t.length) return;
                var start = this.startDate(), end = this.endDate();
                var fmt = this.dateFormatMoment || 'ddd D MMM';
                if (!start) { $t.text(__('Select your dates', 'sales-igniter-rentals-bookings-lite')); this.$root.removeClass('has-dates'); return; }
                var useTime = this.times && this.times.enabled();
                var a = start.format(fmt) + (useTime && this.times.getTime('from') ? ' ' + this.times.label(this.times.getTime('from')) : '');
                // start and end are separate non-breaking chunks: when the field is too narrow
                // for both, the whole "→ End Date" moves to the next line instead of the end
                // date breaking in the middle
                var html = '<span class="sib-trigger-part">' + esc(a) + '</span>';
                if (end && this.steps.indexOf('end') !== -1) {
                    html += ' <span class="sib-trigger-part">' + onward() + ' ' + esc(end.format(fmt) + (useTime && this.times.getTime('to') ? ' ' + this.times.label(this.times.getTime('to')) : '')) + '</span>';
                }
                $t.html(html);
                this.$root.addClass('has-dates');
            }

        }

        // extensions (see the header): each may hand back a subclass to build the page with
        var kit = {
            Calendar: SibookingCalendarUi, TimeSlots: SibookingTimeSlots, R: R, i18n: i18n, __: __, esc: esc,
            data: data, ui: ui, lowStock: lowStock, onward: onward, bidiLtr: bidiLtr,
            STEP_LABELS: STEP_LABELS, ICON_CAL: ICON_CAL, ICON_CLOCK: ICON_CLOCK
        };
        (window.sibookingCalendarExtensions || []).forEach(function (extend) {
            if (typeof extend !== 'function') return;
            var Extended = extend(kit);
            if (typeof Extended === 'function') kit.Calendar = Extended;
        });
        window.SibookingCalendar = new kit.Calendar();
        window.SibookingCalendar.init();
        // the time slots under their older global name
        window.SibookingTimepicker = window.SibookingCalendar.times || {
            timepickerfrom: $('#timepicker'), timepickerto: $('#timepicker2'),
            setInitialTimes: function () {}, updateFromDisabledTimes: function () {}, updateToDisabledTimes: function () {}
        };
        if (window.SibookingCalendar.isdatepicker() && window.SibookingCalendar.$root.length) {
            window.SibookingCalendar.setInitialDates();
        }
    });

})(jQuery);
