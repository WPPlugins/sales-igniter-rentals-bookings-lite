/**
 * Sales Igniter Bookings -- calendar rules engine.
 *
 * Pure functions, no DOM, no jQuery: everything the front-end date picker
 * decides about *which* days and times a customer may pick lives here, so it
 * can be unit-tested under node (tests/js/rules.test.js) and used by the date
 * picker (sibookingCalendarUi.js).
 *
 * The input is the `sibooking.data` object built by Ajax\Calendar::getCalendarData():
 *   fullybooked_dates   [{date:'Y-m-d', quantity:n}]   units out per calendar day
 *   inventoryArray      [{s:'Y-m-d H:i:s', e:'...', q:n}] bookings incl. turnover buffer
 *   inventoryQuantity   stock level (100000 = not managed)
 *   isComposite         server already filtered fullybooked_dates for the quantity
 *   disabled_dates      admin closed days that apply to start AND end ({from,to})
 *   disabled_dates_start / disabled_dates_end   closed days for one side only
 *   minDate, maxFutureDaysDate, minLength {quantity,type}, maxLength {quantity,type}
 *   storeopen / storeclose 'HH:mm'
 *
 * Behaviour that must not regress: a rental may run THROUGH an admin closed day. Closed days only
 * stop a rental from starting or ending on them. Fully booked days, on the
 * other hand, cannot be crossed: the end calendar is capped at the first fully
 * booked day after the chosen start.
 *
 * Works as a browser global (window.SibookingCalendarRules) and as a CommonJS
 * module; `moment` is taken from the global or from require('moment'). The
 * browser global is a plain object, so another script may add rules to it.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        // node (tests): a preloaded global moment wins over the npm package
        module.exports = factory(typeof globalThis !== 'undefined' && globalThis.moment ? globalThis.moment : require('moment'));
    } else {
        root.SibookingCalendarRules = factory(root.moment);
    }
}(typeof self !== 'undefined' ? self : this, function (moment) {
    'use strict';

    var DAY = 'YYYY-MM-DD';
    var END_OF_DAY = '23:59';
    var START_OF_DAY = '00:00';

    function toMoment(d) {
        return moment.isMoment(d) ? d.clone() : moment(d);
    }

    /** Requested quantity as a positive integer (the quantity box may be empty). */
    function normalizeQuantity(q) {
        var n = parseInt(q, 10);
        return isNaN(n) || n < 1 ? 1 : n;
    }

    /**
     * Days where the requested quantity is not available.
     * @returns {string[]} 'YYYY-MM-DD'
     */
    function bookedDatesForQuantity(data, quantity) {
        var q = normalizeQuantity(quantity);
        var out = [];
        (data.fullybooked_dates || []).forEach(function (booked) {
            if (data.isComposite) {
                // composite / bundle: the server already removed days with enough stock
                out.push(booked.date);
            } else if (q > data.inventoryQuantity - booked.quantity) {
                out.push(booked.date);
            }
        });
        return out;
    }

    /**
     * Units still free on a day for the "n left" badge, or null when stock is
     * not managed (inventoryQuantity is the 100000 sentinel) or the product is
     * a composite (the server only sends unavailable days for those).
     */
    function unitsLeft(data, dateStr) {
        if (data.isComposite || !data.inventoryQuantity || data.inventoryQuantity >= 100000) return null;
        var booked = 0;
        (data.fullybooked_dates || []).some(function (b) {
            if (b.date === dateStr) { booked = b.quantity; return true; }
            return false;
        });
        return Math.max(0, data.inventoryQuantity - booked);
    }

    /** Add a {quantity,type} length to a moment; h/d/w/m/y and hours/days spellings. */
    function addLength(m, len) {
        var out = toMoment(m);
        if (!len || len.quantity === undefined || len.quantity === '') return out;
        var q = parseFloat(len.quantity);
        switch (len.type) {
            case 'hours': case 'h': out.add(q, 'h'); break;
            case 'days': case 'd': out.add(q, 'd'); break;
            case 'w': out.add(q, 'w'); break;
            case 'm': out.add(q, 'M'); break; // a lowercase m is a month
            case 'y': out.add(q, 'y'); break;
        }
        return out;
    }

    function hasLength(len) {
        return len && typeof len === 'object' && len.quantity !== undefined && len.quantity !== '' && len.quantity !== null;
    }

    /** True when date lies inside a {from,to} closed-day range (dates or datetimes). */
    function inRange(date, range) {
        var d = toMoment(date);
        return d.isSameOrAfter(moment(range.from)) && d.isSameOrBefore(moment(range.to));
    }

    /**
     * Compile a mixed disable list ('YYYY-MM-DD' strings and {from,to} ranges)
     * into a lookup: a Set of day strings plus ranges as millisecond bounds.
     * Cached per list array (WeakMap), because onDayCreate asks about every
     * visible day on every redraw and a weekly-repeating closure produces ~150
     * ranges -- parsing those with moment each time took seconds on a product
     * with many bookings.
     */
    var compiled = typeof WeakMap === 'function' ? new WeakMap() : null;
    function compileDisabled(list) {
        list = list || [];
        if (compiled && compiled.has(list)) return compiled.get(list);
        var days = {}, ranges = [];
        for (var i = 0; i < list.length; i++) {
            var item = list[i];
            if (typeof item === 'string') days[item] = true;
            else if (item && item.from !== undefined) {
                var f = moment(item.from), t = moment(item.to);
                if (f.isValid() && t.isValid()) ranges.push({ from: f.valueOf(), to: t.valueOf(), item: item });
            }
        }
        var out = { days: days, ranges: ranges };
        if (compiled) compiled.set(list, out);
        return out;
    }

    /** [dayStartMs, dayEndMs] for a 'YYYY-MM-DD' string, local time. */
    function dayBounds(dateStr) {
        var p = dateStr.split('-');
        var start = new Date(+p[0], +p[1] - 1, +p[2], 0, 0, 0, 0).getTime();
        var end = new Date(+p[0], +p[1] - 1, +p[2], 23, 59, 59, 999).getTime();
        return [start, end];
    }

    /**
     * Is a calendar day disabled by a mixed list of 'YYYY-MM-DD' strings and
     * {from,to} ranges (the shape flatpickr's `disable` option takes)?
     * A range that starts part-way through a day (a closure from 14:00) still
     * disables that day for picking, matching how flatpickr treats it.
     */
    function isDayDisabled(dateStr, list) {
        return disabledBy(dateStr, list).length > 0;
    }

    /** The entries of `list` that disable `dateStr` (strings and range items). */
    function disabledBy(dateStr, list) {
        var c = compileDisabled(list);
        var hits = [];
        if (c.days[dateStr]) hits.push(dateStr);
        if (c.ranges.length) {
            var b = dayBounds(dateStr);
            for (var i = 0; i < c.ranges.length; i++) {
                var r = c.ranges[i];
                if (r.from <= b[1] && r.to >= b[0]) hits.push(r.item);
            }
        }
        return hits;
    }

    /**
     * Days after the start that are too early to end on (start + minimum length).
     * flatpickr has no per-side minDate that also allows "same day", so these
     * are added to the end calendar's disable list instead.
     */
    function daysFromStartUntilMinDate(start, minLength) {
        var out = [];
        if (!start || !hasLength(minLength)) return out;
        var dayAfter = toMoment(start).startOf('day').add(1, 'd');
        var minEnd = addLength(toMoment(start).startOf('day'), minLength);
        var i = dayAfter.clone();
        while (i.isBefore(minEnd, 'day')) {
            out.push(i.format(DAY));
            i.add(1, 'd');
        }
        return out;
    }

    /**
     * Earliest day the rental may end on: the start day itself, or start + minimum length.
     * A stay of nights (nightly) always ends at least one day after its check-in.
     */
    function minEndDate(start, minLength, nightly) {
        var s = toMoment(start).startOf('day');
        if (nightly) {
            var floor = s.clone().add(1, 'd');
            if (hasLength(minLength)) {
                var mm = addLength(s.clone(), minLength);
                if (mm.isAfter(floor)) floor = mm;
            }
            return floor.format(DAY);
        }
        if (hasLength(minLength)) {
            var m = addLength(s.clone(), minLength);
            if (m.isAfter(s)) return m.format(DAY);
        }
        return s.format(DAY);
    }

    /** First fully booked day on or after the start (searching two years). */
    function firstFullyBookedFrom(start, bookedDates) {
        if (!start) return undefined;
        var set = {};
        (bookedDates || []).forEach(function (d) { set[d] = true; });
        var i = toMoment(start).startOf('day');
        for (var n = 0; n < 730; n++) {
            var key = i.format(DAY);
            if (set[key]) return key;
            i.add(1, 'd');
        }
        return undefined;
    }

    /**
     * Latest selectable day. Without a start: only the max-future-days cap.
     * With a start: also start + maximum length, and the first fully booked
     * day after the start (a rental cannot cross a day with no stock).
     * @returns {string|null} 'YYYY-MM-DD'
     */
    function maxDate(data, start, bookedDates) {
        var cands = [];
        if (data.maxFutureDaysDate) cands.push(moment(data.maxFutureDaysDate));
        if (start && hasLength(data.maxLength)) cands.push(addLength(toMoment(start), data.maxLength));
        if (start) {
            var fb = firstFullyBookedFrom(start, bookedDates);
            if (fb && data.nightly) {
                // a stay of nights may check out on the day the first sold night begins (the
                // cap is inclusive), less its own cleaning days, which must not reach it either
                cands.push(moment(fb, DAY).subtract(wholeDays(data.bufferAfterDays), 'd'));
            } else if (fb) {
                // the sold-out day itself is never an end (it is in the end list); a rental with
                // an after-buffer (turnaround) must also leave that buffer before it: a date
                // rental runs to the end of its last day, so any buffer takes whole days (1 day:
                // the day before the day before); a time rental can end early on its last day,
                // so only whole days of buffer count here (the time slots handle the hours)
                var mins = Number(data.bufferAfterMinutes) || 0;
                var timed = data.calendarType === 'datetime';
                var buf = mins > 0 ? (timed ? Math.floor(mins / 1440) : Math.ceil(mins / 1440)) : 0;
                cands.push(buf > 0 ? moment(fb, DAY).subtract(1 + buf, 'd') : moment(fb, DAY));
            }
        }
        if (!cands.length) return null;
        var min = cands.reduce(function (a, b) { return a.isBefore(b) ? a : b; });
        return min.format(DAY);
    }

    /**
     * The three disable lists the calendars use.
     *   both  : quantity-booked days + admin closed days (both sides)
     *   start : both + admin start-only closures + extraStart (more days that
     *           cannot start a rental, from the caller)
     *   end   : both + admin end-only closures + days before the minimum length
     */
    function disabledLists(data, quantity, start, extraStart) {
        if (data.nightly) return nightlyLists(data, quantity, start, extraStart);
        var booked = bookedDatesForQuantity(data, quantity);
        var both = booked.concat(data.disabled_dates || []);
        var startList = both.concat(extraStart || []).concat(data.disabled_dates_start || []);
        var endList = both.concat(start ? daysFromStartUntilMinDate(start, data.minLength) : []).concat(data.disabled_dates_end || []);
        return { booked: booked, both: both, start: startList, end: endList };
    }

    /* ---------------------------------------------------------- stays of nights */

    function wholeDays(x) {
        var n = Math.ceil(Number(x) || 0);
        return n > 0 ? n : 0;
    }

    /** Nights between two dates: check-out - check-in, in calendar days (never hours). */
    function nightsBetween(from, to) {
        return toMoment(to).startOf('day').diff(toMoment(from).startOf('day'), 'days');
    }

    /** @returns {Object<string, boolean>} night 'YYYY-MM-DD' => too few units for the quantity */
    function soldNights(data, quantity) {
        var set = {};
        bookedDatesForQuantity(data, quantity).forEach(function (d) { set[d] = true; });
        return set;
    }

    /**
     * The disable lists for a stay of nights (data.nightly): a stay is [check-in, check-out),
     * so a sold night blocks that day as a check-in but not as a check-out.
     *   start : a day whose nights [d - before, d + max(1, minimum) + after) are not all free,
     *           plus closures on both ends or on check-in, and the extra blocked starts passed in
     *   end   : closures on both ends or on check-out, and the days before the minimum end;
     *           sold nights are not in it -- maxDate() caps the end at the first one
     */
    function nightlyLists(data, quantity, start, extraStart) {
        var sold = soldNights(data, quantity);
        var booked = Object.keys(sold).sort();
        var before = wholeDays(data.bufferBeforeDays), after = wholeDays(data.bufferAfterDays);
        var minNights = hasLength(data.minLength) ? Math.max(1, nightsBetween(moment('2000-01-01', DAY), addLength(moment('2000-01-01', DAY), data.minLength))) : 1;
        var blockedStarts = {};
        booked.forEach(function (night) {
            // every check-in day d whose needed nights [d - before, d + minimum + after)
            // include this one: n - minimum - after < d <= n + before
            var n = moment(night, DAY);
            for (var k = -(minNights + after - 1); k <= before; k++) {
                blockedStarts[n.clone().add(k, 'd').format(DAY)] = true;
            }
        });
        var startList = Object.keys(blockedStarts).sort()
            .concat(data.disabled_dates || []).concat(extraStart || []).concat(data.disabled_dates_start || []);
        if (typeof data.inventoryQuantity === 'number' && normalizeQuantity(quantity) > data.inventoryQuantity) {
            // not that many units at all: no night can be sold
            startList = startList.concat([{ from: '1900-01-01', to: '2999-12-31' }]);
        }
        // the check-in day itself and every day before the minimum stay cannot be a check-out
        var tooSoon = [];
        if (start) {
            var minEnd = moment(minEndDate(start, data.minLength, true), DAY);
            for (var d = toMoment(start).startOf('day'); d.isBefore(minEnd, 'day'); d.add(1, 'd')) {
                tooSoon.push(d.format(DAY));
            }
        }
        var endList = (data.disabled_dates || []).concat(tooSoon).concat(data.disabled_dates_end || []);
        return { booked: booked, both: booked.concat(data.disabled_dates || []), start: startList, end: endList };
    }

    /**
     * How a day looks in a stay-of-nights calendar, for the quantity asked:
     *   free          nights d-1 and d both have room
     *   checkin-only  night d-1 sold, night d free: someone checks out that morning
     *   checkout-only night d-1 free, night d sold: someone checks in that day
     *   turnover      both sold, and one stay ends where another begins
     *   booked        both sold by the same stay
     */
    function dayState(data, quantity, dayStr) {
        var sold = soldNights(data, quantity);
        var prev = !!sold[moment(dayStr, DAY).subtract(1, 'd').format(DAY)];
        var cur = !!sold[dayStr];
        if (!prev && !cur) return 'free';
        if (prev && !cur) return 'checkin-only';
        if (!prev && cur) return 'checkout-only';
        return (data.turnover_dates || []).indexOf(dayStr) !== -1 ? 'turnover' : 'booked';
    }

    /* ----------------------------------------------------------------- times */

    /**
     * Time ranges [['HH:mm','HH:mm'], ...] on `day` that the requested quantity
     * is not available for. Port of sibookingTimepicker.js
     * updateFromDisabledTimes() / updateToDisabledTimes() (the two were
     * identical); a range blocks slots t with start <= t < end.
     */
    function disabledTimeRangesForDay(data, day, quantity) {
        var q = normalizeQuantity(quantity);
        var cur = toMoment(day).startOf('day');
        var out = [];
        (data.inventoryArray || []).forEach(function (b) {
            if (!(q > data.inventoryQuantity - b.q)) return;
            var s = moment(b.s), e = moment(b.e);
            var sSame = cur.isSame(s, 'day'), eSame = cur.isSame(e, 'day');
            if (sSame && eSame) {
                out.push([s.format('HH:mm'), e.format('HH:mm')]);
            } else if (sSame && e.isAfter(cur, 'day')) {
                out.push([s.format('HH:mm'), END_OF_DAY]);
            } else if (eSame && s.isBefore(e, 'day')) {
                out.push([START_OF_DAY, e.format('HH:mm')]);
            } else if (s.isBefore(cur, 'day') && e.isAfter(cur, 'day')) {
                // booking spans the whole day (the day itself is normally fully
                // booked already, but with more stock than one unit it may not be)
                out.push([START_OF_DAY, END_OF_DAY]);
            }
        });
        return out;
    }

    /** 'HH:mm' -> minutes since midnight */
    function toMinutes(hhmm) {
        var p = String(hhmm).split(':');
        return parseInt(p[0], 10) * 60 + parseInt(p[1] || '0', 10);
    }

    /** Slot times between store open and close (inclusive) at `interval` minutes. */
    function timeSlots(storeopen, storeclose, interval) {
        var step = parseInt(interval, 10);
        if (isNaN(step) || step < 5) step = 30;
        var open = toMinutes(storeopen || '08:00'), close = toMinutes(storeclose || '18:00');
        var out = [];
        for (var t = open; t <= close; t += step) {
            var h = Math.floor(t / 60), m = t % 60;
            out.push((h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m);
        }
        return out;
    }

    /**
     * Availability of each slot.
     * @param slots      ['HH:mm']
     * @param ranges     from disabledTimeRangesForDay()
     * @param opts.notBefore  'HH:mm' -- for a same-day return, slots at or before
     *                   the pick-up time are disabled with reason 'before-pickup'
     * @param opts.notAfter   'HH:mm' -- for a same-day pick-up when the return is
     *                   already chosen, slots at or after it are disabled
     * @returns [{time, disabled, reason}]  reason: 'booked' | 'before-pickup' | 'after-return' | null
     */
    function slotAvailability(slots, ranges, opts) {
        opts = opts || {};
        return (slots || []).map(function (t) {
            var mins = toMinutes(t);
            var reason = null;
            if (opts.notBefore && mins <= toMinutes(opts.notBefore)) reason = 'before-pickup';
            else if (opts.notAfter && mins >= toMinutes(opts.notAfter)) reason = 'after-return';
            else {
                (ranges || []).some(function (r) {
                    if (mins >= toMinutes(r[0]) && mins < toMinutes(r[1])) { reason = 'booked'; return true; }
                    return false;
                });
            }
            return { time: t, disabled: reason !== null, reason: reason };
        });
    }

    /** First enabled slot, or null. */
    function firstAvailableSlot(availability) {
        for (var i = 0; i < availability.length; i++) if (!availability[i].disabled) return availability[i].time;
        return null;
    }

    /* ----------------------------------------------------------------- steps */

    /**
     * The guided flow's steps for a calendar type.
     *  date            start, end
     *  datetime        start, starttime, end, endtime
     */
    function buildSteps(calendarType) {
        return calendarType === 'datetime' ? ['start', 'starttime', 'end', 'endtime'] : ['start', 'end'];
    }

    /** Whole days between two dates, at least 1 (same day = 1); for a stay of nights, the nights. */
    function dayCount(start, end, nightly) {
        var s = toMoment(start).startOf('day'), e = toMoment(end).startOf('day');
        return nightly ? Math.max(0, e.diff(s, 'days')) : Math.max(1, e.diff(s, 'days'));
    }

    return {
        DAY: DAY,
        normalizeQuantity: normalizeQuantity,
        bookedDatesForQuantity: bookedDatesForQuantity,
        unitsLeft: unitsLeft,
        addLength: addLength,
        hasLength: hasLength,
        inRange: inRange,
        isDayDisabled: isDayDisabled,
        disabledBy: disabledBy,
        compileDisabled: compileDisabled,
        daysFromStartUntilMinDate: daysFromStartUntilMinDate,
        minEndDate: minEndDate,
        firstFullyBookedFrom: firstFullyBookedFrom,
        maxDate: maxDate,
        disabledLists: disabledLists,
        disabledTimeRangesForDay: disabledTimeRangesForDay,
        timeSlots: timeSlots,
        slotAvailability: slotAvailability,
        firstAvailableSlot: firstAvailableSlot,
        toMinutes: toMinutes,
        buildSteps: buildSteps,
        dayCount: dayCount,
        nightsBetween: nightsBetween,
        dayState: dayState,
        soldNights: soldNights
    };
}));
