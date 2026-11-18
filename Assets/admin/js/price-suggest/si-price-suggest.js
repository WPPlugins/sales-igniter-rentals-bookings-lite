/**
 * si-price-suggest.js: price suggestions ("Generate my price"), the JavaScript twin of the engine's PHP class
 * SalesIgniter\RentalPricing\Core\PriceSuggest (SPEC.md §4.14, PS1–PS16). A plain ES module with no dependencies,
 * for the admin panels of the three platforms and the website calculator.
 *
 *   import { suggest, check, DEFAULTS, LADDERS } from './si-price-suggest.js';
 *   suggest({ price: 500 }).day   // { exact: '8.561644', minor: 900 }
 *
 * Same input, same output as the PHP class: the arithmetic is exact (fractions of BigInts), and the golden cases in
 * tests/golden/price-suggest/ hold both to it. Pure, never throws on merchant input (bad input: ok false + errors).
 * Copy it into a platform by commit (README.md "Copying into a platform").
 */

export const VERSION = '1.16.0';
export const METHODS = Object.freeze(['roi', 'payback', 'margin', 'percent', 'market']);
export const ROUNDINGS = Object.freeze(['whole', '99', '5', 'none']);
/** PS8: the market position factors. */
export const POSITIONS = Object.freeze({ match: '1', under: '0.9', over: '1.1' });
/** PS10: rate = exact day rate × factor (decimal strings, exact). */
export const LADDERS = Object.freeze({
    '1-3-9': Object.freeze({ hour: '0.25', halfDay: '0.7', day: '1', weekend: '1.5', week: '3', month: '9' }),
    '1-4-12': Object.freeze({ hour: '0.25', halfDay: '0.7', day: '1', weekend: '1.5', week: '4', month: '12' }),
});
/** PS1: what a blank (missing, null or empty) input means. */
export const DEFAULTS = Object.freeze({
    method: 'roi',
    price: null,
    lifeYears: 2,
    utilisation: 20,
    rentalDays: 1,
    costPerRental: 0,
    yearlyCosts: 0,
    resale: 0,
    returnPercent: 250,
    paybackRentals: 10,
    marginPercent: 60,
    pricePercent: 3,
    competitorRates: Object.freeze([]),
    marketPosition: 'match',
    ladder: '1-3-9',
    rounding: 'whole',
    decimals: 2,
});
/** PS12: the days in an average month (payback months). */
export const MONTH_DAYS = '30.4';

const BLANK = Symbol('blank');
const NAN = Symbol('nan');
const HUGE = Symbol('huge');
const SCALE = 10000n;
const BILLION_FINE = 10000000000000n; // 10^9 major units in fine units
const MAX_RENTALS = 1000000000n;
const MAX_MINOR = 1000000000000000n;

/**
 * The suggested rates for an item.
 * @param {object} input see README.md (all keys optional; numbers may be strings)
 * @returns {object} { ok, errors, warnings, method, day, rates, payback, verdict, formula }
 */
export function suggest(input) {
    const [method, g, errors] = validate(obj(input), false, null);
    if (errors.length) return fail(method, errors);
    const [day, steps] = dayRate(method, g);
    const exact6 = roundToRat(day, 6);
    if (cmp(exact6, fine(BILLION_FINE)) >= 0) return fail(method, [{ code: 'rate_too_large', field: null }]);
    steps.push(['day_exact', day]);
    const rates = ladder(exact6, g, null);
    steps.push(['day_rounded', rat(BigInt(rates.day), 10n ** BigInt(g.decimals))]);
    return result(method, g, exact6, rates, rates.day, steps);
}

/**
 * PS15: the payback of a day rate the merchant already charges.
 * @param {object} input
 * @param {number|string} dayRate major units
 */
export function check(input, dayRate) {
    const [, g, errors] = validate(obj(input), true, dayRate);
    if (errors.length) return fail('check', errors);
    const exact6 = roundToRat(g.dayRate, 6);
    const minor = Number(roundTo(mul(g.dayRate, rat(10n ** BigInt(g.decimals))), 0));
    const rates = ladder(exact6, g, minor);
    const steps = [['day_rate', rat(BigInt(minor), 10n ** BigInt(g.decimals))]];
    return result('check', g, exact6, rates, minor, steps);
}

function obj(v) {
    return v !== null && typeof v === 'object' && !Array.isArray(v) ? v : {};
}

// ---- PS2 validation ---------------------------------------------------------------------------------------------

function validate(input, isCheck, dayRateIn) {
    const errors = [];
    const err = (code, field) => errors.push({ code, field });
    const get = (k) => (Object.prototype.hasOwnProperty.call(input, k) ? input[k] : null);
    const g = {};
    let method = 'check';
    if (!isCheck) {
        const m = choice(get('method'));
        method = m === '' ? 'roi' : m;
        if (!METHODS.includes(method)) {
            err('method_unknown', 'method');
            method = null;
        }
    }

    let v = read(get('price'));
    let price = null;
    if (v === NAN) err('not_a_number', 'price');
    else if (v === HUGE || (typeof v === 'bigint' && (v < 0n || v >= BILLION_FINE))) err('price_range', 'price');
    else if (v === BLANK || v === 0n) {
        if (['roi', 'payback', 'margin', 'percent', 'check'].includes(method)) err('price_required', 'price');
    } else price = fine(v);
    g.price = price;

    const num = (field, required, lowOk, high, highIncl, range) => {
        const x = read(get(field));
        if (x === BLANK) return fine(BigInt(DEFAULTS[field]) * SCALE);
        if (x === NAN) { err('not_a_number', field); return null; }
        if (x === HUGE) { err(range, field); return null; }
        if (required !== null && x === 0n) { err(required, field); return null; }
        if (!lowOk(x) || (highIncl ? x > high : x >= high)) { err(range, field); return null; }
        return fine(x);
    };
    const pos = (x) => x > 0n;
    const nonNeg = (x) => x >= 0n;
    g.lifeYears = num('lifeYears', 'life_required', pos, 100n * SCALE, true, 'life_range');
    g.utilisation = num('utilisation', null, pos, 100n * SCALE, true, 'utilisation_range');
    g.rentalDays = num('rentalDays', null, pos, 365n * SCALE, true, 'rental_days_range');
    g.costPerRental = num('costPerRental', null, nonNeg, BILLION_FINE, false, 'cost_range');
    g.yearlyCosts = num('yearlyCosts', null, nonNeg, BILLION_FINE, false, 'yearly_range');
    let resale = num('resale', null, nonNeg, BILLION_FINE, false, 'resale_range');
    if (resale !== null && price !== null && cmp(resale, price) >= 0) {
        err('resale_range', 'resale');
        resale = null;
    }
    g.resale = resale;

    if (isCheck) {
        v = read(dayRateIn === undefined ? null : dayRateIn);
        let d = null;
        if (v === NAN) err('not_a_number', 'dayRate');
        else if (v === HUGE || (typeof v === 'bigint' && (v < 0n || v >= BILLION_FINE))) err('day_rate_range', 'dayRate');
        else if (v === BLANK || v === 0n) err('day_rate_required', 'dayRate');
        else d = fine(v);
        g.dayRate = d;
    } else if (method === 'roi') {
        const r = num('returnPercent', null, pos, 100000n * SCALE, true, 'return_range');
        if (r !== null && price !== null && resale !== null && cmp(mul(price, div(r, rat(100n))), resale) <= 0) {
            err('return_below_resale', 'returnPercent');
        }
        g.returnPercent = r;
    } else if (method === 'payback') {
        g.paybackRentals = num('paybackRentals', null, (x) => x >= SCALE, 100000n * SCALE, true, 'payback_range');
    } else if (method === 'margin') {
        g.marginPercent = num('marginPercent', null, nonNeg, 100n * SCALE, false, 'margin_range');
    } else if (method === 'percent') {
        g.pricePercent = num('pricePercent', null, pos, 100n * SCALE, true, 'percent_range');
    } else if (method === 'market') {
        const raw = get('competitorRates');
        let items;
        if (raw === null || raw === undefined) items = [];
        else if (Array.isArray(raw)) items = raw;
        else if (typeof raw === 'object') items = Object.values(raw);
        else items = [raw];
        const vals = items.map(read);
        if (vals.includes(NAN)) err('not_a_number', 'competitorRates');
        else if (vals.some((x) => x === HUGE || (typeof x === 'bigint' && (x < 0n || x >= BILLION_FINE)))) {
            err('competitor_range', 'competitorRates');
        } else {
            const used = vals.filter((x) => typeof x === 'bigint' && x > 0n).slice(0, 3).map(fine);
            if (!used.length) err('no_competitor_rates', 'competitorRates');
            g.competitorRates = used;
        }
        const p = choice(get('marketPosition'));
        const position = p === '' ? 'match' : p;
        if (typeof position !== 'string' || !Object.prototype.hasOwnProperty.call(POSITIONS, position)) {
            err('market_position_unknown', 'marketPosition');
        }
        g.marketPosition = position;
    }

    const l = choice(get('ladder'));
    const ladderKey = l === '' ? '1-3-9' : l;
    if (typeof ladderKey !== 'string' || !Object.prototype.hasOwnProperty.call(LADDERS, ladderKey)) {
        err('ladder_unknown', 'ladder');
    }
    const r = choice(get('rounding'));
    const rounding = r === '' ? 'whole' : r;
    if (!ROUNDINGS.includes(rounding)) err('rounding_unknown', 'rounding');
    const d = read(get('decimals'));
    let decimals = 2;
    if (d === NAN) err('not_a_number', 'decimals');
    else if (d === HUGE || (typeof d === 'bigint' && (d % SCALE !== 0n || d < 0n || d > 4n * SCALE))) {
        err('decimals_range', 'decimals');
    } else if (typeof d === 'bigint') decimals = Number(d / SCALE);
    g.ladder = ladderKey;
    g.rounding = rounding;
    g.decimals = decimals;
    return [method, g, errors];
}

function fail(method, errors) {
    return { ok: false, errors, warnings: [], method, day: null, rates: null, payback: null, verdict: null, formula: null };
}

// ---- PS3–PS8 the day rate ---------------------------------------------------------------------------------------

function dayRate(method, g) {
    const hundred = rat(100n);
    const life = g.lifeYears;
    const u = div(g.utilisation, hundred);
    const len = g.rentalDays;
    const cpr = g.costPerRental;
    const yearly = g.yearlyCosts;
    const resale = g.resale;
    const price = g.price;
    const rented = mul(mul(life, rat(365n)), u);
    const steps = [];
    let day;
    if (method === 'roi') {
        const target = div(mul(price, g.returnPercent), hundred);
        const overLife = mul(yearly, life);
        const need = add(sub(target, resale), overLife);
        const per = div(need, rented);
        const cpd = div(cpr, len);
        day = add(per, cpd);
        steps.push(['rented_days', rented], ['return_target', target], ['resale', resale],
            ['yearly_costs_over_life', overLife], ['income_needed', need], ['income_per_rented_day', per],
            ['cost_per_rented_day', cpd]);
    } else if (method === 'payback') {
        const recover = sub(price, resale);
        const share = div(recover, g.paybackRentals);
        const per = add(share, cpr);
        day = div(per, len);
        steps.push(['to_recover', recover], ['recover_per_rental', share], ['cost_per_rental', cpr], ['price_per_rental', per]);
    } else if (method === 'margin') {
        const overLife = mul(yearly, life);
        const costOverLife = add(sub(price, resale), overLife);
        const item = div(costOverLife, rented);
        const cpd = div(cpr, len);
        const total = add(item, cpd);
        const divisor = sub(rat(1n), div(g.marginPercent, hundred));
        day = div(total, divisor);
        steps.push(['rented_days', rented], ['yearly_costs_over_life', overLife], ['cost_over_life', costOverLife],
            ['item_cost_per_rented_day', item], ['cost_per_rented_day', cpd], ['total_cost_per_rented_day', total],
            ['margin_divisor', divisor]);
    } else if (method === 'percent') {
        day = div(mul(price, g.pricePercent), hundred);
    } else {
        let sum = rat(0n);
        for (const c of g.competitorRates) sum = add(sum, c);
        const avg = div(sum, rat(BigInt(g.competitorRates.length)));
        const factor = dec(POSITIONS[g.marketPosition]);
        day = mul(avg, factor);
        steps.push(['competitor_average', avg], ['position_factor', factor]);
    }
    return [day, steps];
}

// ---- PS10–PS11 the ladder and rounding --------------------------------------------------------------------------

function ladder(exact6, g, keepDay) {
    const out = {};
    for (const [key, factor] of Object.entries(LADDERS[g.ladder])) {
        out[key] = key === 'day' && keepDay !== null ? keepDay : roundRate(mul(exact6, dec(factor)), g.rounding, g.decimals);
    }
    return out;
}

function roundRate(x, mode, decimals) {
    const dd = BigInt(decimals);
    const q = mul(x, rat(10n ** dd));
    if (mode === 'none') return Number(roundTo(q, 0));
    if (mode === 'whole' || mode === '5') {
        const step = (mode === '5' ? 5n : 1n) * 10n ** dd;
        return Number(roundTo(div(q, rat(step)), 0) * step);
    }
    const step = 10n ** (dd > 2n ? dd : 2n);
    const tick = 10n ** (dd > 2n ? dd - 2n : 0n);
    const w = roundTo(div(q, rat(step)), 0) * step;
    return Number(w > 0n ? w - tick : 0n);
}

// ---- PS12–PS14 payback, verdict, warnings, the result -----------------------------------------------------------

function result(method, g, exact6, rates, dayMinor, steps) {
    const hundred = rat(100n);
    const life = g.lifeYears;
    const u = div(g.utilisation, hundred);
    const len = g.rentalDays;
    const cpr = g.costPerRental;
    const price = g.price;
    const perYear = div(mul(rat(365n), u), len);
    let payback = { rentals: null, months: null, profitPerYear: null, rentalsPerYear: Number(fixed(perYear, 1)) };
    let verdict = null;
    let months = null;
    if (price !== null) {
        const resale = g.resale;
        const d = rat(BigInt(dayMinor), 10n ** BigInt(g.decimals));
        const income = mul(d, len);
        const profit = sub(income, cpr);
        let rentals = null;
        if (profit[0] > 0n) {
            rentals = ceilPos(div(sub(price, resale), profit));
            if (rentals > MAX_RENTALS) rentals = null;
        }
        const perMonth = div(mul(dec(MONTH_DAYS), u), len);
        const monthsExact = rentals !== null ? div(rat(rentals), perMonth) : null;
        months = monthsExact !== null ? roundToRat(monthsExact, 1) : null;
        const incomeYear = mul(mul(d, rat(365n)), u);
        const depreciation = div(sub(price, resale), life);
        const running = add(g.yearlyCosts, mul(cpr, perYear));
        const profitYear = sub(sub(incomeYear, depreciation), running);
        const ppy = roundTo(mul(profitYear, rat(10n ** BigInt(g.decimals))), 0);
        if ((ppy < 0n ? -ppy : ppy) >= MAX_MINOR) return fail(method, [{ code: 'amount_too_large', field: null }]);
        steps.push(['income_per_rental', income], ['profit_per_rental', profit],
            ['payback_rentals', rentals !== null ? rat(rentals) : null], ['rentals_per_month', perMonth],
            ['payback_months', monthsExact], ['rentals_per_year', perYear], ['income_per_year', incomeYear],
            ['depreciation_per_year', depreciation], ['running_costs_per_year', running], ['profit_per_year', profitYear]);
        payback = {
            rentals: rentals !== null ? Number(rentals) : null,
            months: months !== null ? Number(fixed(months, 1)) : null,
            profitPerYear: Number(ppy),
            rentalsPerYear: Number(fixed(perYear, 1)),
        };
        const lifeMonths = mul(life, rat(12n));
        const halfLife = div(lifeMonths, rat(2n));
        if (rentals === null || payback.profitPerYear < 0 || cmp(months, lifeMonths) > 0) verdict = 'loss';
        else if (cmp(months, rat(12n)) <= 0 && cmp(months, halfLife) <= 0) verdict = 'strong';
        else if (cmp(months, halfLife) <= 0) verdict = 'ok';
        else verdict = 'slow';
    }

    const warnings = [];
    if (Object.values(rates).includes(0)) warnings.push({ code: 'rounded_to_zero' });
    if (price === null) {
        warnings.push({ code: 'payback_needs_price' });
    } else {
        if (payback.rentals === null) warnings.push({ code: 'never_pays_back' });
        if (months !== null && cmp(months, mul(life, rat(12n))) > 0) warnings.push({ code: 'beyond_life' });
        if (payback.profitPerYear < 0) warnings.push({ code: 'loses_money' });
    }

    return {
        ok: true,
        errors: [],
        warnings,
        method,
        day: { exact: fixed(exact6, 6), minor: dayMinor },
        rates,
        payback,
        verdict,
        formula: {
            method,
            inputs: inputs(method, g),
            steps: steps.map(([code, value]) => ({ code, value: value !== null ? trimmed(value, 6) : null })),
        },
    };
}

function inputs(method, g) {
    const t = (x) => (x !== null ? trimmed(x, 4) : null);
    const out = {
        price: t(g.price), lifeYears: t(g.lifeYears), utilisation: t(g.utilisation), rentalDays: t(g.rentalDays),
        costPerRental: t(g.costPerRental), yearlyCosts: t(g.yearlyCosts), resale: t(g.resale),
    };
    if (method === 'roi') out.returnPercent = t(g.returnPercent);
    else if (method === 'payback') out.paybackRentals = t(g.paybackRentals);
    else if (method === 'margin') out.marginPercent = t(g.marginPercent);
    else if (method === 'percent') out.pricePercent = t(g.pricePercent);
    else if (method === 'market') {
        out.competitorRates = g.competitorRates.map(t);
        out.marketPosition = g.marketPosition;
    } else if (method === 'check') out.dayRate = t(g.dayRate);
    out.ladder = g.ladder;
    out.rounding = g.rounding;
    out.decimals = g.decimals;
    return out;
}

// ---- PS1 reading numbers and choices ----------------------------------------------------------------------------

/** A number as fine units (BigInt, 1/10,000), BLANK, NAN or HUGE (|x| ≥ 10^12); more than 4 decimals round half away. */
function read(v) {
    if (v === null || v === undefined) return BLANK;
    let s;
    if (typeof v === 'boolean') return NAN;
    if (typeof v === 'bigint') s = v.toString();
    else if (typeof v === 'number') {
        if (!Number.isFinite(v)) return NAN;
        s = String(v);
    } else if (typeof v === 'string') {
        s = v.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, '');
        if (s === '') return BLANK;
    } else return NAN;
    const m = /^([+-]?)(\d+\.?\d*|\.\d+)(?:[eE]([+-]?\d+))?$/.exec(s);
    if (!m) return NAN;
    const dot = m[2].indexOf('.');
    const ip = dot < 0 ? m[2] : m[2].slice(0, dot);
    const fp = dot < 0 ? '' : m[2].slice(dot + 1);
    if ((ip + fp).replace(/^0+/, '') === '') return 0n;
    let e = 0;
    const exp = m[3] === undefined ? '' : m[3];
    if (exp !== '') {
        const neg = exp[0] === '-';
        const es = exp.replace(/^[+-]/, '').replace(/^0+/, '');
        if (es.length > 6) return neg ? 0n : HUGE;
        e = es === '' ? 0 : (neg ? -Number(es) : Number(es));
    }
    const lead = ip.replace(/^0+/, '').length;
    const msd = lead > 0 ? lead + e : e - (fp.length - fp.replace(/^0+/, '').length);
    if (msd > 12) return HUGE;
    if (msd < -4) return 0n;
    const digits = ip + fp;
    const shift = e - fp.length + 4;
    let f;
    if (shift >= 0) {
        f = BigInt(digits.replace(/^0+/, '') + '0'.repeat(shift));
    } else {
        const cut = digits.length + shift;
        const kept = cut > 0 ? digits.slice(0, cut) : '';
        const next = cut >= 0 && cut < digits.length ? Number(digits[cut]) : 0;
        f = BigInt(kept.replace(/^0+/, '') || '0') + (next >= 5 ? 1n : 0n);
    }
    return m[1] === '-' && f !== 0n ? -f : f;
}

/** A choice (method, position, ladder, rounding): '' when blank, trimmed ASCII lower-case text, null when unusable. */
function choice(v) {
    if (v === null || v === undefined) return '';
    if (typeof v === 'number' || typeof v === 'bigint') {
        const r = read(v);
        return typeof r === 'bigint' ? trimmed(fine(r), 4) : null;
    }
    if (typeof v !== 'string') return null;
    return v.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, '').replace(/[A-Z]/g, (c) => c.toLowerCase());
}

// ---- exact fractions [numerator, denominator] of BigInts --------------------------------------------------------

function fine(v) {
    return rat(v, SCALE);
}

function dec(s) {
    const [ip, fp = ''] = s.split('.');
    return rat(BigInt(ip + fp), 10n ** BigInt(fp.length));
}

function gcd(a, b) {
    a = a < 0n ? -a : a;
    while (b) [a, b] = [b, a % b];
    return a;
}

function rat(n, d = 1n) {
    if (n === 0n) return [0n, 1n];
    const k = gcd(n, d);
    return k > 1n ? [n / k, d / k] : [n, d];
}

const add = (a, b) => rat(a[0] * b[1] + b[0] * a[1], a[1] * b[1]);
const sub = (a, b) => rat(a[0] * b[1] - b[0] * a[1], a[1] * b[1]);
const mul = (a, b) => rat(a[0] * b[0], a[1] * b[1]);
function div(a, b) {
    const n = a[0] * b[1];
    const d = a[1] * b[0];
    return d < 0n ? rat(-n, -d) : rat(n, d);
}
function cmp(a, b) {
    const x = a[0] * b[1];
    const y = b[0] * a[1];
    return x < y ? -1 : x > y ? 1 : 0;
}

/** a × 10^places rounded half away from zero (BigInt). */
function roundTo(a, places) {
    const neg = a[0] < 0n;
    const n = (neg ? -a[0] : a[0]) * 10n ** BigInt(places);
    let q = n / a[1];
    if ((n % a[1]) * 2n >= a[1]) q += 1n;
    return neg && q !== 0n ? -q : q;
}

function roundToRat(a, places) {
    return rat(roundTo(a, places), 10n ** BigInt(places));
}

function ceilPos(a) {
    const q = a[0] / a[1];
    return a[0] % a[1] === 0n ? q : q + 1n;
}

/** a with exactly `places` decimals ("8.561644"). */
function fixed(a, places) {
    const q = roundTo(a, places);
    const neg = q < 0n;
    let s = (neg ? -q : q).toString();
    if (places > 0) {
        s = s.padStart(places + 1, '0');
        s = s.slice(0, -places) + '.' + s.slice(-places);
    }
    return (neg ? '-' : '') + s;
}

/** a with up to `places` decimals, trailing zeros dropped ("146", "6.08"). */
function trimmed(a, places) {
    let s = fixed(a, places);
    if (s.includes('.')) s = s.replace(/0+$/, '').replace(/\.$/, '');
    return s === '-0' ? '0' : s;
}
