(() => {
  'use strict';
  const c = window.DELONIXPE_RUM_CONFIG;
  if (!c) return;
  const synthetic = !!navigator.webdriver || /(lighthouse|pagespeed|chrome-lighthouse|gtmetrix|pingdom|webpagetest|sitespeed|speedcurve)/i.test(navigator.userAgent || '');
  const rumSampled = !synthetic && Math.random() <= Number(c.sampleRate || 0);
  if (!rumSampled) return;
  let lcp = 0, lcpUrl = '', lcpTag = '', lcpWidth = 0, lcpHeight = 0, lcpNaturalWidth = 0, lcpNaturalHeight = 0, cls = 0, inp = 0;
  let lcpElement = null, lcpResizeObserver = null;
  const sameOrigin = (u) => { try { return new URL(u, location.href).origin === location.origin; } catch (_) { return false; } };
  const observeLcpSize = (el) => {
    if (!el) return;
    lcpNaturalWidth = Math.max(0, Math.round(el.naturalWidth || 0));
    lcpNaturalHeight = Math.max(0, Math.round(el.naturalHeight || 0));

    // Avoid synchronous layout reads such as getBoundingClientRect() in the LCP
    // observer. ResizeObserver reports the rendered box after layout and does not
    // force a style/layout flush in the performance-observer callback.
    if (typeof ResizeObserver !== 'function') return;
    try {
      if (!lcpResizeObserver) {
        lcpResizeObserver = new ResizeObserver((entries) => {
          for (const entry of entries) {
            if (entry.target !== lcpElement) continue;
            const r = entry.contentRect;
            lcpWidth = Math.max(0, Math.round(r.width || 0));
            lcpHeight = Math.max(0, Math.round(r.height || 0));
          }
        });
      }
      if (lcpElement && lcpElement !== el) lcpResizeObserver.unobserve(lcpElement);
      lcpElement = el;
      lcpResizeObserver.observe(el);
    } catch (_) {}
  };
  {
    try {
      new PerformanceObserver((list) => {
        for (const e of list.getEntries()) {
          if (e.startTime >= lcp) {
            lcp = e.startTime;
            const el = e.element;
            lcpTag = el && el.tagName ? el.tagName : '';
            const stableOrigin = el && el.dataset ? (el.dataset.delonixpeOriginSrc || '') : '';
            lcpUrl = stableOrigin || e.url || (el && (el.currentSrc || el.src)) || '';
            observeLcpSize(el);
          }
        }
      }).observe({type:'largest-contentful-paint', buffered:true});
    } catch (_) {}
  }

  {
    try {
      new PerformanceObserver((list) => {
        for (const e of list.getEntries()) if (!e.hadRecentInput) cls += e.value;
      }).observe({type:'layout-shift', buffered:true});
    } catch (_) {}
    try {
      new PerformanceObserver((list) => {
        for (const e of list.getEntries()) inp = Math.max(inp, e.duration || 0);
      }).observe({type:'event', buffered:true, durationThreshold:40});
    } catch (_) {}

    const send = () => {
      const nav = performance.getEntriesByType('navigation')[0];
      const ttfb = nav ? Math.max(0, nav.responseStart) : 0;
      const cacheHit = !!(nav && nav.serverTiming && Array.from(nav.serverTiming).some(x => x.name === 'delonixpe' && /HIT|STALE/i.test(x.description || '')));
      const payload = JSON.stringify({path:c.path || location.pathname, device:c.device, rumToken:c.rumToken || '', lcp, cls, inp, ttfb, lcpUrl: sameOrigin(lcpUrl) ? lcpUrl : '', lcpTag, lcpWidth, lcpHeight, lcpNaturalWidth, lcpNaturalHeight, cacheHit});
      if (lcp > 0) navigator.sendBeacon(c.endpoint, new Blob([payload], {type:'application/json'}));
    };
    addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') send(); }, {once:true});
    addEventListener('pagehide', send, {once:true});
  }
})();
