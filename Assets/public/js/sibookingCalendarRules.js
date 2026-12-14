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
 *   inventoryQuantity   stock level (99999 or more = not managed: Inventory::UNLIMITED)
 *   isComposite         server already filtered fullybooked_dates for the quantity
 *   disabled_dates      admin closed days that apply to start AND end ({from,to})
 *   disabled_dates_start / disabled_dates_end   closed days for one side only
 *   minDate, maxFutureDaysDate, minLength {quantity,type}, maxLength {quantity,type}
 *   storeopen / storeclose 'HH:mm'
 *   timed               a time-of-day calendar with a slot grid (not a stay of nights)
 *   dated               a date calendar for one product (no times, not a stay of nights)
 *   turnoverBeforeMinutes / turnoverAfterMinutes   the NEW rental's own turnover, exact
 *                       minutes (Model\Turnover); add-to-cart widens the rental by it
 *   buffer_days         [{date, quantity}] fully booked days only a turnover buffer fills,
 *                       with the units the rentals themselves have out (bufferDay())
 *
 * Behaviour that must not regress: a rental may run THROUGH an admin closed day. Closed days only
 * stop a rental from starting or ending on them. Fully booked days, on the
 * other hand, cannot be crossed: the end calendar is capped at the first fully
 * booked day after the chosen start.
 *
 * Works as a browser global (window.SibookingCalendarRules) and as a CommonJS
 * module; `moment` is taken from the global or from require('moment'). The
 * browser global is a plain object, so another script may add rules to it.
 *
 * Extending the rules (extend()): another script may hand the rules an object that changes
 * the closed days a rental's own start and end are checked against, adds days of its own
 * that cannot start or end one, and widens the time a rental holds its unit (days it spends
 * on the way out and back). With no extension every answer is exactly as before.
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

    /* ------------------------------------------------------------ extensions */

    /**
     * Rules another script adds: SibookingCalendarRules.extend(ext). `ext` may answer any of
     *   key(data)          -> string   what its other answers depend on besides `data` (a choice
     *                                  made on the page): the rules keep their caches per key
     *   lists(parts, data) -> parts    the closed days a rental's own start and end are checked
     *                                  against, { closed, closedStart, closedEnd } (data.disabled_dates,
     *                                  _start, _end), and { start, end }: more days that cannot start
     *                                  or end a rental (strings or { from, to, reason }). Return them,
     *                                  changed; return the same arrays for the same answer (each list
     *                                  is compiled once)
     *   hold(data, s, e)   -> { s, e } the minutes (absMinutes()) a rental from s to e holds its unit,
     *                                  before turnover: widen them by the time it is away. Only a
     *                                  wider answer is used. Not asked for stays of nights
     *   reach(data)        -> days     the most whole days hold() widens a rental by on either side
     *                                  (how far around a reservation a start is looked at)
     *   times(data, day, side) -> [[from, to], ...] | null   the windows ('HH:mm', from included,
     *                                  to not) a time on that side ('from' the pick-up, 'to' the
     *                                  return) of `day` ('YYYY-MM-DD') must fall inside; the slot
     *                                  grid refuses the others ('outside'). null: no limit
     * Extensions apply in the order they were added. Returns `ext`.
     */
    var extensions = [];
    function extend(ext) {
        if (ext && typeof ext === 'object' && extensions.indexOf(ext) === -1) extensions.push(ext);
        return ext;
    }

    /** The extensions' key() answers joined: '' when none answers. */
    function extensionKey(data) {
        var k = '';
        extensions.forEach(function (x) {
            if (typeof x.key === 'function') k += '|' + String(x.key(data));
        });
        return k;
    }

    /** Does an extension widen what a rental holds? */
    function holds() {
        return extensions.some(function (x) { return typeof x.hold === 'function'; });
    }

    /**
     * The minutes a rental from `s` to `e` (absMinutes(), before turnover) holds its unit:
     * [s, e] itself, or wider when an extension says so (hold()).
     * @returns {{s: number, e: number}}
     */
    function held(data, s, e) {
        var out = { s: s, e: e };
        extensions.forEach(function (x) {
            if (typeof x.hold !== 'function') return;
            var h = x.hold(data, out.s, out.e);
            if (!h || typeof h !== 'object') return;
            var hs = Number(h.s), he = Number(h.e);
            if (isFinite(hs) && hs < out.s) out.s = hs;
            if (isFinite(he) && he > out.e) out.e = he;
        });
        return out;
    }

    /**
     * The windows a time on `side` of `day` must fall inside, from every extension that answers
     * times() (a time must fit one window of each); null when none limits it.
     * @returns {Array<Array<string>>[]|null}
     */
    function timeWindows(data, dayStr, side) {
        var out = null;
        extensions.forEach(function (x) {
            if (typeof x.times !== 'function') return;
            var w = x.times(data, dayStr, side);
            if (Array.isArray(w)) (out = out || []).push(w);
        });
        return out;
    }

    /** The most whole days the extensions widen a rental by (reach()); 0 without one. */
    function reach(data) {
        var n = 0;
        extensions.forEach(function (x) {
            if (typeof x.reach !== 'function') return;
            var r = Math.ceil(Number(x.reach(data)) || 0);
            if (r > n) n = r;
        });
        return Math.min(n, 366);
    }

    /**
     * The closed days a rental's own start and end are checked against, and the extensions'
     * own days (lists()): { closed, closedStart, closedEnd, start, end }.
     */
    function listParts(data) {
        var parts = {
            closed: data.disabled_dates || [],
            closedStart: data.disabled_dates_start || [],
            closedEnd: data.disabled_dates_end || [],
            start: [],
            end: []
        };
        extensions.forEach(function (x) {
            if (typeof x.lists !== 'function') return;
            var p = x.lists(parts, data);
            if (!p || typeof p !== 'object') return;
            parts = {
                closed: p.closed || [],
                closedStart: p.closedStart || [],
                closedEnd: p.closedEnd || [],
                start: p.start || [],
                end: p.end || []
            };
        });
        return parts;
    }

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
            if (data.isComposite && !data.compositeUnits) {
                // a composite / bundle answer from before 1.0.13: the server already removed
                // the days with enough stock (since then it counts whole combinations,
                // compositeUnits, and the quantity rule below applies to it as to a product)
                out.push(booked.date);
            } else if (q > data.inventoryQuantity - booked.quantity) {
                out.push(booked.date);
            }
        });
        return out;
    }

    /**
     * Units still free on a day for the "n left" badge, or null when stock is
     * not managed (inventoryQuantity at Inventory::UNLIMITED, 99999) or the product is
     * a composite (the server only sends unavailable days for those).
     */
    function unitsLeft(data, dateStr) {
        if ((data.isComposite && !data.compositeUnits) || !data.inventoryQuantity || data.inventoryQuantity >= 99999) return null;
        var booked = 0;
        (data.fullybooked_dates || []).some(function (b) {
            if (b.date === dateStr) { booked = b.quantity; return true; }
            return false;
        });
        return Math.max(0, data.inventoryQuantity - booked);
    }

    /**
     * The most units (for a composite or bundle: whole combinations) that can be rented:
     * with no start day, the stock (data.inventoryQuantity); with dates, the fewest left on
     * any day from the start to the end day, both included (a date rental holds its end
     * day). null when stock is not counted (unmanaged stock, an answer from before 1.0.13
     * for a composite). Used to cap the quantity box of a composite or bundle rental.
     */
    function unitsCap(data, startDay, endDay) {
        if ((data.isComposite && !data.compositeUnits) || data.inventoryQuantity === undefined || data.inventoryQuantity === null || data.inventoryQuantity >= 99999) return null;
        var cap = Math.max(0, parseInt(data.inventoryQuantity, 10) || 0);
        if (!startDay || !cap) return cap;
        var cur = toMoment(startDay).startOf('day');
        var last = toMoment(endDay || startDay).startOf('day');
        if (last.isBefore(cur)) last = cur.clone();
        var left = {};
        (data.fullybooked_dates || []).forEach(function (b) {
            left[b.date] = Math.min(left[b.date] === undefined ? Infinity : left[b.date], cap - (parseInt(b.quantity, 10) || 0));
        });
        for (var guard = 0; !cur.isAfter(last, 'day') && guard < 3660; guard++) {
            var k = cur.format(DAY);
            if (left[k] !== undefined) cap = Math.min(cap, Math.max(0, left[k]));
            cur.add(1, 'd');
        }
        return cap;
    }

    /** Add a {quantity,type} length to a moment; min/h/d/w/m/y and plural spellings. */
    function addLength(m, len) {
        var out = toMoment(m);
        if (!len || len.quantity === undefined || len.quantity === '') return out;
        var q = parseFloat(len.quantity);
        if (isNaN(q)) return out;
        switch (len.type) {
            case 'minutes': case 'min': case 'mins': out.add(q, 'minutes'); break;
            case 'hours': case 'h': out.add(q, 'h'); break;
            case 'days': case 'd': out.add(q, 'd'); break;
            case 'weeks': case 'w': out.add(q, 'w'); break;
            case 'months': case 'm': out.add(q, 'M'); break; // a lowercase m is a month
            case 'years': case 'y': out.add(q, 'y'); break;
        }
        return out;
    }

    function hasLength(len) {
        return len && typeof len === 'object' && len.quantity !== undefined && len.quantity !== '' && len.quantity !== null;
    }

    /** Approximate positive length in minutes (0 when empty or invalid). */
    function lengthMinutes(len) {
        if (!hasLength(len)) return 0;
        var q = parseFloat(len.quantity);
        if (isNaN(q) || q <= 0) return 0;
        switch (len.type) {
            case 'minutes': case 'min': case 'mins': return q;
            case 'hours': case 'h': return q * 60;
            case 'days': case 'd': return q * MIN_PER_DAY;
            case 'weeks': case 'w': return q * MIN_PER_DAY * 7;
            case 'months': case 'm': return q * MIN_PER_DAY * 30;
            case 'years': case 'y': return q * MIN_PER_DAY * 365;
        }
        return 0;
    }

    /**
     * Does a timed rental [startDay fromTime, endDay toTime] satisfy minLength?
     * Mirrors Model\Availability::length() (2-minute grace).
     */
    function meetsMinLength(startDay, fromTime, endDay, toTime, minLength) {
        if (!hasLength(minLength) || !(parseFloat(minLength.quantity) > 0)) return true;
        var sDay = moment.isMoment(startDay) ? startDay.format(DAY) : String(startDay || '').slice(0, 10);
        var eDay = moment.isMoment(endDay) ? endDay.format(DAY) : String(endDay || '').slice(0, 10);
        var sAbs = absMinutes(sDay + (fromTime ? ' ' + fromTime : ' 00:00'));
        var eAbs = absMinutes(eDay + (toTime ? ' ' + toTime : ' 00:00'));
        if (isNaN(sAbs) || isNaN(eAbs)) return true;
        var minEnd = absMinutes(addLength(moment.utc(0).add(sAbs, 'minutes'), minLength).format('YYYY-MM-DD HH:mm'));
        return isNaN(minEnd) ? true : eAbs >= minEnd - 2;
    }

    /**
     * Does a timed rental [startDay fromTime, endDay toTime] stay within maxLength?
     * Mirrors Model\Availability::length() (2-minute grace).
     */
    function withinMaxLength(startDay, fromTime, endDay, toTime, maxLength) {
        if (!hasLength(maxLength) || !(parseFloat(maxLength.quantity) > 0)) return true;
        var sDay = moment.isMoment(startDay) ? startDay.format(DAY) : String(startDay || '').slice(0, 10);
        var eDay = moment.isMoment(endDay) ? endDay.format(DAY) : String(endDay || '').slice(0, 10);
        var sAbs = absMinutes(sDay + (fromTime ? ' ' + fromTime : ' 00:00'));
        var eAbs = absMinutes(eDay + (toTime ? ' ' + toTime : ' 00:00'));
        if (isNaN(sAbs) || isNaN(eAbs)) return true;
        var maxEnd = absMinutes(addLength(moment.utc(0).add(sAbs, 'minutes'), maxLength).format('YYYY-MM-DD HH:mm'));
        return isNaN(maxEnd) ? true : eAbs <= maxEnd + 2;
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
     * Days from the start that are too early to end on (start + minimum length): the days
     * strictly between the two, and the start day itself when the minimum is longer than
     * one day -- a same-day rental is one day long (the cart stores it 00:00 to 23:59), so
     * add-to-cart refuses it then (Model\Availability, AVAIL-03).
     * flatpickr has no per-side minDate that also allows "same day", so these
     * are added to the end calendar's disable list instead.
     */
    function daysFromStartUntilMinDate(start, minLength) {
        var out = [];
        if (!start || !hasLength(minLength)) return out;
        var dayAfter = toMoment(start).startOf('day').add(1, 'd');
        var minEnd = addLength(toMoment(start).startOf('day'), minLength);
        if (minEnd.isAfter(dayAfter, 'day')) out.push(toMoment(start).format(DAY));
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
     * A time-of-day calendar with the pick-up time known (pickupTime 'HH:mm'): also the
     * last day a return is possible before the next reservation (lastReturnDay()); a
     * date calendar: the last end day before it (lastEndDay()).
     * @returns {string|null} 'YYYY-MM-DD'
     */
    function maxDate(data, start, bookedDates, pickupTime, quantity) {
        var cands = [];
        if (data.maxFutureDaysDate) cands.push(moment(data.maxFutureDaysDate));
        if (start && hasLength(data.maxLength)) {
            if (pickupTime && data.timed) {
                var startDayStr = toMoment(start).format(DAY);
                var pickStr = startDayStr + ' ' + pickupTime;
                var pAbs = absMinutes(pickStr);
                if (!isNaN(pAbs)) {
                    var maxM = addLength(moment.utc(0).add(pAbs, 'minutes'), data.maxLength);
                    var maxDay = maxM.format(DAY);
                    if (maxDay > startDayStr && !slotsFor(data, maxDay, quantity, 'to', { pickup: pickStr }).some(function (s) { return !s.disabled; })) {
                        var prevDay = moment.utc(maxDay, DAY).subtract(1, 'd').format(DAY);
                        maxDay = prevDay < startDayStr ? startDayStr : prevDay;
                    }
                    cands.push(moment(maxDay, DAY));
                } else {
                    cands.push(addLength(toMoment(start), data.maxLength));
                }
            } else {
                cands.push(addLength(toMoment(start), data.maxLength));
            }
        }
        if (start && data.dated) {
            // a date rental runs to 23:59 of its last day: it must be back After minutes
            // before the next reservation it would reach (lastEndDay())
            var lastEnd = lastEndDay(data, toMoment(start).format(DAY), quantity);
            if (lastEnd) cands.push(moment(lastEnd, DAY));
        }
        if (start && pickupTime && data.timed) {
            // the pick-up is known: the rental must be back After minutes before the next
            // reservation it would reach, which may be a part of a day (returnCap())
            var lastDay = lastReturnDay(data, toMoment(start).format(DAY) + ' ' + pickupTime, quantity);
            if (lastDay) cands.push(moment(lastDay, DAY));
        }
        if (start) {
            var fb = firstFullyBookedFrom(start, bookedDates);
            if (fb && data.nightly) {
                // a stay of nights may check out on the day the first sold night begins (the
                // cap is inclusive), less its own cleaning days, which must not reach it either
                cands.push(moment(fb, DAY).subtract(wholeDays(data.bufferAfterDays), 'd'));
            } else if (fb && data.dated && data.returnDayFree) {
                // the store lets a rental start on the day another is returned: a rental of two
                // or more days holds up to its last day's 00:00, so it may end on the first
                // sold-out day itself, less its own turnover after in whole days (lastEndDay()
                // works the exact minutes out from the reservations)
                var minsFree = Number(data.bufferAfterMinutes) || 0;
                cands.push(moment(fb, DAY).subtract(minsFree > 0 ? Math.ceil(minsFree / 1440) : 0, 'd'));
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
     * (the closures as the extensions leave them, plus their own days: listParts())
     */
    function disabledLists(data, quantity, start, extraStart) {
        var parts = listParts(data);
        if (data.nightly) return nightlyLists(data, quantity, start, extraStart, parts);
        var booked = bookedDatesForQuantity(data, quantity);
        var both = booked.concat(parts.closed);
        // a date calendar: a day from which no rental the cart accepts can be made (the
        // new rental's own turnover reaches a reservation even on its shortest length)
        var noStart = data.dated ? noStartDays(data, quantity) : [];
        var startList = both.concat(extraStart || []).concat(parts.closedStart).concat(parts.start)
            // a time-of-day calendar: a day on which no pick-up time is left (the reservations
            // and the new rental's own turnover cover every slot) cannot start a rental either
            .concat(data.timed ? noPickupDays(data, quantity) : [])
            .concat(noStart);
        // a rental may end on a booked day when the store lets one start on the day another
        // is returned (data.returnDayFree): it holds that day only up to 00:00, and maxDate()
        // stops the end before the first day it would hold that has no unit left
        var endBase = data.dated && data.returnDayFree ? parts.closed : both;
        var endList = endBase.concat(start ? daysFromStartUntilMinDate(start, data.minLength) : []).concat(parts.closedEnd).concat(parts.end);
        return { booked: booked, both: both, start: startList, end: endList, noStart: noStart };
    }

    /**
     * Is this fully booked day one that only a turnover buffer fills, for the quantity asked
     * (W-26)? The rentals themselves leave enough units that day; the unit is being got ready
     * before one or turned round after one. The day stays blocked: only its title differs
     * ("Preparation day", not "Fully booked").
     */
    function bufferDay(data, quantity, dayStr) {
        var q = normalizeQuantity(quantity);
        var hit = null;
        (data.buffer_days || []).some(function (b) {
            if (b.date === dayStr) { hit = b; return true; }
            return false;
        });
        return !!hit && q <= (Number(data.inventoryQuantity) || 0) - (parseInt(hit.quantity, 10) || 0);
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
    function nightlyLists(data, quantity, start, extraStart, parts) {
        parts = parts || listParts(data);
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
            .concat(parts.closed).concat(extraStart || []).concat(parts.closedStart).concat(parts.start);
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
        var endList = parts.closed.concat(tooSoon).concat(parts.closedEnd).concat(parts.end);
        return { booked: booked, both: booked.concat(parts.closed), start: startList, end: endList };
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

    var MIN_PER_DAY = 1440;

    /** Minutes since 1970-01-01 00:00 of a floating 'YYYY-MM-DD[ HH:mm[:ss]]' (no time zone). */
    function absMinutes(str) {
        var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{1,2}):(\d{2}))?/.exec(String(str));
        if (!m) return NaN;
        return Math.round(Date.UTC(+m[1], +m[2] - 1, +m[3]) / 60000) + (m[4] ? (+m[4]) * 60 + (+m[5]) : 0);
    }

    /** 'YYYY-MM-DD' of the day an absMinutes() value falls on. */
    function dayOf(abs) {
        return new Date(Math.floor(abs / MIN_PER_DAY) * 86400000).toISOString().slice(0, 10);
    }

    /** 'HH:mm' of minutes since midnight; 1440 is '24:00', the end of the day. */
    function hhmm(mins) {
        var h = Math.floor(mins / 60), m = mins % 60;
        return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m;
    }

    /**
     * The NEW rental's own turnover, exact minutes (Ajax\Calendar::turnoverMinutes(), from
     * Model\Turnover, the conversion add-to-cart and the stored reservations use).
     * @returns {{before: number, after: number}}
     */
    function turnoverMinutes(data) {
        var b = parseInt(data && data.turnoverBeforeMinutes, 10), a = parseInt(data && data.turnoverAfterMinutes, 10);
        return { before: b > 0 ? b : 0, after: a > 0 ? a : 0 };
    }

    /**
     * The reservations the requested quantity cannot share, in absolute minutes [{s, e}]
     * (inventoryArray, each already widened by its own turnover when it was written).
     * Cached per data object and quantity: the pick-up days and the return cap ask often.
     */
    var fullCache = typeof WeakMap === 'function' ? new WeakMap() : null;
    function cacheFor(data) {
        if (!fullCache || !data || typeof data !== 'object') return null;
        var c = fullCache.get(data);
        if (!c || c.list !== data.inventoryArray || c.before !== data.turnoverBeforeMinutes || c.after !== data.turnoverAfterMinutes || c.qty !== data.inventoryQuantity) {
            c = { list: data.inventoryArray, before: data.turnoverBeforeMinutes, after: data.turnoverAfterMinutes, qty: data.inventoryQuantity };
            fullCache.set(data, c);
        }
        return c;
    }
    function fullReservations(data, quantity) {
        var q = normalizeQuantity(quantity);
        var c = cacheFor(data);
        if (c && c['full' + q]) return c['full' + q];
        var out = [];
        (data.inventoryArray || []).forEach(function (b) {
            if (!b || !(q > data.inventoryQuantity - b.q)) return;
            var s = absMinutes(b.s), e = absMinutes(b.e);
            if (!isNaN(s) && !isNaN(e) && e > s) out.push({ s: s, e: e });
        });
        if (c) c['full' + q] = out;
        return out;
    }

    /**
     * Time ranges [['HH:mm','HH:mm'], ...] on `day` that the requested quantity
     * is not available for, the reservations as they are stored. Port of
     * sibookingTimepicker.js updateFromDisabledTimes() / updateToDisabledTimes()
     * (the two were identical); a range blocks slots t with start <= t < end.
     * The slot grid itself is slotsFor(), which also counts the new rental's own
     * turnover.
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

    /**
     * Does add-to-cart refuse the rental [pickup, ret] (absolute minutes) for the quantity?
     * Its own rule (Includes\Validation::validate_dates()): the rental widened by the new
     * rental's turnover, [pickup - before, ret + after], may not overlap a reservation the
     * quantity cannot share -- strictly, so a window that only touches one is accepted.
     */
    function refusedWindow(full, tm, pickup, ret) {
        for (var i = 0; i < full.length; i++) {
            if (pickup - tm.before < full[i].e && ret + tm.after > full[i].s) return true;
        }
        return false;
    }

    /**
     * 'HH:mm' before which no pick-up on `dayStr` is accepted: on minDate's own day, minDate's
     * time (now plus the start padding; add-to-cart refuses "The start date is too early"),
     * a part minute rounded up. null on any other day.
     */
    function earliestPickupTime(data, dayStr) {
        if (!data.minDate || String(data.minDate).slice(0, 10) !== dayStr) return null;
        var m = /[ T](\d{1,2}):(\d{2})(?::(\d{2}))?/.exec(String(data.minDate));
        if (!m) return null;
        var mins = (+m[1]) * 60 + (+m[2]) + (m[3] && +m[3] > 0 ? 1 : 0);
        return mins > 0 ? hhmm(Math.min(mins, MIN_PER_DAY)) : null;
    }

    /**
     * One side's slot grid on one day, as the customer sees it: [{time, disabled, reason}]
     * (the shape slotAvailability() returns). The slots stay on the increment grid from
     * store open. A slot is refused ('booked') exactly when add-to-cart would refuse the
     * rental it makes (refusedWindow()), with the other end
     *   ctx.pickup / ctx.ret 'YYYY-MM-DD HH:mm'  the pick-up (for the return grid) or the
     *                        return (for the pick-up grid) when it is already chosen;
     *   otherwise the nearest the grid could offer: the next slot after a pick-up (or the
     *                        first of the next day), the slot before a return (or the last
     *                        of the day before) -- a pick-up after which no return can be
     *                        made, or a return no pick-up can reach, is not offered.
     * So a pick-up waits the new rental's Before minutes after a reservation (as stored,
     * with its own turnover) ends, and a return exactly After minutes before the next one
     * starts is offered. Also: the return grid refuses the pick-up time itself and earlier
     * on the pick-up day ('before-pickup'), the pick-up grid refuses times before minDate on
     * its day ('too-early'), and either grid refuses times outside an extension's windows
     * (times(), 'outside').
     *   ctx.length {quantity, type}  (Lite 1.0.22) the pick-up grid of a rental whose end follows
     *                        its start by a fixed length (addLength()): each start is checked with
     *                        the whole rental, start to start + length, past midnight too; a start
     *                        free itself whose length runs into a booking is refused 'too-long'.
     */
    function slotsFor(data, day, quantity, side, ctx) {
        ctx = ctx || {};
        var dayStr = toMoment(day).format(DAY);
        var d0 = absMinutes(dayStr);
        var slots = timeSlots(data.storeopen, data.storeclose, (data.ui && data.ui.slotInterval) || data.timeIncrement);
        var opts = {};
        if (side === 'to' && ctx.pickup && String(ctx.pickup).slice(0, 10) === dayStr) opts.notBefore = String(ctx.pickup).slice(11, 16);
        if (side !== 'to') {
            var early = earliestPickupTime(data, dayStr);
            if (early) opts.notEarlierThan = early;
        }
        var av = slotAvailability(slots, [], opts);
        if (!slots.length) return av;
        var limits = timeWindows(data, dayStr, side === 'to' ? 'to' : 'from');
        if (limits) {
            av.forEach(function (slot) {
                if (slot.disabled) return;
                var m = toMinutes(slot.time);
                var inside = limits.every(function (list) {
                    return list.some(function (w) {
                        var to = w[1] === '24:00' ? MIN_PER_DAY : toMinutes(w[1]);
                        return m >= toMinutes(w[0]) && m < to;
                    });
                });
                if (!inside) { slot.disabled = true; slot.reason = 'outside'; }
            });
        }
        var tm = turnoverMinutes(data);
        var full = fullReservations(data, quantity);
        var first = toMinutes(slots[0]), last = toMinutes(slots[slots.length - 1]);
        var other = absMinutes(side === 'to' ? ctx.pickup : ctx.ret);
        var span = side !== 'to' && hasLength(ctx.length) && parseFloat(ctx.length.quantity) > 0 ? ctx.length : null;
        var minEndAbs = null, maxEndAbs = null;
        if (side === 'to' && !isNaN(other)) {
            if (hasLength(data.minLength) && parseFloat(data.minLength.quantity) > 0) {
                var minM = absMinutes(addLength(moment.utc(0).add(other, 'minutes'), data.minLength).format('YYYY-MM-DD HH:mm'));
                if (!isNaN(minM)) minEndAbs = minM;
            }
            if (hasLength(data.maxLength) && parseFloat(data.maxLength.quantity) > 0) {
                var maxM = absMinutes(addLength(moment.utc(0).add(other, 'minutes'), data.maxLength).format('YYYY-MM-DD HH:mm'));
                if (!isNaN(maxM)) maxEndAbs = maxM;
            }
        }
        av.forEach(function (slot, i) {
            if (slot.disabled) return;
            var t = d0 + toMinutes(slot.time);
            if (minEndAbs !== null && t < minEndAbs) {
                slot.disabled = true;
                slot.reason = 'too-short';
                return;
            }
            if (maxEndAbs !== null && t > maxEndAbs) {
                slot.disabled = true;
                slot.reason = 'too-long';
                return;
            }
            var o = other;
            if (isNaN(o)) {
                if (side === 'to') o = i > 0 ? d0 + toMinutes(slots[i - 1]) : d0 - MIN_PER_DAY + last;
                else o = i < slots.length - 1 ? d0 + toMinutes(slots[i + 1]) : d0 + MIN_PER_DAY + first;
            }
            if (span) {
                // the whole fixed-length rental, as add-to-cart checks it (Shopify's spanBlocked(), A-Z D13):
                // 'booked' when the start's own minute is taken, 'too-long' when only the length runs into one
                var end = absMinutes(addLength(moment.utc(0).add(t, 'minutes'), span).format('YYYY-MM-DD HH:mm'));
                var ws = held(data, t, isNaN(end) ? t + 1 : Math.max(t + 1, end));
                if (refusedWindow(full, tm, ws.s, ws.e)) {
                    slot.disabled = true;
                    slot.reason = refusedWindow(full, tm, t, t + 1) ? 'booked' : 'too-long';
                }
                return;
            }
            var w = side === 'to' ? held(data, o, t) : held(data, t, o);
            var refused = refusedWindow(full, tm, w.s, w.e);
            if (refused) { slot.disabled = true; slot.reason = 'booked'; }
        });
        return av;
    }

    /**
     * Days on which the pick-up grid has no time left (slotsFor(..., 'from')): the
     * reservations the quantity cannot share and the new rental's own turnover cover every
     * slot, or it is minDate's day and its remaining slots are too early. Only the days
     * around the ends of a reservation's widened window [s - after, e + before) are worked
     * out slot by slot; the days wholly inside it are simply covered.
     * @returns {string[]} 'YYYY-MM-DD'
     */
    function noPickupDays(data, quantity) {
        var q = normalizeQuantity(quantity);
        var c = cacheFor(data);
        var npKey = 'np' + q + extensionKey(data);
        if (c && c[npKey] && c.minDate === data.minDate && c.hours === data.storeopen + '-' + data.storeclose) return c[npKey];
        var tm = turnoverMinutes(data);
        var far = reach(data);
        var edge = {}, inside = {};
        fullReservations(data, q).forEach(function (r) {
            var first = Math.floor((r.s - tm.after) / MIN_PER_DAY), last = Math.floor((r.e + tm.before - 1) / MIN_PER_DAY);
            // the day before can lose its last pick-up too (no return left before the
            // reservation), and the day after is where the pick-ups come back; an extension's
            // hold reaches `far` days further each way
            for (var k = 0; k <= 1 + far; k++) edge[first - k] = edge[last + k] = true;
            // at most ten years of whole days from one reservation (a subscription reserves two)
            for (var d = first + 1, n = 0; d < last && n < 3660; d++, n++) inside[d] = true;
        });
        if (data.minDate) {
            var md = absMinutes(String(data.minDate).slice(0, 10));
            if (!isNaN(md)) edge[Math.floor(md / MIN_PER_DAY)] = true;
        }
        var out = [];
        Object.keys(inside).forEach(function (d) { if (!edge[d]) out.push(dayOf(d * MIN_PER_DAY)); });
        Object.keys(edge).forEach(function (d) {
            var dayStr = dayOf(d * MIN_PER_DAY);
            var free = slotsFor(data, dayStr, q, 'from').some(function (s) { return !s.disabled; });
            if (!free) out.push(dayStr);
        });
        out.sort();
        if (c) { c[npKey] = out; c.minDate = data.minDate; c.hours = data.storeopen + '-' + data.storeclose; }
        return out;
    }

    /**
     * The latest return for a rental picked up at `pickup` ('YYYY-MM-DD HH:mm'): After
     * minutes before the first reservation the quantity cannot share that it would reach
     * (one ending after pickup - Before), as absolute minutes; null when none follows.
     */
    function returnCap(data, pickup, quantity) {
        var P = absMinutes(pickup);
        if (isNaN(P)) return null;
        var tm = turnoverMinutes(data);
        var from = held(data, P, P).s;
        var cap = null;
        fullReservations(data, quantity).forEach(function (r) {
            if (r.e > from - tm.before) {
                var c = r.s - tm.after;
                if (cap === null || c < cap) cap = c;
            }
        });
        return cap;
    }

    /**
     * The last day the end calendar offers for a rental picked up at `pickup`: the day of
     * returnCap() when a return slot is left on it at or before the cap, else the day
     * before (never before the pick-up day). null when nothing caps it.
     * @returns {string|null} 'YYYY-MM-DD'
     */
    function lastReturnDay(data, pickup, quantity) {
        var cap = returnCap(data, pickup, quantity);
        if (cap === null) return null;
        var pickDay = String(pickup).slice(0, 10);
        var capDay = dayOf(cap);
        if (capDay < pickDay) return pickDay;
        if (slotsFor(data, capDay, quantity, 'to', { pickup: pickup }).some(function (s) { return !s.disabled; })) return capDay;
        var prev = dayOf(Math.floor(cap / MIN_PER_DAY) * MIN_PER_DAY - MIN_PER_DAY);
        if (holds()) {
            // an extension's hold after the return: walk back to a day with a return left
            for (var n = 0, far = reach(data); n < far && prev > pickDay; n++) {
                if (slotsFor(data, prev, quantity, 'to', { pickup: pickup }).some(function (s) { return !s.disabled; })) break;
                prev = dayOf(absMinutes(prev) - MIN_PER_DAY);
            }
        }
        return prev < pickDay ? pickDay : prev;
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
     * @param opts.notEarlierThan 'HH:mm' -- slots before it are disabled with reason
     *                   'too-early' (a pick-up on minDate's day, earliestPickupTime())
     * @returns [{time, disabled, reason}]  reason: 'booked' | 'before-pickup' | 'after-return' | 'too-early' | null
     */
    function slotAvailability(slots, ranges, opts) {
        opts = opts || {};
        return (slots || []).map(function (t) {
            var mins = toMinutes(t);
            var reason = null;
            if (opts.notBefore && mins <= toMinutes(opts.notBefore)) reason = 'before-pickup';
            else if (opts.notAfter && mins >= toMinutes(opts.notAfter)) reason = 'after-return';
            else if (opts.notEarlierThan && mins < toMinutes(opts.notEarlierThan)) reason = 'too-early';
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

    /**
     * Does the product have any sub-day rate period (< 24h / 1440 min)?
     * Used by same-day-first `auto` mode so hourly/sub-day products skip the redundant
     * return-date grid while day-only rentals (e.g. $85/day campervans) stay classic 4-step.
     */
    function hasSubDayRate(data) {
        if (!data || typeof data !== 'object') return false;
        if (Array.isArray(data.durationTiers)) {
            if (data.durationTiers.some(function (m) { var n = Number(m); return isFinite(n) && n > 0 && n < MIN_PER_DAY; })) {
                return true;
            }
        }
        if (Array.isArray(data.rates)) {
            return data.rates.some(function (r) {
                if (!r || !r.period) return false;
                var m = /^\s*(\d+)\s*(min|mins|minute|minutes|h|hr|hrs|hour|hours)\s*$/i.exec(String(r.period));
                if (!m) return false;
                var n = parseInt(m[1], 10);
                var mins = /^m/i.test(m[2]) ? n : n * 60;
                return mins > 0 && mins < MIN_PER_DAY;
            });
        }
        return false;
    }

    /**
     * Quick duration chips for a same-day return, strictly derived from `slots` (the output of
     * slotsFor(..., 'to')). Never invents off-grid times or bypasses bookings, buffers, minLength
     * or maxLength.
     *
     * Rules:
     *  - Candidate durations come from sub-day tiers (< 1440 min); flat hourly ([60] or empty)
     *    falls back to [60, 120, 240] (1h, 2h, 4h).
     *  - Appends "Until close" (`kind: 'until_close'`) when storeClose > storeOpen (omitted for
     *    overnight stores where close <= open) and closing time is an enabled slot not already covered.
     *  - Hides chips that run past closing, exceed maxLength, or hit a booking/buffer/outside window.
     *  - When a mid-day booking/buffer hides a longer candidate chip AND a later enabled slot exists
     *    past the longest remaining chip, appends one `kind: 'longest_available'` chip for the last
     *    enabled slot before the block.
     *  - Returns [] when fewer than 2 chips are available (hide the entire strip).
     *
     * @param {Array<{time:string,disabled:boolean,reason:string|null}>} slots
     * @param {number[]} tiers          sub-day tier durations in minutes (no prices)
     * @param {string}   storeOpen      'HH:mm'
     * @param {string}   storeClose     'HH:mm'
     * @param {object}   maxLength      {quantity, type} or empty
     * @param {string}   [pickupTime]   'HH:mm' (derived from last 'before-pickup' slot when omitted)
     * @returns {Array<{kind:'duration'|'until_close'|'longest_available', minutes:number, endTime:string}>}
     */
    function computeDurationChips(slots, tiers, storeOpen, storeClose, maxLength, pickupTime) {
        if (!Array.isArray(slots) || !slots.length) return [];
        var allByTime = {};
        var enabled = [];
        var derivedPickup = null;
        for (var i = 0; i < slots.length; i++) {
            var s = slots[i];
            if (!s || !s.time) continue;
            allByTime[s.time] = s;
            if (!s.disabled) enabled.push(s);
            if (s.reason === 'before-pickup') derivedPickup = s.time;
        }
        if (!enabled.length) return [];
        var pickStr = pickupTime || derivedPickup;
        if (!pickStr) return [];
        var pickupMins = toMinutes(pickStr);
        if (isNaN(pickupMins)) return [];

        var openMins = toMinutes(storeOpen || '08:00');
        var closeMins = toMinutes(storeClose || '18:00');
        var isOvernight = !(closeMins > openMins);
        var maxMins = lengthMinutes(maxLength) || Infinity;

        var cleanTiers = [];
        if (Array.isArray(tiers)) {
            tiers.forEach(function (v) {
                var n = Math.round(Number(v));
                if (isFinite(n) && n > 0 && n < MIN_PER_DAY && cleanTiers.indexOf(n) === -1) cleanTiers.push(n);
            });
            cleanTiers.sort(function (a, b) { return a - b; });
        }
        var candidates = (!cleanTiers.length || (cleanTiers.length === 1 && cleanTiers[0] === 60))
            ? [60, 120, 240]
            : cleanTiers;

        var chips = [];
        var seenEnd = {};
        var hadBookingBlock = false;
        var longestNormalMins = 0;

        candidates.forEach(function (dur) {
            if (dur > maxMins) return;
            var targetMins = pickupMins + dur;
            if (!isOvernight && targetMins > closeMins) return;
            if (targetMins >= MIN_PER_DAY) return;
            var tStr = hhmm(targetMins);
            var slot = allByTime[tStr];
            if (!slot) return;
            if (!slot.disabled) {
                if (!seenEnd[tStr]) {
                    seenEnd[tStr] = true;
                    chips.push({ kind: 'duration', minutes: dur, endTime: tStr });
                    if (dur > longestNormalMins) longestNormalMins = dur;
                }
            } else if (slot.reason === 'booked' || slot.reason === 'outside') {
                hadBookingBlock = true;
            }
        });

        if (!isOvernight) {
            var closeDur = closeMins - pickupMins;
            if (closeDur > 0 && closeDur <= maxMins) {
                var closeStr = hhmm(closeMins);
                var closeSlot = allByTime[closeStr];
                if (closeSlot) {
                    if (!closeSlot.disabled) {
                        if (!seenEnd[closeStr]) {
                            seenEnd[closeStr] = true;
                            chips.push({ kind: 'until_close', minutes: closeDur, endTime: closeStr });
                            if (closeDur > longestNormalMins) longestNormalMins = closeDur;
                        }
                    } else if (closeSlot.reason === 'booked' || closeSlot.reason === 'outside') {
                        hadBookingBlock = true;
                    }
                }
            }
        }

        if (hadBookingBlock) {
            // Find the last enabled slot in the contiguous/available window before the block
            // (all slots in slotsFor('to') past a blocking reservation are already marked 'booked',
            // so the last enabled slot is the exact end of the longest available same-day rental).
            var lastEnabled = enabled[enabled.length - 1];
            var lastDur = toMinutes(lastEnabled.time) - pickupMins;
            if (lastDur > 0 && lastDur > longestNormalMins && !seenEnd[lastEnabled.time]) {
                seenEnd[lastEnabled.time] = true;
                chips.push({ kind: 'longest_available', minutes: lastDur, endTime: lastEnabled.time });
            }
        }

        return chips.length >= 2 ? chips : [];
    }

    /* ---------------------------------------------------- a date calendar */

    /**
     * Does add-to-cart refuse the date rental [startDay, endDay] ('YYYY-MM-DD') for the
     * quantity? A date rental holds the unit from its start day 00:00 to its end day 23:59
     * (Model\Buffer: a date-only end is 23:59 of its last day), widened by the new rental's
     * own turnover, and may not overlap a reservation the quantity cannot share
     * (refusedWindow(), strictly). The same rule the slot grid follows, on whole days.
     */
    function dateRentalRefused(data, quantity, startDay, endDay) {
        var s = absMinutes(toMoment(startDay).format(DAY)), e = absMinutes(toMoment(endDay).format(DAY));
        if (isNaN(s) || isNaN(e)) return false;
        var h = held(data, s, dateRentalEnd(data, s, e));
        return refusedWindow(fullReservations(data, quantity), turnoverMinutes(data), h.s, h.e);
    }

    /**
     * The minute a date rental from day-start `s` to day-start `e` (absMinutes) holds its
     * unit until, before turnover: its last day's 23:59 -- or, when the store lets a rental
     * start on the day another is returned (data.returnDayFree, Model\Buffer::startOnReturnDay()),
     * its last day's 00:00 for a rental of two or more days (a same-day rental holds its day).
     */
    function dateRentalEnd(data, s, e) {
        return data.returnDayFree && e > s ? e : e + MIN_PER_DAY - 1;
    }

    /**
     * The first end day the end calendar lets a start have, bookings aside: the start day
     * itself (a same-day rental) unless the minimum length is longer than a day or it is
     * closed for returns -- then the first day after it that is neither too soon
     * (daysFromStartUntilMinDate()) nor closed.
     */
    function firstEndDay(data, startDay) {
        var parts = listParts(data);
        var closed = parts.closed.concat(parts.closedEnd).concat(parts.end);
        var tooSoon = {};
        daysFromStartUntilMinDate(startDay, data.minLength).forEach(function (d) { tooSoon[d] = true; });
        var d = moment(toMoment(startDay).format(DAY), DAY);
        for (var n = 0; n < 400; n++, d.add(1, 'd')) {
            var key = d.format(DAY);
            if (!tooSoon[key] && !(closed.length && isDayDisabled(key, closed))) return key;
        }
        return toMoment(startDay).format(DAY);
    }

    /**
     * Days a date rental cannot start on (data.dated): add-to-cart refuses even the
     * shortest rental from them, to firstEndDay() -- the day after a reservation when the
     * new rental's own turnover before (or the reservation's after-turnover under a day)
     * reaches back into it, the day before one when its turnover after reaches forward.
     * Only the days a rental closed for returns could push into a reservation are worked
     * out one by one; the days on which even a one-day rental overlaps it are simply refused.
     * @returns {string[]} 'YYYY-MM-DD'
     */
    function noStartDays(data, quantity) {
        var q = normalizeQuantity(quantity);
        var c = cacheFor(data);
        var key = 'ns' + q + '|' + JSON.stringify([data.minLength || '', data.disabled_dates_end || [], (data.disabled_dates || []).length]) + extensionKey(data);
        if (c && c[key]) return c[key];
        var tm = turnoverMinutes(data);
        var span = 0;
        if (hasLength(data.minLength)) {
            span = Math.max(0, nightsBetween(moment('2000-01-01', DAY), addLength(moment('2000-01-01', DAY), data.minLength)));
        }
        // closed return days can push the first end day on; look back far enough for them
        var parts = listParts(data);
        var skip = parts.closed.length + parts.closedEnd.length + parts.end.length ? 62 : 0;
        // an extension's hold reaches this many days further each way
        var far = reach(data);
        var always = {}, check = {};
        fullReservations(data, q).forEach(function (r) {
            // a start S is refused whatever its end once S 23:59 + after > s (and S 00:00 - before < e)
            var firstAlways = Math.floor((r.s - tm.after - (MIN_PER_DAY - 1)) / MIN_PER_DAY) + 1;
            var last = Math.floor((r.e + tm.before - 1) / MIN_PER_DAY);
            for (var d = firstAlways, n = 0; d <= last && n < 3660; d++, n++) always[d] = true;
            // before it: a longer shortest rental (the minimum length, closed return days) reaches it
            for (var k = firstAlways - span - skip - far - 1; k < firstAlways; k++) check[k] = true;
            // after it: the days whose time away before their start reaches back into it
            for (var j = last + 1; j <= last + far; j++) check[j] = true;
        });
        var out = Object.keys(always).map(function (d) { return dayOf(d * MIN_PER_DAY); });
        Object.keys(check).forEach(function (d) {
            if (always[d]) return;
            var dayStr = dayOf(d * MIN_PER_DAY);
            if (dateRentalRefused(data, q, dayStr, firstEndDay(data, dayStr))) out.push(dayStr);
        });
        out.sort();
        if (c) c[key] = out;
        return out;
    }

    /**
     * The last end day for a date rental starting on `startDay`: its 23:59 plus the new
     * rental's After minutes may not pass the start of the first reservation it would reach
     * (one ending after the start's 00:00 less Before). null when none follows.
     * @returns {string|null} 'YYYY-MM-DD'
     */
    function lastEndDay(data, startDay, quantity) {
        var P = absMinutes(startDay);
        if (isNaN(P)) return null;
        var tm = turnoverMinutes(data);
        var from = held(data, P, P + MIN_PER_DAY - 1).s;
        var cap = null;
        fullReservations(data, quantity).forEach(function (r) {
            if (r.e > from - tm.before && (cap === null || r.s < cap)) cap = r.s;
        });
        if (cap === null) return null;
        // held to 23:59 of the last day, or to its 00:00 when the return day is free
        // (dateRentalEnd(); a same-day rental still runs to 23:59, which the start list covers)
        var lastMinute = data.returnDayFree ? 0 : MIN_PER_DAY - 1;
        var last = dayOf(Math.floor((cap - tm.after - lastMinute) / MIN_PER_DAY) * MIN_PER_DAY);
        if (holds()) {
            // an extension's hold after the end (the way back): walk back to the last end day
            // whose held window still ends After minutes before the reservation
            for (var n = 0, far = reach(data); n <= far && last > startDay; n++) {
                var L = absMinutes(last);
                if (held(data, P, dateRentalEnd(data, P, L)).e + tm.after <= cap) break;
                last = dayOf(L - MIN_PER_DAY);
            }
        }
        return last < startDay ? startDay : last;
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
    function dayCount(start, end, nightly, chargeReturnDay) {
        var s = toMoment(start).startOf('day'), e = toMoment(end).startOf('day');
        if (nightly) return Math.max(0, e.diff(s, 'days'));
        // "Also charge the return day" (data.chargeReturnDay): the 1st to the 3rd is 3 days
        if (chargeReturnDay && e.diff(s, 'days') > 0) return e.diff(s, 'days') + 1;
        return Math.max(1, e.diff(s, 'days'));
    }

    /**
     * The days the booking summary says (B07): once the price for these very dates is in, the
     * days that price charged (Ajax\Price::quote()'s `days`, from the pricing engine), so the
     * summary and the price are one answer; before it arrives, dayCount(). A stay of nights
     * always counts its nights. quote: the last answer for the current selection, or null.
     */
    function summaryDays(start, end, nightly, chargeReturnDay, quote) {
        if (!nightly && quote && parseInt(quote.days, 10) > 0
            && String(quote.start || '').slice(0, 10) === toMoment(start).format(DAY)
            && String(quote.end || '').slice(0, 10) === toMoment(end).format(DAY)) {
            return parseInt(quote.days, 10);
        }
        return dayCount(start, end, nightly, chargeReturnDay);
    }

    /**
     * Hours from one day and time to another on the wall clock, as the store prices them (W05).
     * A moment diff counts elapsed time in the visitor's own time zone, so a rental over the
     * autumn clock change ran 73 hours and was labelled 4 days while it was priced as 3.
     * @param {string|moment} startDay 'YYYY-MM-DD' (or a moment)
     * @param {string} fromTime 'HH:mm'
     * @param {string|moment} endDay
     * @param {string} toTime
     * @returns {number}
     */
    function wallHours(startDay, fromTime, endDay, toTime) {
        var day = function (d) { return moment.isMoment(d) ? d.format(DAY) : String(d).slice(0, 10); };
        return (absMinutes(day(endDay) + ' ' + toTime) - absMinutes(day(startDay) + ' ' + fromTime)) / 60;
    }

    /**
     * The pick-up and return times a remembered range starts the time pickers at.
     *
     * A remembered time inside the store's hours is kept; outside them the pick-up starts at
     * the opening time and the return at the closing time. A range remembered without times
     * (a date search: 00:00 to 23:59, or to 00:00) over more than one day picks up and returns
     * at the opening time (W01): a search card prices Saturday to Sunday as one day, and opening
     * Saturday to closing Sunday was priced as two on the product page a click later.
     *
     * @param {string} from 'YYYY-MM-DD HH:mm[:ss]' (the session's fromdate)
     * @param {string} to   'YYYY-MM-DD HH:mm[:ss]' (todate)
     * @param {string} storeopen  'HH:mm[:ss]'
     * @param {string} storeclose 'HH:mm[:ss]'
     * @returns {{from: string, to: string}} 'HH:mm' each
     */
    function initialTimes(from, to, storeopen, storeclose) {
        var f = toMoment(from), t = toMoment(to);
        var open = toMinutes(storeopen || '08:00'), close = toMinutes(storeclose || '18:00');
        var mins = function (m) { return m.hours() * 60 + m.minutes(); };
        var inside = function (m) { var x = mins(m); return x >= open && x <= close; };
        var dateOnly = mins(f) === 0 && (mins(t) === 0 || mins(t) === MIN_PER_DAY - 1) && t.isAfter(f, 'day');
        if (dateOnly) return { from: hhmm(open), to: hhmm(open) };
        return {
            from: inside(f) ? f.format('HH:mm') : hhmm(open),
            to: inside(t) ? t.format('HH:mm') : hhmm(close)
        };
    }


    /**
     * Day prices on demand (Ajax\\Calendar::forPage()): the days to load so that the month on show
     * and the `ahead` months after it have their prices before the visitor gets there.
     *
     * @param {{first:string,last:string,from:string,to:string}} win sibooking.data.dayPricesWindow:
     *        the year the prices cover and the days the page printed (Y-m-d)
     * @param {Array<string[]>} loaded [[from, to], ...] the days loaded (or asked for) since
     * @param {string} viewDay any day ('YYYY-MM-DD') of the month on show
     * @param {number} ahead   how many months after it
     * @return {{from:string,to:string}|null} the first run of months not loaded yet, whole months
     *         inside the year, or null when nothing is missing
     */
    function dayPricesToLoad(win, loaded, viewDay, ahead) {
        if (!win || !win.first || !win.last || !viewDay || !/^\d{4}-\d{2}/.test(viewDay)) { return null; }
        var have = [[win.from, win.to]].concat(loaded || []);
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        var ymd = function (dt) { return dt.getUTCFullYear() + '-' + pad(dt.getUTCMonth() + 1) + '-' + pad(dt.getUTCDate()); };
        var y = parseInt(viewDay.slice(0, 4), 10), m = parseInt(viewDay.slice(5, 7), 10) - 1;
        var from = null, to = null;
        for (var i = 0; i <= (ahead || 0); i++) {
            var a = ymd(new Date(Date.UTC(y, m + i, 1))), b = ymd(new Date(Date.UTC(y, m + i + 1, 0)));
            if (a < win.first) { a = win.first; }
            if (b > win.last) { b = win.last; }
            if (a > b) { continue; }
            var known = have.some(function (r) { return r && r[0] <= a && r[1] >= b; });
            if (known) {
                if (from) { break; }
                continue;
            }
            if (!from) { from = a; }
            to = b;
        }
        return from ? { from: from, to: to } : null;
    }

    return {
        DAY: DAY,
        extend: extend,
        extensionKey: extensionKey,
        held: held,
        timeWindows: timeWindows,
        listParts: listParts,
        dayOf: dayOf,
        normalizeQuantity: normalizeQuantity,
        bookedDatesForQuantity: bookedDatesForQuantity,
        bufferDay: bufferDay,
        unitsLeft: unitsLeft,
        unitsCap: unitsCap,
        addLength: addLength,
        hasLength: hasLength,
        lengthMinutes: lengthMinutes,
        meetsMinLength: meetsMinLength,
        withinMaxLength: withinMaxLength,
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
        turnoverMinutes: turnoverMinutes,
        slotsFor: slotsFor,
        noPickupDays: noPickupDays,
        returnCap: returnCap,
        lastReturnDay: lastReturnDay,
        dateRentalRefused: dateRentalRefused,
        dateRentalEnd: dateRentalEnd,
        firstEndDay: firstEndDay,
        noStartDays: noStartDays,
        lastEndDay: lastEndDay,
        earliestPickupTime: earliestPickupTime,
        absMinutes: absMinutes,
        timeSlots: timeSlots,
        slotAvailability: slotAvailability,
        firstAvailableSlot: firstAvailableSlot,
        hasSubDayRate: hasSubDayRate,
        computeDurationChips: computeDurationChips,
        toMinutes: toMinutes,
        buildSteps: buildSteps,
        dayCount: dayCount,
        summaryDays: summaryDays,
        wallHours: wallHours,
        initialTimes: initialTimes,
        nightsBetween: nightsBetween,
        dayState: dayState,
        soldNights: soldNights,
        dayPricesToLoad: dayPricesToLoad
    };
}));
