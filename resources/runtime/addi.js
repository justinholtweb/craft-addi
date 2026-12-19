/**
 * Addi's runtime.
 *
 * The page arrives with slots holding every ad the *page* allows, each inert in a <template>.
 * This file makes the per-visitor decisions a cached page cannot: which ad wins the rotation,
 * device and other visitor rules, consent, ad blockers — then draws the winner and reports the
 * impression in a second, signed request. See docs/plan.md, decision 1.
 *
 * Rules it keeps:
 * - It sets no cookies. The only storage is the Pro frequency cap, and only for ads that have one.
 * - Nothing here needs `unsafe-inline`: configuration is read from JSON, and every script an ad
 *   carries is re-created with this file's own nonce.
 * - Unknown consent is not denied consent: a slot whose best candidate is waiting on an answer
 *   waits (briefly), then falls back to the next ad that needs none.
 */
(function () {
  'use strict';

  if (window.Addi && window.Addi.version) {
    return;
  }

  var configEl = document.getElementById('addi-config');
  var config = {};

  try {
    config = configEl ? JSON.parse(configEl.textContent || '{}') : {};
  } catch (e) {
    config = {};
  }

  var self = document.currentScript || document.querySelector('script[data-addi-runtime][src]');
  var nonce = self ? (self.nonce || self.getAttribute('nonce') || '') : '';
  var CONSENT_WAIT = 2500;
  var started = Date.now();
  var loadedSrc = {};
  var queue = [];
  var flushTimer = null;
  var pending = [];
  var adblocked = null;

  // ---------------------------------------------------------------- consent

  var consent = {
    mode: (config.consent && config.consent.mode) || 'off',
    state: {},

    // true | false | null (not known yet)
    has: function (category) {
      if (!category || this.mode === 'off') {
        return true;
      }

      if (Object.prototype.hasOwnProperty.call(this.state, category)) {
        return this.state[category];
      }

      return null;
    },

    set: function (category, value) {
      var changed = this.state[category] !== value;
      this.state[category] = value;

      if (changed) {
        retry();
      }
    }
  };

  function setAll(value) {
    ['marketing', 'analytics', 'preferences'].forEach(function (c) {
      consent.set(c, value);
    });
  }

  function initConsent() {
    var mode = consent.mode;

    if (mode === 'toss') {
      var onToss = function (snapshot) {
        var cats = (snapshot && snapshot.categories) || {};
        Object.keys(cats).forEach(function (c) {
          if (c !== 'necessary') {
            consent.set(c, cats[c] === true ? true : (cats[c] === false ? false : null));
          }
        });
      };

      if (window.Toss && typeof window.Toss.onConsent === 'function') {
        window.Toss.onConsent(onToss);
      } else {
        document.addEventListener('toss:consent', function (event) {
          onToss(event.detail);
        });
      }
    } else if (mode === 'tcf') {
      var attempts = 0;
      var hook = function () {
        if (typeof window.__tcfapi !== 'function') {
          if (attempts++ < 40) {
            setTimeout(hook, 100);
          }
          return;
        }

        window.__tcfapi('addEventListener', 2, function (data, ok) {
          if (!ok || !data) {
            return;
          }

          if (data.gdprApplies === false) {
            setAll(true);
            return;
          }

          if (data.eventStatus === 'tcloaded' || data.eventStatus === 'useractioncomplete') {
            var granted = !!(data.purpose && data.purpose.consents && data.purpose.consents[1]);
            setAll(granted);
          }
        });
      };
      hook();
    } else if (mode === 'cookie') {
      var name = (config.consent && config.consent.cookie) || '';
      var want = (config.consent && config.consent.value) || '';
      var checks = 0;
      var check = function () {
        var value = readCookie(name);

        if (value !== null && (want === '' || value.indexOf(want) !== -1)) {
          setAll(true);
          return;
        }

        if (value !== null) {
          setAll(false);
        }

        // Banners write their cookie when the visitor answers, with no event; look again for a
        // couple of minutes, then stop.
        if (checks++ < 80) {
          setTimeout(check, 1500);
        }
      };
      check();
    }

    // Every mode also listens for the manual API, so a site can always say yes or no itself.
    document.addEventListener('addi:consent', function (event) {
      var detail = event.detail || {};
      Object.keys(detail).forEach(function (c) {
        consent.set(c, detail[c] === true ? true : (detail[c] === false ? false : null));
      });
    });
  }

  function readCookie(name) {
    if (!name) {
      return null;
    }

    var parts = document.cookie ? document.cookie.split('; ') : [];

    for (var i = 0; i < parts.length; i++) {
      var eq = parts[i].indexOf('=');

      if (eq > 0 && parts[i].slice(0, eq) === name) {
        try {
          return decodeURIComponent(parts[i].slice(eq + 1));
        } catch (e) {
          return parts[i].slice(eq + 1);
        }
      }
    }

    return null;
  }

  // ---------------------------------------------------------------- visitor rules

  function device() {
    var w = window.innerWidth || document.documentElement.clientWidth || 1024;
    return w < 768 ? 'mobile' : (w < 1024 ? 'tablet' : 'desktop');
  }

  function zonedNow() {
    var tz = config.tz || undefined;

    try {
      var parts = new Intl.DateTimeFormat('en-US', {
        timeZone: tz, hour12: false, weekday: 'short', hour: '2-digit', minute: '2-digit'
      }).formatToParts(new Date());
      var out = {};
      parts.forEach(function (p) { out[p.type] = p.value; });
      var days = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };
      var hour = out.hour === '24' ? '00' : out.hour;
      return { day: days[out.weekday], time: hour + ':' + out.minute };
    } catch (e) {
      var d = new Date();
      return { day: d.getDay(), time: ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2) };
    }
  }

  function capKey(id) {
    return 'addi:cap:' + id;
  }

  function capHits(id, hours) {
    try {
      var now = Date.now();
      var list = JSON.parse(window.localStorage.getItem(capKey(id)) || '[]');
      return list.filter(function (t) { return now - t < hours * 3600000; });
    } catch (e) {
      return [];
    }
  }

  function recordCap(candidate) {
    var cap = candidate.v && candidate.v.cap;

    if (!cap) {
      return;
    }

    try {
      var list = capHits(candidate.id, cap[1]);
      list.push(Date.now());
      window.localStorage.setItem(capKey(candidate.id), JSON.stringify(list.slice(-200)));
    } catch (e) {
      /* Storage refused: the cap cannot be kept, and the ad still shows. */
    }
  }

  function rulesPass(v) {
    if (!v) {
      return true;
    }

    if (v.dev && v.dev.length && v.dev.indexOf(device()) === -1) {
      return false;
    }

    if (v.ref && v.ref.length) {
      var ref = (document.referrer || '').toLowerCase();
      if (!v.ref.some(function (r) { return ref.indexOf(String(r).toLowerCase()) !== -1; })) {
        return false;
      }
    }

    if (v.lang && v.lang.length) {
      var langs = (navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language || ''])
        .map(function (l) { return String(l).toLowerCase(); });
      if (!v.lang.some(function (want) {
        return langs.some(function (l) { return l === want || l.indexOf(want + '-') === 0; });
      })) {
        return false;
      }
    }

    if ((v.days && v.days.length) || v.from || v.to) {
      var now = zonedNow();

      if (v.days && v.days.length && v.days.indexOf(now.day) === -1) {
        return false;
      }

      if (v.from && v.to) {
        var inside = v.from <= v.to ? (now.time >= v.from && now.time < v.to) : (now.time >= v.from || now.time < v.to);
        if (!inside) {
          return false;
        }
      } else if (v.from && now.time < v.from) {
        return false;
      } else if (v.to && now.time >= v.to) {
        return false;
      }
    }

    return true;
  }

  // ---------------------------------------------------------------- ad blockers

  function detectAdblock(done) {
    if (!config.adblock) {
      adblocked = false;
      done();
      return;
    }

    if (adblocked !== null) {
      done();
      return;
    }

    var bait = document.createElement('div');
    bait.className = 'adsbox ad-banner ad-placement pub_300x250 textads banner-ads';
    bait.setAttribute('aria-hidden', 'true');
    bait.innerHTML = '&nbsp;';
    bait.style.cssText = 'position:absolute;left:-9999px;top:-9999px;width:1px;height:1px;';
    document.body.appendChild(bait);

    setTimeout(function () {
      var style = window.getComputedStyle ? window.getComputedStyle(bait) : null;
      adblocked = !bait.offsetParent || bait.offsetHeight === 0 || (style && (style.display === 'none' || style.visibility === 'hidden'));
      if (bait.parentNode) {
        bait.parentNode.removeChild(bait);
      }
      done();
    }, 60);
  }

  // ---------------------------------------------------------------- choosing

  function weightedOrder(list) {
    var pool = list.slice();
    var out = [];

    while (pool.length) {
      var total = 0;
      pool.forEach(function (c) { total += Math.max(0, c.w || 0); });

      if (total <= 0) {
        return out.concat(pool);
      }

      var roll = Math.random() * total;
      var index = 0;

      for (var i = 0; i < pool.length; i++) {
        roll -= Math.max(0, pool[i].w || 0);
        if (roll < 0) {
          index = i;
          break;
        }
      }

      out.push(pool.splice(index, 1)[0]);
    }

    return out;
  }

  /**
   * The ads this slot shows now, or null to wait for a consent answer.
   */
  function choose(candidates, count) {
    var chosen = [];
    var waiting = Date.now() - started < CONSENT_WAIT;

    for (var i = 0; i < candidates.length && chosen.length < count; i++) {
      var c = candidates[i];

      if (!rulesPass(c.v)) {
        continue;
      }

      if (c.v && c.v.cap && capHits(c.id, c.v.cap[1]).length >= c.v.cap[0]) {
        continue;
      }

      var answer = consent.has(c.c);

      if (answer === null && waiting) {
        // A better-ranked ad may yet be allowed: hold the slot rather than settle for less.
        return null;
      }

      if (answer === true) {
        chosen.push(c);
      }
    }

    return chosen;
  }

  // ---------------------------------------------------------------- drawing

  function materialize(html, target) {
    var tpl = document.createElement('template');

    if (typeof html === 'string') {
      tpl.innerHTML = html;
    } else {
      tpl = html;
    }

    var fragment = document.importNode(tpl.content, true);
    var scripts = fragment.querySelectorAll('script');

    for (var i = 0; i < scripts.length; i++) {
      var old = scripts[i];
      var src = old.getAttribute('src');

      if (src && loadedSrc[src]) {
        old.parentNode.removeChild(old);
        continue;
      }

      var fresh = document.createElement('script');

      for (var a = 0; a < old.attributes.length; a++) {
        fresh.setAttribute(old.attributes[a].name, old.attributes[a].value);
      }

      if (nonce) {
        fresh.nonce = nonce;
      }

      if (src) {
        loadedSrc[src] = true;
      } else {
        fresh.text = old.textContent;
      }

      old.parentNode.replaceChild(fresh, old);
    }

    target.appendChild(fragment);
  }

  var seenObserver = null;
  var timers = typeof WeakMap === 'function' ? new WeakMap() : null;

  function watchImpression(el, candidate) {
    if (!config.track || !candidate.t) {
      recordCap(candidate);
      return;
    }

    if (config.trigger !== 'visible' || typeof IntersectionObserver !== 'function' || !timers) {
      report(candidate);
      return;
    }

    el.__addiCandidate = candidate;

    if (!seenObserver) {
      seenObserver = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          var target = entry.target;

          if (entry.isIntersecting && entry.intersectionRatio >= 0.5) {
            if (!timers.has(target)) {
              // IAB: half the ad, in view, for a second.
              timers.set(target, setTimeout(function () {
                seenObserver.unobserve(target);
                timers.delete(target);
                report(target.__addiCandidate);
              }, 1000));
            }
          } else if (timers.has(target)) {
            clearTimeout(timers.get(target));
            timers.delete(target);
          }
        });
      }, { threshold: [0, 0.5] });
    }

    seenObserver.observe(el);
  }

  function report(candidate) {
    if (!candidate || candidate.__reported) {
      return;
    }

    candidate.__reported = true;
    recordCap(candidate);

    if (!config.track || !candidate.t || !config.seen) {
      return;
    }

    queue.push(candidate.t);

    if (!flushTimer) {
      flushTimer = setTimeout(flush, 400);
    }
  }

  function flush() {
    flushTimer = null;

    if (!queue.length || !config.seen) {
      return;
    }

    var batch = queue.splice(0, 24);
    var url = config.seen + (config.seen.indexOf('?') === -1 ? '?' : '&') +
      batch.map(function (t) { return 'addiToken%5B%5D=' + encodeURIComponent(t); }).join('&');

    try {
      window.fetch(url, { method: 'GET', credentials: 'same-origin', keepalive: true, cache: 'no-store' })
        .catch(function () { /* A missed count is not worth a console error on somebody's site. */ });
    } catch (e) {
      new Image().src = url;
    }

    if (queue.length) {
      flushTimer = setTimeout(flush, 50);
    }
  }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') {
      flush();
    }
  });

  // ---------------------------------------------------------------- slots

  function readCandidates(slot, attr) {
    var out = [];
    var templates = slot.querySelectorAll('template[' + attr + ']');

    for (var i = 0; i < templates.length; i++) {
      try {
        var data = JSON.parse(templates[i].getAttribute(attr));
        data.tpl = templates[i];
        out.push(data);
      } catch (e) { /* skip a malformed candidate */ }
    }

    return out;
  }

  function fill(slot, cfg, list) {
    if (!rulesPass(cfg.v)) {
      settleEmpty(slot);
      return;
    }

    var count = Math.max(1, cfg.n || 1);
    var chosen = choose(list, count);

    if (chosen === null) {
      pending.push(slot);
      return;
    }

    if (!chosen.length) {
      settleEmpty(slot);
      return;
    }

    slot.__addiDone = true;

    var holder = document.createElement('div');
    holder.className = 'addi-items addi-items--' + (cfg.m || 'random');
    slot.appendChild(holder);

    var items = chosen.map(function (candidate) {
      var item = document.createElement('div');
      item.className = 'addi-item';
      holder.appendChild(item);
      return { el: item, candidate: candidate, drawn: false };
    });

    function draw(entry) {
      if (!entry.drawn) {
        entry.drawn = true;
        materialize(entry.candidate.tpl || entry.candidate.h || '', entry.el);
      }
      watchImpression(entry.el, entry.candidate);
    }

    slot.__addiItems = items;
    slot.__addiPool = list;

    if (cfg.m === 'slider' && items.length > 1) {
      var current = 0;
      items.forEach(function (entry, i) { entry.el.hidden = i !== 0; });
      draw(items[0]);

      setInterval(function () {
        if (document.visibilityState === 'hidden') {
          return;
        }
        items[current].el.hidden = true;
        current = (current + 1) % items.length;
        items[current].el.hidden = false;
        draw(items[current]);
      }, Math.max(2, cfg.iv || 8) * 1000);
    } else {
      items.forEach(draw);

      if (cfg.rf && config.pro) {
        startRefresh(slot, cfg);
      }
    }

    slot.classList.add('addi-slot--filled');

    if (cfg.st && cfg.cl) {
      var close = document.createElement('button');
      close.type = 'button';
      close.className = 'addi-close';
      close.setAttribute('aria-label', 'Close');
      close.textContent = '×';
      close.addEventListener('click', function () {
        slot.hidden = true;
      });
      slot.appendChild(close);
    }

    if (slot.__addiOnFill) {
      slot.__addiOnFill(true);
    }
  }

  function settleEmpty(slot) {
    slot.__addiDone = true;
    slot.classList.add('addi-slot--empty');

    if (slot.__addiOnFill) {
      slot.__addiOnFill(false);
    }
  }

  // ---------------------------------------------------------------- refresh (Pro)

  /**
   * Re-rotates a slot every few seconds while at least half of it is in view and the tab is
   * showing. Each new draw is a new impression, counted the same way as the first. AdSense is
   * never refreshed: Google's policy forbids it. GAM refreshes through GPT, which is how GAM
   * expects it.
   */
  function startRefresh(slot, cfg) {
    var seconds = Math.max(30, cfg.rf[0] || 0);
    var max = cfg.rf[1] || 0;
    var done = 0;
    var inView = false;

    if (typeof IntersectionObserver === 'function') {
      new IntersectionObserver(function (entries) {
        inView = entries[0].isIntersecting && entries[0].intersectionRatio >= 0.5;
      }, { threshold: [0, 0.5] }).observe(slot);
    } else {
      inView = true;
    }

    var timer = setInterval(function () {
      if (!inView || document.visibilityState !== 'visible' || slot.hidden) {
        return;
      }

      if (refreshSlot(slot, cfg) === false || (max && ++done >= max)) {
        clearInterval(timer);
      }
    }, seconds * 1000);
  }

  function copy(candidate) {
    var out = {};
    Object.keys(candidate).forEach(function (k) {
      if (k !== '__reported') {
        out[k] = candidate[k];
      }
    });
    return out;
  }

  function gamSlotsIn(el) {
    var ids = [];
    var nodes = el.querySelectorAll('.addi-gam[id]');
    for (var i = 0; i < nodes.length; i++) {
      ids.push(nodes[i].id);
    }
    if (!ids.length || !window.googletag || !window.googletag.pubads) {
      return [];
    }
    return window.googletag.pubads().getSlots().filter(function (s) {
      return ids.indexOf(s.getSlotElementId()) !== -1;
    });
  }

  /** Returns false when the slot can never refresh (it shows AdSense). */
  function refreshSlot(slot, cfg) {
    var items = slot.__addiItems || [];

    if (items.some(function (e) { return e.candidate.k === 'adsense'; })) {
      return false;
    }

    var showing = items.map(function (e) { return e.candidate.id; });
    var pool = (cfg.m === 'ordered' ? slot.__addiPool.slice() : weightedOrder(slot.__addiPool))
      .filter(function (c) { return c.k !== 'adsense'; });

    // Prefer what is not on screen now; fall back to the same ads when there is nothing else.
    pool = pool.filter(function (c) { return showing.indexOf(c.id) === -1; })
      .concat(pool.filter(function (c) { return showing.indexOf(c.id) !== -1; }));

    var chosen = choose(pool, items.length);

    if (!chosen || !chosen.length) {
      return true;
    }

    items.forEach(function (entry, i) {
      var next = chosen[i];

      if (!next) {
        return;
      }

      if (next.id === entry.candidate.id) {
        if (next.k === 'gam') {
          var slots = gamSlotsIn(entry.el);
          if (slots.length) {
            window.googletag.cmd.push(function () { window.googletag.pubads().refresh(slots); });
            entry.candidate = copy(next);
            watchImpression(entry.el, entry.candidate);
          }
        }
        // The same house ad again: nothing new was shown, so nothing new is counted.
        return;
      }

      var old = gamSlotsIn(entry.el);
      if (old.length) {
        window.googletag.destroySlots(old);
      }

      entry.el.innerHTML = '';
      entry.candidate = copy(next);
      materialize(next.tpl || next.h || '', entry.el);
      watchImpression(entry.el, entry.candidate);
    });

    return true;
  }

  // ---------------------------------------------------------------- overlays (Pro)

  function overlayKey(ov) {
    return 'addi:ov:' + ov.u;
  }

  function overlayCapped(ov) {
    if (!ov.h) {
      return false;
    }
    try {
      var at = parseInt(window.localStorage.getItem(overlayKey(ov)) || '0', 10);
      return at > 0 && Date.now() - at < ov.h * 3600000;
    } catch (e) {
      return false;
    }
  }

  function overlayShown(ov) {
    if (!ov.h) {
      return;
    }
    try {
      window.localStorage.setItem(overlayKey(ov), String(Date.now()));
    } catch (e) { /* storage refused: it may show again, which is the lesser harm */ }
  }

  function closeButton(label, onClose) {
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'addi-close';
    close.setAttribute('aria-label', label);
    close.textContent = '×';
    close.addEventListener('click', onClose);
    return close;
  }

  /**
   * Arms a popup, layer or peel. Nothing is chosen, drawn or counted until it opens, so a
   * visitor who never triggers it costs no impression.
   */
  function armOverlay(slot, cfg) {
    var ov = cfg.ov;

    if (overlayCapped(ov)) {
      return;
    }

    var opened = false;
    var lastFocus = null;

    function onKey(event) {
      if (event.key === 'Escape') {
        closeIt();
      }
    }

    function closeIt() {
      document.removeEventListener('keydown', onKey);

      if (ov.k === 'peel') {
        slot.classList.remove('addi-peel--open');
        return;
      }

      slot.hidden = true;
      slot.classList.remove('addi-overlay--open');

      if (lastFocus && lastFocus.focus) {
        lastFocus.focus();
      }
    }

    function show() {
      if (ov.k !== 'peel') {
        slot.hidden = false;
      }
      slot.classList.add(ov.k === 'peel' ? 'addi-peel--open' : 'addi-overlay--open');
      overlayShown(ov);
      document.addEventListener('keydown', onKey);
    }

    function open() {
      if (opened) {
        if (slot.__addiDone && slot.classList.contains('addi-slot--filled')) {
          show();
        }
        return;
      }

      opened = true;
      lastFocus = document.activeElement;

      slot.__addiOnFill = function (filled) {
        slot.__addiOnFill = null;

        if (!filled) {
          if (ov.k === 'peel') {
            slot.hidden = true;
          }
          return;
        }

        var close = closeButton('Close advertisement', closeIt);
        // A popup's slot is the backdrop; its close button belongs on the dialog.
        var host = ov.k === 'popup' ? (slot.querySelector('.addi-items') || slot) : slot;
        host.appendChild(close);

        if (ov.k === 'popup') {
          slot.setAttribute('role', 'dialog');
          slot.setAttribute('aria-modal', 'true');
          slot.setAttribute('aria-label', 'Advertisement');
          slot.addEventListener('click', function (event) {
            if (event.target === slot) {
              closeIt();
            }
          });
        } else {
          slot.setAttribute('role', 'complementary');
          slot.setAttribute('aria-label', 'Advertisement');
        }

        show();

        if (ov.k === 'popup') {
          close.focus();
        }
      };

      prepare(slot);
    }

    if (ov.k === 'peel') {
      // The folded corner is the trigger: hover or focus or tap opens it.
      slot.hidden = false;
      var corner = document.createElement('button');
      corner.type = 'button';
      corner.className = 'addi-peel__corner';
      corner.setAttribute('aria-label', 'Open advertisement');
      corner.addEventListener('click', open);
      corner.addEventListener('mouseenter', open);
      corner.addEventListener('focus', open);
      slot.insertBefore(corner, slot.firstChild);
      return;
    }

    if (ov.tr === 'load') {
      open();
    } else if (ov.tr === 'delay') {
      setTimeout(open, Math.max(0, ov.tv || 0) * 1000);
    } else if (ov.tr === 'scroll') {
      var onScroll = function () {
        var doc = document.documentElement;
        var height = Math.max(1, doc.scrollHeight - window.innerHeight);
        if ((window.pageYOffset || doc.scrollTop) / height * 100 >= (ov.tv || 50)) {
          window.removeEventListener('scroll', onScroll);
          open();
        }
      };
      window.addEventListener('scroll', onScroll, { passive: true });
      onScroll();
    } else if (ov.tr === 'exit') {
      var onLeave = function (event) {
        if (!event.relatedTarget && event.clientY <= 0) {
          document.removeEventListener('mouseout', onLeave);
          open();
        }
      };
      document.addEventListener('mouseout', onLeave);

      // Touch screens have no pointer leaving the window. A quick scroll back up, after
      // reading some way down, is the nearest thing to reaching for the back button.
      var deepest = 0;
      var onTouchScroll = function () {
        var y = window.pageYOffset || document.documentElement.scrollTop;
        deepest = Math.max(deepest, y);
        if (deepest > window.innerHeight && deepest - y > window.innerHeight * 0.5) {
          window.removeEventListener('scroll', onTouchScroll);
          open();
        }
      };
      if (window.matchMedia && window.matchMedia('(hover: none)').matches) {
        window.addEventListener('scroll', onTouchScroll, { passive: true });
      }
    }
  }

  function prepare(slot) {
    var cfg;

    try {
      cfg = JSON.parse(slot.getAttribute('data-addi-slot') || '{}');
    } catch (e) {
      return;
    }

    slot.__addiCfg = cfg;

    if (cfg.s && config.serve) {
      var url = config.serve + (config.serve.indexOf('?') === -1 ? '?' : '&') + 'addiToken=' + encodeURIComponent(cfg.s);

      window.fetch(url, { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.ok ? r.json() : { c: [], f: [] }; })
        .then(function (data) {
          slot.__addiList = data.c || [];
          slot.__addiFallback = data.f || [];
          run(slot);
        })
        .catch(function () { settleEmpty(slot); });
      return;
    }

    var list = readCandidates(slot, 'data-addi-c');
    var ordered = cfg.m === 'ordered' ? list : weightedOrder(list);

    slot.__addiList = ordered;
    slot.__addiFallback = weightedOrder(readCandidates(slot, 'data-addi-f'));
    run(slot);
  }

  function run(slot) {
    detectAdblock(function () {
      var list = adblocked && slot.__addiFallback && slot.__addiFallback.length ? slot.__addiFallback : slot.__addiList;
      fill(slot, slot.__addiCfg, list || []);
    });
  }

  function retry() {
    var waiting = pending.splice(0);
    waiting.forEach(function (slot) {
      if (!slot.__addiDone) {
        run(slot);
      }
    });
    codeBlocks();
  }

  setTimeout(function () {
    // The consent wait is over: unknown now reads as "no", and held slots settle.
    retry();
  }, CONSENT_WAIT + 50);

  function codeBlocks() {
    var blocks = document.querySelectorAll('template[data-addi-code]');

    for (var i = 0; i < blocks.length; i++) {
      var tpl = blocks[i];

      if (tpl.__addiDone) {
        continue;
      }

      var data = {};

      try {
        data = JSON.parse(tpl.getAttribute('data-addi-code') || '{}');
      } catch (e) { /* treat as needing nothing */ }

      if (consent.has(data.c) === true) {
        tpl.__addiDone = true;
        var holder = document.createElement('div');
        materialize(tpl, holder);

        while (holder.firstChild) {
          tpl.parentNode.insertBefore(holder.firstChild, tpl);
        }
      }
    }
  }

  function start() {
    initConsent();
    codeBlocks();

    var slots = document.querySelectorAll('[data-addi-slot]');
    var lazy = config.lazy && typeof IntersectionObserver === 'function';
    var observer = lazy ? new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          observer.unobserve(entry.target);
          prepare(entry.target);
        }
      });
    }, { rootMargin: config.lazy + 'px 0px' }) : null;

    for (var i = 0; i < slots.length; i++) {
      var slot = slots[i];

      if (slot.__addiStarted) {
        continue;
      }

      slot.__addiStarted = true;
      var cfg = {};

      try {
        cfg = JSON.parse(slot.getAttribute('data-addi-slot') || '{}');
      } catch (e) { /* default */ }

      if (cfg.ov) {
        if (config.pro) {
          armOverlay(slot, cfg);
        }
      } else if (observer && cfg.lz && !cfg.st) {
        observer.observe(slot);
      } else {
        prepare(slot);
      }
    }
  }

  window.Addi = {
    version: 1,
    grant: function (category) { consent.set(category || 'marketing', true); },
    deny: function (category) { consent.set(category || 'marketing', false); },
    consent: function (category) { return consent.has(category || 'marketing'); },
    // For pages that add slots after load (infinite scroll, Ajax navigation).
    refresh: start
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
