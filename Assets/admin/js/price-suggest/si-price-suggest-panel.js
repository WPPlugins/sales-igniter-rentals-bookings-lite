/**
 * si-price-suggest-panel.js: the shared "Generate my price" admin panel (CONTRACT.md "Panel", SPEC.md §4.14).
 * Plain DOM, no dependencies besides the twin next to it (si-price-suggest.js). Each platform supplies its own modal
 * or slide-in and calls:
 *
 *   import { mountPriceSuggest } from './si-price-suggest-panel.js';
 *   const panel = mountPriceSuggest(el, { currency, targets, currentRates, initial, purchasePrice, onUse });
 *
 * The panel never saves anything: "Use selected prices" calls onUse(selected, settings) and the platform fills its own
 * price fields; the merchant saves the product. Weekend, deposit and damage waiver are advice text only (D2).
 * English strings are built in; pass `strings` to translate or reword any of them. README.md lists every option.
 */

import { suggest, DEFAULTS, METHODS, ROUNDINGS, LADDERS, POSITIONS } from './si-price-suggest.js';

export const VERSION = '1.16.0';
export const RATE_KEYS = Object.freeze(['hour', 'halfDay', 'day', 'weekend', 'week', 'month']);

/** English defaults. Every string can be overridden through options.strings ({name} placeholders). */
export const STRINGS = Object.freeze({
    title: 'Generate my price',
    intro: 'Enter what the item cost you and how you want to price it. The suggestions update as you type.',
    method: 'Pricing method',
    methods: {
        roi: 'Return on investment',
        payback: 'Pay back in N rentals',
        margin: 'Cost plus margin',
        percent: '% of purchase price',
        market: 'Market check',
    },
    methodHelp: {
        roi: 'Earn back a multiple of the price over the item’s useful life.',
        payback: 'Earn back the price in a set number of rentals.',
        margin: 'Cover what the item costs you, then add your margin.',
        percent: 'Charge a share of the purchase price per day.',
        market: 'Start from what other rental shops charge per day.',
    },
    fields: {
        price: 'Purchase price',
        priceOptional: 'Purchase price (optional, for the payback)',
        returnPercent: 'Return over its life (%)',
        paybackRentals: 'Pay back in (rentals)',
        marginPercent: 'Margin (%)',
        pricePercent: 'Day rate (% of the price)',
        competitorRates: 'Competitor day rates',
        competitorRate: 'Competitor {n}',
        marketPosition: 'Your price',
        lifeYears: 'Useful life (years)',
        utilisation: 'Days rented (% of the year)',
        rentalDays: 'Typical rental length (days)',
        costPerRental: 'Cost per rental',
        yearlyCosts: 'Yearly costs',
        resale: 'Resale value at the end',
        ladder: 'Week and month (days of rent)',
        rounding: 'Rounding',
    },
    hints: {
        price: '',
        returnPercent: '250 % means it earns 2.5 times its price over its life.',
        paybackRentals: '',
        marginPercent: 'The share of the price that is profit.',
        pricePercent: '3 % of a $500 item is $15 a day.',
        competitorRates: 'Up to three. Leave the others empty.',
        lifeYears: 'How long you will rent it out before you replace it.',
        utilisation: '20 % is about 73 days a year.',
        rentalDays: '1 is a day; 0.25 is 6 hours.',
        costPerRental: 'Cleaning, wear, fuel, consumables.',
        yearlyCosts: 'Insurance, storage, servicing.',
        resale: 'What you expect to sell it for when you retire it.',
    },
    positions: { match: 'Match the average', under: '10 % under', over: '10 % over' },
    ladders: { '1-3-9': 'Week 3 days, month 9', '1-4-12': 'Week 4 days, month 12' },
    roundings: { whole: 'Nearest whole amount', 99: 'Ending in .99', 5: 'Nearest 5', none: 'No rounding' },
    moreCosts: 'More costs',
    rates: { hour: 'Hour', halfDay: 'Half day', day: 'Day', weekend: 'Weekend', week: 'Week', month: 'Month' },
    table: {
        caption: 'Suggested prices',
        rate: 'Rate',
        suggested: 'Suggested',
        current: 'Now',
        use: 'Use',
        useRow: 'Use the suggested {rate} price',
        notSet: 'Not set',
        none: '—',
    },
    payback: 'Pays for itself after {rentals} rentals (about {months} months).',
    paybackOne: 'Pays for itself after 1 rental (about {months} months).',
    paybackNever: 'At this price it never pays for itself.',
    profit: 'Profit per item per year: {profit}.',
    verdicts: {
        strong: 'Strong: pays back within a year and within half its life.',
        ok: 'Good: pays back within half its life.',
        slow: 'Slow: pays back only in the second half of its life.',
        loss: 'Loses money: it does not pay for itself within its life.',
    },
    warnings: {
        rounded_to_zero: 'Some rates round to zero. Try “No rounding”.',
        never_pays_back: 'Each rental costs more than it earns.',
        beyond_life: 'It pays back only after its useful life ends.',
        loses_money: 'Its costs each year are higher than its income.',
        payback_needs_price: 'Enter the purchase price to see the payback.',
    },
    errors: {
        not_a_number: 'Enter a number (digits and a dot, no commas).',
        price_required: 'Enter the purchase price.',
        price_range: 'Enter a price above 0 and below 1,000,000,000.',
        life_required: 'Enter the useful life in years.',
        life_range: 'Enter a life above 0 and up to 100 years.',
        utilisation_range: 'Enter a percentage above 0 and up to 100.',
        rental_days_range: 'Enter a length above 0 and up to 365 days.',
        cost_range: 'Enter 0 or more.',
        yearly_range: 'Enter 0 or more.',
        resale_range: 'Enter 0 or more, below the purchase price.',
        return_range: 'Enter a return above 0 and up to 100,000 %.',
        return_below_resale: 'The return must be worth more than the resale value.',
        payback_range: 'Enter 1 or more rentals (up to 100,000).',
        margin_range: 'Enter a margin from 0 to below 100 %.',
        percent_range: 'Enter a percentage above 0 and up to 100.',
        no_competitor_rates: 'Enter at least one competitor day rate.',
        competitor_range: 'Competitor rates must be above 0.',
        market_position_unknown: 'Choose match, under or over.',
        method_unknown: 'Choose a pricing method.',
        ladder_unknown: 'Choose a week and month ladder.',
        rounding_unknown: 'Choose a rounding.',
        decimals_range: 'The store currency has an unusual number of decimals.',
        rate_too_large: 'The day rate comes out too large. Check the inputs.',
        amount_too_large: 'The figures come out too large. Check the inputs.',
        fallback: 'Check this value.',
    },
    howTitle: 'How we worked it out',
    steps: {
        rented_days: 'Days rented over its life (life × 365 × days rented %)',
        return_target: 'Return target (price × return %)',
        resale: 'Less the resale value',
        yearly_costs_over_life: 'Plus yearly costs over its life',
        income_needed: 'Income needed over its life',
        income_per_rented_day: 'Income needed per rented day',
        cost_per_rented_day: 'Plus cost per rental, per rented day',
        day_exact: 'Exact day rate',
        day_rounded: 'Day rate after rounding',
        to_recover: 'To pay back (price − resale)',
        recover_per_rental: 'Payback per rental',
        cost_per_rental: 'Plus cost per rental',
        price_per_rental: 'Price per rental',
        cost_over_life: 'Cost over its life (price − resale + yearly costs)',
        item_cost_per_rented_day: 'Item cost per rented day',
        total_cost_per_rented_day: 'Total cost per rented day',
        margin_divisor: 'Divided by (1 − margin)',
        competitor_average: 'Average competitor day rate',
        position_factor: 'Times your position',
        day_rate: 'Your day rate',
        income_per_rental: 'Income per rental',
        profit_per_rental: 'Left per rental after its cost',
        payback_rentals: 'Rentals to pay back',
        rentals_per_month: 'Rentals a month',
        payback_months: 'Months to pay back',
        rentals_per_year: 'Rentals a year',
        income_per_year: 'Income a year',
        depreciation_per_year: 'Loss of value a year',
        running_costs_per_year: 'Running costs a year',
        profit_per_year: 'Profit a year',
    },
    adviceTitle: 'Also worth setting',
    advice: {
        weekend: 'Weekend: {weekend} is 1.5 days’ rent. If you price weekends differently, add a weekend rule.',
        deposit: 'Deposit: a security deposit covers damage or loss; up to the purchase price ({price}) covers it fully.',
        waiver: 'Damage waiver: an optional fee that covers accidental damage, usually a small share of the rental.',
    },
    use: 'Use selected prices',
    overwrite: 'Overwrite current prices',
    overwriteHint: 'Removes the current prices and keeps only the generated ones.',
    replaces: 'Replaces {count} current prices.',
    replacesOne: 'Replaces 1 current price.',
    cancel: 'Cancel',
    note: 'This fills the price fields. Nothing is saved until you save the product.',
    used: 'Prices filled in. Save the product to keep them.',
});

/** Step codes whose values are money (shown with the currency); the rest are plain numbers. */
const MONEY_STEPS = new Set(['return_target', 'resale', 'yearly_costs_over_life', 'income_needed', 'income_per_rented_day',
    'cost_per_rented_day', 'day_exact', 'day_rounded', 'to_recover', 'recover_per_rental', 'cost_per_rental',
    'price_per_rental', 'cost_over_life', 'item_cost_per_rented_day', 'total_cost_per_rented_day', 'competitor_average',
    'day_rate', 'income_per_rental', 'profit_per_rental', 'income_per_year', 'depreciation_per_year',
    'running_costs_per_year', 'profit_per_year']);
/** Optional cost steps, hidden from "How we worked it out" while they are 0. */
const OPTIONAL_STEPS = new Set(['resale', 'yearly_costs_over_life', 'cost_per_rented_day', 'cost_per_rental',
    'running_costs_per_year']);

/** The fields each method shows up front; the others sit under "More costs" (they still feed the payback). */
export const MAIN_FIELDS = Object.freeze({
    roi: ['price', 'returnPercent', 'lifeYears', 'utilisation'],
    payback: ['price', 'paybackRentals'],
    margin: ['price', 'marginPercent', 'lifeYears', 'utilisation'],
    percent: ['price', 'pricePercent'],
    market: ['competitorRates', 'marketPosition', 'price'],
});
const COST_FIELDS = ['lifeYears', 'utilisation', 'rentalDays', 'costPerRental', 'yearlyCosts', 'resale'];
const MONEY_FIELDS = new Set(['price', 'costPerRental', 'yearlyCosts', 'resale']);
const VALUE_KEYS = ['method', 'price', 'lifeYears', 'utilisation', 'rentalDays', 'costPerRental', 'yearlyCosts', 'resale',
    'returnPercent', 'paybackRentals', 'marginPercent', 'pricePercent', 'competitorRates', 'marketPosition', 'ladder',
    'rounding'];

// ---- pure parts (no DOM; node --test covers them) ---------------------------------------------------------------

/** STRINGS with the overrides merged in (one level of nesting: methods, errors, steps, ...). */
export function mergeStrings(overrides) {
    const out = {};
    for (const [k, v] of Object.entries(STRINGS)) {
        const o = overrides && Object.prototype.hasOwnProperty.call(overrides, k) ? overrides[k] : undefined;
        if (v && typeof v === 'object') out[k] = { ...v, ...(o && typeof o === 'object' ? o : {}) };
        else out[k] = typeof o === 'string' ? o : v;
    }
    return out;
}

/** "{n} rentals" with {n} filled. */
export function fill(text, vars) {
    return String(text).replace(/\{(\w+)\}/g, (m, k) => (vars && vars[k] !== undefined && vars[k] !== null ? String(vars[k]) : m));
}

/** The currency, with sane defaults. */
export function normaliseCurrency(c) {
    const decimals = Number.isInteger(c && c.decimals) && c.decimals >= 0 && c.decimals <= 4 ? c.decimals : 2;
    return {
        code: (c && typeof c.code === 'string' && c.code) || 'USD',
        decimals,
        symbol: c && typeof c.symbol === 'string' ? c.symbol : '$',
        position: c && c.position === 'after' ? 'after' : 'before',
        locale: (c && typeof c.locale === 'string' && c.locale) || undefined,
    };
}

function groupNumber(value, minFrac, maxFrac, locale) {
    try {
        return new Intl.NumberFormat(locale, { minimumFractionDigits: minFrac, maximumFractionDigits: maxFrac }).format(value);
    } catch (e) {
        return value.toFixed(maxFrac);
    }
}

/** Minor units as money text: 2600 → "$26.00" (decimals 2), 1399 → "¥1,399" (decimals 0). */
export function formatMoney(minor, currency) {
    if (minor === null || minor === undefined || minor === '') return '';
    const c = normaliseCurrency(currency);
    const n = Number(minor) / 10 ** c.decimals;
    const text = groupNumber(Math.abs(n), c.decimals, c.decimals, c.locale);
    const sign = n < 0 ? '−' : '';
    return c.position === 'after' ? `${sign}${text} ${c.symbol}`.trim() : `${sign}${c.symbol}${text}`;
}

/** A step value (decimal string, major units) as text: money steps get the currency, others plain. */
export function formatStep(code, value, currency) {
    if (value === null || value === undefined) return '—';
    const c = normaliseCurrency(currency);
    const n = Number(value);
    if (!MONEY_STEPS.has(code)) return groupNumber(n, 0, 6, c.locale);
    const text = groupNumber(Math.abs(n), Math.min(2, c.decimals), 6, c.locale);
    const sign = n < 0 ? '−' : '';
    return c.position === 'after' ? `${sign}${text} ${c.symbol}` : `${sign}${c.symbol}${text}`;
}

/** targets: ['hour','day'] or [{ key: 'halfDay', label: '4 hours' }] → [{ key, label }] (unknown keys dropped). */
export function normaliseTargets(targets, strings) {
    const s = strings || STRINGS;
    const list = Array.isArray(targets) && targets.length ? targets : ['hour', 'day', 'week', 'month'];
    const out = [];
    for (const t of list) {
        const key = typeof t === 'string' ? t : t && t.key;
        if (!RATE_KEYS.includes(key) || out.some((o) => o.key === key)) continue;
        const label = t && typeof t === 'object' && typeof t.label === 'string' ? t.label : s.rates[key];
        out.push({ key, label });
    }
    return out;
}

function str(v) {
    return v === null || v === undefined ? '' : String(v);
}

/** The panel's field values (strings as typed) from saved settings, the purchase price prefill (D3) and DEFAULTS. */
export function initialValues(initial, purchasePrice) {
    const v = {};
    for (const k of VALUE_KEYS) v[k] = k === 'competitorRates' ? ['', '', ''] : str(DEFAULTS[k]);
    v.price = '';
    const saved = initial && typeof initial === 'object' ? initial : {};
    for (const k of VALUE_KEYS) {
        if (!Object.prototype.hasOwnProperty.call(saved, k) || saved[k] === null || saved[k] === undefined) continue;
        if (k === 'competitorRates') {
            const list = Array.isArray(saved[k]) ? saved[k] : [saved[k]];
            v[k] = [0, 1, 2].map((i) => str(list[i]));
        } else if (typeof saved[k] !== 'object') {
            v[k] = str(saved[k]);
        }
    }
    if (!METHODS.includes(v.method)) v.method = DEFAULTS.method;
    if (!Object.prototype.hasOwnProperty.call(LADDERS, v.ladder)) v.ladder = DEFAULTS.ladder;
    if (!ROUNDINGS.includes(v.rounding)) v.rounding = DEFAULTS.rounding;
    if (!Object.prototype.hasOwnProperty.call(POSITIONS, v.marketPosition)) v.marketPosition = DEFAULTS.marketPosition;
    if (v.price.trim() === '' && purchasePrice !== null && purchasePrice !== undefined && str(purchasePrice).trim() !== '') {
        v.price = str(purchasePrice).trim();
    }
    return v;
}

/** The twin's input for the field values. */
export function toInput(values, currency) {
    const input = { ...values, competitorRates: [...values.competitorRates] };
    input.decimals = normaliseCurrency(currency).decimals;
    return input;
}

/** The settings to remember with the product (handed to onUse): the field values, trimmed. */
export function settingsOf(values) {
    const out = {};
    for (const k of VALUE_KEYS) {
        out[k] = k === 'competitorRates' ? values[k].map((x) => x.trim()).filter((x) => x !== '') : values[k].trim();
    }
    return out;
}

/** True when a current price counts as empty (its suggestion is ticked by default). */
export function isEmptyRate(v) {
    return v === null || v === undefined || v === '' || Number(v) === 0 || Number.isNaN(Number(v));
}

/** The rate keys ticked when the panel opens: those whose current price is empty. */
/** "Replaces N current prices." */
export function replacesText(strings, count) {
    const s = strings || STRINGS;
    return count === 1 ? s.replacesOne : String(s.replaces).replace('{count}', String(count));
}

export function defaultTicks(targets, currentRates) {
    const cur = currentRates || {};
    return normaliseTargets(targets).filter((t) => isEmptyRate(cur[t.key])).map((t) => t.key);
}

/** One row per target: { key, label, suggested (minor|null), current (minor|null), checked }. */
export function buildRows(result, targets, currentRates, ticks, strings) {
    const cur = currentRates || {};
    const ticked = ticks instanceof Set ? ticks : new Set(ticks || []);
    return normaliseTargets(targets, strings).map((t) => ({
        key: t.key,
        label: t.label,
        suggested: result && result.ok ? result.rates[t.key] : null,
        current: isEmptyRate(cur[t.key]) ? null : Number(cur[t.key]),
        checked: ticked.has(t.key),
    }));
}

/** The ticked suggestions, { key: minor }: what "Use selected prices" hands to onUse. */
export function selectedRates(result, targets, ticks) {
    const out = {};
    if (!result || !result.ok) return out;
    const ticked = ticks instanceof Set ? ticks : new Set(ticks || []);
    for (const t of normaliseTargets(targets)) if (ticked.has(t.key)) out[t.key] = result.rates[t.key];
    return out;
}

/** The payback sentences: { payback, profit, verdict, warnings: [] } (empty strings when not known). */
export function paybackTexts(result, strings, currency) {
    const s = strings || STRINGS;
    const out = { payback: '', profit: '', verdict: '', warnings: [] };
    if (!result || !result.ok) return out;
    const p = result.payback;
    if (p.rentals === 1) {
        out.payback = fill(s.paybackOne, { months: p.months });
    } else if (p.rentals !== null) {
        out.payback = fill(s.payback, { rentals: groupNumber(p.rentals, 0, 0, normaliseCurrency(currency).locale), months: p.months });
    } else if (p.profitPerYear !== null) {
        out.payback = s.paybackNever;
    }
    if (p.profitPerYear !== null) out.profit = fill(s.profit, { profit: formatMoney(p.profitPerYear, currency) });
    if (result.verdict) out.verdict = s.verdicts[result.verdict] || '';
    const shown = new Set();
    for (const w of result.warnings) {
        const text = s.warnings[w.code];
        if (text && !shown.has(text) && text !== out.payback) {
            shown.add(text);
            out.warnings.push(text);
        }
    }
    return out;
}

/** "How we worked it out": [{ code, label, value }] (optional cost lines left out while 0). */
export function stepRows(result, strings, currency) {
    const s = strings || STRINGS;
    if (!result || !result.ok) return [];
    return result.formula.steps
        .filter((st) => !(OPTIONAL_STEPS.has(st.code) && (st.value === '0' || st.value === null)))
        .map((st) => ({ code: st.code, label: s.steps[st.code] || st.code, value: formatStep(st.code, st.value, currency) }));
}

/** The error text for a code. */
export function errorText(code, strings) {
    const s = strings || STRINGS;
    return s.errors[code] || s.errors.fallback;
}

/** The advice lines (D2: text only, nothing is written). */
export function adviceTexts(result, values, strings, currency) {
    const s = strings || STRINGS;
    if (!result || !result.ok) return [];
    const c = normaliseCurrency(currency);
    const out = [fill(s.advice.weekend, { weekend: formatMoney(result.rates.weekend, c) })];
    const priceMinor = Math.round(Number(values.price) * 10 ** c.decimals);
    if (values.price.trim() !== '' && Number.isFinite(priceMinor) && priceMinor > 0) {
        out.push(fill(s.advice.deposit, { price: formatMoney(priceMinor, c) }));
    }
    out.push(s.advice.waiver);
    return out.filter((x) => x);
}

// ---- the DOM panel ------------------------------------------------------------------------------------------------

export const STYLE = `
.sips{--sips-text:#1e1e1e;--sips-muted:#50575e;--sips-bg:#fff;--sips-panel:#f6f7f7;--sips-border:#c3c4c7;
--sips-accent:#2271b1;--sips-accent-text:#fff;--sips-focus:#2271b1;--sips-good:#00703c;--sips-warn:#8a6100;
--sips-bad:#b32d2e;--sips-radius:4px;--sips-gap:12px;--sips-font:inherit;--sips-size:14px;
font-family:var(--sips-font);font-size:var(--sips-size);line-height:1.45;color:var(--sips-text);background:var(--sips-bg);
box-sizing:border-box;max-width:100%}
.sips *,.sips *::before,.sips *::after{box-sizing:border-box}
.sips h2.sips-title{font-size:1.25em;margin:0 0 4px;padding:0;color:inherit}
.sips p{margin:0 0 var(--sips-gap)}
.sips .sips-muted{color:var(--sips-muted)}
.sips .sips-overwrite{display:flex;gap:8px;align-items:flex-start;margin:12px 0 4px}
.sips .sips-overwrite input{margin-top:3px}
.sips fieldset{border:0;margin:0 0 var(--sips-gap);padding:0;min-width:0}
.sips legend{font-weight:600;padding:0;margin:0 0 6px}
.sips .sips-methods{display:flex;flex-wrap:wrap;gap:6px}
.sips .sips-method{position:relative}
.sips .sips-method input{position:absolute;opacity:0;width:1px;height:1px;margin:0}
.sips .sips-method span{display:inline-block;padding:6px 10px;border:1px solid var(--sips-border);border-radius:var(--sips-radius);
background:var(--sips-bg);cursor:pointer}
.sips .sips-method input:checked+span{border-color:var(--sips-accent);box-shadow:inset 0 0 0 1px var(--sips-accent);font-weight:600}
.sips .sips-method input:focus-visible+span{outline:2px solid var(--sips-focus);outline-offset:2px}
.sips .sips-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:var(--sips-gap)}
.sips .sips-field{display:flex;flex-direction:column;gap:3px;min-width:0}
.sips .sips-field label,.sips .sips-field .sips-label{font-weight:600}
.sips .sips-input{display:flex;align-items:stretch;border:1px solid var(--sips-border);border-radius:var(--sips-radius);
background:var(--sips-bg);overflow:hidden}
.sips .sips-input:focus-within{border-color:var(--sips-focus);box-shadow:0 0 0 1px var(--sips-focus)}
.sips .sips-input input,.sips .sips-input select{flex:1;min-width:0;border:0;margin:0;padding:6px 8px;font:inherit;color:inherit;
background:transparent;box-shadow:none;outline:0;min-height:32px}
.sips .sips-affix{display:flex;align-items:center;padding:0 8px;background:var(--sips-panel);color:var(--sips-muted)}
.sips .sips-hint{font-size:.9em;color:var(--sips-muted)}
.sips .sips-error{font-size:.9em;color:var(--sips-bad)}
.sips .sips-error:empty,.sips .sips-hint:empty{display:none}
.sips [aria-invalid=true]{color:var(--sips-bad)}
.sips .sips-rates3{display:flex;gap:6px}
.sips details{margin:0 0 var(--sips-gap);border:1px solid var(--sips-border);border-radius:var(--sips-radius);background:var(--sips-bg)}
.sips summary{cursor:pointer;padding:8px 10px;font-weight:600}
.sips summary:focus-visible{outline:2px solid var(--sips-focus);outline-offset:2px}
.sips details>div{padding:0 10px 10px}
.sips .sips-results{border-top:1px solid var(--sips-border);padding-top:var(--sips-gap);margin-top:var(--sips-gap)}
.sips table{width:100%;border-collapse:collapse;margin:0 0 var(--sips-gap)}
.sips caption{text-align:left;font-weight:600;padding:0 0 6px}
.sips th,.sips td{text-align:left;padding:6px 8px;border-bottom:1px solid var(--sips-border);vertical-align:middle}
.sips thead th{font-size:.9em;color:var(--sips-muted);font-weight:600}
.sips td.sips-num,.sips th.sips-num{text-align:right;font-variant-numeric:tabular-nums}
.sips td.sips-sugg{font-weight:600}
.sips td.sips-use,.sips th.sips-use{text-align:center;width:4em}
.sips td.sips-use input{width:18px;height:18px;margin:0}
.sips .sips-summary{padding:10px;border-radius:var(--sips-radius);background:var(--sips-panel);margin:0 0 var(--sips-gap)}
.sips .sips-summary p{margin:0 0 4px}
.sips .sips-summary p:last-child{margin:0}
.sips .sips-verdict{font-weight:600}
.sips .sips-v-strong{color:var(--sips-good)}.sips .sips-v-ok{color:var(--sips-good)}
.sips .sips-v-slow{color:var(--sips-warn)}.sips .sips-v-loss{color:var(--sips-bad)}
.sips .sips-warn{color:var(--sips-warn)}
.sips .sips-alert{color:var(--sips-bad);font-weight:600}
.sips ol.sips-steps{margin:0;padding:0 0 0 1.4em}
.sips ol.sips-steps li{display:list-item;padding:2px 0;overflow:hidden}
.sips ol.sips-steps .sips-step-value{float:right;font-variant-numeric:tabular-nums;padding-left:12px}
.sips ul.sips-advice{margin:0 0 var(--sips-gap);padding:0 0 0 1.2em;color:var(--sips-muted)}
.sips .sips-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.sips button.sips-btn{font:inherit;padding:7px 14px;border-radius:var(--sips-radius);border:1px solid var(--sips-border);
background:var(--sips-bg);color:var(--sips-text);cursor:pointer;min-height:34px}
.sips button.sips-primary{background:var(--sips-accent);border-color:var(--sips-accent);color:var(--sips-accent-text);font-weight:600}
.sips button.sips-btn:focus-visible{outline:2px solid var(--sips-focus);outline-offset:2px}
.sips button.sips-btn[disabled]{opacity:.55;cursor:not-allowed}
.sips .sips-status{color:var(--sips-good)}
.sips .sips-sr{position:absolute!important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
@media (max-width:520px){.sips .sips-grid{grid-template-columns:1fr}.sips th,.sips td{padding:6px 4px}}
`;

let mounted = 0;

function h(doc, tag, attrs, children) {
    const el = doc.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
        if (v === null || v === undefined || v === false) continue;
        if (k === 'class') el.className = v;
        else if (k === 'text') el.textContent = v;
        else if (k === 'checked' || k === 'disabled' || k === 'open' || k === 'value' || k === 'selected') el[k] = v;
        else el.setAttribute(k, v === true ? '' : String(v));
    }
    for (const c of [].concat(children || [])) {
        if (c === null || c === undefined || c === false) continue;
        el.appendChild(typeof c === 'string' ? doc.createTextNode(c) : c);
    }
    return el;
}

/**
 * Renders the panel into `container` and returns its controller.
 * @param {HTMLElement} container
 * @param {object} options see README.md
 */
export function mountPriceSuggest(container, options) {
    if (!container || !container.ownerDocument) throw new Error('mountPriceSuggest: a container element is required');
    const doc = container.ownerDocument;
    let opts = { ...(options || {}) };
    let strings = mergeStrings(opts.strings);
    let currency = normaliseCurrency(opts.currency);
    let targets = normaliseTargets(opts.targets, strings);
    let current = { ...(opts.currentRates || {}) };
    const methods = (Array.isArray(opts.methods) ? opts.methods : METHODS).filter((m) => METHODS.includes(m));
    const values = initialValues(opts.initial, opts.purchasePrice);
    if (!methods.includes(values.method)) values.method = methods[0] || 'roi';
    let ticks = new Set(defaultTicks(targets.map((t) => t.key), current));
    let result = null;
    let usedMessage = '';
    let howOpen = false;
    let moreOpen = false;
    let overwrite = false;
    const id = (opts.idPrefix || 'sips') + '-' + (++mounted);

    if (opts.injectStyle !== false && doc.head && !doc.getElementById('sips-style')) {
        const st = doc.createElement('style');
        st.id = 'sips-style';
        st.textContent = STYLE;
        doc.head.appendChild(st);
    }

    const root = h(doc, 'div', { class: 'sips', role: 'group', 'aria-labelledby': `${id}-title` });
    const fieldsBox = h(doc, 'div', { class: 'sips-fields' });
    const resultsBox = h(doc, 'div', { class: 'sips-results' });
    const live = h(doc, 'div', { class: 'sips-sr', 'aria-live': 'polite', 'aria-atomic': 'true' });
    container.innerHTML = '';
    container.appendChild(root);

    function field(name, labelText) {
        const fid = `${id}-${name}`;
        const hint = strings.hints[name] || '';
        const input = h(doc, 'input', {
            type: 'text', inputmode: 'decimal', id: fid, name, value: values[name], autocomplete: 'off',
            'aria-describedby': `${fid}-hint ${fid}-err`, 'data-sips': name,
        });
        const wrap = [input];
        if (MONEY_FIELDS.has(name)) {
            const affix = h(doc, 'span', { class: 'sips-affix', 'aria-hidden': 'true', text: currency.symbol });
            if (currency.position === 'after') wrap.push(affix);
            else wrap.unshift(affix);
        }
        return h(doc, 'div', { class: 'sips-field' }, [
            h(doc, 'label', { for: fid, text: labelText }),
            h(doc, 'div', { class: 'sips-input' }, wrap),
            h(doc, 'span', { class: 'sips-hint', id: `${fid}-hint`, text: hint }),
            h(doc, 'span', { class: 'sips-error', id: `${fid}-err` }),
        ]);
    }

    function select(name, choices, labelText) {
        const fid = `${id}-${name}`;
        const sel = h(doc, 'select', { id: fid, name, 'data-sips': name, 'aria-describedby': `${fid}-err` },
            choices.map(([v, t]) => h(doc, 'option', { value: v, text: t, selected: values[name] === v })));
        return h(doc, 'div', { class: 'sips-field' }, [
            h(doc, 'label', { for: fid, text: labelText }),
            h(doc, 'div', { class: 'sips-input' }, [sel]),
            h(doc, 'span', { class: 'sips-error', id: `${fid}-err` }),
        ]);
    }

    function competitorGroup() {
        const gid = `${id}-competitorRates`;
        const inputs = [0, 1, 2].map((i) => h(doc, 'div', { class: 'sips-input' }, [
            h(doc, 'span', { class: 'sips-affix', 'aria-hidden': 'true', text: currency.symbol }),
            h(doc, 'input', {
                type: 'text', inputmode: 'decimal', id: `${gid}-${i}`, name: `competitorRates.${i}`,
                value: values.competitorRates[i], autocomplete: 'off', 'data-sips': `competitorRates.${i}`,
                'aria-label': fill(strings.fields.competitorRate, { n: i + 1 }), 'aria-describedby': `${gid}-hint ${gid}-err`,
            }),
        ]));
        return h(doc, 'div', { class: 'sips-field', role: 'group', 'aria-labelledby': `${gid}-label` }, [
            h(doc, 'span', { class: 'sips-label', id: `${gid}-label`, text: strings.fields.competitorRates }),
            h(doc, 'div', { class: 'sips-rates3' }, inputs),
            h(doc, 'span', { class: 'sips-hint', id: `${gid}-hint`, text: strings.hints.competitorRates || '' }),
            h(doc, 'span', { class: 'sips-error', id: `${gid}-err` }),
        ]);
    }

    function fieldFor(name) {
        if (name === 'competitorRates') return competitorGroup();
        if (name === 'marketPosition') {
            return select('marketPosition', Object.keys(POSITIONS).map((p) => [p, strings.positions[p]]), strings.fields.marketPosition);
        }
        if (name === 'price' && values.method === 'market') return field('price', strings.fields.priceOptional);
        return field(name, strings.fields[name]);
    }

    function renderFields() {
        const oldMore = fieldsBox.querySelector('details.sips-more');
        if (oldMore) moreOpen = oldMore.open;
        const main = MAIN_FIELDS[values.method];
        const more = COST_FIELDS.filter((f) => !main.includes(f));
        fieldsBox.innerHTML = '';
        fieldsBox.appendChild(h(doc, 'p', { class: 'sips-muted', text: strings.methodHelp[values.method] }));
        fieldsBox.appendChild(h(doc, 'div', { class: 'sips-grid' }, main.map(fieldFor)));
        const details = h(doc, 'details', { class: 'sips-more', open: moreOpen }, [
            h(doc, 'summary', { text: strings.moreCosts }),
            h(doc, 'div', {}, [h(doc, 'div', { class: 'sips-grid' }, more.map(fieldFor))]),
        ]);
        fieldsBox.appendChild(h(doc, 'div', { style: `height:var(--sips-gap)` }));
        fieldsBox.appendChild(details);
        fieldsBox.appendChild(h(doc, 'div', { class: 'sips-grid' }, [
            select('rounding', ROUNDINGS.map((r) => [r, strings.roundings[r]]), strings.fields.rounding),
            select('ladder', Object.keys(LADDERS).map((l) => [l, strings.ladders[l]]), strings.fields.ladder),
        ]));
    }

    function render() {
        root.innerHTML = '';
        root.appendChild(h(doc, 'h2', { class: 'sips-title', id: `${id}-title`, text: strings.title }));
        if (strings.intro) root.appendChild(h(doc, 'p', { class: 'sips-muted', text: strings.intro }));
        const radios = methods.map((m) => h(doc, 'label', { class: 'sips-method' }, [
            h(doc, 'input', { type: 'radio', name: `${id}-method`, value: m, checked: values.method === m, 'data-sips': 'method' }),
            h(doc, 'span', { text: strings.methods[m] }),
        ]));
        root.appendChild(h(doc, 'fieldset', {}, [h(doc, 'legend', { text: strings.method }),
            h(doc, 'div', { class: 'sips-methods' }, radios)]));
        root.appendChild(fieldsBox);
        root.appendChild(resultsBox);
        root.appendChild(live);
        renderFields();
        compute();
    }

    function showFieldErrors() {
        for (const el of root.querySelectorAll('.sips-error')) el.textContent = '';
        for (const el of root.querySelectorAll('[aria-invalid]')) el.removeAttribute('aria-invalid');
        if (!result || result.ok) return;
        let openMore = false;
        for (const e of result.errors) {
            if (!e.field) continue;
            const err = root.querySelector(`#${id}-${e.field}-err`);
            if (!err) continue;
            err.textContent = errorText(e.code, strings);
            for (const input of root.querySelectorAll(`[data-sips="${e.field}"],[data-sips^="${e.field}."]`)) {
                input.setAttribute('aria-invalid', 'true');
            }
            if (err.closest('details')) openMore = true;
        }
        if (openMore) {
            const d = root.querySelector('details.sips-more');
            if (d) d.open = true;
        }
    }

    function renderResults() {
        const oldHow = resultsBox.querySelector('details.sips-how');
        if (oldHow) howOpen = oldHow.open;
        resultsBox.innerHTML = '';
        const rows = buildRows(result, targets.map((t) => ({ key: t.key, label: t.label })), current, ticks, strings);
        const general = result && !result.ok ? result.errors.filter((e) => !e.field || !root.querySelector(`#${id}-${e.field}-err`)) : [];
        const tbody = h(doc, 'tbody', {}, rows.map((r) => h(doc, 'tr', {}, [
            h(doc, 'th', { scope: 'row', text: r.label }),
            h(doc, 'td', { class: 'sips-num sips-sugg', text: r.suggested === null ? strings.table.none : formatMoney(r.suggested, currency) }),
            h(doc, 'td', { class: 'sips-num sips-muted', text: r.current === null ? strings.table.notSet : formatMoney(r.current, currency) }),
            h(doc, 'td', { class: 'sips-use' }, [h(doc, 'input', {
                type: 'checkbox', 'data-sips-tick': r.key, checked: r.checked, disabled: r.suggested === null,
                'aria-label': fill(strings.table.useRow, { rate: r.label.toLowerCase() }),
            })]),
        ])));
        resultsBox.appendChild(h(doc, 'table', {}, [
            h(doc, 'caption', { text: strings.table.caption }),
            h(doc, 'thead', {}, [h(doc, 'tr', {}, [
                h(doc, 'th', { scope: 'col', text: strings.table.rate }),
                h(doc, 'th', { scope: 'col', class: 'sips-num', text: strings.table.suggested }),
                h(doc, 'th', { scope: 'col', class: 'sips-num', text: strings.table.current }),
                h(doc, 'th', { scope: 'col', class: 'sips-use', text: strings.table.use }),
            ])]),
            tbody,
        ]));

        const summary = h(doc, 'div', { class: 'sips-summary' });
        let spoken = '';
        if (general.length) {
            for (const e of general) summary.appendChild(h(doc, 'p', { class: 'sips-alert', text: errorText(e.code, strings) }));
        } else if (result && result.ok) {
            const t = paybackTexts(result, strings, currency);
            if (t.verdict) summary.appendChild(h(doc, 'p', { class: `sips-verdict sips-v-${result.verdict}`, text: t.verdict }));
            if (t.payback) summary.appendChild(h(doc, 'p', { text: t.payback }));
            if (t.profit) summary.appendChild(h(doc, 'p', { text: t.profit }));
            for (const w of t.warnings) summary.appendChild(h(doc, 'p', { class: 'sips-warn', text: w }));
            spoken = [t.verdict, t.payback, t.profit].filter(Boolean).join(' ');
        }
        if (summary.childNodes.length) resultsBox.appendChild(summary);
        live.textContent = spoken;

        if (result && result.ok) {
            const steps = stepRows(result, strings, currency);
            resultsBox.appendChild(h(doc, 'details', { class: 'sips-how', open: howOpen }, [
                h(doc, 'summary', { text: strings.howTitle }),
                h(doc, 'div', {}, [h(doc, 'ol', { class: 'sips-steps' }, steps.map((s) => h(doc, 'li', {}, [
                    h(doc, 'span', { class: 'sips-step-value', text: s.value }), s.label,
                ])))]),
            ]));
            if (opts.advice !== false) {
                const advice = adviceTexts(result, values, strings, currency);
                if (advice.length) {
                    resultsBox.appendChild(h(doc, 'p', { class: 'sips-label', text: strings.adviceTitle }));
                    resultsBox.appendChild(h(doc, 'ul', { class: 'sips-advice' }, advice.map((a) => h(doc, 'li', { text: a }))));
                }
            }
        }

        const selected = selectedRates(result, targets, ticks);
        const existing = existingCount();
        if (existing > 0) {
            resultsBox.appendChild(h(doc, 'label', { class: 'sips-overwrite' }, [
                h(doc, 'input', { type: 'checkbox', 'data-sips-overwrite': '1', checked: overwrite }),
                h(doc, 'span', {}, [
                    h(doc, 'strong', { text: strings.overwrite }),
                    h(doc, 'span', { class: 'sips-muted', text: ' ' + strings.overwriteHint }),
                ]),
            ]));
        }
        const actions = h(doc, 'div', { class: 'sips-actions' }, [
            h(doc, 'button', { type: 'button', class: 'sips-btn sips-primary', 'data-sips-action': 'use',
                disabled: Object.keys(selected).length === 0, text: strings.use }),
            typeof opts.onCancel === 'function'
                ? h(doc, 'button', { type: 'button', class: 'sips-btn', 'data-sips-action': 'cancel', text: strings.cancel }) : null,
            h(doc, 'span', { class: usedMessage ? 'sips-status' : 'sips-muted', role: usedMessage ? 'status' : null,
                text: usedMessage || (overwrite && existing > 0 ? replacesText(strings, existing) : strings.note) }),
        ]);
        resultsBox.appendChild(actions);
    }

    /** How many price rows the product has now (the platform's currentCount, else the filled currentRates). */
    function existingCount() {
        if (Number.isFinite(Number(opts.currentCount))) return Math.max(0, Math.floor(Number(opts.currentCount)));
        return Object.values(current).filter((v) => v !== null && v !== undefined && v !== '').length;
    }

    function compute() {
        result = suggest(toInput(values, currency));
        showFieldErrors();
        renderResults();
        if (typeof opts.onChange === 'function') opts.onChange(result, settingsOf(values));
    }

    function onInput(ev) {
        const name = ev.target && ev.target.getAttribute && ev.target.getAttribute('data-sips');
        if (!name || name === 'method') return;
        if (name.startsWith('competitorRates.')) values.competitorRates[Number(name.split('.')[1])] = ev.target.value;
        else values[name] = ev.target.value;
        usedMessage = '';
        compute();
    }

    function onChange(ev) {
        const t = ev.target;
        if (!t || !t.getAttribute) return;
        if (t.getAttribute('data-sips') === 'method') {
            values.method = t.value;
            usedMessage = '';
            renderFields();
            compute();
            return;
        }
        if (t.hasAttribute('data-sips-overwrite')) {
            overwrite = !!t.checked;
            if (overwrite) for (const tg of targets) ticks.add(tg.key); // replacing all prices: offer every generated one
            usedMessage = '';
            renderResults();
            const box = root.querySelector('[data-sips-overwrite]');
            if (box) box.focus();
            return;
        }
        const key = t.getAttribute('data-sips-tick');
        if (key) {
            if (t.checked) ticks.add(key);
            else ticks.delete(key);
            const use = root.querySelector('[data-sips-action="use"]');
            if (use) use.disabled = Object.keys(selectedRates(result, targets, ticks)).length === 0;
            return;
        }
        if (t.tagName === 'SELECT') onInput(ev);
    }

    function onClick(ev) {
        const btn = ev.target && ev.target.closest ? ev.target.closest('[data-sips-action]') : null;
        if (!btn || btn.disabled) return;
        if (btn.getAttribute('data-sips-action') === 'use') {
            const selected = selectedRates(result, targets, ticks);
            if (typeof opts.onUse === 'function') opts.onUse(selected, settingsOf(values), { overwrite: overwrite && existingCount() > 0 });
            usedMessage = strings.used;
            renderResults();
            const again = root.querySelector('[data-sips-action="use"]');
            if (again) again.focus();
        } else if (btn.getAttribute('data-sips-action') === 'cancel' && typeof opts.onCancel === 'function') {
            opts.onCancel();
        }
    }

    root.addEventListener('input', onInput);
    root.addEventListener('change', onChange);
    root.addEventListener('click', onClick);
    render();

    return {
        element: root,
        /** The latest twin result. */
        getResult: () => result,
        /** The settings to remember (same shape as handed to onUse). */
        getSettings: () => settingsOf(values),
        /** The ticked suggestions in minor units. */
        getSelected: () => selectedRates(result, targets, ticks),
        /** Whether "Overwrite current prices" is ticked (only meaningful while the product has prices). */
        getOverwrite: () => overwrite && existingCount() > 0,
        /** Change options after mounting (currentRates, currency, targets, strings, purchasePrice); keeps typed values. */
        update(next) {
            opts = { ...opts, ...(next || {}) };
            strings = mergeStrings(opts.strings);
            currency = normaliseCurrency(opts.currency);
            targets = normaliseTargets(opts.targets, strings);
            if (next && next.currentRates) {
                current = { ...next.currentRates };
                ticks = new Set(defaultTicks(targets.map((t) => t.key), current));
            }
            if (next && next.purchasePrice !== undefined && values.price.trim() === '') {
                values.price = str(next.purchasePrice).trim();
            }
            render();
        },
        /** Removes the panel and its listeners. */
        destroy() {
            root.removeEventListener('input', onInput);
            root.removeEventListener('change', onChange);
            root.removeEventListener('click', onClick);
            root.remove();
        },
    };
}
