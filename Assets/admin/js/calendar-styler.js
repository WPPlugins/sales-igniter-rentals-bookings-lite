/**
 * Rentals -> Calendar Styler: choice cards, colour controls and the live preview.
 */
(function ($) {
    'use strict';

    $(function () {
        var $root = $('#sib-styler');
        if (!$root.length) return;

        var $frame = $('#sib-preview');
        var base = $root.data('preview');
        var reloadTimer = null;
        var loaded = ''; // the settings the frame shows (its address without the cache buster)
        var defaults = (window.sibookingCalendarStyler && window.sibookingCalendarStyler.defaults) || { picker: 'popup', layout: 'pricing' };

        /** A choice's value: the ticked card, or the hidden field when there is nothing to choose. */
        function choice(name, fallback) {
            return $root.find('input[name="' + name + '"]').filter(':checked, [type="hidden"]').first().val() || fallback;
        }

        function val() {
            return {
                picker: choice('sibooking_date_picker_style', defaults.picker),
                layout: choice('sibooking_product_layout', defaults.layout),
                style: $root.find('input[name="sibooking_calendar_style"]:checked').val() || 'airy',
                color: ($('#sib-color').val() || '#0274be').toLowerCase(),
                radius: parseInt($('#sib-radius').val(), 10) || 0,
                interval: $('#sib-interval').val() || 30,
                units: $('#sib-units').is(':checked') ? 1 : 0,
                ok: hex('#sib-sc-ok', '#166534'),
                okbg: hex('#sib-sc-ok_bg', '#e7f6ec'),
                low: hex('#sib-sc-low', '#b8560d'),
                lowbg: hex('#sib-sc-low_bg', '#fef3e7'),
                lowqty: parseInt($('#sib-low').val(), 10) || 2,
                steps: $('#sib-steps').is(':checked') ? 1 : 0,
                prices: $('#sib-prices').is(':checked') ? 1 : 0,
                sameday: $('#sib-sameday').val() || 'auto',
                chips: $('#sib-chips').is(':checked') ? 1 : 0,
                l_start: $('#sib-label-start').val() || '', l_starttime: $('#sib-label-starttime').val() || '', l_end: $('#sib-label-end').val() || '', l_endtime: $('#sib-label-endtime').val() || ''
            };
        }

        function hex(sel, fallback) {
            var v = String($(sel).val() || '').trim().toLowerCase();
            return /^#[0-9a-f]{6}$/.test(v) ? v : fallback;
        }

        function rgb(hex) {
            var m = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex);
            return m ? [parseInt(m[1], 16), parseInt(m[2], 16), parseInt(m[3], 16)].join(',') : '2,116,190';
        }

        function previewUrl() {
            var v = val();
            var sep = base.indexOf('?') === -1 ? '?' : '&';
            // options an add-on put on the screen (CalendarStyler::extras())
            var extra = {};
            $root.find('.sib-styler-extra').each(function () {
                extra[$(this).data('param')] = this.type === 'checkbox' ? (this.checked ? 1 : 0) : this.value;
            });
            return base + sep + $.param($.extend(extra, { picker: v.picker, layout: v.layout, style: v.style, color: v.color, radius: v.radius, interval: v.interval, units: v.units, ok: v.ok, okbg: v.okbg, low: v.low, lowbg: v.lowbg, lowqty: v.lowqty, steps: v.steps, prices: v.prices, sameday: v.sameday, chips: v.chips, l_start: v.l_start, l_starttime: v.l_starttime, l_end: v.l_end, l_endtime: v.l_endtime, _: Date.now() }));
        }

        /**
         * Load the frame with the settings on the screen, once they settle: a click waits 150 ms,
         * typing (delay) a little longer. Settings the frame already shows do not load it again
         * (a text field sends input while typing and change when it loses focus).
         */
        function reload(delay) {
            clearTimeout(reloadTimer);
            reloadTimer = setTimeout(function () {
                var url = previewUrl();
                var key = url.replace(/&_=\d+$/, '');
                if (key === loaded) return;
                loaded = key;
                $frame.attr('src', url);
            }, typeof delay === 'number' ? delay : 150);
        }
        function reloadSoon() { reload(400); }

        function pushVars() {
            var v = val();
            if ($frame[0].contentWindow) {
                $frame[0].contentWindow.postMessage({ type: 'sib-styler-vars', color: v.color, rgb: rgb(v.color), radius: v.radius, style: v.style, sameDayFlow: v.sameday, durationChips: !!v.chips, stock: { '--sib-ok': v.ok, '--sib-ok-bg': v.okbg, '--sib-warn': v.low, '--sib-warn-bg': v.lowbg } }, '*');
            }
        }

        function syncCards() {
            $root.find('.sib-choice').each(function () {
                $(this).toggleClass('is-on', $(this).find('input').is(':checked'));
            });
            // another plugin's picker or layout may need the other controls to follow the choice
            $root.trigger('sib:styler:sync', [val()]);
        }

        // choice cards
        $root.on('change', 'input[name="sibooking_date_picker_style"]', function () { syncCards(); reload(); });
        $root.on('change', 'input[name="sibooking_product_layout"]', function () { syncCards(); reload(); });
        $root.on('change', 'input[name="sibooking_calendar_style"]', function () { syncCards(); pushVars(); });

        // colour: native picker <-> hex field <-> swatches
        function setColor(c, fromPicker) {
            c = String(c || '').trim().toLowerCase();
            if (!/^#[0-9a-f]{6}$/.test(c)) return;
            $('#sib-color').val(c);
            if (!fromPicker) $('#sib-color-picker').val(c);
            $root.find('.sib-swatch').each(function () { $(this).toggleClass('is-on', $(this).data('color') === c); });
            pushVars();
        }
        // the four stock badge colours: same native picker <-> hex field pairing
        $root.on('input change', '.sib-stock-hex', function () {
            var v = String(this.value || '').trim().toLowerCase();
            if (!/^#[0-9a-f]{6}$/.test(v)) return;
            $('#' + this.id + '-picker').val(v);
            pushVars();
        });
        $root.on('input change', 'input[type="color"][id$="-picker"]', function () {
            var target = this.id.replace(/-picker$/, '');
            if (target === 'sib-color') return; // the main colour has its own handler
            $('#' + target).val(String(this.value).toLowerCase());
            pushVars();
        });
        $('#sib-low').on('input change', reloadSoon);

        $('#sib-color-picker').on('input change', function () { setColor(this.value, true); });
        $('#sib-color').on('input change', function () { setColor(this.value); });
        $root.on('click', '.sib-swatch', function () { setColor($(this).data('color')); });

        // radius / interval / units
        $('#sib-radius').on('input change', function () { $('#sib-radius-out').text(this.value + 'px'); pushVars(); });
        $('#sib-interval, #sib-units, #sib-steps, #sib-prices').on('change', function () { reload(); });
        $('#sib-sameday, #sib-chips').on('change', function () { pushVars(); });
        $root.on('change', '.sib-styler-extra', function () { reload(); });
        // text an add-on put here and the four labels follow the typing
        $root.on('input', '.sib-styler-extra:not([type="checkbox"])', reloadSoon);
        $('#sib-label-start, #sib-label-starttime, #sib-label-end, #sib-label-endtime').on('input change', reloadSoon);

        // preview width
        $root.on('click', '.sib-device-toggle button', function () {
            $(this).addClass('is-on').siblings().removeClass('is-on');
            $frame.css('width', $(this).data('width') + 'px');
        });

        // a colour, radius or style changed while the frame was loading went to the page it
        // replaced: give the loaded page the values on the screen now
        $frame.on('load', pushVars);

        // frame height follows the content
        window.addEventListener('message', function (e) {
            if (e.data && e.data.type === 'sib-preview-height' && e.data.height) {
                $frame.css('height', Math.max(420, Math.min(1400, e.data.height + 8)) + 'px');
            }
        });

        // reset
        $('#sib-styler-reset').on('click', function () {
            $root.find('input[name="sibooking_date_picker_style"][value="' + defaults.picker + '"]').prop('checked', true);
            $root.find('input[name="sibooking_product_layout"][value="' + defaults.layout + '"]').prop('checked', true);
            $root.find('input[name="sibooking_calendar_style"][value="airy"]').prop('checked', true);
            setColor('#0274be');
            $('#sib-radius').val(10).trigger('input');
            $('#sib-interval').val('30');
            $('#sib-units').prop('checked', false);
            $('#sib-sc-ok, #sib-sc-ok-picker').val('#166534');
            $('#sib-sc-ok_bg, #sib-sc-ok_bg-picker').val('#e7f6ec');
            $('#sib-sc-low, #sib-sc-low-picker').val('#b8560d');
            $('#sib-sc-low_bg, #sib-sc-low_bg-picker').val('#fef3e7');
            $('#sib-low').val(2);
            $('#sib-steps').prop('checked', true);
            $('#sib-prices').prop('checked', false);
            $('#sib-sameday').val('auto');
            $('#sib-chips').prop('checked', true);
            $('#sib-label-start, #sib-label-starttime, #sib-label-end, #sib-label-endtime').val('');
            // the options an add-on put here go back to their own defaults
            $root.find('.sib-styler-extra').each(function () {
                var def = $(this).attr('data-default');
                if (def === undefined) return;
                if (this.type === 'checkbox') { this.checked = def !== '' && def !== '0'; } else { $(this).val(def).trigger('input'); }
            });
            syncCards();
            reload();
        });

        syncCards();
        setColor(val().color);
        reload(0);
    });

})(jQuery);
