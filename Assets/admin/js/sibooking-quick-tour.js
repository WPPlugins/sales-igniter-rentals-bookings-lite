/* The Quick Tour (Admin\QuickTour): highlight boxes with the calendar mascot on the main Rentals screens.
   - Only dims the page: nothing is blocked, every control stays clickable. "End tour" is always on the box and Esc ends it.
   - A step whose target is not on the page (or is hidden) is skipped. Up to four steps per screen.
   - State (active, ended, seen screens) lives in user meta through admin-ajax (storage 'user') or in localStorage ('browser').
   - Nothing is sent anywhere else. Small and dependency-free. */
(function () {
  'use strict';
  var C = window.sibQuickTour;
  if (!C) return;
  var doc = document;
  var tour = { on: false, i: 0, steps: [], box: null, spot: null, back: null, bound: false };
  var LS_KEY = C.key || 'sibQuickTour';

  /* ---- state --------------------------------------------------------------------------------------------- */
  function lsRead() {
    try {
      var s = JSON.parse(window.localStorage.getItem(LS_KEY) || 'null');
      if (s && typeof s === 'object') return { active: s.active !== false && !s.ended, ended: !!s.ended, seen: Array.isArray(s.seen) ? s.seen : [] };
    } catch (e) { /* storage blocked */ }
    return { active: !!C.auto, ended: false, seen: [] };
  }
  function lsWrite(s) { try { window.localStorage.setItem(LS_KEY, JSON.stringify(s)); } catch (e) { /* storage blocked */ } }
  var state = C.storage === 'browser' ? lsRead() : C.state;

  function post(op, screen) {
    if (C.storage === 'browser') {
      if (op === 'seen' && screen && state.seen.indexOf(screen) < 0) state.seen.push(screen);
      else if (op === 'end') { state.active = false; state.ended = true; }
      else if (op === 'restart') state = { active: true, ended: false, seen: [] };
      lsWrite(state);
      return Promise.resolve();
    }
    if (op === 'seen' && screen && state.seen.indexOf(screen) < 0) state.seen.push(screen);
    else if (op === 'end') { state.active = false; state.ended = true; }
    else if (op === 'restart') state = { active: true, ended: false, seen: [] };
    var body = new URLSearchParams();
    body.set('action', C.action); body.set('nonce', C.nonce); body.set('op', op); body.set('screen', screen || '');
    return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () { /* a hint only */ });
  }

  /* ---- finding things ------------------------------------------------------------------------------------ */
  function shown(el) {
    if (!el) return false;
    var r = el.getBoundingClientRect();
    if (!r.width && !r.height) return false;
    var cs = window.getComputedStyle(el);
    return cs.visibility !== 'hidden' && cs.display !== 'none';
  }
  function find(sel) {
    var list;
    try { list = doc.querySelectorAll(sel); } catch (e) { return null; }
    for (var i = 0; i < list.length; i++) if (shown(list[i])) return list[i];
    return null;
  }
  function exists(sel) {
    if (!sel) return false;
    try { return !!doc.querySelector(sel); } catch (e) { return false; }
  }
  function openFirst(step) {
    if (!step.open) return;
    var el;
    try { el = doc.querySelector(step.open); } catch (e) { el = null; }
    if (el && !(el.parentNode && el.parentNode.classList && el.parentNode.classList.contains('active'))) el.click();
  }
  function usable() {
    var out = [];
    C.steps.forEach(function (s) {
      // Never click step.open during init — that switches away from the user's active tab before step 1 renders.
      if (s.open ? (exists(s.open) && exists(s.target)) : !!find(s.target)) out.push(s);
    });
    return out;
  }

  /* ---- the box ------------------------------------------------------------------------------------------- */
  function el(tag, cls, text) {
    var n = doc.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function btn(label, cls, fn) {
    var b = el('button', 'sibqt__btn ' + (cls || ''), label);
    b.type = 'button';
    b.addEventListener('click', fn);
    return b;
  }
  function pic(i, n) {
    var name = n === 1 ? 'cal-point' : (i === 0 ? 'cal-point' : (i === n - 1 ? 'cal-celebrate' : 'cal-peek'));
    return C.img + name + '.webp';
  }

  function clear() {
    if (tour.timer) { window.clearInterval(tour.timer); tour.timer = null; }
    if (tour.box) tour.box.remove();
    if (tour.spot) tour.spot.remove();
    tour.box = tour.spot = null;
  }

  function finishScreen(goNext) {
    post('seen', C.screen);
    var next = goNext && C.next;
    clear();
    tour.on = false;
    if (next) { window.location.href = next.url; return; }
    if (goNext) { post('end'); } // the last screen's Done finishes the tour
    restoreFocus();
  }
  function endTour() {
    post('end');
    clear();
    tour.on = false;
    restoreFocus();
  }
  function restoreFocus() { if (tour.back && tour.back.focus) { try { tour.back.focus(); } catch (e) { /* gone */ } } }

  function render(i) {
    var s = tour.steps[i];
    if (s) openFirst(s);
    var target = s && find(s.target);
    if (!target) { // vanished since the start: skip forward
      if (i + 1 < tour.steps.length) { render(i + 1); } else { finishScreen(true); }
      return;
    }
    tour.i = i;
    var n = tour.steps.length;
    if (!tour.spot) {
      tour.spot = el('div', 'sibqt-spot');
      tour.spot.setAttribute('aria-hidden', 'true');
      doc.body.appendChild(tour.spot);
    }
    if (tour.box) tour.box.remove();
    var box = el('div', 'sibqt');
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'false');
    box.setAttribute('aria-labelledby', 'sibqt-title');
    box.setAttribute('aria-describedby', 'sibqt-body');
    box.setAttribute('data-sibqt-step', String(i + 1));
    var img = el('img', 'sibqt__pic'); img.src = pic(i, n); img.alt = ''; img.width = 72; img.height = 72;
    var close = el('button', 'sibqt__x'); close.type = 'button'; close.setAttribute('aria-label', C.i18n.end); close.textContent = '×';
    close.addEventListener('click', endTour);
    var label = el('p', 'sibqt__label', C.i18n.label.replace(':n', String(i + 1)).replace(':total', String(n)));
    var h = el('h3', 'sibqt__title', s.title); h.id = 'sibqt-title';
    var p = el('p', 'sibqt__body', s.body); p.id = 'sibqt-body';
    var dots = el('div', 'sibqt__dots'); dots.setAttribute('aria-hidden', 'true');
    for (var d = 0; d < n; d++) dots.appendChild(el('i', d === i ? 'is-on' : ''));
    var actions = el('div', 'sibqt__actions');
    var last = i === n - 1;
    var nextLabel = last ? (C.next ? C.i18n.go.replace(':screen', C.next.label) : C.i18n.done) : C.i18n.next;
    var endBtn = btn(C.i18n.end, 'sibqt__btn--end', endTour);
    var main = btn(nextLabel, 'sibqt__btn--primary', function () { if (last) finishScreen(true); else render(i + 1); });
    var left = el('div', 'sibqt__left');
    left.appendChild(endBtn);
    var right = el('div', 'sibqt__right');
    if (i > 0) right.appendChild(btn(C.i18n.back, '', function () { render(i - 1); }));
    right.appendChild(main);
    actions.appendChild(left); actions.appendChild(right);
    [img, close, label, h, p, dots, actions].forEach(function (c) { box.appendChild(c); });
    doc.body.appendChild(box);
    tour.box = box;
    reveal(target);
    place();
    // the page can move under the highlight (a count that loads late, a panel that opens): follow the target
    if (!tour.timer) tour.timer = window.setInterval(place, 300);
    main.focus({ preventScroll: true });
  }

  /* scroll the target into the part of the window the box does not need */
  function reveal(t) {
    var r = t.getBoundingClientRect();
    var vh = window.innerHeight;
    var room = phone() ? Math.round(vh * 0.45) : 0;      // a bottom sheet takes the lower part
    var top = 90, bottom = vh - 24 - room;
    if (r.top >= top && r.bottom <= bottom) return;
    var y = window.pageYOffset + r.top - (phone() ? 70 : Math.max(top, Math.min(160, (vh - r.height) / 3)));
    window.scrollTo(0, Math.max(0, y));
  }

  function phone() { return window.innerWidth <= 600; }

  function overlap(a, b) {
    var w = Math.min(a.right, b.right) - Math.max(a.left, b.left);
    var h = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);
    return w > 0 && h > 0 ? w * h : 0;
  }

  function place() {
    if (!tour.box || !tour.spot) return;
    var s = tour.steps[tour.i];
    var t = s && find(s.target);
    if (!t) return;
    var r = t.getBoundingClientRect();
    var pad = 6, vw = window.innerWidth, vh = window.innerHeight;
    // the highlight is the visible part of the target
    var hl = { left: Math.max(r.left, 0) - pad, top: Math.max(r.top, 0) - pad, right: Math.min(r.right, vw) + pad, bottom: Math.min(r.bottom, vh) + pad };
    tour.spot.style.top = hl.top + 'px';
    tour.spot.style.left = hl.left + 'px';
    tour.spot.style.width = (hl.right - hl.left) + 'px';
    tour.spot.style.height = (hl.bottom - hl.top) + 'px';
    if (phone()) { // the bottom sheet
      tour.box.classList.add('sibqt--sheet');
      tour.box.style.top = ''; tour.box.style.left = '';
      return;
    }
    tour.box.classList.remove('sibqt--sheet');
    var bw = tour.box.offsetWidth, bh = tour.box.offsetHeight, gap = 18, m = 10;
    var lower = (vw - 100); // keep clear of a corner launcher
    var cands = [
      { left: clamp(r.left, m, vw - bw - m), top: hl.bottom + 54 - pad }, // room for the mascot above the box
      { left: clamp(r.left, m, vw - bw - m), top: hl.top - bh - gap + pad },
      { left: hl.right + gap - pad, top: clamp(r.top, 60, vh - bh - m) },
      { left: hl.left - bw - gap + pad, top: clamp(r.top, 60, vh - bh - m) }
    ];
    var best = null, bestScore = Infinity;
    cands.forEach(function (c) {
      var rect = { left: c.left, top: c.top, right: c.left + bw, bottom: c.top + bh };
      var out = (rect.left < m ? m - rect.left : 0) + (rect.top < 40 ? 40 - rect.top : 0) + (rect.right > vw - m ? rect.right - vw + m : 0) + (rect.bottom > vh - m ? rect.bottom - vh + m : 0);
      var score = out * 1000 + overlap(rect, r) + (c.left + bw > lower && c.top + bh > vh - 90 ? 500 : 0);
      if (score < bestScore) { bestScore = score; best = c; }
    });
    // nothing fits clear of the target (a target taller than the window): the corner with the least overlap
    if (bestScore > 1000) {
      var corners = [
        { left: m, top: vh - bh - m }, { left: vw - bw - m, top: vh - bh - m }, { left: m, top: 60 }, { left: vw - bw - m, top: 60 }
      ];
      var bs = Infinity;
      corners.forEach(function (c) {
        var o = overlap({ left: c.left, top: c.top, right: c.left + bw, bottom: c.top + bh }, r);
        if (o < bs) { bs = o; best = c; }
      });
    }
    tour.box.style.left = Math.round(best.left) + 'px';
    tour.box.style.top = Math.round(best.top) + 'px';
  }
  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }

  /* ---- starting ------------------------------------------------------------------------------------------ */
  function bind() {
    if (tour.bound) return;
    tour.bound = true;
    doc.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && tour.on && tour.box) endTour(); });
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, true);
  }

  function holding() {
    if (!C.hold) return false;
    var h = null;
    try { h = doc.querySelector(C.hold); } catch (e) { return false; }
    return !!h && !h.hidden && shown(h);
  }

  function start(force) {
    if (tour.on || !C.screen) return;
    if (!force && (!state.active || state.ended || state.seen.indexOf(C.screen) >= 0)) return;
    if (holding()) { // another overlay is open: wait until it closes
      var tries = 0, t = window.setInterval(function () { tries++; if (!holding() || tries > 600) { window.clearInterval(t); start(force); } }, 500);
      return;
    }
    tour.steps = usable();
    if (!tour.steps.length) return;
    tour.on = true;
    tour.back = doc.activeElement;
    bind();
    render(0);
  }

  function restart() {
    var wasActive = tour.on;
    clear(); tour.on = false;
    post('restart').then(function () {
      if (C.screen) { start(true); }
      else if (C.first) { window.location.href = C.first.url; }
    });
    return wasActive;
  }

  doc.addEventListener('click', function (ev) {
    var a = ev.target.closest && ev.target.closest('[data-sib-quick-tour]');
    if (!a) return;
    ev.preventDefault();
    var op = a.getAttribute('data-sib-quick-tour');
    if (op === 'restart') restart();
  });
  window.sibQuickTourApi = { restart: restart, start: function () { start(true); }, end: endTour };

  function boot() {
    // ?sib_quick_tour=restart (a "show the tips again" link): start over, then take the word out of the address
    var again = false;
    try {
      var u = new URL(window.location.href);
      if (u.searchParams.get('sib_quick_tour') === 'restart') {
        again = true;
        u.searchParams.delete('sib_quick_tour');
        if (window.history && window.history.replaceState) window.history.replaceState(null, '', u.pathname + u.search + u.hash);
      }
    } catch (e) { /* an old browser: no link, no problem */ }
    if (again) { window.setTimeout(restart, 400); return; }
    window.setTimeout(function () { start(false); }, 400);
  }
  if (doc.readyState === 'complete') boot(); else window.addEventListener('load', boot);
})();
