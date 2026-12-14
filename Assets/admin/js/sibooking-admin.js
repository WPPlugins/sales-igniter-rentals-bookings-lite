/**
 * Shared behaviours for the sibooking admin screens.
 *
 *  - list-table selection bar: counts ticked rows, reveals the bulk-action bar, mirrors
 *    WordPress's own bulk <select> so the existing form handlers keep working
 *  - popover: one floating panel at a time, closes on outside click / Escape
 *  - settings shell: turns the ACF accordions of the options page into tabs; on Rentals >
 *    Settings a grouped left column (a "Section:" drop-down on narrow screens)
 *  - filters toggle: shows / hides the ACF filter form behind a single button
 */
(function ($) {
	'use strict';

	window.sibAdmin = window.sibAdmin || {};

	/* ------------------------------------------------------------------ popover */
	var popoverAnchor = null;
	function positionPopover(pop, anchor) {
		if (!pop || !pop.length || !anchor || typeof anchor.getBoundingClientRect !== 'function') { return; }
		// centred under the clicked cell (above it when there is no room below), kept inside the viewport
		var rect = anchor.getBoundingClientRect();
		var w = pop.outerWidth(), h = pop.outerHeight();
		var vw = document.documentElement.clientWidth, vh = window.innerHeight;
		var left = rect.left + rect.width / 2 - w / 2;
		left = Math.max(12, Math.min(left, vw - w - 12));
		var top = rect.bottom + 6;
		if (top + h > vh - 12 && rect.top - h - 6 > 12) { top = rect.top - h - 6; }
		pop.css({ top: (window.scrollY + top) + 'px', left: (window.scrollX + left) + 'px' });
	}
	function closePopover(restoreFocus) {
		var anchor = popoverAnchor;
		popoverAnchor = null;
		$('.sib-popover').remove();
		if (restoreFocus && anchor && document.body && document.body.contains(anchor) && typeof anchor.focus === 'function') {
			anchor.focus();
		}
	}
	function openPopover(anchor, html, focusReturn) {
		closePopover(false);
		popoverAnchor = focusReturn || anchor || null;
		var pop = $('<div class="sib-popover" role="dialog"></div>').html(html).appendTo('body');
		positionPopover(pop, anchor);
		pop.find('.sib-x').on('click', function () { closePopover(true); });
		return pop;
	}
	$(document).on('click', function (e) {
		if (!$(e.target).closest('.sib-popover, [data-sib-popover-anchor]').length) {
			closePopover(false);
		}
	});
	$(document).on('keydown', function (e) {
		if (e.key === 'Escape' && $('.sib-popover').length) { closePopover(true); }
	});
	window.sibAdmin.openPopover = openPopover;
	window.sibAdmin.closePopover = closePopover;
	window.sibAdmin.positionPopover = positionPopover;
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

	/* ---------------------------------------------------- list search (W-07) */
	// Enter in the list form's own fields (a quantity, a serial custom field) never submits
	// it: its first submit button is WordPress's hidden bulk "Apply", so Enter ran the bulk
	// action on whatever rows were ticked. The search box belongs to its own GET form
	// (ListShell's #sib-search-form): Enter there searches.
	$(document).on('keydown', '#sib-list-form input', function (e) {
		if (e.key !== 'Enter' || !this.form || this.form.id !== 'sib-list-form') { return; }
		if (/^(submit|button|image|reset|checkbox|radio)$/i.test(this.type || '')) { return; }
		e.preventDefault();
	});
	// typing filters the rows on this page at once; Enter or Search asks the server (every
	// page). A row filtered out is unticked, so a bulk action never reaches a hidden row.
	var searchTimer = null;
	$(document).on('input', 'input[data-sib-search]', function () {
		var input = this;
		clearTimeout(searchTimer);
		searchTimer = setTimeout(function () {
			var term = $.trim(input.value).toLowerCase();
			$('#sib-list-form table.wp-list-table > tbody > tr').not('.no-items, .sib-rr-row').each(function () {
				var row = $(this);
				var hit = term === '' || row.text().toLowerCase().indexOf(term) !== -1;
				row.toggleClass('sib-filtered-out', !hit);
				if (!hit) {
					row.find('.check-column input[type="checkbox"]:checked').prop('checked', false).trigger('change');
				}
			});
		}, 150);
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
		// W-10: a section counts the settings it shows, not the ones its switches hide (ACF's
		// conditional logic marks those .acf-hidden) nor its headings and notes
		function sectionCount(acc) {
			// ACF moves the fields that follow an accordion inside its content pane
			var fields = acc.find('.acf-accordion-content > .acf-fields > .acf-field');
			if (!fields.length) { fields = acc.nextUntil('.acf-field-accordion').filter('.acf-field'); }
			return fields.not('.acf-hidden, .acf-field-message, .acf-field-accordion').length;
		}
		function recount() {
			accordions.each(function (i) { nav.find('a[href="#sib-sec-' + i + '"] .sib-n').text(sectionCount($(this))); });
		}
		if (window.acf && typeof window.acf.addAction === 'function') {
			window.acf.addAction('show_field', recount);
			window.acf.addAction('hide_field', recount);
			window.acf.addAction('ready', recount);
		}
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
			shown();
		}
		// the open tab is marked for assistive technology, chosen in the drop-down and kept in
		// view in the column (the grouped layout sets these)
		var afterShow = [];
		function shown() {
			nav.find('a[aria-current]').removeAttr('aria-current');
			nav.find('a.sib-current').attr('aria-current', 'true');
			$.each(afterShow, function (k, f) { f(); });
		}
		accordions.each(function (i) {
			var acc = $(this);
			var label = acc.find('.acf-accordion-title label').first().text().trim();
			var id = 'sib-sec-' + i;
			acc.attr('id', id);
			acc.addClass('-open').find('.acf-accordion-content').show();
			$('<a href="#' + id + '" draggable="false"><span>' + window.sibAdmin.esc(label) + '</span><span class="sib-n">' + sectionCount(acc) + '</span></a>')
				.attr('data-sib-tab', label.toLowerCase().replace(/[^a-z0-9]+/g, '-')).attr('data-key', acc.attr('data-key') || '')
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
			var tab = $('<a href="#' + el.attr('id') + '" draggable="false"><span>' + window.sibAdmin.esc(el.data('label')) + '</span></a>').attr('data-sib-tab', slug);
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
			shown();
		}
		if (window.sibookingSettingsGroups && nav.children('a').length) { groupNav(window.sibookingSettingsGroups); }

		/**
		 * Rentals > Settings (Admin\SettingsGroups): every tab listed once, under its group, in a
		 * column beside the settings; a "Section:" drop-down above them on narrow screens. A panel
		 * names its group with data-group; an accordion is found by its field key or the slug of
		 * its label; a tab no group was named for goes under "More". Links to other screens join
		 * their group (the settings on other pages under "Elsewhere").
		 */
		function groupNav(cfg) {
			var settings = panel.find('.sib-settings').addClass('sib-grouped');
			var col = $('<div class="sib-scol"><div class="sib-scol-search"></div><div class="sib-ssel"><label for="sib-ssel"></label><select id="sib-ssel"></select></div></div>');
			col.find('label').text(cfg.section || '');
			col.prependTo(settings).append(nav);
			var tabs = cfg.tabs || {}, blocks = {}, known = {};
			$.each(cfg.groups || [], function (k, g) {
				known[g.slug] = true;
				blocks[g.slug] = $('<div class="sib-sgroup"><h2 class="sib-sgh"></h2><ul class="sib-slist"></ul></div>').attr('data-group', g.slug);
				blocks[g.slug].find('.sib-sgh').text(g.label).attr('id', 'sib-sg-' + g.slug);
				blocks[g.slug].find('.sib-slist').attr('aria-labelledby', 'sib-sg-' + g.slug);
			});
			var more = known[cfg.more] ? cfg.more : null;
			var place = function (group, a) {
				group = known[group] ? group : more;
				if (!group) { return; }
				a.attr('data-group', group);
				$('<li></li>').append(a).appendTo(blocks[group].find('.sib-slist'));
			};
			nav.children('a').each(function () {
				var a = $(this), target = $(a.attr('href'));
				var group = target.hasClass('sib-extra-tab') ? String(target.data('group') || '') : '';
				if (!known[group]) { group = tabs[a.attr('data-key') || ''] || tabs[a.attr('data-sib-tab') || ''] || ''; }
				place(group, a);
			});
			$.each(cfg.links || [], function (k, l) {
				var a = $('<a class="sib-slink" draggable="false"></a>').attr({ href: l.url, 'data-sib-link': l.slug }).append($('<span></span>').text(l.label));
				if (l.group === 'elsewhere') {
					a.append('<span class="sib-away" aria-hidden="true">\u2197</span>').attr('aria-label', String(cfg.away || '%s').replace('%s', l.label));
				}
				place(l.group, a);
			});
			$.each(cfg.groups || [], function (k, g) {
				if (blocks[g.slug].find('a').length) { blocks[g.slug].appendTo(nav); }
			});

			// the drop-down: the same entries, one group each
			var sel = col.find('select');
			var optText = function (a) {
				var label = a.children('span').not('.sib-n, .sib-ss-n, .sib-dot, .sib-away').first().text().trim();
				var n = panel.hasClass('sib-searching') ? a.find('.sib-ss-n').text() : '';
				return n !== '' ? label + ' (' + n + ')' : label;
			};
			nav.find('.sib-sgroup').each(function () {
				var og = $('<optgroup></optgroup>').attr('label', $(this).find('.sib-sgh').text());
				$(this).find('a').each(function () {
					var a = $(this);
					var o = $('<option></option>').text(optText(a)).data('sibLink', a);
					o.attr('value', a.is('.sib-slink') ? 'link:' + a.attr('data-sib-link') : a.attr('href'));
					og.append(o);
				});
				sel.append(og);
			});
			var sync = function () {
				var cur = nav.find('a.sib-current').first();
				if (cur.length) { sel.val(cur.attr('href')); }
			};
			sel.on('change', function () {
				var a = sel.find('option:selected').data('sibLink');
				if (!a) { return; }
				// a native click, so whatever listens on the column (the add-on's licence lock) hears it
				if (a.is('.sib-slink')) { window.location.href = a.attr('href'); return; }
				a[0].click();
				sync();
			});
			// the search counts per tab: the drop-down says them too
			nav.on('sib-ss-counts', function () {
				sel.find('option').each(function () { var a = $(this).data('sibLink'); if (a) { $(this).text(optText(a)); } });
			});
			// keep the open tab in view inside the column (it scrolls on its own when long)
			var reveal = function () {
				var cur = nav.find('a.sib-current').first()[0], box = col[0];
				if (!cur || box.scrollHeight <= box.clientHeight) { return; }
				// the part of the column on screen (below a navigation bar it starts lower than its sticky top)
				var r = cur.getBoundingClientRect(), b = box.getBoundingClientRect();
				var top = Math.max(b.top, 0), bottom = Math.min(b.bottom, window.innerHeight);
				if (r.top < top + 8 || r.bottom > bottom - 8) { box.scrollTop += r.top - top - (bottom - top) / 3; }
			};
			afterShow.push(sync, reveal);
			// once images above the column (the page's logo) have their height, the open entry may have moved
			if (document.readyState === 'complete') { reveal(); } else { $(window).on('load', reveal); }
		}
		var extraActivate = activate;
		activate = function (i, remember) { hideExtras(); extraActivate(i, remember); };

		var wantExtra = null;
		var m = /[?&]sib_tab=([a-z0-9-]+)/.exec(window.location.search);
		if (m && extras[m[1]]) { wantExtra = m[1]; }
		// ?sib_tab=<section-label-slug> (e.g. sib_tab=contracts) opens that accordion tab. A tab
		// renamed since keeps its old links: its accordion field's wrapper names them in
		// data-sib-tab-alias (space-separated; Regular's "Booking Deposit" was "Payments")
		if (m && !wantExtra) {
			accordions.each(function (i) {
				var slug = $(this).find('.acf-accordion-title label').first().text().trim().toLowerCase().replace(/[^a-z0-9]+/g, '-');
				var aliases = String($(this).attr('data-sib-tab-alias') || '').split(/\s+/);
				if (slug === m[1] || aliases.indexOf(m[1]) > -1) { stored = i; }
			});
		}
		if (!wantExtra) { try { var st = window.localStorage.getItem('sibooking_settings_tab') || ''; if (st.indexOf('extra:') === 0 && extras[st.slice(6)]) { wantExtra = st.slice(6); } } catch (e) { /* ignore */ } }
		if (wantExtra) { activateExtra(wantExtra); } else { activate(stored, false); }
		// ?sib_field=<ACF field key> (with or without sib_tab) opens that field's tab, brings the field into
		// view and marks it for a moment: a link to "that exact setting" from another screen
		var fm = /[?&]sib_field=(field_[a-z0-9]+)/.exec(window.location.search);
		var field = fm ? form.find('.acf-field[data-key="' + fm[1] + '"]').first() : $();
		if (field.length) {
			var fieldTab = accordions.index(field.closest('.acf-field-accordion'));
			if (fieldTab > -1 && !wantExtra) { activate(fieldTab, false); }
			field.addClass('sib-field-flash');
			setTimeout(function () { field[0].scrollIntoView({ block: 'center' }); field.find(':input').not('[type="hidden"]').first().trigger('focus'); }, 0);
			setTimeout(function () { field.removeClass('sib-field-flash'); }, 2600);
		}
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

		// W-10: each form on this page saves only itself (the settings, the Calendar Styler,
		// another plugin's panel). Saving one while another has unsaved edits, or leaving the
		// page with some, asks first; ACF's own warning stops at any form's submit.
		var dirty = [], leaving = false, confirmed = null;
		panel.on('change input', 'form :input', function () {
			if (this.form && dirty.indexOf(this.form) === -1) { dirty.push(this.form); }
		});
		panel.on('submit', 'form', function (e) {
			if (String(this.method || '').toLowerCase() !== 'post') { return; }
			var self = this;
			var others = dirty.filter(function (f) { return f !== self; });
			if (others.length && confirmed !== self && !window.confirm(sibookingAdminL10n.unsavedOther)) {
				e.preventDefault();
				e.stopPropagation();
				return false;
			}
			// ACF submits its form again once its validation passed: ask once
			confirmed = self;
			leaving = true;
		});
		if (window.acf && typeof window.acf.addAction === 'function') {
			window.acf.addAction('validation_failure', function () { leaving = false; confirmed = null; });
		}
		window.addEventListener('beforeunload', function (e) {
			if (!leaving && dirty.length) {
				e.preventDefault();
				e.returnValue = '';
				return '';
			}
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
		// a "← Back to ..." / "← All ..." link goes to the title row as a quiet button, not with the actions
		var back = heading.children('a').filter(function () { return /←|&larr;|Back|All /.test($(this).text()); });
		var actions = heading.children('a, .page-title-action').not(back);

		var panel = $('<div class="sib-panel sib-auto"></div>');
		var titlerow = $('<div class="sib-titlerow"></div>').append($('<h1></h1>').text(title));
		var toolbar = $('<div class="sib-toolbar"></div>');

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
			// one primary action per screen: an action marked .sib-secondary stays a plain button
			actions.addClass('sib-btn').removeClass('page-title-action add-new-h2').not('.sib-secondary').addClass('sib-primary');
			actions.appendTo(toolbar);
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

	/* ------------------------------------------------- links that ask first */
	// a row action such as the Bookings list's Delete (data-sib-confirm: the question to ask)
	$(document).on('click', 'a[data-sib-confirm]', function (e) {
		if (!window.confirm($(this).data('sib-confirm'))) { e.preventDefault(); }
	});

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
