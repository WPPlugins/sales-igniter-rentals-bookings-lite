/**
 * Rentals > Settings: a search box that filters the settings as you type, across every tab.
 *
 * Every tab of the page is in the page as it loads: the field framework's accordions (which
 * sibooking-admin.js turns into tabs) and the panels other plugins print as `.sib-extra-tab`. So
 * the search reads the page itself and filters it in place:
 *
 *  - a field matches on its label, its help text and its option name (`sibooking_mode`, also
 *    as stored: `options_sibooking_mode`); a row of an extra panel (a form-table row, a
 *    `.sib-row`, a choice, a list item, a paragraph, a label, or what the panel marks with
 *    `data-sib-search-item`) on its text and the names of its inputs; every word must match;
 *  - while searching, every tab with matches shows at once under its name, with only the matching
 *    settings (still editable), the matched words highlighted; the tabs (the grouped column on
 *    Rentals > Settings, and its drop-down) count the matches per tab; a field hidden by a switch
 *    that matches shows the switch, with a note;
 *  - "Show in tab", or Enter in the box (the first match named by the words, else the first
 *    match), opens that tab and scrolls to the setting; Esc or the clear button restores the
 *    page as it was, the open tab included;
 *  - the other settings pages (Admin\SettingsSearch::index()) are listed under "Also in", each
 *    with its count, and open with the search already typed (?sib_search=).
 *
 * Nothing about the forms changes: the page's own fields are shown and hidden with classes, and
 * the highlight is drawn with the CSS Custom Highlight API (no highlight where a browser lacks it).
 */
(function ($) {
	'use strict';

	var i18n = window.wp && window.wp.i18n;
	var __ = i18n ? i18n.__ : function (s) { return s; };
	var _n = i18n ? i18n._n : function (s, p, n) { return n === 1 ? s : p; };
	var sprintf = i18n ? i18n.sprintf : function (f) { var a = [].slice.call(arguments, 1), k = 0; return String(f).replace(/%(\d+\$)?[sd]/g, function (m, pos) { return String(a[pos ? parseInt(pos, 10) - 1 : k++]); }); };

	var cfg = $.extend({ query: 'sib_search', minLength: 2, pages: [], place: 'top' }, window.sibookingSettingsSearch || {});

	// the rows of an extra panel that are searched one by one, outermost first
	var ITEM = '[data-sib-search-item],tr,.sib-row,.sib-choice,li,fieldset,article,.card,dt,dd,p,label';
	var HEADING = 'h1,h2,h3,h4,h5,h6,legend,thead,caption';
	var SKIP_TEXT = 'script,style,select,option,textarea,.screen-reader-text,.sib-ss-tools,.sib-ss-note,.sib-docs';
	// where the matched words are not marked: form controls, notes, the "Show in tab" buttons (a
	// tab's name in its heading and the option name chip are marked)
	var SKIP_LIGHT = 'script,style,select,option,textarea,.screen-reader-text,.sib-ss-note,.sib-ss-go:not(.sib-ss-tab),.sib-docs';

	/** lower case, accents folded (so "cafe" finds "café") */
	function fold(s) {
		s = String(s == null ? '' : s).toLowerCase();
		return s.normalize ? s.normalize('NFD').replace(/[̀-ͯ]/g, '') : s;
	}
	function squish(s) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); }
	function textOf(el) {
		if (!el) { return ''; }
		var c = $(el).clone();
		c.find(SKIP_TEXT).remove();
		return squish(c.text());
	}
	function every(hay, terms) {
		for (var i = 0; i < terms.length; i++) { if (hay.indexOf(terms[i]) === -1) { return false; } }
		return true;
	}

	/* ------------------------------------------------------------------ index */

	function sectionLabel(a) {
		var c = $(a).clone();
		c.find('.sib-n, .sib-ss-n, .sib-dot').remove();
		return squish(c.text());
	}

	function acfItem(field, section) {
		var f = $(field);
		var lab = f.children('.acf-label');
		var label = textOf(lab.children('label')[0]);
		var help = lab.children('p.description').add(f.children('.acf-input').children('p.description')).map(function () { return textOf(this); }).get().join(' ');
		var msg = f.hasClass('acf-field-message') ? textOf(f.children('.acf-input')[0]) : '';
		var name = f.attr('data-name') || '';
		var keys = name ? [name, 'options_' + name] : [];
		var subs = [], seen = {};
		var add = function (list, v) { if (v && !seen[v]) { seen[v] = true; list.push(v); } };
		// a repeater's columns, a group's fields: their labels, help and names (once each, not per row)
		f.find('th.acf-th, .acf-field').each(function () {
			var s = $(this), lab2 = s.is('th') ? s : s.children('.acf-label');
			add(subs, textOf(lab2.children('label')[0]));
			add(subs, textOf(lab2.children('p.description')[0]));
			add(keys, s.attr('data-name'));
		});
		var visible = [label, help, msg].concat(subs).join(' | ');
		return {
			el: field, section: section, label: label || squish(msg).slice(0, 60), labelText: fold(label), kind: 'acf',
			text: fold(visible), keys: keys, keyText: fold(keys.join(' ') + ' ' + (f.attr('data-key') || '')),
			conditions: f.attr('data-conditions') || '', key: f.attr('data-key') || '',
			message: f.hasClass('acf-field-message')
		};
	}

	function rowLabel(el) {
		var e = $(el);
		var pick = e.is('tr') ? e.children('th').first() : $();
		if (!pick.length || !textOf(pick[0])) { pick = e.find('.sib-choice-name, > label, th, label, strong, h2, h3, h4, legend').first(); }
		var t = pick.length ? textOf(pick[0]) : '';
		return (t || textOf(el)).slice(0, 80);
	}

	function rowItem(el, section) {
		var names = [];
		$(el).find('input[name], select[name], textarea[name]').each(function () {
			if (this.type === 'hidden') { return; }
			var n = String(this.name).replace(/\[\]$/, '');
			if (names.indexOf(n) === -1) { names.push(n); }
		});
		var text = textOf(el);
		if (!text && !names.length) { return null; }
		var label = rowLabel(el);
		return { el: el, section: section, label: label, labelText: fold(label), kind: 'row', text: fold(text), keys: names, keyText: fold(names.join(' ')), conditions: '', key: '', message: false };
	}

	function extraItems(root, section) {
		var out = [];
		$(root).find(ITEM).each(function () {
			var el = this;
			if ($(el).closest('.sib-ss-head, .sib-ss-tools, .sib-ss-note').length || $(el).is('label.screen-reader-text')) { return; }
			if ($(el).is('tr') && $(el).parent().is('thead')) { return; }
			// inside a row already taken
			for (var p = el.parentElement; p && p !== root; p = p.parentElement) {
				if (p.sibSsItem) { return; }
			}
			var item = rowItem(el, section);
			if (item) { el.sibSsItem = true; out.push(item); }
		});
		return out;
	}

	function acfFields(acc) {
		var fields = $(acc).find('> .acf-accordion-content > .acf-fields > .acf-field');
		if (!fields.length) { fields = $(acc).nextUntil('.acf-field-accordion').filter('.acf-field'); }
		return fields.not('.acf-field-accordion');
	}

	/* ------------------------------------------------------------------ search */

	function SettingsSearch(panel) {
		this.panel = panel;
		this.body = panel.find('.sib-sbody');
		this.nav = panel.find('.sib-snav');
		this.form = this.body.children('form').first();
		this.sections = null;
		this.searching = false;
		this.term = '';
		this.hits = [];
		this.injected = [];
		this.timer = null;
		this.announceTimer = null;
		this.savedScroll = 0;
		this.focusScroll = null;
		this.build();
	}

	SettingsSearch.prototype.build = function () {
		var self = this;
		var box = $(
			'<div class="sib-ss" role="search">' +
			'<label class="sib-field sib-ss-field">' +
			'<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>' +
			'<span class="screen-reader-text"></span>' +
			'<input type="search" id="sib-ss-input" autocomplete="off" spellcheck="false" aria-describedby="sib-ss-status" />' +
			'<button type="button" class="sib-ss-clear" hidden><span aria-hidden="true">&times;</span></button>' +
			'</label>' +
			'<span id="sib-ss-status" class="screen-reader-text" role="status" aria-live="polite"></span>' +
			'</div>'
		);
		box.find('.screen-reader-text').first().text(__('Search settings', 'sales-igniter-rentals-bookings-lite'));
		this.input = box.find('input');
		this.input.attr('placeholder', __('Search settings', 'sales-igniter-rentals-bookings-lite'));
		this.clearBtn = box.find('.sib-ss-clear').attr('aria-label', __('Clear search', 'sales-igniter-rentals-bookings-lite'));
		this.status = box.find('#sib-ss-status');
		// the title row at the top of the page; the top of the grouped column (Rentals > Settings)
		// instead when the site asks for it (sibooking_settings_search_in_column)
		var slot = cfg.place === 'column' ? this.panel.find('.sib-scol-search').first() : $();
		var row = this.panel.children('.sib-titlerow').first();
		if (slot.length) { slot.append(box); } else if (row.length) { row.append(box); this.panel.addClass('sib-ss-top'); } else { this.panel.prepend(box); }

		this.bar = $('<div class="sib-ss-bar"><span class="sib-ss-sum"></span><span class="sib-ss-also"></span></div>').prependTo(this.body);
		this.empty = $('<div class="sib-ss-empty"><p class="sib-ss-empty-title"></p><p class="sib-ss-empty-hint"></p></div>').insertAfter(this.bar);
		this.empty.find('.sib-ss-empty-hint').text(__('Try another word, or part of one. The search looks at the setting names, their help text and their option names.', 'sales-igniter-rentals-bookings-lite'));

		// where the page was when the box was reached (typing scrolls a box out of view back
		// into it): Esc goes back there
		this.input.on('focus', function () { if (!self.searching) { self.focusScroll = window.scrollY; } });
		this.input.on('blur', function () { if (!self.searching) { self.focusScroll = null; } });
		this.input.on('input', function () {
			clearTimeout(self.timer);
			self.timer = setTimeout(function () { self.run(self.input.val()); }, 120);
		});
		this.input.on('keydown', function (e) {
			if (e.key === 'Escape') {
				if (self.input.val() !== '') { e.preventDefault(); e.stopPropagation(); self.clear(true); }
				return;
			}
			if (e.key === 'Enter') {
				e.preventDefault();
				clearTimeout(self.timer);
				self.run(self.input.val());
				if (self.hits.length) { self.go(self.best()); }
				return;
			}
			if (e.key === 'ArrowDown' && self.searching) {
				var first = self.panel.find('.sib-ss-go:visible').first();
				if (first.length) { e.preventDefault(); first.trigger('focus'); }
			}
		});
		this.clearBtn.on('click', function (e) {
			e.preventDefault();
			self.clear(true);
			self.input.trigger('focus');
		});
		// the results: "Show in tab", the tab names, arrows between them, Esc back to the box
		this.panel.on('click', '.sib-ss-go', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var hit = $(this).data('sibSsHit');
			if (hit) { self.go(hit); }
		});
		this.panel.on('keydown', '.sib-ss-go', function (e) {
			if (e.key === 'Escape') { e.preventDefault(); self.clear(true); self.input.trigger('focus'); return; }
			if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') { return; }
			e.preventDefault();
			var all = self.panel.find('.sib-ss-go:visible');
			var i = all.index(this) + (e.key === 'ArrowDown' ? 1 : -1);
			if (i < 0) { self.input.trigger('focus'); return; }
			if (i < all.length) { all.eq(i).trigger('focus'); }
		});
		// a tab clicked while searching: the search ends and that tab shows (the shell opened it)
		this.nav.on('click', 'a', function () {
			if (!self.searching) { return; }
			self.clear(false);
			self.toTop();
		});
		// a switch turned on in the results shows the fields it controls: search again
		if (window.acf && typeof window.acf.addAction === 'function') {
			var again = function () {
				if (!self.searching || self.rerunning) { return; }
				clearTimeout(self.timer);
				self.timer = setTimeout(function () { self.run(self.input.val(), true); }, 60);
			};
			window.acf.addAction('show_field', again);
			window.acf.addAction('hide_field', again);
		}

		// ?sib_search=…: open with the search typed (the "Also in" links of the other pages)
		var m = new RegExp('[?&]' + cfg.query + '=([^&#]*)').exec(window.location.search);
		if (m) {
			var q = '';
			try { q = decodeURIComponent(m[1].replace(/\+/g, ' ')); } catch (err) { q = ''; }
			if (squish(q).length >= cfg.minLength) {
				this.input.val(q);
				this.run(q);
			}
		}
	};

	/** The tabs and what each one holds, read once, on the first search. */
	SettingsSearch.prototype.index = function () {
		if (this.sections) { return this.sections; }
		var self = this, sections = [];
		var anchors = this.nav.find('a[href^="#"]');
		anchors.each(function () {
			var a = $(this), target = $(a.attr('href'));
			if (!target.length) { return; }
			var sec = { anchor: a, root: target[0], label: sectionLabel(this), items: [], extra: target.hasClass('sib-extra-tab') };
			if (!a.find('.sib-ss-n').length) { a.append('<span class="sib-ss-n"></span>'); }
			sec.badge = a.find('.sib-ss-n');
			sec.head = self.head(sec);
			sections.push(sec);
		});
		// an options page without tabs is one section: the whole form
		if (!sections.length && this.form.length) {
			sections.push({ anchor: null, root: this.form[0], label: '', items: [], extra: false, badge: $(), head: $() });
		}
		$.each(sections, function (i, sec) {
			if (sec.extra) {
				sec.items = extraItems(sec.root, sec);
			} else {
				// the top-level fields: the tab's, or (no tabs) every field group's on the page
				var fields = sec.anchor ? acfFields(sec.root) : $(sec.root).find('.acf-fields').filter(function () { return !$(this).closest('.acf-field').length; }).children('.acf-field').not('.acf-field-accordion');
				fields.each(function () { sec.items.push(acfItem(this, sec)); });
			}
			sec.title = { el: sec.head[0] || null, section: sec, label: sec.label, labelText: fold(sec.label), kind: 'tab', text: fold(sec.label), keys: [], keyText: '', conditions: '', key: '', message: false };
			sec.head.find('.sib-ss-tab').data('sibSsHit', sec.title);
		});
		this.sections = sections;
		return sections;
	};

	/** The heading a tab gets while searching: its name, which opens it, and its count. */
	SettingsSearch.prototype.head = function (sec) {
		var root = $(sec.root);
		var head = root.children('.sib-ss-head');
		if (!head.length) {
			head = $('<div class="sib-ss-head"><span class="sib-ss-tools"><button type="button" class="sib-ss-go sib-ss-tab"></button></span><span class="sib-ss-head-n"></span></div>');
			/* translators: %s: the name of a settings tab */
			head.find('.sib-ss-tab').text(sec.label).attr('aria-label', sprintf(__('Open the %s tab', 'sales-igniter-rentals-bookings-lite'), sec.label));
			root.prepend(head);
		}
		return head;
	};

	/** Is the element shown when its tab is open (not hidden by a switch, a class or a style)? */
	function shownInTab(el, root) {
		for (var n = el; n && n !== root; n = n.parentElement) {
			if (n.hidden || (n.classList && n.classList.contains('acf-hidden'))) { return false; }
			var cs = window.getComputedStyle(n);
			if (cs.display === 'none' || cs.visibility === 'hidden') { return false; }
		}
		return true;
	}

	SettingsSearch.prototype.run = function (raw, keepScroll) {
		var q = squish(raw);
		this.clearBtn.prop('hidden', q === '');
		if (q.length < cfg.minLength) {
			if (this.searching) { this.clear(true, true); }
			this.announce('');
			return;
		}
		var sections = this.index();
		var phrase = fold(q), terms = phrase.split(' ').filter(Boolean);
		this.phrase = phrase;
		var rawTerms = q.toLowerCase().split(' ').filter(Boolean);
		var match = this.matcher = function (item) {
			// the words as typed, anywhere it is found by; or each word in its name
			if ((item.text + ' | ' + item.keyText).indexOf(phrase) !== -1) { return 'phrase'; }
			if (terms.length > 1 && every(item.labelText + ' | ' + item.keyText, terms)) { return 'words'; }
			return '';
		};
		var entering = !this.searching;
		if (entering) { this.savedScroll = this.focusScroll !== null ? this.focusScroll : window.scrollY; }
		this.rerunning = true;
		this.reset();
		this.term = q;
		this.searching = true;
		this.panel.addClass('sib-searching');

		var hits = [], notes = [], tabs = 0, acfHit = false;
		var self = this;
		$.each(sections, function (si, sec) {
			var secHits = [];
			$.each(sec.items, function (ii, item) {
				item.how = match(item);
				if (!item.how) { return; }
				if (shownInTab(item.el, sec.root)) {
					if (secHits.indexOf(item) === -1) { secHits.push(item); }
					return;
				}
				// hidden by a switch: show the switch that reveals it
				var ctl = sec.extra ? self.panelSwitch(item, sec) : self.controller(item, sec, 0);
				if (ctl) {
					if (secHits.indexOf(ctl) === -1) { secHits.push(ctl); }
					notes.push({ ctl: ctl, item: item });
				}
			});
			var tabHit = sec.anchor && !!(sec.title.how = match(sec.title));
			var n = secHits.length + (tabHit && !secHits.length ? 1 : 0);
			sec.badge.text(n);
			if (sec.anchor) { sec.anchor.toggleClass('sib-ss-zero', n === 0); }
			if (!n) { return; }
			tabs++;
			$(sec.root).addClass('sib-ss-on');
			if (!sec.extra) { acfHit = true; }
			sec.head.find('.sib-ss-head-n').text(n);
			if (tabHit && !secHits.length) { hits.push(sec.title); }
			// matches in tab order, the tab's own heading first
			secHits.sort(function (a, b) { return a.el === b.el ? 0 : (a.el.compareDocumentPosition(b.el) & 4 ? -1 : 1); });
			hits = hits.concat(secHits);
		});
		this.hits = hits;
		if (acfHit) { this.form.addClass('sib-ss-on'); this.panel.addClass('sib-ss-acf'); }
		this.apply(hits, notes, { phrase: phrase, terms: terms, raw: q.toLowerCase(), rawTerms: rawTerms });
		this.nav.trigger('sib-ss-counts');

		var count = hits.length;
		var tabbed = sections.length && sections[0].anchor;
		var sum;
		if (!count) {
			/* translators: %s: what was typed in the search box */
			sum = sprintf(__('No settings match “%s”.', 'sales-igniter-rentals-bookings-lite'), q);
		} else if (tabbed) {
			/* translators: 1: number of matching settings, 2: "3 tabs" (the number of tabs they are in) */
			sum = sprintf(_n('%1$d match in %2$s', '%1$d matches in %2$s', count, 'sales-igniter-rentals-bookings-lite'), count,
				sprintf(_n('%d tab', '%d tabs', tabs, 'sales-igniter-rentals-bookings-lite'), tabs));
		} else {
			sum = sprintf(_n('%d match', '%d matches', count, 'sales-igniter-rentals-bookings-lite'), count);
		}
		this.bar.toggleClass('sib-ss-shown', count > 0).find('.sib-ss-sum').text(count ? sum : '');
		this.empty.toggleClass('sib-ss-shown', !count).find('.sib-ss-empty-title').text(sum);
		var also = this.also(match, q);
		this.announce(sum + (also ? ' ' + also : ''));
		if (entering && !keepScroll) { this.toTop(); }
		this.rerunning = false;
	};

	/** The visible field whose switch shows this hidden one (one step up a chain at most three). */
	/**
	 * In a panel another screen prints, the switch that shows a hidden row: the nearest shown
	 * setting before the hidden block, in the same form, that holds a checkbox, a radio or a
	 * select (a panel says nothing about its own conditions, so this is the best guess).
	 */
	SettingsSearch.prototype.panelSwitch = function (item, sec) {
		var hider = null;
		for (var n = item.el; n && n !== sec.root; n = n.parentElement) {
			if (!shownInTab(n, n.parentElement || sec.root) || n.hidden) { hider = n; }
		}
		if (!hider) { return null; }
		var form = $(hider).closest('form')[0] || null, best = null;
		for (var i = 0; i < sec.items.length; i++) {
			var c = sec.items[i];
			if (c === item || c.el === hider || $.contains(hider, c.el) || $.contains(c.el, hider)) { continue; }
			if (!(c.el.compareDocumentPosition(hider) & 4)) { continue; } // it comes after the hidden block
			if (form && !$.contains(form, c.el)) { continue; }
			if (!shownInTab(c.el, sec.root) || !$(c.el).find('input[type="checkbox"], input[type="radio"], select').length) { continue; }
			best = c;
		}
		return best;
	};

	SettingsSearch.prototype.controller = function (item, sec, depth) {
		if (!item.conditions || depth > 2) { return null; }
		var groups;
		try { groups = JSON.parse(item.conditions); } catch (e) { return null; }
		var keys = [];
		$.each(Array.isArray(groups) ? groups : [], function (i, g) { $.each(Array.isArray(g) ? g : [], function (j, r) { if (r && r.field && keys.indexOf(r.field) === -1) { keys.push(r.field); } }); });
		for (var k = 0; k < keys.length; k++) {
			for (var i = 0; i < sec.items.length; i++) {
				var c = sec.items[i];
				if (c.key !== keys[k]) { continue; }
				if (shownInTab(c.el, sec.root)) { return c; }
				var up = this.controller(c, sec, depth + 1);
				if (up) { return up; }
			}
		}
		return null;
	};

	/** Show the hits and what places them (their tab, the heading above them); hide the rest. */
	SettingsSearch.prototype.apply = function (hits, notes, words) {
		var self = this, keep = [], path = [];
		var mark = function (el) { if (keep.indexOf(el) === -1) { keep.push(el); } };
		$.each(hits, function (i, hit) {
			if (hit.kind === 'tab') { return; }
			mark(hit.el);
			$(hit.el).addClass('sib-ss-hit');
			self.tools(hit, words);
			// the note a heading field gives the fields under it (an email's name above its Subject)
			if (hit.kind === 'acf') {
				var prev = $(hit.el).prevAll('.acf-field-message').filter(function () { return textOf(this).length <= 400; }).first();
				if (prev.length && !prev.hasClass('acf-hidden')) { mark(prev[0]); }
			}
		});
		// a form in an extra panel keeps its save button next to its matches
		$.each(this.sections, function (i, sec) {
			if (!sec.extra || !$(sec.root).hasClass('sib-ss-on')) { return; }
			$(sec.root).find('form').each(function () {
				if (!$(this).find('.sib-ss-hit').length) { return; }
				$(this).find('input[type="submit"], button[type="submit"], button:not([type])').each(function () { mark(this); });
			});
		});
		$.each(notes, function (i, n) { self.note(n.ctl, n.item); });
		$.each(this.sections, function (i, sec) { if ($(sec.root).hasClass('sib-ss-on') && sec.head.length) { mark(sec.head[0]); } });

		// every ancestor of what is kept, up to its tab, is a path; the heading that introduces
		// a path is kept too
		$.each(keep.slice(), function (i, el) {
			var root = self.rootOf(el);
			for (var n = el; n && n !== root; n = n.parentElement) {
				var p = n.parentElement;
				if (!p) { break; }
				if (path.indexOf(p) === -1) { path.push(p); }
				var h = $(n).prevAll(HEADING).first();
				if (h.length && keep.indexOf(h[0]) === -1) { keep.push(h[0]); }
				var first = $(p).children(HEADING).first();
				if (first.length && p !== root && keep.indexOf(first[0]) === -1) { keep.push(first[0]); }
				if (p === root) { break; }
			}
		});
		$.each(path, function (i, p) {
			$(p).children().each(function () {
				if (path.indexOf(this) === -1 && keep.indexOf(this) === -1 && !$(this).is('script, style, input[type="hidden"]')) {
					$(this).addClass('sib-ss-off');
				}
			});
		});
		this.highlight(hits, words);
	};

	SettingsSearch.prototype.rootOf = function (el) {
		for (var i = 0; i < this.sections.length; i++) {
			if (this.sections[i].root === el || $.contains(this.sections[i].root, el)) { return this.sections[i].root; }
		}
		return this.body[0];
	};

	/** "Show in tab" (and the option name, when that is what matched) beside a hit. */
	SettingsSearch.prototype.tools = function (hit, words) {
		var tools = $('<span class="sib-ss-tools"></span>');
		var seen = hit.how === 'words' ? every(hit.labelText, words.terms) : hit.text.indexOf(words.phrase) !== -1;
		if (!seen && hit.keys.length) {
			var key = '';
			var wanted = hit.how === 'words' ? words.terms : [words.phrase];
			$.each(hit.keys, function (i, k) { if (!key && wanted.some(function (t) { return fold(k).indexOf(t) !== -1; })) { key = k; } });
			if (key) { $('<code class="sib-ss-key"></code>').text(key).appendTo(tools); }
		}
		var go = $('<button type="button" class="sib-ss-go"></button>');
		if (hit.section.anchor) {
			go.text(__('Show in tab', 'sales-igniter-rentals-bookings-lite'));
			/* translators: 1: a setting's name, 2: the settings tab it is on */
			go.attr('aria-label', sprintf(__('Show “%1$s” in the %2$s tab', 'sales-igniter-rentals-bookings-lite'), hit.label, hit.section.label));
		} else {
			go.text(__('Show', 'sales-igniter-rentals-bookings-lite'));
			/* translators: %s: a setting's name */
			go.attr('aria-label', sprintf(__('Show “%s” on the page', 'sales-igniter-rentals-bookings-lite'), hit.label));
		}
		go.data('sibSsHit', hit).appendTo(tools);
		var el = $(hit.el), host;
		if (hit.kind === 'acf') {
			host = el.children('.acf-label');
			if (!host.length || !host.children('label').length || !textOf(host.children('label')[0])) { host = el; }
		} else if (el.is('tr')) {
			host = el.children('th, td').first();
		} else {
			host = el;
		}
		if (host.is(el) && hit.kind === 'acf') { tools.addClass('sib-ss-tools-top'); host.prepend(tools); } else { host.append(tools); }
		this.injected.push(tools[0]);
	};

	/** Under a switch: the matching settings it shows once it is set. */
	SettingsSearch.prototype.note = function (ctl, item) {
		var el = $(ctl.el);
		// a table row takes it in its last cell, under the switch
		if (el.is('tr') && el.children('td').length) { el = el.children('td').last(); }
		var note = el.children('.sib-ss-note');
		if (!note.length) {
			note = $('<p class="sib-ss-note"></p>').data('labels', []);
			el.append(note);
			this.injected.push(note[0]);
		}
		var labels = note.data('labels');
		if (item.label && labels.indexOf(item.label) === -1) { labels.push(item.label); }
		/* translators: %s: names of settings, comma separated */
		note.text(sprintf(__('Also matching, shown once this is set: %s', 'sales-igniter-rentals-bookings-lite'), labels.join(', ')));
	};

	SettingsSearch.prototype.highlight = function (hits, words) {
		if (!(window.CSS && CSS.highlights && typeof window.Highlight === 'function')) { return; }
		var ranges = [];
		$.each(hits, function (i, hit) {
			if (!hit.el || !hit.how) { return; }
			var rawTerms = hit.how === 'words' ? words.rawTerms : [words.raw];
			var scope = hit.kind === 'tab' ? $(hit.el).find('.sib-ss-tab')[0] : hit.el;
			if (!scope) { return; }
			var walker = document.createTreeWalker(scope, NodeFilter.SHOW_TEXT, {
				acceptNode: function (node) {
					return $(node.parentElement).closest(SKIP_LIGHT).length ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
				}
			});
			var node;
			while ((node = walker.nextNode())) {
				var low = node.data.toLowerCase();
				$.each(rawTerms, function (j, t) {
					for (var at = low.indexOf(t); at !== -1; at = low.indexOf(t, at + t.length)) {
						var r = document.createRange();
						r.setStart(node, at);
						r.setEnd(node, at + t.length);
						ranges.push(r);
					}
				});
			}
		});
		try { CSS.highlights.set('sib-ss', new Highlight(...ranges)); } catch (e) { /* ignore */ }
	};

	/** "Also in": the other settings pages with matches, opened with this search. */
	SettingsSearch.prototype.also = function (match, q) {
		var box = this.bar.find('.sib-ss-also').empty();
		var emptyAlso = this.empty.find('.sib-ss-also');
		if (!emptyAlso.length) { emptyAlso = $('<p class="sib-ss-also"></p>').appendTo(this.empty); }
		emptyAlso.empty();
		var parts = [], said = [];
		$.each(cfg.pages || [], function (i, page) {
			var found = [];
			$.each(page.entries || [], function (j, e) {
				if (e.f === undefined) { e.f = { text: fold(e.h + ' | ' + e.s), labelText: fold(e.l), keyText: '' }; }
				if (match(e.f)) { found.push(e.l || e.s); }
			});
			if (!found.length) { return; }
			var url = page.url + (page.url.indexOf('?') === -1 ? '?' : '&') + encodeURIComponent(cfg.query) + '=' + encodeURIComponent(q);
			/* translators: 1: a settings page's title, 2: how many of its settings match */
			var a = $('<a class="sib-ss-page"></a>').attr('href', url).text(sprintf(__('%1$s (%2$d)', 'sales-igniter-rentals-bookings-lite'), page.title, found.length)).attr('title', found.slice(0, 6).join(', '));
			parts.push(a);
			said.push(page.title);
		});
		if (!parts.length) { return ''; }
		var lead = __('Also in:', 'sales-igniter-rentals-bookings-lite');
		$.each([box, emptyAlso], function (i, el) {
			el.append($('<span class="sib-ss-also-lead"></span>').text(lead));
			$.each(parts, function (j, a) { el.append(' ').append(a.clone()); });
		});
		return lead + ' ' + said.join(', ');
	};

	/** Bring the tab strip to the top of the window when the page is scrolled past it. */
	SettingsSearch.prototype.toTop = function () {
		var t = this.panel.find('.sib-settings')[0];
		if (!t) { return; }
		var top = t.getBoundingClientRect().top;
		if (top < 40) { window.scrollTo(window.scrollX, Math.max(0, top + window.scrollY - 40)); }
	};

	/** The count for screen readers, once typing pauses (emptied first, so the same words are read again). */
	SettingsSearch.prototype.announce = function (text) {
		var status = this.status;
		clearTimeout(this.announceTimer);
		status.text('');
		if (text) { this.announceTimer = setTimeout(function () { status.text(text); }, 450); }
	};

	/** Undo what a search changed (classes, tools, notes, highlight); the shell's state was never touched. */
	SettingsSearch.prototype.reset = function () {
		this.panel.find('.sib-ss-off').removeClass('sib-ss-off');
		this.panel.find('.sib-ss-hit').removeClass('sib-ss-hit');
		this.panel.find('.sib-ss-on').removeClass('sib-ss-on');
		this.panel.removeClass('sib-ss-acf');
		$(this.injected).remove();
		this.injected = [];
		this.hits = [];
		if (window.CSS && CSS.highlights) { CSS.highlights.delete('sib-ss'); }
	};

	/** End the search: the page as it was (restoreScroll), or as a tab click left it. */
	SettingsSearch.prototype.clear = function (restoreScroll, keepInput) {
		var was = this.searching;
		this.reset();
		this.searching = false;
		this.term = '';
		this.panel.removeClass('sib-searching');
		this.nav.find('.sib-ss-zero').removeClass('sib-ss-zero');
		if (was) { this.nav.trigger('sib-ss-counts'); }
		this.empty.removeClass('sib-ss-shown');
		if (!keepInput) {
			this.input.val('');
			this.clearBtn.prop('hidden', true);
		}
		this.announce('');
		if (was && restoreScroll) { window.scrollTo(window.scrollX, this.savedScroll); }
		this.focusScroll = document.activeElement === this.input[0] ? window.scrollY : null;
	};

	/**
	 * The match Enter opens: the first one named by the words typed (the tabs are listed by
	 * group, so a setting that only mentions them can come first), else the first one.
	 */
	SettingsSearch.prototype.best = function () {
		var phrase = this.phrase || '';
		for (var i = 0; i < this.hits.length; i++) {
			if (phrase && String(this.hits[i].labelText || '').indexOf(phrase) !== -1) { return this.hits[i]; }
		}
		return this.hits[0];
	};

	/** Open the hit's tab, scroll to the setting and point it out. */
	SettingsSearch.prototype.go = function (hit) {
		var sec = hit.section, el = hit.el;
		this.clear(false);
		if (sec.anchor) { sec.anchor.trigger('click'); }
		if (hit.kind === 'tab' || !el) {
			this.toTop();
			if (sec.anchor) { sec.anchor.trigger('focus'); }
			return;
		}
		el.scrollIntoView({ block: 'center' });
		var $el = $(el).removeClass('sib-ss-flash');
		void el.offsetWidth; // restart the animation
		$el.addClass('sib-ss-flash');
		setTimeout(function () { $el.removeClass('sib-ss-flash'); }, 2600);
		// its first control (not a help icon), else the row itself
		var usable = function () { return $(this).is(':visible') || $(this).hasClass('acf-switch-input'); };
		var focusable = $el.find('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])').filter(usable).first();
		if (!focusable.length) { focusable = $el.find('button:not([disabled]), a[href]').not('.sib-tip').filter(usable).first(); }
		if (!focusable.length) { focusable = $el.attr('tabindex', '-1'); }
		try { focusable[0].focus({ preventScroll: true }); } catch (e) { focusable.trigger('focus'); }
	};

	$(function () {
		var panel = $('body.sib-settings-page .acf-settings-wrap .sib-panel').first();
		if (!panel.length || !panel.find('.sib-sbody').length) { return; }
		window.sibAdmin = window.sibAdmin || {};
		window.sibAdmin.settingsSearch = new SettingsSearch(panel);
	});
})(jQuery);
