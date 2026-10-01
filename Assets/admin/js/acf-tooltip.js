/**
 * Field-description tooltips for ACF / SCF fields (replaces lib/acf-tooltip + qTip2).
 *
 * For every .acf-field whose label has a p.description — and every repeater / group
 * column header <th> that carries sub-field instructions — add a help icon after the
 * label text and hide the paragraph. On hover / focus / click of the icon the text is
 * shown in one floating box appended to <body> (position: fixed), placed ABOVE the
 * icon and flipped below only when there is no room. Floating it from <body> is what
 * keeps it visible inside repeater tables, accordions and anything else that clips
 * its overflow. The hidden paragraph keeps its id so aria-describedby still works.
 */
(function ($) {
	'use strict';

	var cfg = window.sibookingAcfTooltip || { only: '', skip: '', label: 'Help', groups: [] };

	/** Only the fields of this plugin's field groups (ACF renders each group as #acf-<key>). */
	function ours($el) {
		var box = $el.closest('.acf-postbox, .acf-field-group-settings');
		var id = box.length ? String(box.attr('id') || '') : '';
		return id.indexOf('acf-') === 0 && (cfg.groups || []).indexOf(id.slice(4)) !== -1;
	}
	var uid = 0;
	var $box = null;          // the single floating tooltip
	var $pinned = null;       // icon whose tooltip was opened by click

	function box() {
		if (!$box) {
			$box = $('<div class="sib-tipbox" role="tooltip" hidden><div class="sib-tipbox-body"></div><i class="sib-tipbox-arrow"></i></div>').appendTo(document.body);
		}
		return $box;
	}

	function show($icon) {
		var $desc = $('#' + $icon.attr('aria-describedby'));
		if (!$desc.length) { return; }
		var $b = box();
		$b.find('.sib-tipbox-body').html($desc.html());
		$b.prop('hidden', false).removeClass('sib-below');
		var r = $icon[0].getBoundingClientRect();
		var w = $b.outerWidth(), h = $b.outerHeight();
		var gap = 8;
		var left = Math.max(8, Math.min(r.left + r.width / 2 - w / 2, window.innerWidth - w - 8));
		var top = r.top - h - gap;
		if (top < 8) { top = r.bottom + gap; $b.addClass('sib-below'); }   // no room above: flip
		$b.css({ left: left, top: top });
		// the arrow points at the icon even when the box was pushed sideways
		$b.find('.sib-tipbox-arrow').css('left', Math.max(12, Math.min(r.left + r.width / 2 - left, w - 12)));
	}

	function hide(force) {
		if ($pinned && !force) { return; }
		if ($box) { $box.prop('hidden', true); }
		if (force) { $pinned = null; }
	}

	function icon(id) {
		var $icon = $('<button type="button" class="sib-tip dashicons dashicons-editor-help"></button>')
			.attr({ 'aria-label': cfg.label, 'aria-describedby': id })
			.on('click', function (e) {
				e.preventDefault(); e.stopPropagation();
				if ($pinned && $pinned[0] === this) { hide(true); return; }
				$pinned = $(this); show($pinned);
			})
			.on('mouseenter focus', function () { if (!$pinned) { show($(this)); } })
			.on('mouseleave blur', function () { hide(false); });
		return $icon;
	}

	function decorate(field) {
		var $field = $(field);
		if ($field.data('sibTip')) { return; }
		if (cfg.skip && $field.hasClass(cfg.skip)) { return; }
		if (cfg.only && !$field.hasClass(cfg.only)) { return; }
		if (!ours($field)) { return; }

		var $label = $field.children('.acf-label');
		var $desc = $label.children('p.description');
		if (!$label.length || !$desc.length || !$.trim($desc.text())) { return; }

		var id = 'sib-tip-' + (++uid);
		$desc.attr('id', id).addClass('sib-tip-body');
		$label.children('label').first().append(' ').append(icon(id));
		$field.addClass('sib-has-tip').data('sibTip', true);
	}

	/** Repeater / group sub-field instructions live in the column header <th>. */
	function decorateTh(th) {
		var $th = $(th);
		if ($th.data('sibTip') || !ours($th)) { return; }
		var $desc = $th.children('p.description, .description').first();
		if (!$desc.length || !$.trim($desc.text())) { return; }
		var id = 'sib-tip-' + (++uid);
		$desc.attr('id', id).addClass('sib-tip-body');
		($th.children('label').first().length ? $th.children('label').first() : $th).append(' ').append(icon(id));
		$th.addClass('sib-has-tip').data('sibTip', true);
	}

	function scan(root) {
		$(root).find('.acf-field').addBack('.acf-field').each(function () { decorate(this); });
		$(root).find('th.acf-th').each(function () { decorateTh(this); });
	}

	$(function () { scan(document); });

	// fields ACF renders later (repeater rows, appended groups, ajax-loaded metaboxes)
	if (window.acf && typeof acf.addAction === 'function') {
		acf.addAction('append', function ($el) { scan($el); });
		acf.addAction('ready', function ($el) { scan($el); });
	}

	// a click-opened tooltip closes on click elsewhere / Escape / scroll / resize
	$(document).on('click', function (e) {
		if (!$(e.target).closest('.sib-tip, .sib-tipbox').length) { hide(true); }
	});
	$(document).on('keydown', function (e) { if (e.key === 'Escape') { hide(true); } });
	$(window).on('scroll resize', function () { if ($pinned) { show($pinned); } else { hide(false); } });
})(jQuery);
