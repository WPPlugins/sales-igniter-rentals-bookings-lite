/**
 * Stays of nights on the product page (Includes\Stays loads it only for a calendar of a
 * stay). The picker decides which days can be picked (its rules know the check-out day is
 * free) and marks every day with data-sib-day-state; this script
 * - tags the calendars .sib-nightly;
 * - says what each day is, for a screen reader and on hover: "check-out only: another stay
 *   begins that day";
 * - explains a tapped refused day, words the step hints as a stay, announces the choice in
 *   a polite live region, and shows the check-in / check-out times.
 * Nothing here changes a date, a rule or a refusal.
 */
(function ($) {
    'use strict';

    var i18n = (window.wp && window.wp.i18n) ? window.wp.i18n : {
        __: function (s) { return s; },
        _n: function (one, many, n) { return n === 1 ? one : many; },
        sprintf: function (s) { var a = arguments, i = 1; return String(s).replace(/%(\d\$)?[sd]/g, function (m, pos) { return pos ? a[parseInt(pos, 10)] : a[i++]; }); }
    };
    var __ = i18n.__;

    function data() { return (window.sibooking && window.sibooking.data) || {}; }
    function stay() { return data().stay || {}; }

    var STATE_TEXT = {
        'checkin-only': __('check-in only: a stay ends that morning', 'sales-igniter-rentals-bookings-lite'),
        'checkout-only': __('check-out only: another stay begins that day', 'sales-igniter-rentals-bookings-lite'),
        'turnover': __('one stay ends and another begins', 'sales-igniter-rentals-bookings-lite')
    };

    function tag() {
        $('#sib-cal, .sib-fp').toggleClass('sib-nightly', !!data().nightly);
    }

    function times() {
        var $cal = $('#sib-cal');
        $cal.find('.sib-stay-times').remove();
        if (!data().nightly) return;
        var s = stay(), parts = [];
        if (s.checkIn) parts.push(i18n.sprintf(__('Check-in from %s', 'sales-igniter-rentals-bookings-lite'), s.checkIn));
        if (s.checkOut) parts.push(i18n.sprintf(__('Check-out by %s', 'sales-igniter-rentals-bookings-lite'), s.checkOut));
        if (!parts.length) return;
        var $line = $('<p class="sib-stay-times"></p>').text(parts.join(' · '));
        var $after = $cal.find('.sib-stay-legend, .sib-stage-hint').last();
        if ($after.length) { $after.after($line); } else { $cal.append($line); }
    }

    $(document).on('sibooking:daycreate', function (e, dayElem, dayStr, which, state) {
        if (!data().nightly || !state || !STATE_TEXT[state] || !dayElem) return;
        var text = STATE_TEXT[state];
        var label = dayElem.getAttribute('aria-label') || dayStr;
        if (label.indexOf(text) === -1) dayElem.setAttribute('aria-label', label + ', ' + text);
        if (!dayElem.getAttribute('title')) dayElem.setAttribute('title', text.charAt(0).toUpperCase() + text.slice(1));
        if (dayStr) dayElem.setAttribute('data-sib-date', dayStr);
    });

    function shortDate(ymd) {
        return window.moment ? window.moment(ymd, 'YYYY-MM-DD').format('ddd D MMM') : ymd;
    }

    /** One line under the calendar, read out politely: why a day was refused, or what was chosen. */
    function say(cls, text) {
        var $cal = $('#sib-cal');
        var $el = $cal.find('.' + cls);
        if (!$el.length) {
            $el = $('<p class="' + cls + '" role="status" aria-live="polite"></p>');
            var $after = $cal.find('.sib-stay-times, .sib-stay-legend, .sib-stage-hint').last();
            if ($after.length) { $after.after($el); } else { $cal.append($el); }
        }
        $el.text(text);
    }

    // a touch screen has no hover: a refused day says why when it is tapped. Captured on the
    // way down, because the picker redraws its days on a click and the tapped element is
    // detached by the time the click would bubble to a delegated handler.
    document.addEventListener('click', function (e) {
        var el = e.target && e.target.closest ? e.target.closest('.sib-fp--start .flatpickr-day.flatpickr-disabled') : null;
        if (!el || !data().nightly) return;
        var state = el.getAttribute('data-sib-day-state'), d = el.getAttribute('data-sib-date');
        if (!d || (state !== 'checkout-only' && state !== 'turnover')) return;
        say('sib-stay-hint', i18n.sprintf(__('Someone checks in on %s. Pick it as your check-out day instead.', 'sales-igniter-rentals-bookings-lite'), shortDate(d)));
    }, true);

    // the step hints in the words of a stay (the base plugin's speak of pick-up and return)
    var STEP_HINTS = {
        start: __('Tap your check-in day. Greyed days are booked, closed, or too close to the next stay.', 'sales-igniter-rentals-bookings-lite'),
        end: __('Tap your check-out day: at least one night after check-in, and no later than the next stay\'s check-in.', 'sales-igniter-rentals-bookings-lite')
    };

    $(document).on('sibooking:step', function (e, step, $root) {
        if (!data().nightly) return;
        if (STEP_HINTS[step]) {
            ($root && $root.length ? $root : $('#sib-cal')).find('.sib-stage-hint').first().text(STEP_HINTS[step]);
        }
        // a refused tap stays explained until the guest moves on (a tap on the start
        // calendar re-announces the start step, so that alone does not clear it)
        if (step !== 'start') {
            $('#sib-cal .sib-stay-hint').text('');
        }
        if (step !== 'done') return;
        var from = $('input[name="sibooking-from"]').val(), to = $('input[name="sibooking-to"]').val();
        if (!from || !to || !window.moment) return;
        var n = window.moment(String(to).slice(0, 10), 'YYYY-MM-DD').diff(window.moment(String(from).slice(0, 10), 'YYYY-MM-DD'), 'days');
        if (n < 1) return;
        say('sib-stay-live', i18n.sprintf(i18n._n('%1$d night selected, check-out %2$s', '%1$d nights selected, check-out %2$s', n, 'sales-igniter-rentals-bookings-lite'), n, shortDate(String(to).slice(0, 10))));
    });

    $(document).on('sibooking:calendars sibooking:step sibooking:data-refreshed', function () {
        tag();
        times();
    });

    $(window).on('load', function () { setTimeout(function () { tag(); times(); }, 0); });
})(jQuery);
