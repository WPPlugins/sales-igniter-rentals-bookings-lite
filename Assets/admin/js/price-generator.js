/**
 * "Generate my price" on the product edit screen (Admin\PriceGenerator), a script module.
 *
 * Queued only while the tool is switched on. It reads its settings from the JSON in
 * #sibooking-price-generator-config, puts a "Generate my price" button beside Daily Price on the
 * "Rentals & Bookings" box's Pricing tab, and on a click loads the shared price suggestion panel
 * (price-suggest/si-price-suggest-panel.js, the pricing engine's copy, see si-price-suggest.REF)
 * into a dialog. "Use selected prices" fills the ticked price fields and adds the panel's settings
 * to the product form; nothing is saved until the product is updated.
 *
 * Extension point (for another plugin; this file names none):
 *
 *   (window.sibookingPriceGeneratorExtensions = window.sibookingPriceGeneratorExtensions || []).push(function (kit) {
 *       return {
 *           // optional: put the button (its wrapper element) somewhere else; return true when placed
 *           place: function (el) { ...; return true; },
 *           // optional, asked at every opening: other price fields for the panel, or null for the
 *           // next extension (and finally this plugin's own Hourly / Daily Price fields)
 *           adapter: function () {
 *               return { targets: [{ key: 'day', label: '1 day' }, ...],   // the panel's rate keys
 *                        currentRates: { day: 4500, ... },               // minor units, null when empty
 *                        fill: function (selected, options) { ... },     // { day: 900, ... } minor units
 *                        // optional, to take part in "Overwrite current prices": say so, and say how
 *                        // many price rows the product has now. fill() then gets options.overwrite
 *                        // true when the merchant ticked it: end with ONLY the selected prices (every
 *                        // other row removed or emptied). An adapter without overwrite: true never
 *                        // shows the box.
 *                        overwrite: true,
 *                        currentCount: 3 };
 *           },
 *       };
 *   });
 *
 * Push from a classic script queued on `sibooking_price_generator_enqueue`: it runs before this
 * deferred module. The kit: config, currency, toMinor(text), toMajor(minor), field(key, scope),
 * input(key, scope), label(key), setValue(input, value).
 */

const CONFIG_ID = 'sibooking-price-generator-config';
const PANEL = '@sibooking/price-suggest-panel';
const BOX = 'acf-group_61d28753aedd5';

// ---- pure parts (tests/js/price-generator.test.js) -----------------------------------------------------------

/**
 * A typed price as integer minor units: '45' → 4500, '8.5' → 850 (decimals 2). Exact on the decimal
 * text (no float maths); more digits than the currency has are rounded half up. Empty, not a
 * number or negative: null.
 *
 * @param {string|number|null} value
 * @param {number} decimals
 * @returns {number|null}
 */
export function toMinor(value, decimals) {
    if (value === null || value === undefined) return null;
    const text = String(value).trim();
    const m = /^(\d*)(?:\.(\d*))?$/.exec(text);
    if (!m || (m[1] === '' && (m[2] === undefined || m[2] === ''))) return null;
    const d = Math.max(0, Math.min(4, Number(decimals) || 0));
    const whole = m[1] === '' ? '0' : m[1];
    const frac = m[2] || '';
    const kept = (frac + '0'.repeat(d)).slice(0, d);
    let minor = Number(whole + kept);
    if (frac.length > d && Number(frac.charAt(d)) >= 5) minor += 1;
    return Number.isSafeInteger(minor) ? minor : null;
}

/**
 * Integer minor units as the text a price field takes: 900 → '9', 856 → '8.56', 850 → '8.50'
 * (decimals 2); whole amounts drop their zeros, others keep the currency's digits.
 *
 * @param {number} minor
 * @param {number} decimals
 * @returns {string}
 */
export function toMajor(minor, decimals) {
    const d = Math.max(0, Math.min(4, Number(decimals) || 0));
    const n = Math.round(Number(minor));
    if (!Number.isFinite(n)) return '';
    const sign = n < 0 ? '-' : '';
    const digits = String(Math.abs(n)).padStart(d + 1, '0');
    const whole = d ? digits.slice(0, digits.length - d) : digits;
    const frac = d ? digits.slice(digits.length - d) : '';
    return sign + (frac && /[1-9]/.test(frac) ? whole + '.' + frac : whole);
}

/**
 * How many prices are set now: the rates that are not empty (null, undefined or '').
 *
 * @param {Object<string, number|null>} rates minor units by rate key
 * @returns {number}
 */
export function countFilled(rates) {
    return Object.values(rates || {}).filter((v) => v !== null && v !== undefined && v !== '').length;
}

/**
 * The target fields "Overwrite current prices" empties: with overwrite on, every target the
 * merchant did not pick; with it off, none.
 *
 * @param {string[]} targetKeys every rate key the screen holds
 * @param {string[]} selectedKeys the keys the merchant picked
 * @param {boolean} overwrite
 * @returns {string[]}
 */
export function keysToClear(targetKeys, selectedKeys, overwrite) {
    if (!overwrite) return [];
    return (targetKeys || []).filter((k) => !(selectedKeys || []).includes(k));
}

/**
 * The rates this plugin's own fields hold: the hourly price (unless the rental is booked by the
 * date only) and the daily price.
 *
 * @param {string} rentalType the Rental Type select's value
 * @param {{hour?: string, day?: string}} labels the fields' own labels
 * @returns {{key: string, label: string}[]}
 */
export function ownTargets(rentalType, labels) {
    const l = labels || {};
    const out = [];
    if (rentalType !== 'date') out.push({ key: 'hour', label: l.hour || 'Hourly Price' });
    out.push({ key: 'day', label: l.day || 'Daily Price' });
    return out;
}

// ---- the screen ------------------------------------------------------------------------------------------------

function readConfig(doc) {
    const el = doc.getElementById(CONFIG_ID);
    if (!el) return null;
    try {
        return JSON.parse(el.textContent || 'null');
    } catch (e) {
        return null;
    }
}

function makeKit(doc, config) {
    const decimals = config.currency && Number.isInteger(config.currency.decimals) ? config.currency.decimals : 2;
    const box = () => doc.getElementById(BOX) || doc;
    const kit = {
        config,
        currency: config.currency,
        toMinor: (value) => toMinor(value, decimals),
        toMajor: (minor) => toMajor(minor, decimals),
        /** The ACF field wrapper of key (outside repeater template rows), in scope or the product box. */
        field(key, scope) {
            const list = (scope || box()).querySelectorAll('.acf-field[data-key="' + key + '"]');
            for (const f of list) {
                if (!f.closest('.acf-clone')) return f;
            }
            return null;
        },
        /** The field's input or select. */
        input(key, scope) {
            const f = kit.field(key, scope);
            return f ? f.querySelector('.acf-input input:not([type="hidden"]), .acf-input select') : null;
        },
        /** The field's label as shown (its own text, without the required mark or a help icon). */
        label(key) {
            const f = kit.field(key);
            const label = f ? f.querySelector('.acf-label label') : null;
            if (!label) return '';
            let text = '';
            label.childNodes.forEach((n) => {
                if (n.nodeType === 3) text += n.textContent;
            });
            return text.replace(/\s+/g, ' ').trim();
        },
        /** Sets a field's value as typing would (input + change, so the screen's own scripts follow). */
        setValue(input, value) {
            if (!input) return;
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            const f = input.closest('.acf-field') || input;
            f.classList.remove('sibooking-pg-filled');
            void f.offsetWidth; // restart the highlight
            f.classList.add('sibooking-pg-filled');
            setTimeout(() => f.classList.remove('sibooking-pg-filled'), 2500);
        },
    };
    return kit;
}

/** This plugin's own fields: Hourly Price and Daily Price. */
function ownAdapter(kit) {
    const f = kit.config.fields || {};
    const typeInput = kit.input(f.rentalType);
    const inputs = { hour: kit.input(f.hour), day: kit.input(f.day) };
    const targets = ownTargets(typeInput ? typeInput.value : '', { hour: kit.label(f.hour), day: kit.label(f.day) })
        .filter((t) => inputs[t.key]);
    const currentRates = {};
    for (const t of targets) currentRates[t.key] = kit.toMinor(inputs[t.key].value);
    return {
        targets,
        currentRates,
        overwrite: true,
        currentCount: countFilled(currentRates),
        fill(selected, options) {
            const clear = keysToClear(targets.map((t) => t.key), Object.keys(selected || {}), !!(options && options.overwrite));
            for (const t of targets) {
                if (Object.prototype.hasOwnProperty.call(selected, t.key)) kit.setValue(inputs[t.key], kit.toMajor(selected[t.key]));
                else if (clear.includes(t.key) && inputs[t.key].value !== '') kit.setValue(inputs[t.key], '');
            }
        },
    };
}

function start(doc, win) {
    const config = readConfig(doc);
    if (!config || doc.querySelector('.sibooking-pg')) return;
    const kit = makeKit(doc, config);
    const strings = config.strings || {};
    const extensions = (Array.isArray(win.sibookingPriceGeneratorExtensions) ? win.sibookingPriceGeneratorExtensions : [])
        .map((fn) => {
            try {
                return typeof fn === 'function' ? fn(kit) || null : null;
            } catch (e) {
                win.console && win.console.error(e);
                return null;
            }
        })
        .filter(Boolean);

    // the button and its status line
    const wrap = doc.createElement('div');
    wrap.className = 'sibooking-pg';
    const button = doc.createElement('button');
    button.type = 'button';
    button.className = 'button sibooking-pg-button';
    button.setAttribute('aria-haspopup', 'dialog');
    button.textContent = strings.button || 'Generate my price';
    const status = doc.createElement('span');
    status.className = 'sibooking-pg-status';
    status.setAttribute('role', 'status');
    wrap.append(button, status);

    let placed = false;
    for (const ext of extensions) {
        if (typeof ext.place === 'function' && ext.place(wrap) === true) {
            placed = true;
            break;
        }
    }
    if (!placed) {
        const day = kit.field((config.fields || {}).day);
        const at = day ? day.querySelector('.acf-input') : null;
        if (!at) return;
        at.appendChild(wrap);
    }

    let dialog = null;
    let body = null;
    let panel = null;
    let settings = config.initial || null;

    function closeDialog() {
        if (dialog && dialog.open) {
            dialog.close();
            button.focus();
        }
    }

    function ensureDialog() {
        if (dialog) return;
        dialog = doc.createElement('dialog');
        dialog.className = 'sibooking-pg-dialog';
        const inner = doc.createElement('div');
        inner.className = 'sibooking-pg-inner';
        const close = doc.createElement('button');
        close.type = 'button';
        close.className = 'sibooking-pg-close';
        close.setAttribute('aria-label', strings.close || 'Close');
        close.textContent = '×';
        close.addEventListener('click', closeDialog);
        body = doc.createElement('div');
        body.className = 'sibooking-pg-body';
        inner.append(close, body);
        dialog.appendChild(inner);
        // outside the product form: the panel's own inputs are never posted with the product
        doc.body.appendChild(dialog);
        dialog.addEventListener('click', (e) => {
            if (e.target === dialog) closeDialog();
        });
        dialog.addEventListener('close', () => {
            if (panel) {
                panel.destroy();
                panel = null;
            }
            button.focus();
        });
    }

    function remember(next) {
        settings = next;
        const form = button.closest('form') || doc.getElementById('post');
        if (!form) return;
        for (const [name, value] of [[config.input, JSON.stringify(next)], [config.nonceName, config.nonce]]) {
            let input = form.querySelector('input[type="hidden"][name="' + name + '"]');
            if (!input) {
                input = doc.createElement('input');
                input.type = 'hidden';
                input.name = name;
                form.appendChild(input);
            }
            input.value = value;
        }
    }

    function adapter() {
        for (const ext of extensions) {
            if (typeof ext.adapter !== 'function') continue;
            const a = ext.adapter();
            if (a && Array.isArray(a.targets) && typeof a.fill === 'function') return a;
        }
        return ownAdapter(kit);
    }

    // busy while the panel loads; never disabled, so the button keeps the focus and the dialog
    // gives it back when it closes
    let busy = false;
    button.addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        button.setAttribute('aria-busy', 'true');
        try {
            const { mountPriceSuggest } = await import(PANEL);
            const a = adapter();
            ensureDialog();
            if (panel) panel.destroy();
            status.textContent = '';
            panel = mountPriceSuggest(body, {
                initial: settings,
                purchasePrice: config.purchasePrice,
                currency: config.currency,
                targets: a.targets,
                currentRates: a.currentRates || {},
                // the box only for an adapter that can overwrite (an older extension cannot)
                currentCount: a.overwrite === true && Number.isFinite(Number(a.currentCount)) ? Number(a.currentCount) : 0,
                idPrefix: 'sibooking-pg',
                onUse(selected, next, used) {
                    a.fill(selected, { overwrite: !!(used && used.overwrite) });
                    remember(next);
                    closeDialog();
                    status.textContent = strings.filled || '';
                },
                onCancel: closeDialog,
            });
            const title = body.querySelector('.sips-title');
            if (title && title.id) dialog.setAttribute('aria-labelledby', title.id);
            dialog.showModal();
            const first = body.querySelector('input[data-sips]:checked, input[data-sips]');
            if (first) first.focus();
        } catch (e) {
            win.console && win.console.error(e);
        } finally {
            busy = false;
            button.removeAttribute('aria-busy');
        }
    });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => start(document, window));
    } else {
        start(document, window);
    }
}
