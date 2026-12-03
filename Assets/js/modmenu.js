/*! ModMenu — CSP-safe, document-delegated. */
(function () {
    'use strict';
    // Tests load this file with `new Function('document', 'exports', src)`; in the page `exports` is undefined.
    var api = typeof exports === 'object' && exports ? exports : {};

    document.addEventListener('submit', function (e) {
        var form = e.target.closest && e.target.closest('form.modmenu-action, form.modmenu-bulk, form.modmenu-update-all');
        if (!form) { return; }
        var btn = form.querySelector('button[type="submit"], input[type="submit"]');
        if (btn) { btn.setAttribute('disabled', 'disabled'); }
    });

    // ── Filter and sort (Installed and Browse) ─────────────────────────────
    // The no-JS order mirrors DirectoryClient::sortPlugins; Test/fixtures/sort-parity.json pins both.

    var STATUS_RANK = { update: 0, installed: 1, available: 2, disabled: 3 };

    function cmp(a, b) { return a < b ? -1 : (a > b ? 1 : 0); }

    /** Does a row (its dataset) pass the filters f = {terms, query, cats, status, state, source}? */
    function matches(d, f) {
        var deprecated = d.deprecated === '1';
        var search = deprecated
            ? f.query !== '' && f.query === (d.name || '').toLowerCase()
            : f.terms.every(function (t) { return (d.search || '').indexOf(t) !== -1; });
        if (!search) { return false; }
        if (f.cats.length && f.cats.indexOf(d.category || '') === -1) { return false; }
        var status = d.status || '';
        if (f.status === 'installed' && status === 'available') { return false; }
        if (f.status === 'available' && status !== 'available') { return false; }
        if (f.status === 'update' && status !== 'update') { return false; }
        if (f.status === 'current' && status === 'update') { return false; }
        if (f.state === 'enabled' && d.state !== 'enabled') { return false; }
        if (f.state === 'disabled' && d.state !== 'disabled') { return false; }
        if (f.state === 'conflict' && d.conflict !== '1') { return false; }
        if (f.source && f.source !== 'all' && d.source !== f.source) { return false; }
        return true;
    }

    /** Comparator over datasets. Rows without a value for the key sort last in both directions. */
    function comparator(order, dir) {
        var sign = dir === 'desc' ? -1 : 1;
        function key(d) {
            switch (order) {
                case 'updated': return d.updated || '';
                case 'added': return d.added || '';
                case 'author': return (d.author || '').toLowerCase();
                case 'category': return (d.category || '').toLowerCase();
                case 'status': return String(STATUS_RANK[d.status] !== undefined ? STATUS_RANK[d.status] : 9);
                default: return (d.title || d.name || '').toLowerCase();
            }
        }
        return function (a, b) {
            var ka = key(a);
            var kb = key(b);
            var c = (ka === '' || kb === '') ? (ka === '' ? 1 : 0) - (kb === '' ? 1 : 0) : sign * cmp(ka, kb);
            if (c === 0) { c = cmp((a.title || '').toLowerCase(), (b.title || '').toLowerCase()); }
            return c !== 0 ? c : cmp(a.name || '', b.name || '');
        };
    }

    function rows(list) {
        return Array.prototype.filter.call(list.children, function (el) { return el.classList.contains('modmenu-card'); });
    }

    function readFilters(toolbar) {
        function val(sel) { var el = toolbar.querySelector(sel); return el ? el.value : 'all'; }
        var search = toolbar.querySelector('#modmenu-search');
        var query = (search ? search.value : '').trim().toLowerCase();
        var cats = Array.prototype.filter.call(toolbar.querySelectorAll('.modmenu-chip[data-category]'), function (c) {
            return c.dataset.category !== '' && c.getAttribute('aria-pressed') === 'true';
        }).map(function (c) { return c.dataset.category; });
        var dir = toolbar.querySelector('#modmenu-dir');
        return {
            query: query, terms: query.split(/\s+/).filter(Boolean), cats: cats,
            status: val('#modmenu-status'), state: val('#modmenu-state'), source: val('#modmenu-source'),
            sort: val('#modmenu-sort'), dir: dir ? dir.dataset.dir : 'desc'
        };
    }

    function apply() {
        var toolbar = document.querySelector('.modmenu-toolbar');
        var list = document.querySelector('.modmenu-cards');
        if (!toolbar || !list) { return; }
        var f = readFilters(toolbar);
        var shown = 0;
        var total = 0;
        var selectable = 0;
        rows(list).forEach(function (row) {
            var match = matches(row.dataset, f);
            row.hidden = !match;
            if (match) { shown++; }
            if (row.dataset.deprecated !== '1' || match) { total++; }
            var box = row.querySelector('.modmenu-select');
            if (match && box && !box.hidden && !box.checked) { selectable++; }
        });
        var cmpFn = comparator(f.sort, f.dir);
        rows(list).sort(function (a, b) { return cmpFn(a.dataset, b.dataset); })
            .forEach(function (row) { list.appendChild(row); });

        var count = toolbar.querySelector('.modmenu-toolbar__count [data-format]');
        if (count) { count.textContent = count.dataset.format.replace('{shown}', shown).replace('{total}', total); }
        var empty = document.querySelector('.modmenu-empty');
        if (empty) { empty.hidden = shown !== 0; }
        var selectShown = toolbar.querySelector('.modmenu-select-shown');
        if (selectShown) { selectShown.hidden = selectable === 0; }
        var clear = toolbar.querySelector('.modmenu-clear-filters');
        if (clear) {
            clear.hidden = !(f.query || f.cats.length || f.status !== 'all' || f.state !== 'all' || (f.source && f.source !== 'all'));
        }
    }

    function setDir(btn, dir) {
        btn.dataset.dir = dir;
        var label = btn.dataset[dir] || dir;
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        var glyph = btn.querySelector('span');
        if (glyph) { glyph.textContent = dir === 'asc' ? '↑' : '↓'; }
    }

    // ── Bulk selection ──────────────────────────────────────────────────────

    function syncBulk() {
        var form = document.getElementById('modmenu-bulk');
        if (!form) { return; }
        var picked = document.querySelectorAll('.modmenu-select:checked').length;
        form.classList.add('is-enhanced');
        form.hidden = picked === 0;
        var count = form.querySelector('.modmenu-bulk__count');
        if (count) { count.textContent = count.dataset.format.replace('{n}', picked); }
        var clear = form.querySelector('.modmenu-bulk__clear');
        if (clear) { clear.hidden = picked === 0; }
        Array.prototype.forEach.call(document.querySelectorAll('.modmenu-select'), function (box) {
            var row = box.closest('.modmenu-card');
            if (row) { row.classList.toggle('is-selected', box.checked); }
        });
    }

    document.addEventListener('input', function (e) {
        if (e.target.closest && e.target.closest('.modmenu-toolbar')) { apply(); }
    });
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t.closest && t.closest('.modmenu-toolbar')) {
            if (t.id === 'modmenu-sort') {
                var opt = t.options[t.selectedIndex];
                var btn = document.getElementById('modmenu-dir');
                if (btn && opt && opt.dataset.dir) { setDir(btn, opt.dataset.dir); }
            }
            apply();
        }
        if (t.classList && t.classList.contains('modmenu-select')) { syncBulk(); apply(); }
    });
    document.addEventListener('click', function (e) {
        var t = e.target.closest ? e.target.closest('button') : null;
        if (!t) { return; }
        if (t.id === 'modmenu-dir') {
            setDir(t, t.dataset.dir === 'asc' ? 'desc' : 'asc');
            apply();
        } else if (t.classList.contains('modmenu-chip')) {
            var chips = t.parentNode.querySelectorAll('.modmenu-chip');
            if (t.dataset.category === '') {
                Array.prototype.forEach.call(chips, function (c) { c.setAttribute('aria-pressed', c === t ? 'true' : 'false'); });
            } else {
                t.setAttribute('aria-pressed', t.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
                var any = Array.prototype.some.call(chips, function (c) { return c.dataset.category !== '' && c.getAttribute('aria-pressed') === 'true'; });
                Array.prototype.forEach.call(chips, function (c) { if (c.dataset.category === '') { c.setAttribute('aria-pressed', any ? 'false' : 'true'); } });
            }
            apply();
        } else if (t.classList.contains('modmenu-clear-filters')) {
            var bar = t.closest('.modmenu-toolbar');
            var search = bar.querySelector('#modmenu-search');
            if (search) { search.value = ''; }
            Array.prototype.forEach.call(bar.querySelectorAll('.modmenu-toolbar__filter'), function (s) { s.value = 'all'; });
            Array.prototype.forEach.call(bar.querySelectorAll('.modmenu-chip'), function (c) { c.setAttribute('aria-pressed', c.dataset.category === '' ? 'true' : 'false'); });
            apply();
        } else if (t.classList.contains('modmenu-select-shown')) {
            Array.prototype.forEach.call(document.querySelectorAll('.modmenu-card:not([hidden]) .modmenu-select:not([hidden])'), function (box) { box.checked = true; });
            syncBulk();
            apply();
        } else if (t.classList.contains('modmenu-bulk__clear')) {
            Array.prototype.forEach.call(document.querySelectorAll('.modmenu-select:checked'), function (box) { box.checked = false; });
            syncBulk();
            apply();
        }
    });

    // ── Installed: catalog facts arrive after the page loads ───────────────

    var CATALOG_CACHE_KEY = 'modmenu:installedCatalog';
    var CATALOG_CACHE_TTL = 600000;

    function cachedCatalog(storage, fingerprint, now) {
        if (!storage) { return null; }
        try {
            var entry = JSON.parse(storage.getItem(CATALOG_CACHE_KEY));
            if (!entry || entry.fingerprint !== fingerprint || !Number.isFinite(entry.at)) { return null; }
            var age = now - entry.at;
            return age >= 0 && age < CATALOG_CACHE_TTL ? entry.data || null : null;
        } catch (err) {
            return null;
        }
    }

    function storeCatalog(storage, fingerprint, at, data) {
        if (!storage) { return; }
        try {
            storage.setItem(CATALOG_CACHE_KEY, JSON.stringify({ fingerprint: fingerprint, at: at, data: data }));
        } catch (err) { /* storage can be unavailable or full */ }
    }

    /** Apply {plugins: {Name: {update, updated, source}}} to the Installed rows; returns the source labels seen. */
    function applyCatalog(list, data) {
        var plugins = data && typeof data.plugins === 'object' && data.plugins ? data.plugins : {};
        var sources = {};
        var updates = 0;
        rows(list).forEach(function (row) {
            var info = Object.prototype.hasOwnProperty.call(plugins, row.dataset.name) ? plugins[row.dataset.name] : null;
            if (!info) { return; }
            if (typeof info.updated === 'string') { row.dataset.updated = info.updated; }
            if (typeof info.source === 'string' && info.source !== '') {
                row.dataset.source = info.source;
                sources[info.source] = true;
            }
            var box = row.querySelector('.modmenu-select');
            if (typeof info.update === 'string' && info.update !== '' && box) {
                row.dataset.status = 'update';
                box.hidden = false;
                var badge = row.querySelector('[data-update-badge]');
                if (badge) {
                    badge.textContent = badge.dataset.format.replace('{v}', info.update);
                    badge.hidden = false;
                }
                updates++;
            }
        });
        return { sources: Object.keys(sources).sort(), updates: updates };
    }

    function loadCatalog() {
        var list = document.querySelector('.modmenu-cards[data-catalog]');
        if (!list) { return; }
        var fingerprint = list.dataset.fingerprint;
        var storage = null;
        if (fingerprint) {
            try { storage = window.sessionStorage; } catch (err) { /* access can be blocked */ }
        }
        var cached = cachedCatalog(storage, fingerprint, Date.now());
        var catalog;
        if (cached) {
            catalog = Promise.resolve(cached);
        } else {
            if (typeof fetch !== 'function') { return; }
            catalog = fetch(list.dataset.catalog, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (data) { storeCatalog(storage, fingerprint, Date.now(), data); }
                    return data;
                });
        }
        catalog
            .then(function (data) {
                if (!data) { return; }
                var seen = applyCatalog(list, data);
                var all = document.querySelector('.modmenu-update-all');
                if (all && seen.updates > 0) {
                    var n = all.querySelector('.modmenu-update-all__n');
                    if (n) { n.textContent = '(' + seen.updates + ')'; }
                    all.hidden = false;
                }
                var field = document.querySelector('.modmenu-toolbar__field--source');
                var select = document.getElementById('modmenu-source');
                if (field && select && seen.sources.length >= 2) {
                    seen.sources.forEach(function (label) {
                        var o = document.createElement('option');
                        o.value = label;
                        o.textContent = label;
                        select.appendChild(o);
                    });
                    field.hidden = false;
                }
                apply();
            })
            .catch(function () { /* the page already works without these facts */ });
    }

    // ── Browse: Latest hero ─────────────────────────────────────────────────

    /** The largest of the measured screenshots ({url, w, h}) at least minWidth wide, or null. */
    function pickShot(dims, minWidth) {
        var best = null;
        dims.forEach(function (d) {
            if (d && d.w >= minWidth && (!best || d.w * d.h > best.w * best.h)) { best = d; }
        });
        return best;
    }

    function probe(url) {
        return new Promise(function (resolve) {
            var img = new Image();
            var timer = setTimeout(function () { img.src = ''; resolve(null); }, 8000);
            img.onload = function () { clearTimeout(timer); resolve({ url: url, w: img.naturalWidth, h: img.naturalHeight }); };
            img.onerror = function () { clearTimeout(timer); resolve(null); };
            img.src = url;
        });
    }

    function initHero(hero) {
        var track = hero.querySelector('.modmenu-hero__track');
        var slides = Array.prototype.slice.call(track.querySelectorAll('.modmenu-hero__slide'));
        var minWidth = parseInt(hero.dataset.minWidth, 10) || 0;
        var max = parseInt(hero.dataset.max, 10) || 6;
        Promise.all(slides.map(function (slide) {
            var shots;
            try { shots = JSON.parse(slide.dataset.shots || '[]'); } catch (err) { shots = []; }
            shots = Array.isArray(shots) ? shots.filter(function (s) { return typeof s === 'string'; }) : [];
            return Promise.all(shots.map(probe)).then(function (dims) { return pickShot(dims, minWidth); });
        })).then(function (best) {
            var kept = [];
            slides.forEach(function (slide, i) {
                if (best[i] && kept.length < max) {
                    var img = slide.querySelector('.modmenu-hero__shot img');
                    img.width = best[i].w;
                    img.height = best[i].h;
                    img.src = best[i].url;
                    if (Math.abs(best[i].w / best[i].h - 1.6) < 0.08) { img.classList.add('is-fill'); }
                    kept.push(slide);
                } else {
                    slide.parentNode.removeChild(slide);
                }
            });
            if (kept.length) { runHero(hero, track, kept); }
        });
    }

    function runHero(hero, track, slides) {
        var n = slides.length;
        var index = 0;
        var paused = false;
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var dots = hero.querySelector('.modmenu-hero__dots');
        var pause = hero.querySelector('.modmenu-hero__pause');

        if (n > 1) {
            // A copy of slide 1 after the last lets the loop slide forward, then snap back unseen.
            var clone = slides[0].cloneNode(true);
            clone.setAttribute('aria-hidden', 'true');
            clone.setAttribute('inert', '');
            track.appendChild(clone);
            slides.forEach(function (slide, i) {
                var dot = document.createElement('button');
                dot.type = 'button';
                dot.className = 'modmenu-hero__dot';
                dot.setAttribute('aria-label', (slide.querySelector('.modmenu-hero__title') || {}).textContent || String(i + 1));
                dot.addEventListener('click', function () { go(i); });
                dots.appendChild(dot);
            });
        } else if (pause) {
            pause.hidden = true;
        }
        slides.forEach(function (slide, i) { slide.setAttribute('aria-label', (i + 1) + ' / ' + n); });

        function mark() {
            Array.prototype.forEach.call(dots.children, function (dot, i) { dot.setAttribute('aria-current', i === index ? 'true' : 'false'); });
            slides.forEach(function (slide, i) { if (i === index) { slide.removeAttribute('inert'); } else { slide.setAttribute('inert', ''); } });
        }
        function go(next) {
            track.classList.remove('is-snapping');
            track.style.transform = 'translateX(' + (-100 * next) + '%)';
            index = next % n;
            mark();
            if (next === n) {
                track.addEventListener('transitionend', function snap() {
                    track.removeEventListener('transitionend', snap);
                    track.classList.add('is-snapping');
                    track.style.transform = 'translateX(0)';
                    void track.offsetWidth;
                    track.classList.remove('is-snapping');
                });
            }
        }
        if (pause) {
            pause.addEventListener('click', function () {
                paused = !paused;
                pause.setAttribute('aria-pressed', paused ? 'true' : 'false');
                pause.textContent = paused ? pause.dataset.play : pause.dataset.pause;
            });
        }
        mark();
        hero.hidden = false;
        if (n > 1 && !reduce) {
            setInterval(function () {
                if (paused || document.hidden || hero.matches(':hover') || hero.matches(':focus-within')) { return; }
                go(index + 1);
            }, 6000);
        } else if (reduce && pause) {
            pause.hidden = true;
        }
    }

    function init() {
        var toolbar = document.querySelector('.modmenu-toolbar');
        if (toolbar) {
            toolbar.hidden = false;
            apply();
        }
        syncBulk();
        loadCatalog();
        var hero = document.querySelector('.modmenu-hero');
        if (hero && typeof Promise === 'function') { initHero(hero); }
    }

    api.matches = matches;
    api.comparator = comparator;
    api.pickShot = pickShot;
    api.applyCatalog = applyCatalog;
    api.cachedCatalog = cachedCatalog;
    api.storeCatalog = storeCatalog;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
