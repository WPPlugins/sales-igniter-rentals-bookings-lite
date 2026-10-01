/**
 * Shared behaviours for the sibooking admin screens.
 *
 *  - list-table selection bar: counts ticked rows, reveals the bulk-action bar, mirrors
 *    WordPress's own bulk <select> so the existing form handlers keep working
 *  - popover: one floating panel at a time, closes on outside click / Escape
 *  - settings shell: turns the ACF accordions of the options page into a side nav
 *  - filters toggle: shows / hides the ACF filter form behind a single button
 */
(function ($) {
	'use strict';

	window.sibAdmin = window.sibAdmin || {};

	/* ------------------------------------------------------------------ popover */
	function closePopover() {
		$('.sib-popover').remove();
	}
	function openPopover(anchor, html) {
		closePopover();
		var pop = $('<div class="sib-popover" role="dialog"></div>').html(html).appendTo('body');
		// centred under the clicked cell (above it when there is no room below), kept inside the viewport
		var rect = anchor.getBoundingClientRect();
		var w = pop.outerWidth(), h = pop.outerHeight();
		var vw = document.documentElement.clientWidth, vh = window.innerHeight;
		var left = rect.left + rect.width / 2 - w / 2;
		left = Math.max(12, Math.min(left, vw - w - 12));
		var top = rect.bottom + 6;
		if (top + h > vh - 12 && rect.top - h - 6 > 12) { top = rect.top - h - 6; }
		pop.css({ top: (window.scrollY + top) + 'px', left: (window.scrollX + left) + 'px' });
		pop.find('.sib-x').on('click', closePopover);
		return pop;
	}
	$(document).on('click', function (e) {
		if (!$(e.target).closest('.sib-popover, [data-sib-popover-anchor]').length) {
			closePopover();
		}
	});
	$(document).on('keydown', function (e) {
		if (e.key === 'Escape') { closePopover(); }
	});
	window.sibAdmin.openPopover = openPopover;
	window.sibAdmin.closePopover = closePopover;
	window.sibAdmin.esc = function (s) {
		return $('<div>').text(s == null ? '' : String(s)).html();
	};

	/* ------------------------------------------- list filters that submit on change */
	// A rows-per-page or product filter in a list toolbar reloads the list as soon as it
	// changes. It cannot say so with onchange="": ListShell prints the toolbar through
	// wp_kses(), which keeps no event-handler attributes.
	$(document).on('change', '#sib-list-form select[data-sib-autosubmit], #sib-list-form select[name="per_page"], #sib-list-form select[name="product_filter"]', function () {
		if (this.form) { this.form.submit(); }
	});

	/* --------------------------------------------------------- selection bar */
	function initSelectionBar(panel) {
		var bar = panel.find('.sib-selbar');
		if (!bar.length) { return; }
		var table = panel.find('table.wp-list-table');
		var boxes = function () { return table.find('tbody .check-column input[type="checkbox"]'); };
		var sync = function () {
			var n = 0;
			boxes().each(function () {
				$(this).closest('tr').toggleClass('sib-selected', this.checked);
				if (this.checked) { n++; }
			});
			bar.prop('hidden', n === 0);
			bar.find('.sib-n').text(bar.data('label').replace('%d', n));
			panel.find('[data-sib-needs-selection]').prop('disabled', n === 0);
		};
		table.on('change', 'input[type="checkbox"]', function () {
			// WordPress's own select-all lives in <thead>; let it run first
			setTimeout(sync, 0);
		});
		sync();

		// the visible bulk buttons drive the hidden WordPress bulk <select> + submit
		bar.on('click', '[data-sib-bulk]', function () {
			var action = $(this).data('sib-bulk');
			var form = table.closest('form');
			form.find('select[name="action"]').val(action);
			form.find('select[name="action2"]').val(action);
			// pass through any extra option (e.g. show_product_name) the bar exposes
			bar.find('input[data-sib-mirror]').each(function () {
				var target = form.find('input[name="' + $(this).data('sib-mirror') + '"]').not(this);
				target.prop('checked', this.checked);
			});
			if ($(this).data('sib-confirm') && !window.confirm($(this).data('sib-confirm'))) { return; }
			form.find('#doaction').trigger('click');
		});
	}

	/* -------------------------------------------------------- filters toggle */
	function initFilters(panel) {
		panel.on('click', '[data-sib-filters]', function () {
			var form = panel.find('.sib-filters');
			var open = !form.hasClass('sib-open');
			form.toggleClass('sib-open', open);
			$(this).attr('aria-expanded', open ? 'true' : 'false');
		});
	}

	/* ----------------------------------------------------------- settings nav */
	function initSettingsShell() {
		var wrap = $('.acf-settings-wrap');
		if (!wrap.length || !$('body').hasClass('sib-settings-page')) { return; }
		var form = wrap.find('form#post');
		if (!form.length) { return; }

		var title = wrap.find('> h1').first().text() || 'Settings';
		var panel = $(
			'<div class="sib-panel">' +
			(sibookingAdminL10n.logoUrl ? '<img class="sib-logo" src="' + window.sibAdmin.esc(sibookingAdminL10n.logoUrl) + '" alt="Sales Igniter" width="180" height="69" />' : '') +
			'<div class="sib-titlerow"><h1></h1><span class="sib-count"></span></div>' +
			'<div class="sib-settings"><nav class="sib-snav" aria-label="Settings sections"><span class="sib-sh"></span></nav><div class="sib-sbody"></div></div>' +
			'<div class="sib-savebar"></div>' +
			'</div>'
		);
		panel.find('h1').text(title);
		panel.find('.sib-count').text(sibookingAdminL10n.storeDefaults);
		panel.find('.sib-sh').text(sibookingAdminL10n.sections);

		// move the whole ACF form into the body so nothing about its submit changes
		form.detach().appendTo(panel.find('.sib-sbody'));
		wrap.append(panel);

		// each ACF accordion becomes a tab across the top; one section shows at a time
		var nav = panel.find('.sib-snav');
		// a fast mousedown / move / mouseup between two tabs would start a native link drag or a
		// text selection instead of a click, which reads as the tabs being stuck: the tabs are
		// not draggable, not selectable, and a mouse click never leaves a focus ring behind
		nav.on('mousedown', 'a', function (e) { if (e.button === 0) { e.preventDefault(); } });
		nav.on('dragstart', 'a', function (e) { e.preventDefault(); });
		var accordions = form.find('.acf-field-accordion');
		var stored = 0;
		try { stored = parseInt(window.localStorage.getItem('sibooking_settings_tab'), 10) || 0; } catch (e) { /* ignore */ }
		if (stored >= accordions.length) { stored = 0; }
		// an options page without accordions (contract signing, subscriptions) is one plain section
		if (!accordions.length) { panel.addClass('sib-no-tabs'); nav.hide(); }
		function activate(i, remember) {
			// an extra tab (the Calendar Styler, another plugin's panel) hides the form;
			// every ordinary tab brings it back
			form.show(); panel.find('.sib-savebar').show();
			accordions.removeClass('sib-active').eq(i).addClass('sib-active');
			nav.find('a').removeClass('sib-current').filter('[href="#sib-sec-' + i + '"]').addClass('sib-current');
			if (remember !== false) { try { window.localStorage.setItem('sibooking_settings_tab', String(i)); } catch (e) { /* ignore */ } }
		}
		accordions.each(function (i) {
			var acc = $(this);
			var label = acc.find('.acf-accordion-title label').first().text().trim();
			// ACF moves the fields that follow an accordion inside its content pane
			var count = acc.find('.acf-accordion-content > .acf-fields > .acf-field').length || acc.nextUntil('.acf-field-accordion').filter('.acf-field').length;
			var id = 'sib-sec-' + i;
			acc.attr('id', id);
			acc.addClass('-open').find('.acf-accordion-content').show();
			$('<a href="#' + id + '" role="tab" draggable="false"><span>' + window.sibAdmin.esc(label) + '</span><span class="sib-n">' + count + '</span></a>')
				.on('click', function (e) { e.preventDefault(); activate(i); })
				.appendTo(nav);
		});
		// extra panels printed on admin_footer (Admin\CalendarStyler::settings_tab, or another
		// plugin's) become tabs too: right after the accordion tab named in data-after, first
		// with data-position="first", otherwise last
		var extras = {};
		$('.sib-extra-tab').each(function () {
			var el = $(this).detach().prop('hidden', false).hide().appendTo(panel.find('.sib-sbody'));
			var slug = String(el.data('slug'));
			var tab = $('<a href="#' + el.attr('id') + '" role="tab" draggable="false"><span>' + window.sibAdmin.esc(el.data('label')) + '</span></a>');
			// data-after names the tab it follows; an empty data-after puts it last
			var afterLabel = el.data('after') === undefined ? '' : String(el.data('after'));
			var after = afterLabel === '' ? $() : nav.find('a').filter(function () { return $(this).find('span').first().text().trim() === afterLabel; }).first();
			if (String(el.data('position')) === 'first') { tab.prependTo(nav); } else if (after.length) { tab.insertAfter(after); } else { tab.appendTo(nav); }
			extras[slug] = { el: el, tab: tab };
			tab.on('click', function (e) { e.preventDefault(); activateExtra(slug); });
		});
		function hideExtras() { $.each(extras, function (k, x) { x.el.hide(); x.tab.removeClass('sib-current'); }); }
		function activateExtra(slug) {
			var x = extras[slug]; if (!x) { return; }
			accordions.removeClass('sib-active');
			nav.find('a').removeClass('sib-current');
			hideExtras();
			form.hide();
			panel.find('.sib-savebar').hide();
			x.el.show();
			x.tab.addClass('sib-current');
			try { window.localStorage.setItem('sibooking_settings_tab', 'extra:' + slug); } catch (e) { /* ignore */ }
		}
		var extraActivate = activate;
		activate = function (i, remember) { hideExtras(); extraActivate(i, remember); };

		var wantExtra = null;
		var m = /[?&]sib_tab=([a-z0-9-]+)/.exec(window.location.search);
		if (m && extras[m[1]]) { wantExtra = m[1]; }
		// ?sib_tab=<section-label-slug> (e.g. sib_tab=contracts) opens that accordion tab
		if (m && !wantExtra) {
			accordions.each(function (i) {
				var slug = $(this).find('.acf-accordion-title label').first().text().trim().toLowerCase().replace(/[^a-z0-9]+/g, '-');
				if (slug === m[1]) { stored = i; }
			});
		}
		if (!wantExtra) { try { var st = window.localStorage.getItem('sibooking_settings_tab') || ''; if (st.indexOf('extra:') === 0 && extras[st.slice(6)]) { wantExtra = st.slice(6); } } catch (e) { /* ignore */ } }
		if (wantExtra) { activateExtra(wantExtra); } else { activate(stored, false); }
		// ACF toggles accordions on click; the tabs own navigation now
		form.on('click', '.acf-accordion-title', function (e) { e.stopImmediatePropagation(); e.preventDefault(); });
		// a validation error in a hidden section would be invisible: jump to its tab
		form.on('submit', function () {
			setTimeout(function () {
				var bad = form.find('.acf-field.acf-error').first();
				if (bad.length) {
					var idx = accordions.index(bad.closest('.acf-field-accordion'));
					if (idx > -1) { activate(idx); }
				}
			}, 400);
		});

		// the sticky bar's button proxies ACF's real submit, which must stay inside the form
		var submit = form.find('#submitdiv, #publishing-action, .acf-form-submit').first();
		var saveBtn = submit.find('input[type="submit"], button[type="submit"]').first();
		var bar = panel.find('.sib-savebar');
		if (saveBtn.length) {
			$('<button type="button" class="sib-btn sib-primary"></button>')
				.text(saveBtn.val() || saveBtn.text() || 'Save')
				.on('click', function () { saveBtn[0].click(); })
				.appendTo(bar);
			submit.hide();
		}
		var status = $('<span class="sib-st"></span>').appendTo(bar).text(sibookingAdminL10n.noChanges);
		var changed = 0;
		form.on('change', ':input', function () {
			changed++;
			status.html('<b>' + sibookingAdminL10n.unsaved.replace('%d', changed) + '</b>');
		});

	}

	/* ------------------------------------------------------------ auto shell */
	/**
	 * Screens that have not been rebuilt on Admin\Ui\ListShell (the add-ons' list
	 * tables, tools pages) still get the panel: the page heading becomes the title
	 * row, the search box and any filter form move into a toolbar, the table and
	 * postboxes go inside the panel. Purely presentational; nothing about the forms
	 * or their handlers changes.
	 */
	function autoShell() {
		if (!$('body').hasClass('sib-admin') || $('.sib-panel').length || $('body').hasClass('sib-settings-page')) { return; }
		var wrap = $('#wpbody-content .wrap').first();
		if (!wrap.length || wrap.hasClass('acf-settings-wrap')) { return; }

		var heading = wrap.children('h1, h2').first();
		if (!heading.length) { return; }
		var title = heading.clone().children('a, .page-title-action').remove().end().text().trim();
		var actions = heading.children('a, .page-title-action');

		var panel = $('<div class="sib-panel sib-auto"></div>');
		var titlerow = $('<div class="sib-titlerow"></div>').append($('<h1></h1>').text(title));
		var toolbar = $('<div class="sib-toolbar"></div>');
		var back = heading.children('a').filter(function () { return /←|&larr;|Back|All /.test($(this).text()); });

		// everything after the heading goes into the panel body
		var body = heading.nextAll().not('script, style, .notice, .updated, .error');
		heading.remove();
		wrap.children('.notice, .updated, .error').addClass('sib-auto-notice');

		panel.append(titlerow);
		// the search box becomes the toolbar's search field
		var search = body.find('.search-box').first();
		if (search.length) {
			var input = search.find('input[type="search"], input[type="text"]').first();
			var field = $('<label class="sib-field"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg></label>');
			field.append(input.attr('type', 'search').removeAttr('class'));
			toolbar.append(field);
			search.find('input[type="submit"]').addClass('sib-btn').appendTo(toolbar);
			search.remove();
		}
		// standalone filter <form>s (renewals log, queue return) join the toolbar
		body.filter('form').not(':has(.wp-list-table)').each(function () {
			$(this).addClass('sib-auto-filters');
			$(this).find('input[type="text"], input[type="number"], input[type="date"], select').addClass('sib-inp').css({ width: 'auto', minWidth: '120px' });
			$(this).find('input[type="submit"], .button').addClass('sib-btn').removeClass('button button-primary button-secondary');
			toolbar.append($(this));
		});
		if (actions.length) {
			toolbar.append('<span class="sib-grow"></span>');
			actions.addClass('sib-btn sib-primary').removeClass('page-title-action add-new-h2').appendTo(toolbar);
		}
		if (back.length && !back.closest(toolbar).length) { titlerow.append('<span class="sib-grow"></span>').append(back.addClass('sib-btn sib-quiet')); }
		if (toolbar.children().length) { panel.append(toolbar); }

		var scroll = $('<div class="sib-scroll"></div>');
		body.filter(':not(.sib-auto-filters)').each(function () { scroll.append(this); });
		panel.append(scroll);
		wrap.append(panel);

		// postboxes inside the panel read as cards
		panel.find('.postbox').addClass('sib-card').find('.postbox-header, h2.hndle, .handlediv').remove();
		// WordPress's fixed table layout squeezes wide column sets into overlapping headers
		panel.find('table.wp-list-table').removeClass('fixed');
		panel.find('.sib-toolbar input[type="submit"]').each(function () {
			var v = $(this).val(); if (v) { $(this).val(v.charAt(0).toUpperCase() + v.slice(1)); }
		});
		$('body').addClass('sib-auto-shell');

		// the list-table's own bulk selector stays; give it a selection bar feel
		var form = panel.find('table.wp-list-table').closest('form');
		if (form.length && form.find('.bulkactions').length) {
			var bar = $('<div class="sib-selbar" data-label="%d selected" hidden><span class="sib-n"></span></div>');
			form.find('.tablenav.top .bulkactions').first().appendTo(bar);
			form.find('.tablenav.top').first().before(bar);
			initSelectionBar(panel);
		}
		// a top tablenav with nothing left in it is just a grey band
		form.find('.tablenav.top').each(function () {
			if (!$(this).find('select, input, a, button').filter(':visible').length) { $(this).remove(); }
		});
		// filter controls printed inside the table's own form (renewals log, queue return)
		// become a toolbar row above the table
		if (form.length) {
			var lead = form.children().not('table, .tablenav, .sib-selbar, input[type="hidden"], script, style, .sib-toolbar');
			lead = lead.filter(function () { return $(this).find('input, select, button, a').length || $(this).is('input, select, button, label'); });
			if (lead.length) {
				var fbar = $('<div class="sib-toolbar sib-auto-filterbar"></div>');
				lead.each(function () { fbar.append(this); });
				fbar.find('input[type="text"], input[type="number"], input[type="date"], select, textarea').addClass('sib-inp').css({ width: 'auto', minWidth: '120px' });
				fbar.find('input[type="submit"], button, .button').addClass('sib-btn').removeClass('button button-primary button-secondary');
				fbar.find('br').remove();
				form.prepend(fbar);
			}
		}
	}

	/* ------------------------------------------------------------------- boot */
	$(function () {
		autoShell();
		$('.sib-panel').each(function () {
			var panel = $(this);
			initSelectionBar(panel);
			initFilters(panel);
		});
		initSettingsShell();
		// shells are built: show the page (see body.sib-pending in sibooking-admin.css)
		$('body').removeClass('sib-pending').addClass('sib-ready');
	});
})(jQuery);
