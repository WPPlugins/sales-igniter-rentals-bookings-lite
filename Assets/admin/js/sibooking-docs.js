/**
 * The "Docs" links (Admin\DocsLinks hands this script the addresses as sibookingDocs). Runs after
 * sibooking-admin.js has built the settings shell and the panels. Only what has a page gets a
 * link. A tab's link sits beside the tab's own heading, never inside it: the shell cancels every
 * click on an accordion's title, and the title is a button to assistive technology.
 */
(function ($) {
	'use strict';

	var cfg = window.sibookingDocs;
	if (!cfg) { return; }

	function link(url, name, extra) {
		var label = String(cfg.i18n.named).replace('%s', name);
		return $('<a class="sib-docs" target="_blank" rel="noopener"></a>')
			.addClass(extra || '')
			.attr({ href: url, title: label, 'aria-label': label })
			.text(cfg.i18n.docs)
			.append('<span class="dashicons dashicons-external" aria-hidden="true"></span>');
	}

	/** A panel's own heading: the first thing in it, going down through wrappers. */
	function topHeading(panel) {
		var node = panel;
		for (var depth = 0; depth < 4; depth++) {
			var first = node.children().not('input[type="hidden"], script, style, template, dialog, [hidden], .notice').first();
			if (!first.length) { return $(); }
			if (first.is('h1, h2, h3')) { return first; }
			node = first;
		}
		return $();
	}

	function tabLinks() {
		$('.sib-settings .sib-snav a[href^="#"]').each(function () {
			var tab = $(this);
			var url = cfg.tabs[tab.attr('data-key') || ''] || cfg.tabs[tab.attr('data-sib-tab') || ''];
			var target = $(document.getElementById(tab.attr('href').slice(1)));
			if (!url || !target.length) { return; }
			var a = link(url, tab.children('span').first().text().trim(), 'sib-docs-tab');
			if (target.is('.acf-field-accordion')) {
				target.addClass('sib-has-docs').children('.acf-accordion-title').after(a);
				return;
			}
			var heading = topHeading(target);
			if (heading.length) {
				heading.wrap('<div class="sib-docs-row"></div>').after(a);
			} else {
				target.prepend($('<div class="sib-docs-row sib-docs-alone"></div>').append(a));
			}
		});
	}

	function fieldLinks() {
		$.each(cfg.fields, function (key, url) {
			var label = $('.acf-field').filter(function () { return this.getAttribute('data-key') === key; }).first().children('.acf-label').children('label').first();
			if (label.length) {
				label.after(link(url, label.clone().children().remove().end().text().trim(), 'sib-docs-sm'));
			}
		});
	}

	/** The open screen's link: in its title row. A screen with tabs has a link per tab instead. */
	function screenLink() {
		if (!cfg.screen || $('.sib-settings .sib-snav a[href^="#"]').length) { return; }
		var row = $('#wpbody-content .sib-titlerow:visible').first();
		var heading = row.length ? row.children('h1, h2').first() : $('#wpbody-content .wrap').first().children('h1, h2').filter(':visible').first();
		if (!heading.length) { return; }
		var name = heading.clone().children().remove().end().text().trim();
		if (cfg.screenTab) {
			// the tabs of this screen open different pages: the link names the open one
			var open = $('#wpbody-content .wrap a[aria-current="page"]').not('.sib-docs').filter(':visible').first().text().trim();
			name = open ? name + ': ' + open : name;
		}
		var a = link(cfg.screen, name);
		var count = heading.nextAll('.sib-count').first();
		if (!row.length && heading.css('display') === 'block') {
			// a heading on a line of its own: the link joins that line
			heading.wrap('<div class="sib-docs-row sib-docs-near"></div>').after(a);
		} else {
			(count.length ? count : heading).after(a);
		}
	}

	/**
	 * A link on a line of its own (it wrapped under its heading) is pulled left by its padding, so
	 * its text lines up with the heading's. Measured with the pull off, so a resize can undo it.
	 */
	function flushWrapped() {
		var links = $('.sib-titlerow > a.sib-docs, .sib-docs-row > a.sib-docs').removeClass('sib-docs-flush');
		links.each(function () {
			var prev = this.previousElementSibling;
			if (prev && prev.getBoundingClientRect().bottom <= this.getBoundingClientRect().top + 0.5) {
				$(this).addClass('sib-docs-flush');
			}
		});
	}

	/**
	 * A tab panel with no heading row of its own (a panel narrower than the settings body) gets its
	 * link at the body's right edge, where the other tabs put it.
	 */
	function reachBodyEdge() {
		$('.sib-docs-row.sib-docs-alone').each(function () {
			var row = $(this), body = row.closest('.sib-sbody');
			row.css('margin-inline-end', 0);
			if (!body.length || !row.is(':visible') || $('html').attr('dir') === 'rtl') { return; }
			var edge = body[0].getBoundingClientRect().right - (parseFloat(body.css('padding-right')) || 0);
			var gap = edge - this.getBoundingClientRect().right;
			if (gap > 0) { row.css('margin-inline-end', -gap + 'px'); }
		});
	}

	function layoutLinks() {
		flushWrapped();
		reachBodyEdge();
	}

	$(function () {
		tabLinks();
		fieldLinks();
		screenLink();
		layoutLinks();
		var later;
		$(window).on('resize load', function () { clearTimeout(later); later = setTimeout(layoutLinks, 80); });
		// a tab opened by the settings menu shows its panel after the click
		$(document).on('click hashchange', '.sib-snav a', function () { clearTimeout(later); later = setTimeout(layoutLinks, 120); });
		$(window).on('hashchange', function () { clearTimeout(later); later = setTimeout(layoutLinks, 120); });
	});
}(jQuery));
