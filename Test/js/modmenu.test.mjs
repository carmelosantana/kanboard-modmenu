import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(new URL('../../Assets/js/modmenu.js', import.meta.url), 'utf8');
const fixture = JSON.parse(readFileSync(new URL('../fixtures/sort-parity.json', import.meta.url), 'utf8'));

function load({ list = null, getStorage = () => null, fetchCatalog } = {}) {
  const document = {
    readyState: 'complete',
    querySelector: (selector) => selector === '.modmenu-cards[data-catalog]' ? list : null,
    querySelectorAll: () => [],
    getElementById: () => null,
    addEventListener() {},
  };
  const exports = {};
  const window = { get sessionStorage() { return getStorage(); } };
  new Function('document', 'exports', 'window', 'fetch', src)(document, exports, window, fetchCatalog);
  return exports;
}

const mm = load();
const filters = (over = {}) => ({ query: '', terms: [], cats: [], status: 'all', state: 'all', source: 'all', ...over });
const row = (over = {}) => ({ name: 'Harbor', title: 'Harbor', search: 'harbor theme', category: 'Appearance', status: 'available', state: '', conflict: '0', source: 'acme/dir', ...over });

test('deprecated plugins match only their exact folder name, case-insensitively', () => {
  const dep = row({ name: 'ShadcnTheme', search: 'shadcn theme shadcntheme', deprecated: '1' });
  assert.equal(mm.matches(dep, filters()), false);
  assert.equal(mm.matches(dep, filters({ query: 'shadcntheme', terms: ['shadcntheme'] })), true);
  assert.equal(mm.matches(dep, filters({ query: 'shadcn', terms: ['shadcn'] })), false);
  assert.equal(mm.matches(row(), filters({ query: 'har', terms: ['har'] })), true);
});

test('every search term has to match', () => {
  assert.equal(mm.matches(row(), filters({ terms: ['harbor', 'theme'] })), true);
  assert.equal(mm.matches(row(), filters({ terms: ['harbor', 'chat'] })), false);
});

test('categories are an any-of filter', () => {
  assert.equal(mm.matches(row(), filters({ cats: ['Fun', 'Appearance'] })), true);
  assert.equal(mm.matches(row(), filters({ cats: ['Fun'] })), false);
});

test('status filter: installed, not installed, update available, up to date', () => {
  const cases = { available: row(), installed: row({ status: 'installed' }), update: row({ status: 'update' }), disabled: row({ status: 'disabled' }) };
  const pass = (status) => Object.keys(cases).filter((k) => mm.matches(cases[k], filters({ status })));
  assert.deepEqual(pass('installed'), ['installed', 'update', 'disabled']);
  assert.deepEqual(pass('available'), ['available']);
  assert.deepEqual(pass('update'), ['update']);
  assert.deepEqual(pass('current'), ['available', 'installed', 'disabled']);
});

test('state filter: enabled, disabled, conflict', () => {
  assert.equal(mm.matches(row({ state: 'enabled' }), filters({ state: 'enabled' })), true);
  assert.equal(mm.matches(row({ state: 'disabled' }), filters({ state: 'enabled' })), false);
  assert.equal(mm.matches(row({ state: 'disabled' }), filters({ state: 'disabled' })), true);
  assert.equal(mm.matches(row({ conflict: '1' }), filters({ state: 'conflict' })), true);
  assert.equal(mm.matches(row(), filters({ state: 'conflict' })), false);
});

test('source filter', () => {
  assert.equal(mm.matches(row(), filters({ source: 'acme/dir' })), true);
  assert.equal(mm.matches(row(), filters({ source: 'other' })), false);
});

const datasets = fixture.plugins.map((p) => ({ name: p.name, title: p.title, author: p.author, added: p.added, updated: p.last_updated }));
const order = (sort, dir) => [...datasets].sort(mm.comparator(sort, dir)).map((d) => d.name);

for (const [sort, dir] of [['updated', 'desc'], ['added', 'asc'], ['author', 'asc']]) {
  test(`JS ${sort} order matches the PHP default order (sort-parity fixture)`, () => {
    assert.deepEqual(order(sort, dir), fixture.expected[sort]);
  });
}

test('reversing a sort keeps undated rows last', () => {
  assert.deepEqual(order('updated', 'asc'), ['Charlie', 'Alpha', 'Bravo', 'Echo', 'Delta']);
  assert.deepEqual(order('added', 'desc'), ['Alpha', 'Echo', 'Bravo', 'Delta', 'Charlie']);
});

test('name sort uses the title case-insensitively, both ways', () => {
  assert.deepEqual(order('name', 'asc'), ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo']);
  assert.deepEqual(order('name', 'desc'), ['Echo', 'Delta', 'Charlie', 'Bravo', 'Alpha']);
});

test('status sort puts updates first, then installed, available, disabled', () => {
  const ds = ['disabled', 'available', 'update', 'installed'].map((status, i) => ({ name: `P${i}`, title: `P${i}`, status }));
  assert.deepEqual(ds.sort(mm.comparator('status', 'asc')).map((d) => d.status), ['update', 'installed', 'available', 'disabled']);
});

test('the hero keeps the largest screenshot that is wide enough, never a small one', () => {
  const dims = [{ url: 'a', w: 1280, h: 800 }, { url: 'b', w: 1280, h: 262 }, null, { url: 'c', w: 604, h: 280 }];
  assert.equal(mm.pickShot(dims, 960).url, 'a');
  assert.equal(mm.pickShot([{ url: 'c', w: 604, h: 280 }], 960), null);
  assert.equal(mm.pickShot([], 960), null);
});

test('applyCatalog marks updates, dates and sources on Installed rows', () => {
  const el = (attrs = {}) => ({ hidden: true, dataset: { ...attrs }, textContent: '' });
  function installedRow(name, withBox) {
    const box = withBox ? el() : null;
    const badge = withBox ? el({ format: 'Update to {v}' }) : null;
    return {
      dataset: { name, status: 'installed', updated: '', source: '' },
      classList: { contains: (c) => c === 'modmenu-card' },
      querySelector: (sel) => (sel === '.modmenu-select' ? box : sel === '[data-update-badge]' ? badge : null),
      box, badge,
    };
  }
  const a = installedRow('Alpha', true);
  const b = installedRow('Beta', true);
  const self = installedRow('ModMenu', false);
  const list = { children: [a, b, self] };
  const seen = mm.applyCatalog(list, { plugins: {
    Alpha: { update: '1.1.0', updated: '2026-11-30', source: 'acme/dir' },
    Beta: { update: null, updated: '2026-10-01', source: 'b.example.com' },
    ModMenu: { update: '9.9.9', updated: '2026-12-01', source: 'acme/dir' },
    constructor: { update: '6.6.6' },
  } });
  assert.equal(a.dataset.status, 'update');
  assert.equal(a.box.hidden, false);
  assert.equal(a.badge.textContent, 'Update to 1.1.0');
  assert.equal(b.dataset.status, 'installed');
  assert.equal(b.box.hidden, true);
  assert.equal(b.dataset.updated, '2026-10-01');
  assert.equal(self.dataset.status, 'installed', 'no checkbox, no update mark');
  assert.deepEqual(seen, { sources: ['acme/dir', 'b.example.com'], updates: 1 });
  assert.deepEqual(mm.applyCatalog(list, null), { sources: [], updates: 0 });
});

const catalogKey = 'modmenu:installedCatalog';
const catalog = { plugins: { Alpha: { update: '1.1.0', updated: '2026-11-30', source: 'acme/dir' } } };

function memoryStorage() {
  const entries = new Map();
  return {
    getItem: (key) => entries.get(key) ?? null,
    setItem: (key, value) => entries.set(key, value),
  };
}

test('cachedCatalog only returns matching entries younger than ten minutes', () => {
  const storage = memoryStorage();
  const at = 1000;
  assert.equal(mm.cachedCatalog(storage, 'installed', at), null);
  storage.setItem(catalogKey, JSON.stringify({ fingerprint: 'installed', at, data: catalog }));
  assert.deepEqual(mm.cachedCatalog(storage, 'installed', at), catalog);
  assert.deepEqual(mm.cachedCatalog(storage, 'installed', at + 599_999), catalog);
  assert.equal(mm.cachedCatalog(storage, 'installed', at + 600_000), null);
  assert.equal(mm.cachedCatalog(storage, 'installed', at + 600_001), null);
  assert.equal(mm.cachedCatalog(storage, 'changed', at), null);
  storage.setItem(catalogKey, '{');
  assert.equal(mm.cachedCatalog(storage, 'installed', at), null);
});

test('storeCatalog writes the fingerprint, timestamp and catalog to session storage', () => {
  const storage = memoryStorage();
  mm.storeCatalog(storage, 'installed', 1000, catalog);
  assert.deepEqual(JSON.parse(storage.getItem(catalogKey)), { fingerprint: 'installed', at: 1000, data: catalog });
});

test('catalog helpers treat storage errors as an empty cache', () => {
  const blocked = () => { throw new Error('Storage unavailable'); };
  const storage = { getItem: blocked, setItem: blocked };
  assert.equal(mm.cachedCatalog(storage, 'installed', 1000), null);
  assert.doesNotThrow(() => mm.storeCatalog(storage, 'installed', 1000, catalog));
});

test('Installed revisits apply cached data and fetch again after a fingerprint change', async () => {
  const storage = memoryStorage();
  const requests = [];
  const fetchCatalog = async (url) => {
    requests.push(url);
    return { ok: true, json: async () => catalog };
  };
  async function visit(fingerprint, getStorage = () => storage) {
    const alpha = {
      dataset: { name: 'Alpha' },
      classList: { contains: (name) => name === 'modmenu-card' },
      querySelector: () => null,
    };
    const list = { dataset: { catalog: '/installed-catalog', fingerprint }, children: [alpha] };
    load({ list, getStorage, fetchCatalog });
    await new Promise(setImmediate);
    assert.equal(alpha.dataset.source, 'acme/dir');
  }

  await visit('installed');
  await visit('installed');
  assert.deepEqual(requests, ['/installed-catalog']);
  await visit('changed');
  await visit('changed', () => { throw new Error('Storage unavailable'); });
  assert.deepEqual(requests, ['/installed-catalog', '/installed-catalog', '/installed-catalog']);
});
