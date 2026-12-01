(() => {
  'use strict';
  const c = window.DELONIXPE_RUM_CONFIG;
  if (!c) return;
  const synthetic = !!navigator.webdriver || /(lighthouse|pagespeed|chrome-lighthouse|gtmetrix|pingdom|webpagetest|sitespeed|speedcurve)/i.test(navigator.userAgent || '');
  const rumSampled = !synthetic && Math.random() <= Number(c.sampleRate || 0);
  if (!rumSampled) return;

  let lcp = 0, lcpUrl = '', lcpTag = '', lcpWidth = 0, lcpHeight = 0, lcpNaturalWidth = 0, lcpNaturalHeight = 0;
  let cls = 0, clsSessionValue = 0, clsFirstTime = -1, clsPrevTime = -1;
  let sent = false;
  let lcpElement = null, lcpResizeObserver = null;

  // Track interactions per W3C/web-vitals INP definition (entries with
  // interactionId > 0, keeping the longest duration per interaction and
  // reporting the p98 interaction across the page lifecycle).
  const interactionDurations = new Map();
  let interactionCount = 0;

  const computeInp = () => {
    if (!interactionDurations.size) return 0;
    const sorted = Array.from(interactionDurations.values()).sort((a, b) => b - a);
    const total = Math.max(interactionCount, sorted.length);
    const idx = Math.min(sorted.length - 1, Math.floor(total / 50));
    return sorted[idx] || 0;
  };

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

  // W3C CLS session window: maximum sum of unexpected layout shifts within a
  // burst separated by < 1 s and spanning at most 5 s.
  try {
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) {
        if (e.hadRecentInput) continue;
        const start = Number(e.startTime || 0);
        const val = Number(e.value || 0);
        if (clsFirstTime >= 0 && (start - clsPrevTime) < 1000 && (start - clsFirstTime) < 5000) {
          clsSessionValue += val;
        } else {
          clsSessionValue = val;
          clsFirstTime = start;
        }
        clsPrevTime = start;
        if (clsSessionValue > cls) cls = clsSessionValue;
      }
    }).observe({type:'layout-shift', buffered:true});
  } catch (_) {}

  try {
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) {
        const id = Number(e.interactionId || 0);
        if (!id) continue;
        const dur = Number(e.duration || 0);
        const prev = interactionDurations.get(id);
        if (prev === undefined) {
          interactionCount += 1;
          interactionDurations.set(id, dur);
          // Bound memory on very long sessions while preserving the top 50 slowest interactions.
          if (interactionDurations.size > 100) {
            const entries = Array.from(interactionDurations.entries()).sort((a, b) => b[1] - a[1]).slice(0, 50);
            interactionDurations.clear();
            for (const [k, v] of entries) interactionDurations.set(k, v);
          }
        } else if (dur > prev) {
          interactionDurations.set(id, dur);
        }
      }
    }).observe({type:'event', buffered:true, durationThreshold:40});
  } catch (_) {}

  const send = () => {
    if (sent || lcp <= 0) return;
    sent = true;
    const nav = performance.getEntriesByType('navigation')[0];
    const ttfb = nav ? Math.max(0, nav.responseStart) : 0;
    const cacheHit = !!(nav && nav.serverTiming && Array.from(nav.serverTiming).some(x => x.name === 'delonixpe' && /HIT|STALE/i.test(x.description || '')));
    const inp = computeInp();
    const payload = JSON.stringify({path:c.path || location.pathname, device:c.device, rumToken:c.rumToken || '', lcp, cls, inp, ttfb, lcpUrl: sameOrigin(lcpUrl) ? lcpUrl : '', lcpTag, lcpWidth, lcpHeight, lcpNaturalWidth, lcpNaturalHeight, cacheHit});
    navigator.sendBeacon(c.endpoint, new Blob([payload], {type:'application/json'}));
  };
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') send(); });
  addEventListener('pagehide', send, {once:true});
})();
