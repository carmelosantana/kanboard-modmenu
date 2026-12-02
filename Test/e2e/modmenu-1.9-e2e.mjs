// Live E2E of ModMenu 1.9 (flat rows, filters, sort direction, bulk update/install, Latest hero)
// on a throwaway stack. Not shipped (Test/ is left out of the release zip).
//
//   PLAYWRIGHT=<path to playwright> BASE=http://localhost:8087 SHOTS=<dir> node Test/e2e/modmenu-1.9-e2e.mjs
//
// The stack: kanboard/kanboard with an empty tmpfs plugins dir, ModMenu and Harbor mounted :ro, admin/admin,
// admin's theme set to "auto" (so colorScheme picks light or dark), the public directory as the only source,
// and HelloHarmozi + BulkProjectDelete copied in at version 1.0.0 so both have a real update.
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const BASE = process.env.BASE || 'http://localhost:8087';
const SHOTS = process.env.SHOTS || new URL('./shots/', import.meta.url).pathname;
mkdirSync(SHOTS, { recursive: true });
const MM = {
  show: `${BASE}/?controller=ModMenuController&action=show&plugin=ModMenu`,
  dir: `${BASE}/?controller=ModMenuController&action=directory&plugin=ModMenu`,
};

let failures = 0;
const errors = [];
function step(name, ok, detail = '') {
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  — ' + detail : ''}`);
  if (!ok) failures++;
}

const browser = await chromium.launch({ headless: true });

async function session(viewport, colorScheme) {
  const ctx = await browser.newContext({ viewport, colorScheme });
  const page = await ctx.newPage();
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push(m.text()); });
  page.on('pageerror', (e) => errors.push('pageerror: ' + String(e)));
  page.on('response', (r) => { if (r.status() >= 400 && /plugins\/ModMenu\/|installedCatalog/.test(r.url())) errors.push(`${r.status()} ${r.url()}`); });
  await page.goto(`${BASE}/login`);
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', 'admin');
  await Promise.all([page.waitForNavigation(), page.click('form button[type="submit"]')]);
  return page;
}

async function shot(page, name) {
  const png = `${SHOTS}/${name}.png`;
  await page.screenshot({ path: png, fullPage: false });
  execFileSync('convert', [png, '-strip', '-quality', '80', `${SHOTS}/${name}.webp`]);
  execFileSync('rm', ['-f', png]);
}

const visibleNames = (page) => page.$$eval('.modmenu-cards > .modmenu-card:not([hidden])', (rows) => rows.map((r) => r.dataset.name));

try {
  // ── Installed: flat rows, catalog after load, filters, bulk update ───────
  const page = await session({ width: 1280, height: 800 }, 'dark');
  await page.goto(MM.show);
  const rowBorder = await page.$eval('.modmenu-cards > .modmenu-card', (r) => getComputedStyle(r).borderLeftWidth + ' ' + getComputedStyle(r).borderRightWidth);
  step('Installed rows have no card border of their own', rowBorder === '0px 0px', rowBorder);
  await page.waitForSelector('.modmenu-update-all:not([hidden])', { timeout: 20000 });
  const updatable = await page.$$eval('.modmenu-select:not([hidden])', (b) => b.map((x) => x.value).sort());
  step('catalog marks exactly the two outdated plugins', JSON.stringify(updatable) === '["BulkProjectDelete","HelloHarmozi"]', updatable.join(','));
  step('Update all shows the count', (await page.textContent('.modmenu-update-all')).includes('(2)'));
  await page.selectOption('#modmenu-status', 'update');
  step('status filter "Update available"', JSON.stringify((await visibleNames(page)).sort()) === '["BulkProjectDelete","HelloHarmozi"]');
  await page.selectOption('#modmenu-status', 'all');
  await page.click('#modmenu-dir');
  const desc = await visibleNames(page);
  step('name sort reverses with the direction toggle', desc[0] === 'ModMenu' && desc[desc.length - 1] === 'BulkProjectDelete', desc.join(','));
  await page.click('#modmenu-dir');
  step('bulk bar hidden with nothing ticked', await page.$eval('#modmenu-bulk', (f) => f.hidden));
  await page.check('.modmenu-select[value="HelloHarmozi"]');
  step('bulk bar shows "1 selected"', (await page.textContent('.modmenu-bulk__count')).trim() === '1 selected');
  await shot(page, 'installed-desktop-dark-selected');
  await Promise.all([page.waitForNavigation(), page.click('.modmenu-bulk__go')]);
  const flash = (await page.textContent('.alert, #main .alert-success, .alert-error').catch(() => '')) || '';
  step('bulk update reports what it did', /Updated 1: HelloHarmozi\./.test(flash), flash.trim().slice(0, 120));
  const version = execFileSync('docker', ['exec', 'kb-e2e-modmenu', 'sh', '-c', 'grep -o \'"version": *"[^"]*"\' /var/www/app/plugins/HelloHarmozi/plugin.json']).toString().trim();
  step('HelloHarmozi is now the directory version', /1\.0\.1/.test(version), version);
  await page.goto(MM.show);
  await page.waitForSelector('.modmenu-update-all:not([hidden])', { timeout: 20000 });
  step('one update left after the bulk run', (await page.$$eval('.modmenu-select:not([hidden])', (b) => b.map((x) => x.value))).join() === 'BulkProjectDelete');

  // ── Browse: hero, chips, filters, bulk install ──────────────────────────
  await page.goto(MM.dir);
  await page.waitForSelector('.modmenu-hero:not([hidden])', { timeout: 30000 });
  const slides = await page.$$eval('.modmenu-hero__slide:not([aria-hidden])', (s) => s.length);
  step('hero shows between 1 and 6 slides', slides >= 1 && slides <= 6, `${slides}`);
  const heights = new Set();
  const upscaled = [];
  for (let i = 0; i < slides; i++) {
    await page.click(`.modmenu-hero__dot >> nth=${i}`);
    await page.waitForTimeout(1000);
    heights.add(await page.$eval('.modmenu-hero', (h) => Math.round(h.getBoundingClientRect().height)));
    const r = await page.$$eval('.modmenu-hero__slide:not([aria-hidden]) img', (imgs, i) => ({ w: imgs[i].getBoundingClientRect().width * devicePixelRatio, nw: imgs[i].naturalWidth, src: imgs[i].src }), i);
    if (r.w > r.nw + 1) upscaled.push(`${r.src} ${Math.round(r.w)}>${r.nw}`);
    if (r.nw < 960) upscaled.push(`${r.src} natural ${r.nw}`);
  }
  step('hero height is the same on every slide', heights.size === 1, [...heights].join(','));
  step('no hero image is upscaled or under 960px', upscaled.length === 0, upscaled.join('; '));
  const transition = await page.$eval('.modmenu-hero__track', (t) => getComputedStyle(t).transitionTimingFunction + ' ' + getComputedStyle(t).transitionDuration);
  step('hero slides with an eased transform', /cubic-bezier/.test(transition) && /0\.9s/.test(transition), transition);
  await shot(page, 'browse-desktop-dark-hero');

  const total = (await visibleNames(page)).length;
  await page.click('.modmenu-chip[data-category="AI"]');
  const ai = await page.$$eval('.modmenu-cards > .modmenu-card:not([hidden])', (r) => r.map((x) => x.dataset.category));
  step('AI chip filters to AI plugins', ai.length > 0 && ai.every((c) => c === 'AI'), `${ai.length} of ${total}`);
  await page.click('.modmenu-clear-filters');
  step('Clear filters restores the list', (await visibleNames(page)).length === total);
  await page.selectOption('#modmenu-status', 'available');
  const avail = await page.$$eval('.modmenu-cards > .modmenu-card:not([hidden])', (r) => r.map((x) => x.dataset.status));
  step('"Not installed" shows only available plugins', avail.length > 0 && avail.every((s) => s === 'available'));
  await page.selectOption('#modmenu-status', 'all');
  await page.selectOption('#modmenu-sort', 'name');
  const asc = await page.$$eval('.modmenu-cards > .modmenu-card:not([hidden])', (r) => r.map((x) => x.dataset.title.toLowerCase()));
  step('name sort is A→Z by default', asc.join('|') === [...asc].sort().join('|'));

  // Bulk install two plugins with no requirements, plus the remaining update.
  const picks = ['Presence', 'Kensho'];
  for (const p of picks) await page.check(`.modmenu-select[value="${p}"]`);
  await page.check('.modmenu-select[value="BulkProjectDelete"]');
  step('bulk bar shows "3 selected"', (await page.textContent('.modmenu-bulk__count')).trim() === '3 selected');
  await shot(page, 'browse-desktop-dark-selected');
  await Promise.all([page.waitForNavigation({ timeout: 120000 }), page.click('.modmenu-bulk__go')]);
  const flash2 = (await page.textContent('.alert').catch(() => '')) || '';
  step('bulk install + update reports both', /Installed 2: (Presence, Kensho|Kensho, Presence)\./.test(flash2) && /Updated 1: BulkProjectDelete\./.test(flash2), flash2.trim().slice(0, 160));
  const installed = execFileSync('docker', ['exec', 'kb-e2e-modmenu', 'ls', '/var/www/app/plugins']).toString();
  step('both plugins are on disk', picks.every((p) => installed.includes(p)));
  await page.close();

  // ── Matrix: desktop and phone, light and dark ───────────────────────────
  for (const [vp, viewport] of [['desktop', { width: 1280, height: 800 }], ['phone', { width: 375, height: 812 }]]) {
    for (const scheme of ['light', 'dark']) {
      const p = await session(viewport, scheme);
      for (const [tab, url] of [['installed', MM.show], ['browse', MM.dir]]) {
        await p.goto(url);
        if (tab === 'browse') await p.waitForSelector('.modmenu-hero:not([hidden])', { timeout: 30000 });
        else await p.waitForTimeout(1500);
        const overflow = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth);
        step(`${tab} ${vp} ${scheme}: no horizontal overflow`, overflow <= 0, `${overflow}px`);
        await shot(p, `${tab}-${vp}-${scheme}`);
      }
      await p.close();
    }
  }
} catch (e) {
  step('run', false, String(e));
} finally {
  await browser.close();
}

step('no console or asset errors', errors.length === 0, errors.slice(0, 5).join(' | '));
console.log(failures === 0 ? 'ALL PASS' : `${failures} FAILED`);
process.exit(failures === 0 ? 0 : 1);
