(() => {
    'use strict';

    const config = window.delonixPerformanceAdmin || {};
    const strings = config.strings || {};

    document.querySelectorAll('[data-delonixpe-confirm]').forEach((button) => {
        button.addEventListener('click', (event) => {
            const message = button.getAttribute('data-delonixpe-confirm') || '';
            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    });

    // Settings screen: section tabs, search, and unsaved-change tracking.
    const settingsRoot = document.querySelector('[data-delonixpe-settings]');
    if (settingsRoot) {
        const tabs = Array.from(settingsRoot.querySelectorAll('[role="tab"][data-tab]'));
        const panels = Array.from(settingsRoot.querySelectorAll('[data-panel]'));
        const form = document.getElementById('delonixpe-settings-form');
        const savebar = settingsRoot.querySelector('[data-delonixpe-savebar]');
        const search = document.getElementById('delonixpe-settings-search');
        const noResults = settingsRoot.querySelector('.delonixpe-no-results');
        const storageKey = 'delonixpe.settings.tab';
        let searching = false;

        const remember = (slug) => {
            try { window.sessionStorage.setItem(storageKey, slug); } catch (e) { /* storage unavailable */ }
        };
        const recall = () => {
            try { return window.sessionStorage.getItem(storageKey) || ''; } catch (e) { return ''; }
        };

        const select = (slug, focus) => {
            if (!tabs.some((tab) => tab.dataset.tab === slug)) {
                slug = tabs[0].dataset.tab;
            }
            tabs.forEach((tab) => {
                const on = tab.dataset.tab === slug;
                tab.setAttribute('aria-selected', on ? 'true' : 'false');
                tab.tabIndex = on ? 0 : -1;
                if (on && focus) { tab.focus(); }
            });
            panels.forEach((panel) => { panel.hidden = panel.dataset.panel !== slug; });
            // The save bar belongs to the settings form; the import tab has its own forms.
            if (savebar) { savebar.hidden = slug === 'import'; }
            remember(slug);
            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', '#' + slug);
            }
        };

        tabs.forEach((tab, i) => {
            tab.addEventListener('click', () => {
                if (searching && search) { search.value = ''; runSearch(); }
                select(tab.dataset.tab, false);
            });
            tab.addEventListener('keydown', (event) => {
                const keys = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 };
                if (event.key === 'Home' || event.key === 'End') {
                    event.preventDefault();
                    select(tabs[event.key === 'Home' ? 0 : tabs.length - 1].dataset.tab, true);
                    return;
                }
                if (!(event.key in keys)) { return; }
                event.preventDefault();
                let step = keys[event.key];
                if (document.dir === 'rtl' && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) { step = -step; }
                select(tabs[(i + step + tabs.length) % tabs.length].dataset.tab, true);
            });
        });

        const fromHash = window.location.hash.replace('#', '');
        select(fromHash || recall() || tabs[0].dataset.tab, false);

        // Search: show every matching row across sections at once.
        const rows = Array.from(settingsRoot.querySelectorAll('.delonixpe-setting[data-setting]'));
        const runSearch = () => {
            const q = (search.value || '').trim().toLowerCase();
            searching = q !== '';
            if (!searching) {
                rows.forEach((row) => { row.hidden = false; });
                settingsRoot.querySelectorAll('.delonixpe-group, .delonixpe-more').forEach((el) => { el.hidden = false; });
                if (noResults) { noResults.hidden = true; }
                const current = tabs.find((tab) => tab.getAttribute('aria-selected') === 'true');
                select(current ? current.dataset.tab : tabs[0].dataset.tab, false);
                return;
            }
            let total = 0;
            rows.forEach((row) => {
                const hit = row.textContent.toLowerCase().includes(q) || row.dataset.setting.includes(q.replace(/\s+/g, '_'));
                row.hidden = !hit;
                if (hit) { total++; }
            });
            settingsRoot.querySelectorAll('.delonixpe-group, .delonixpe-more').forEach((el) => {
                const visible = el.querySelector('.delonixpe-setting[data-setting]:not([hidden])');
                el.hidden = !visible;
                if (visible && el.tagName === 'DETAILS') { el.open = true; }
            });
            panels.forEach((panel) => {
                panel.hidden = panel.dataset.panel === 'import' || !panel.querySelector('.delonixpe-setting[data-setting]:not([hidden])');
            });
            if (noResults) { noResults.hidden = total > 0; }
            if (savebar) { savebar.hidden = false; }
        };
        if (search) {
            search.addEventListener('input', runSearch);
            search.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') { search.value = ''; runSearch(); }
            });
        }

        // Unsaved changes: compare every control with its value on page load.
        if (form && savebar) {
            const controls = Array.from(form.querySelectorAll('input[name^="settings["], select[name^="settings["], textarea[name^="settings["]'))
                .filter((el) => el.type !== 'hidden');
            const value = (el) => (el.type === 'checkbox' ? String(el.checked) : el.value);
            const initial = new Map(controls.map((el) => [el, value(el)]));
            let saving = false;

            const refresh = () => {
                const counts = {};
                let dirty = 0;
                controls.forEach((el) => {
                    const changed = initial.get(el) !== value(el);
                    const row = el.closest('.delonixpe-setting');
                    if (row) { row.classList.toggle('is-dirty', changed); }
                    if (changed) {
                        dirty++;
                        const panel = el.closest('[data-panel]');
                        if (panel) { counts[panel.dataset.panel] = (counts[panel.dataset.panel] || 0) + 1; }
                    }
                });
                savebar.classList.toggle('is-dirty', dirty > 0);
                tabs.forEach((tab) => {
                    const badge = tab.querySelector('.delonixpe-count');
                    if (!badge) { return; }
                    const n = counts[tab.dataset.tab] || 0;
                    badge.hidden = n === 0;
                    badge.textContent = n ? String(n) : '';
                });
                return dirty;
            };

            form.addEventListener('input', refresh);
            form.addEventListener('change', refresh);
            form.addEventListener('reset', () => { window.setTimeout(refresh, 0); });
            form.addEventListener('submit', () => { saving = true; });
            window.addEventListener('beforeunload', (event) => {
                if (!saving && refresh() > 0) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            });
            refresh();
        }
    }

    const get = (id) => document.getElementById(id);
    // Buttons hold an icon plus a label span; only swap the label text.
    const setLabel = (btn, label) => {
        const target = btn.querySelector('.delonixpe-btn-label') || btn;
        target.textContent = label;
    };
    const start = get('delonixpe-image-start');

    if (!start || !config.ajaxUrl || !config.imageNonce) {
        return;
    }

    const stop = get('delonixpe-image-stop');
    const bar = get('delonixpe-image-progress-bar');
    const text = get('delonixpe-image-progress-text');
    const count = get('delonixpe-image-progress-count');
    const progress = get('delonixpe-image-progress');
    const live = get('delonixpe-image-live');
    const thumb = get('delonixpe-image-thumb');
    const title = get('delonixpe-image-title');
    const status = get('delonixpe-image-status');
    const optimizedEl = get('delonixpe-image-optimized');
    const skippedEl = get('delonixpe-image-skipped');
    const failedEl = get('delonixpe-image-failed');
    const savedEl = get('delonixpe-image-saved');
    const log = get('delonixpe-image-log');

    let queue = [];
    let index = 0;
    let running = false;
    let paused = false;
    let optimized = 0;
    let skipped = 0;
    let failed = 0;
    let saved = 0;

    const formatBytes = (bytes) => {
        const value = Number(bytes || 0);
        if (value < 1024) return `${value} B`;
        if (value < 1048576) return `${(value / 1024).toFixed(1)} KB`;
        if (value < 1073741824) return `${(value / 1048576).toFixed(1)} MB`;
        return `${(value / 1073741824).toFixed(1)} GB`;
    };

    const post = async (action, data = {}) => {
        const body = new URLSearchParams({
            action,
            nonce: config.imageNonce,
            ...data
        });

        const response = await window.fetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        });

        let json;
        try {
            json = await response.json();
        } catch (error) {
            throw new Error(strings.requestFailed || 'The request failed.');
        }

        if (!response.ok || !json.success) {
            const message = json && json.data && json.data.message
                ? String(json.data.message)
                : `${strings.requestFailed || 'The request failed.'} (${response.status})`;
            throw new Error(message);
        }

        return json.data || {};
    };

    const updateStats = () => {
        if (optimizedEl) optimizedEl.textContent = String(optimized);
        if (skippedEl) skippedEl.textContent = String(skipped);
        if (failedEl) failedEl.textContent = String(failed);
        if (savedEl) savedEl.textContent = formatBytes(saved);

        const total = queue.length;
        const percentage = total ? Math.round((index / total) * 100) : 0;
        if (bar) bar.style.width = `${percentage}%`;
        if (count) count.textContent = `${index} / ${total}`;
    };

    const appendLog = (message, type = '') => {
        if (!log) return;
        const row = document.createElement('div');
        if (type) row.className = type;
        row.textContent = message;
        log.prepend(row);

        while (log.children.length > 16) {
            log.lastElementChild.remove();
        }
    };

    const setBusy = (busy) => {
        progress?.setAttribute('aria-busy', busy ? 'true' : 'false');
    };

    const finish = () => {
        running = false;
        paused = false;
        setBusy(false);
        start.disabled = false;
        setLabel(start, strings.runAgain || 'Run optimization again');
        if (stop) {
            stop.disabled = true;
            setLabel(stop, strings.pause || 'Pause');
        }
        progress?.classList.remove('is-idle');
        if (text) {
            text.textContent = `Finished. ${optimized} optimized, ${skipped} unchanged/skipped, ${failed} failed.`;
        }
        if (bar) bar.style.width = '100%';
        if (live) live.hidden = false;
        if (status) status.textContent = `Complete · ${formatBytes(saved)} estimated savings`;
    };

    const processNext = async () => {
        if (!running || paused) return;
        if (index >= queue.length) {
            finish();
            return;
        }

        const attachmentId = queue[index];
        if (text) text.textContent = `Optimizing image ${index + 1} of ${queue.length}…`;

        try {
            const data = await post('delonixpe_image_optimize', {
                attachment_id: String(attachmentId)
            });

            if (live) live.hidden = false;
            if (thumb) {
                if (data.thumbnail) {
                    thumb.src = String(data.thumbnail);
                    thumb.hidden = false;
                } else {
                    thumb.removeAttribute('src');
                    thumb.hidden = true;
                }
            }
            if (title) title.textContent = data.title || `Attachment #${attachmentId}`;

            if (data.status === 'optimized') {
                optimized += 1;
                saved += Number(data.saved || 0);
                if (status) status.textContent = `${data.generated || 0} variants written · saved ${formatBytes(data.saved || 0)}`;
                appendLog(`✓ ${data.title || attachmentId}: ${data.generated || 0} variants, ${formatBytes(data.saved || 0)} saved`, 'ok');
            } else {
                skipped += 1;
                if (status) status.textContent = data.message || strings.alreadyOptimized || 'Already optimized — no rewrite needed.';
                appendLog(`• ${data.title || attachmentId}: already optimized / skipped`, 'skip');
            }
        } catch (error) {
            failed += 1;
            if (live) live.hidden = false;
            if (title) title.textContent = `Attachment #${attachmentId}`;
            if (status) status.textContent = error.message;
            appendLog(`× #${attachmentId}: ${error.message}`, 'error');
        }

        index += 1;
        updateStats();
        window.setTimeout(processNext, 80);
    };

    const begin = async () => {
        if (running && paused) {
            paused = false;
            start.disabled = true;
            setLabel(start, strings.optimizing || 'Optimizing…');
            if (stop) setLabel(stop, strings.pause || 'Pause');
            if (text) text.textContent = 'Resuming image optimization…';
            setBusy(true);
            processNext();
            return;
        }

        if (running) return;

        start.disabled = true;
        setLabel(start, strings.scanning || 'Scanning…');
        if (stop) {
            stop.disabled = false;
            setLabel(stop, strings.pause || 'Pause');
        }
        progress?.classList.remove('is-idle');
        setBusy(true);
        if (text) text.textContent = 'Scanning eligible JPEG/PNG attachments…';
        if (bar) bar.style.width = '0%';

        queue = [];
        index = 0;
        optimized = 0;
        skipped = 0;
        failed = 0;
        saved = 0;
        updateStats();
        log?.replaceChildren();

        try {
            const data = await post('delonixpe_image_queue');
            queue = Array.isArray(data.ids) ? data.ids : [];
            running = true;
            paused = false;
            setLabel(start, strings.optimizing || 'Optimizing…');

            if (!queue.length) {
                if (text) text.textContent = strings.noImages || 'No JPEG or PNG images were found in the Media Library.';
                finish();
                return;
            }

            if (count) count.textContent = `0 / ${queue.length}`;
            processNext();
        } catch (error) {
            running = false;
            paused = false;
            setBusy(false);
            start.disabled = false;
            setLabel(start, strings.scan || 'Scan & optimize images');
            if (stop) {
                stop.disabled = true;
                setLabel(stop, strings.pause || 'Pause');
            }
            if (text) text.textContent = error.message;
            appendLog(`× ${error.message}`, 'error');
        }
    };

    start.addEventListener('click', begin);

    stop?.addEventListener('click', () => {
        if (!running || paused) return;
        paused = true;
        setBusy(false);
        start.disabled = false;
        setLabel(start, strings.resume || 'Resume');
        setLabel(stop, strings.paused || 'Paused');
        if (text) text.textContent = `Paused after ${index} of ${queue.length} images.`;
    });
})();
