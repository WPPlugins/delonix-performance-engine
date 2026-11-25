/*
 * Delonix Performance Engine: accessibility-tree repair for AI agents and
 * assistive technology. Only fills gaps: an element that already has a name or
 * a valid role is never touched.
 */
(function () {
  'use strict';
  var L = window.delonixpeA11y || {};
  var BRANDS = ['instagram', 'telegram', 'whatsapp', 'facebook', 'twitter', 'linkedin', 'youtube', 'pinterest', 'tiktok', 'aparat', 'bale', 'eitaa', 'rubika', 'soroush', 'threads', 'snapchat', 'discord', 'github', 'vimeo', 'spotify', 'skype', 'viber', 'email', 'envelope', 'phone', 'rss'];
  var ROLE_CHILD = { list: 'listitem', menu: 'menuitem', menubar: 'menuitem', tablist: 'tab', listbox: 'option' };

  function text(el) { return (el.textContent || '').replace(/\s+/g, ' ').trim(); }

  function hasName(el) {
    if ((el.getAttribute('aria-label') || '').trim()) return true;
    var by = el.getAttribute('aria-labelledby');
    if (by && by.split(/\s+/).some(function (id) { var t = document.getElementById(id); return t && text(t); })) return true;
    if ((el.getAttribute('title') || '').trim()) return true;
    if (text(el)) return true;
    var named = el.querySelector('img[alt]:not([alt=""]), [aria-label]:not([aria-label=""]), svg title');
    return !!(named && ((named.getAttribute && (named.getAttribute('alt') || named.getAttribute('aria-label'))) || text(named)));
  }

  function titleCase(s) { return s.charAt(0).toUpperCase() + s.slice(1); }

  function guessName(el) {
    var hint = ((el.className && el.className.baseVal !== undefined ? el.className.baseVal : el.className) || '') + ' ' + (el.id || '');
    el.querySelectorAll('[class]').forEach(function (c) { hint += ' ' + (c.className.baseVal !== undefined ? c.className.baseVal : c.className); });
    hint = hint.toLowerCase();
    var href = (el.getAttribute('href') || '').toLowerCase();
    for (var i = 0; i < BRANDS.length; i++) {
      var b = BRANDS[i];
      if (hint.indexOf(b) !== -1 || href.indexOf(b) !== -1) {
        if (b === 'envelope' || b === 'email') return 'Email';
        return titleCase(b);
      }
    }
    if (href.indexOf('mailto:') === 0) return 'Email';
    if (href.indexOf('tel:') === 0) return el.getAttribute('href').slice(4);
    if (/search|wcas|magnif|loupe/.test(hint)) return L.search || 'Search';
    if (/cart|basket/.test(hint)) return L.cart || 'Cart';
    if (/close|dismiss/.test(hint)) return L.close || 'Close';
    if (/menu|hamburger|nav-toggle|toggle/.test(hint)) return L.menu || 'Menu';
    if (/next/.test(hint)) return L.next || 'Next';
    if (/prev/.test(hint)) return L.prev || 'Previous';
    if (href && href !== '#' && href.indexOf('javascript:') !== 0) {
      try {
        var u = new URL(el.getAttribute('href'), location.href);
        if (u.host && u.host !== location.host) return u.host.replace(/^www\./, '');
        if (u.pathname === '/' || u.pathname === '') return L.home || 'Home';
        var seg = decodeURIComponent(u.pathname.replace(/\/+$/, '').split('/').pop() || '');
        if (seg) return seg.replace(/[-_]+/g, ' ');
      } catch (e) {}
    }
    return '';
  }

  function repairNames(root) {
    root.querySelectorAll('a[href], button, [role="button"], [role="link"]').forEach(function (el) {
      if (el.dataset.delonixpeA11y || hasName(el)) return;
      var name = guessName(el);
      if (name) { el.setAttribute('aria-label', name); el.dataset.delonixpeA11y = '1'; }
    });
  }

  function repairDialogs(root) {
    root.querySelectorAll('[role="dialog"], [role="alertdialog"], dialog').forEach(function (el) {
      if (el.getAttribute('aria-label') || el.getAttribute('aria-labelledby')) return;
      var h = el.querySelector('h1, h2, h3, h4, h5, h6, [role="heading"]');
      if (h && text(h)) {
        if (!h.id) h.id = 'delonixpe-dlg-' + Math.random().toString(36).slice(2, 9);
        el.setAttribute('aria-labelledby', h.id);
      } else {
        el.setAttribute('aria-label', el.getAttribute('title') || L.dialog || 'Dialog');
      }
    });
  }

  // Every direct child must carry the required role (axe checks owned elements,
  // so a list item nested deep inside a slide does not make a carousel a list).
  function ownsRequired(el, role) {
    var want = ROLE_CHILD[role], kids = [].filter.call(el.children, function (c) { return !/^(SCRIPT|TEMPLATE|STYLE)$/.test(c.tagName); });
    return kids.length > 0 && kids.every(function (c) {
      var r = c.getAttribute('role');
      return r === want || r === 'none' || r === 'presentation' || (role === 'list' && !r && c.tagName === 'LI');
    });
  }

  // A composite role whose direct children lack the required role is a
  // broken container (carousels that mark the track role="list"); the role adds
  // nothing for assistive technology, so it is removed rather than guessed.
  function repairRoles(root) {
    Object.keys(ROLE_CHILD).forEach(function (role) {
      root.querySelectorAll('[role="' + role + '"]').forEach(function (el) {
        var tag = el.tagName.toLowerCase();
        if (role === 'list' && (tag === 'ul' || tag === 'ol')) return;
        if (ownsRequired(el, role)) return;
        el.setAttribute('data-delonixpe-role', role);
        el.removeAttribute('role');
      });
    });
  }

  function repair(root) {
    try { repairRoles(root); repairDialogs(root); repairNames(root); } catch (e) {}
  }

  var pending = false;
  function schedule() {
    if (pending) return;
    pending = true;
    (window.requestIdleCallback || function (cb) { return setTimeout(cb, 200); })(function () { pending = false; repair(document); });
  }

  function start() {
    repair(document);
    if (!window.MutationObserver) return;
    var mo = new MutationObserver(schedule);
    mo.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['role', 'aria-label'] });
    // Sliders and popups settle shortly after load; stop watching afterwards.
    setTimeout(function () { mo.disconnect(); repair(document); }, 15000);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
