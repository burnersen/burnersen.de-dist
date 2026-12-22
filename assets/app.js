// Kleine Helfer: Suche/Filter auf der Startseite, Bildbetrachter auf Projektseiten.
// Speichert nichts, setzt keine Cookies, lädt nichts nach. Ohne JavaScript funktioniert alles weiter.
(function () {
  'use strict';

  // Suche und Filter
  var filters = document.querySelector('.filters');
  var hq = document.getElementById('hq');
  if (filters) {
    filters.hidden = false;
    var q = hq || { value: '' };  // die eine Suche oben ist die Quelle
    var cards = Array.prototype.slice.call(document.querySelectorAll('.grid .card'));
    var chips = Array.prototype.slice.call(document.querySelectorAll('.chip'));
    var empty = document.querySelector('.empty');
    var tools = document.getElementById('tools');
    var lang = '';
    var termsOf = function (v) { return v.toLowerCase().trim().split(/\s+/).filter(Boolean); };
    var hits = function (c, terms) { return terms.every(function (t) { return c.getAttribute('data-search').indexOf(t) !== -1; }); };
    var apply = function () {
      var terms = termsOf(q.value);
      var shown = 0;
      cards.forEach(function (c) {
        var ok = (!lang || c.getAttribute('data-lang') === lang) && hits(c, terms);
        c.hidden = !ok;
        if (ok) shown++;
      });
      if (empty) empty.hidden = shown !== 0;
    };
    var toResults = function () { if (tools) tools.scrollIntoView({ block: 'start' }); };
    chips.forEach(function (b) {
      b.addEventListener('click', function () {
        lang = b.getAttribute('data-lang');
        chips.forEach(function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        apply();
      });
    });

    // Große Suche oben: zeigt beim Tippen direkt passende Tools, Enter springt zur gefilterten Liste.
    if (hq) {
      var form = hq.form;
      var list = document.getElementById('hq-list');
      form.hidden = false;
      var data = cards.map(function (c) {
        var a = c.querySelector('a');
        return { el: c, href: a.getAttribute('href'), name: (c.querySelector('.name') || a).textContent, teaser: (c.querySelector('.teaser') || {}).textContent || '' };
      });
      var item = function (href, cls, parts) {
        var li = document.createElement('li');
        var a = document.createElement('a');
        a.href = href; a.className = cls; a.setAttribute('role', 'option');
        parts.forEach(function (p) { var s = document.createElement('span'); s.className = p[0]; s.textContent = p[1]; a.appendChild(s); });
        li.appendChild(a); list.appendChild(li);
        return a;
      };
      var close = function () { list.hidden = true; hq.setAttribute('aria-expanded', 'false'); };
      var suggest = function () {
        var terms = termsOf(hq.value);
        list.textContent = '';
        if (!terms.length) { close(); return; }
        var found = data.filter(function (d) { return hits(d.el, terms); });
        var rank = function (d) {
          var all = function (txt) { txt = txt.toLowerCase(); return terms.every(function (t) { return txt.indexOf(t) !== -1; }); };
          return all(d.name) ? 0 : all(d.teaser) ? 1 : 2;
        };
        found.sort(function (x, y) { return rank(x) - rank(y); });
        found.slice(0, 6).forEach(function (d) { item(d.href, 'sg', [['sg-name', d.name], ['sg-teaser', d.teaser]]); });
        if (found.length) {
          item('#tools', 'sg-all', [['', list.getAttribute('data-all').replace('{n}', found.length) + ' ↓']]).addEventListener('click', function (e) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit')); });
        } else {
          var li = document.createElement('li'); li.className = 'sg-none'; li.textContent = list.getAttribute('data-none'); list.appendChild(li);
        }
        list.hidden = false;
        hq.setAttribute('aria-expanded', 'true');
      };
      hq.addEventListener('input', function () { apply(); suggest(); });
      hq.addEventListener('focus', function () { if (hq.value.trim()) suggest(); });
      form.addEventListener('submit', function (e) { e.preventDefault(); apply(); close(); hq.blur(); toResults(); });
      // Liste schließt nur bei Tipp/Klick außerhalb oder wenn der Fokus per Tastatur woanders hingeht.
      // Nicht beim bloßen Fokusverlust: Safari auf dem iPhone gibt Links beim Antippen keinen Fokus.
      document.addEventListener('pointerdown', function (e) { if (!form.contains(e.target)) close(); });
      form.addEventListener('focusout', function (e) { if (e.relatedTarget && !form.contains(e.relatedTarget)) close(); });
      list.addEventListener('mousedown', function (e) { e.preventDefault(); });
      form.addEventListener('keydown', function (e) {
        var links = Array.prototype.slice.call(list.querySelectorAll('a'));
        var i = links.indexOf(document.activeElement);
        if (e.key === 'Escape') { close(); hq.focus(); }
        else if (e.key === 'ArrowDown' && links.length) { e.preventDefault(); if (list.hidden) suggest(); links[Math.min(i + 1, links.length - 1)].focus(); }
        else if (e.key === 'ArrowUp' && i !== -1) { e.preventDefault(); if (i === 0) hq.focus(); else links[i - 1].focus(); }
      });
    }

    // Suche aus dem Kopf einer Unterseite (?q=...) übernehmen
    var start = new URLSearchParams(location.search).get('q');
    if (start) {
      if (hq) hq.value = start;
      apply();
      toResults();
    }
  }

  // Taste "/" springt in die Suche (wie bei GitHub)
  var searchBox = hq || document.querySelector('.nsearch input');
  if (searchBox) {
    document.addEventListener('keydown', function (e) {
      if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
      var el = document.activeElement;
      if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable)) return;
      if (document.querySelector('dialog[open]')) return;
      e.preventDefault();
      searchBox.focus();
    });
  }

  // Bildbetrachter
  var dlg = document.querySelector('.lightbox');
  var shots = Array.prototype.slice.call(document.querySelectorAll('a.shot'));
  if (dlg && shots.length && typeof dlg.showModal === 'function') {
    var img = dlg.querySelector('img');
    var cap = dlg.querySelector('.cap');
    var idx = 0;
    var showShot = function (i) {
      idx = (i + shots.length) % shots.length;
      img.src = shots[idx].getAttribute('href');
      img.alt = shots[idx].getAttribute('data-caption') || '';
      cap.textContent = (img.alt ? img.alt + ' · ' : '') + (idx + 1) + ' / ' + shots.length;
    };
    var multi = shots.length > 1;
    dlg.querySelector('.lb-prev').hidden = !multi;
    dlg.querySelector('.lb-next').hidden = !multi;
    shots.forEach(function (a, i) {
      a.addEventListener('click', function (e) { e.preventDefault(); showShot(i); dlg.showModal(); });
    });
    dlg.querySelector('.lb-close').addEventListener('click', function () { dlg.close(); });
    dlg.querySelector('.lb-prev').addEventListener('click', function () { showShot(idx - 1); });
    dlg.querySelector('.lb-next').addEventListener('click', function () { showShot(idx + 1); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
    dlg.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft') showShot(idx - 1);
      if (e.key === 'ArrowRight') showShot(idx + 1);
    });
  }

  // Diashow oben: alle Projekte, bei jedem Besuch gemischt (das erste bleibt vorn), wechselt alle 6 Sekunden.
  // Hält an, solange die Maus darauf liegt, der Fokus darin ist oder der Tab im Hintergrund ist.
  // Bei "weniger Bewegung" läuft sie nicht von allein. Bilder werden erst kurz vor dem Zeigen geladen.
  var show = document.querySelector('.show');
  var slides = show ? Array.prototype.slice.call(show.querySelectorAll('.slide')) : [];
  if (slides.length > 1) {
    var box = show.querySelector('.slides');
    var rest = slides.slice(1);
    for (var k = rest.length - 1; k > 0; k--) { var r = Math.floor(Math.random() * (k + 1)); var tmp = rest[k]; rest[k] = rest[r]; rest[r] = tmp; }
    rest.forEach(function (el) { box.appendChild(el); });
    slides = [slides[0]].concat(rest);
    var nav = show.querySelector('.show-nav');
    var count = nav.querySelector('.s-count');
    var bar = nav.querySelector('.s-bar span');
    var playBtn = nav.querySelector('.s-play');
    var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var STEP = 6000;
    var cur = 0, playing = !still, hold = false, t0 = 0, left = STEP, raf = 0;
    var load = function (i) {
      var im = slides[(i + slides.length) % slides.length].querySelector('img[data-src]');
      if (im) { im.src = im.getAttribute('data-src'); im.removeAttribute('data-src'); }
    };
    var go = function (i) {
      slides[cur].classList.remove('on');
      slides[cur].setAttribute('aria-hidden', 'true');
      slides[cur].tabIndex = -1;
      cur = (i + slides.length) % slides.length;
      load(cur); load(cur + 1);
      slides[cur].classList.add('on');
      slides[cur].removeAttribute('aria-hidden');
      slides[cur].removeAttribute('tabindex');
      count.textContent = (cur + 1) + ' / ' + slides.length;
      left = STEP; t0 = performance.now();
    };
    var tick = function (now) {
      raf = 0;
      if (!playing || hold || document.hidden) return;
      var done = STEP - left + (now - t0);
      bar.style.width = Math.min(100, done / STEP * 100) + '%';
      if (done >= STEP) go(cur + 1);
      raf = requestAnimationFrame(tick);
    };
    var run = function () { if (!raf && playing && !hold && !document.hidden) { t0 = performance.now(); raf = requestAnimationFrame(tick); } };
    var pause = function () { if (raf) { cancelAnimationFrame(raf); raf = 0; left = Math.max(0, left - (performance.now() - t0)); } };
    var setPlay = function (on) {
      playing = on;
      playBtn.textContent = on ? '❚❚' : '▶';
      playBtn.setAttribute('aria-label', playBtn.getAttribute(on ? 'data-pause' : 'data-play'));
      if (on) run(); else { pause(); bar.style.width = '0'; }
    };
    nav.hidden = false;
    go(0); load(1);
    setPlay(playing);
    nav.querySelector('.s-prev').addEventListener('click', function () { go(cur - 1); bar.style.width = '0'; });
    nav.querySelector('.s-next').addEventListener('click', function () { go(cur + 1); bar.style.width = '0'; });
    playBtn.addEventListener('click', function () { setPlay(!playing); });
    box.addEventListener('pointerenter', function (e) { if (e.pointerType === 'mouse') { hold = true; pause(); } });
    box.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') { hold = false; run(); } });
    show.addEventListener('focusin', function () { hold = true; pause(); });
    show.addEventListener('focusout', function () { hold = false; run(); });
    document.addEventListener('visibilitychange', function () { if (document.hidden) pause(); else run(); });
    var x0 = null, y0 = 0;
    box.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
    box.addEventListener('touchend', function (e) {
      if (x0 === null) return;
      var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
      x0 = null;
      if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) { go(cur + (dx < 0 ? 1 : -1)); bar.style.width = '0'; run(); }
    }, { passive: true });
  }
})();
