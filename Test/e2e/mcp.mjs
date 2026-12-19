// Live check of ModMenu's MCP tools and the approval page, over real MCP and a real browser.
// Not shipped (Test/ is left out of the release zip).
//
//   PLAYWRIGHT=<path to playwright> MCP_SERVER=<McpServer 0.7.0 checkout> PORT=18207 [HARBOR=<Harbor checkout>] \
//     [SHOTS=<dir>] [KB_IMAGE=kanboard/kanboard:latest] node Test/e2e/mcp.mjs
//
// It starts its own container on 127.0.0.1:PORT and removes it afterwards. The checkouts are mounted read-only
// under /src and copied into a tmpfs plugins folder, so ModMenu can replace real folders. Plugins come from the
// public directory, so the run needs the network.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const port = Number(process.env.PORT || 18207);
const name = `kb-e2e-modmenu-mcp-${port}`;
const base = `http://127.0.0.1:${port}`;
const modmenu = fileURLToPath(new URL('../../', import.meta.url));
const { MCP_SERVER: mcpServer, HARBOR: harbor, SHOTS: shots, KB_IMAGE: image = 'kanboard/kanboard:latest' } = process.env;
assert.ok(mcpServer, 'Set MCP_SERVER to a McpServer 0.7.0 checkout.');

const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
const sh = (script) => docker('exec', '-u', 'nginx', name, 'sh', '-ec', script);
const php = (code) => docker('exec', '-u', 'nginx', name, 'php', '-r', `require "/var/www/app/app/common.php"; ${code}`);
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const pass = (text) => console.log('PASS ' + text);
const P = '/var/www/app/plugins';
const copyIn = (plugin) => sh(`rm -rf ${P}/${plugin} && mkdir ${P}/${plugin} && cd /src/${plugin} && tar cf - --exclude=.git --exclude=Test . | tar xf - -C ${P}/${plugin}`);
const setVersion = (plugin, version) => sh(`sed -i 's/"version": "[^"]*"/"version": "${version}"/' ${P}/${plugin}/plugin.json ${P}/${plugin}/mcp-tools.json 2>/dev/null || true
  sed -i "/function getPluginVersion/,/}/s/return '[^']*'/return '${version}'/" ${P}/${plugin}/Plugin.php`);
const folders = () => sh(`cd ${P} && for d in */; do printf '%s ' "$d"; (cd "$d" && find . -type f | sort | xargs sha256sum | sha256sum); done`);
const stored = (id) => JSON.parse(php(`echo $container["configModel"]->getOption("modmenu_request_${id}");`));

async function until(what, check, seconds = 60) {
  for (let i = 0; i < seconds * 2; i++) {
    if (await Promise.resolve().then(check).catch(() => false)) return;
    await sleep(500);
  }
  throw new Error('Timed out: ' + what);
}

let rpcId = 0;
async function rpc(path, token, method, params = {}) {
  const response = await fetch(base + path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: 'Bearer ' + token },
    body: JSON.stringify({ jsonrpc: '2.0', id: ++rpcId, method, params }),
  });
  const text = await response.text();
  let body = null;
  try { body = JSON.parse(text); } catch { /* a plain-text refusal */ }
  return { status: response.status, body, text };
}
const tools = async (path, token) => (await rpc(path, token, 'tools/list')).body.result.tools;

let browser;
try {
  // ── Stack ────────────────────────────────────────────────────────────────
  const mounts = [['ModMenu', modmenu], ['McpServer', mcpServer], ...(harbor ? [['Harbor', harbor]] : [])];
  docker('run', '--pull=never', '-d', '--name', name, '--network', 'bridge', '-p', `127.0.0.1:${port}:80`,
    '--tmpfs', '/var/www/app/data:mode=0777', '--tmpfs', `${P}:mode=0777`,
    ...mounts.flatMap(([plugin, path]) => ['-v', `${path}:/src/${plugin}:ro`]), image);
  await until('Kanboard', async () => (await fetch(base + '/login')).status === 200);
  for (const [plugin] of mounts) copyIn(plugin);
  // A real directory plugin at an older version, so the directory has an update for it.
  sh(`mkdir ${P}/HelloHarmozi && printf '%s' '{"name":"HelloHarmozi","version":"1.0.0"}' > ${P}/HelloHarmozi/plugin.json
    printf '%s' '<?php namespace Kanboard\\Plugin\\HelloHarmozi; class Plugin extends \\Kanboard\\Core\\Plugin\\Base { public function initialize() {} public function getPluginVersion() { return "1.0.0"; } }' > ${P}/HelloHarmozi/Plugin.php`);
  await until('MCP health', async () => (await (await fetch(base + '/mcp/health')).json()).status === 'ok');
  const tokens = JSON.parse(php(`
    $loader = new Kanboard\\Core\\Plugin\\Loader($container); $loader->scan();
    $container["db"]->table("users")->eq("id", 1)->update(["theme" => "auto"]);
    $plain = $container["userModel"]->create(["username" => "plain", "password" => "plain123", "role" => "app-manager"]);
    $store = new Kanboard\\Plugin\\McpServer\\Auth\\TokenStore($container["db"]);
    echo json_encode(["write" => "admin:".$store->issue(1, "write", "write", null)["token"],
      "read" => "admin:".$store->issue(1, "read", "read", null)["token"],
      "plain" => "plain:".$store->issue($plain, "plain", "write", null)["token"]]);`));
  pass('stack up: ' + sh(`php -r 'require "/var/www/app/app/version.php"; echo "Kanboard ", defined("APP_VERSION") ? APP_VERSION : "?", ", PHP ", PHP_VERSION;' 2>/dev/null || php -v | head -1`).trim());

  // ── Who sees what ────────────────────────────────────────────────────────
  const listed = (await tools('/mcp/admin', tokens.write)).filter((t) => t.name.startsWith('modmenu_'));
  assert.deepEqual(listed.map((t) => t.name).sort(), ['modmenu_plugins', 'modmenu_request']);
  // McpServer 0.7.0 publishes a tool's title as the title annotation.
  assert.deepEqual(listed.map((t) => t.annotations.title).sort(), ['ModMenu change request', 'ModMenu plugins']);
  for (const tool of listed) {
    const size = JSON.stringify(tool.inputSchema).length;
    assert.ok(size < 5000, `${tool.name} schema is ${size} bytes`);
  }
  pass('tools/list on /mcp/admin: ' + listed.map((t) => `${t.name} (${t.inputSchema.properties.action.enum.join(', ')}; ${JSON.stringify(t.inputSchema).length} B)`).join(', '));
  for (const [path, token, who] of [['/mcp', tokens.write, 'full profile'], ['/mcp/admin', tokens.read, 'read-only token']]) {
    assert.ok(!(await tools(path, token)).some((t) => t.name.startsWith('modmenu_')), who);
    const refused = await rpc(path, token, 'tools/call', { name: 'modmenu_plugins', arguments: { action: 'installed' } });
    assert.ok(refused.body.error || refused.body.result.isError, who);
    pass(`${who}: no ModMenu tool listed, call refused (${(refused.body.error?.message ?? refused.body.result.content[0].text).slice(0, 80)})`);
  }
  const denied = await rpc('/mcp/admin', tokens.plain, 'tools/call', { name: 'modmenu_plugins', arguments: { action: 'installed' } });
  assert.equal(denied.status, 403);
  pass(`app manager: HTTP ${denied.status} ${denied.text.trim()}`);

  const call = async (tool, args) => {
    const { body } = await rpc('/mcp/admin', tokens.write, 'tools/call', { name: tool, arguments: args });
    if (body.error) return { refused: body.error.message };
    const text = body.result.content[0].text;
    return body.result.isError ? { refused: text } : JSON.parse(text);
  };

  // ── Reads ────────────────────────────────────────────────────────────────
  const installed = await call('modmenu_plugins', { action: 'installed' });
  assert.ok(installed.plugins.some((p) => p.name === 'HelloHarmozi' && p.version === '1.0.0' && p.status === 'active'));
  const updates = await call('modmenu_plugins', { action: 'directory', status: 'update' });
  assert.ok(updates.plugins.some((p) => p.name === 'HelloHarmozi' && p.installed_version === '1.0.0'));
  const found = await call('modmenu_plugins', { action: 'directory', query: 'bulkproject', limit: 1 });
  assert.equal(found.plugins[0].name, 'BulkProjectDelete');
  for (const args of [{ action: 'directory', status: 'nope' }, { action: 'directory', limit: 101 }, { action: 'preview', names: Array(21).fill('A') }]) {
    assert.ok((await call('modmenu_plugins', args)).refused, JSON.stringify(args));
  }
  pass(`installed (${installed.total}), directory (${updates.total} update(s)), bad status, limit and 21 names refused`);

  const names = ['HelloHarmozi', 'BulkProjectDelete'];
  const request = async (wanted) => {
    const preview = await call('modmenu_plugins', { action: 'preview', names: wanted });
    assert.equal(preview.ready, true, JSON.stringify(preview));
    const created = await call('modmenu_request', { action: 'create', names: wanted, plan_digest: preview.plan_digest });
    assert.equal(created.state, 'pending', JSON.stringify(created));
    return { preview, id: created.request_id, url: new URL(created.approve_url, base).href };
  };
  const before = folders();
  const stale = await call('modmenu_request', { action: 'create', names, plan_digest: 'f'.repeat(64) });
  assert.match(stale.refused, /Preview it again/);
  const main = await request(names);
  assert.ok(!JSON.stringify(main.preview).includes('.zip'));
  assert.equal(folders(), before);
  pass(`preview and create: ${main.preview.plan.map((r) => `${r.action} ${r.plugin} ${r.from ?? ''}>${r.to}`).join(', ')}; stale digest refused; folders unchanged`);

  // ── Browser ──────────────────────────────────────────────────────────────
  browser = await chromium.launch();
  const errors = [];
  const page = await browser.newPage();
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error' && /ModMenu/i.test(m.text() + m.location().url)) errors.push(m.text()); });
  page.on('response', (r) => { if (r.status() >= 400 && /ModMenu/.test(r.url())) errors.push(`${r.status()} ${r.url()}`); });
  await page.goto(base + '/login');
  await page.fill('[name=username]', 'admin');
  await page.fill('[name=password]', 'admin');
  await Promise.all([page.waitForNavigation(), page.click('form button[type=submit]')]);
  if (shots) mkdirSync(shots, { recursive: true });
  const matrix = async (screen) => {
    for (const [width, height] of [[1280, 800], [375, 812]]) {
      for (const colorScheme of ['light', 'dark']) {
        await page.setViewportSize({ width, height });
        await page.emulateMedia({ colorScheme });
        await page.waitForTimeout(500); // Let colour transitions end before the shot.
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${screen} overflows at ${width}`);
        if (shots) {
          const input = await page.screenshot({ fullPage: screen !== 'installed' });
          execFileSync('convert', ['png:-', '-strip', '-quality', '80', `${shots}/${harbor ? 'harbor-' : ''}${screen}-${width}-${colorScheme}.webp`], { input });
        }
      }
    }
    await page.setViewportSize({ width: 1280, height: 800 });
  };
  const installedPage = `${base}/?controller=ModMenuController&action=show&plugin=ModMenu`;
  await page.goto(installedPage);
  await page.getByText('1 change request is waiting for approval.').waitFor();
  await matrix('installed');
  await page.getByRole('link', { name: 'Review' }).click();
  await page.getByRole('button', { name: 'Approve and run' }).waitFor();
  assert.equal(new URL(page.url()).searchParams.get('request_id'), main.id);
  await matrix('request');

  const approve = () => Promise.all([page.waitForNavigation({ timeout: 120000 }), page.getByRole('button', { name: 'Approve and run' }).click()]);
  const oldForm = await page.evaluate(() => Object.fromEntries(new FormData(document.querySelector('form[action*="approve"]'))));
  await approve();
  await page.getByText('Finished').waitFor();
  await matrix('done');
  const done = (await call('modmenu_plugins', { action: 'requests', request_id: main.id })).requests[0];
  assert.equal(done.state, 'done');
  assert.deepEqual(done.results.map((r) => [r.plugin, r.outcome]), [['BulkProjectDelete', 'installed'], ['HelloHarmozi', 'updated']]);
  for (const row of done.plan) assert.equal(done.on_disk.find((d) => d.plugin === row.plugin).version, row.to);
  assert.equal(done.decided_by, 'admin');
  pass('approved in the browser: ' + done.on_disk.map((d) => `${d.plugin} ${d.version}`).join(', '));

  const after = folders();
  await page.request.post(`${base}/?controller=ChangeRequestController&action=approve&plugin=ModMenu`, { form: oldForm });
  assert.equal(stored(main.id).finished_at, done.finished_at ? Date.parse(done.finished_at) / 1000 : 0);
  await page.goto(installedPage);
  assert.equal(await page.getByText('waiting for approval').count(), 0);

  // ── Decline and withdraw change no folder ────────────────────────────────
  sh(`rm -rf ${P}/BulkProjectDelete`);
  const without = folders();
  const declined = await request(['BulkProjectDelete']);
  const withdrawn = await request(['BulkProjectDelete']);
  await page.goto(declined.url);
  await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Decline' }).click()]);
  assert.equal((await call('modmenu_request', { action: 'withdraw', request_id: withdrawn.id })).state, 'withdrawn');
  assert.match((await call('modmenu_request', { action: 'withdraw', request_id: withdrawn.id })).refused, /no longer waiting/);
  const states = (await call('modmenu_plugins', { action: 'requests' })).requests.map((r) => r.state);
  assert.deepEqual(states, ['withdrawn', 'declined', 'done']);
  assert.equal(folders(), without);
  assert.notEqual(after, without);
  pass('replayed approval ignored; decline and withdraw leave the folders alone; requests: ' + states.join(', '));

  // ── A plan that clashes, shown on the page ───────────────────────────────
  const warned = await call('modmenu_plugins', { action: 'preview', names: ['TimeInvoice'] });
  assert.equal(warned.ready, false);
  assert.equal(warned.needs[0].needs[0].plugin, 'TimeReport');
  assert.match((await call('modmenu_request', { action: 'create', names: ['TimeInvoice'], plan_digest: warned.plan_digest })).refused, /not ready/);
  pass('an install with an unmet requirement is previewed with its needs and cannot be requested');

  // ── McpServer, then ModMenu, replaced by the published release ───────────
  for (const [plugin, older] of [['McpServer', '0.5.9'], ['ModMenu', '1.11.1']]) {
    setVersion(plugin, older);
    await until(`${plugin} ${older} in the directory`, async () =>
      (await call('modmenu_plugins', { action: 'directory', status: 'update' })).plugins?.some((p) => p.name === plugin));
    const self = await request([plugin]);
    await page.goto(self.url);
    await matrix(plugin.toLowerCase());
    await approve();
    assert.equal(page.url().includes('ChangeRequestController'), plugin !== 'ModMenu', page.url());
    const record = stored(self.id);
    assert.deepEqual([record.state, record.results[0].outcome], ['done', 'updated']);
    const version = JSON.parse(sh(`cat ${P}/${plugin}/plugin.json`)).version;
    assert.equal(version, record.rows[0].to);
    await page.goto(installedPage);
    await page.getByText(`ModMenu · v`).first().waitFor();
    assert.equal((await (await fetch(base + '/mcp/health')).json()).status, 'ok');
    // The published release does not have these tools yet: put the checkout back and reconnect.
    copyIn(plugin);
    await until('tools after reconnect', async () => (await tools('/mcp/admin', tokens.write)).some((t) => t.name === 'modmenu_plugins'));
    const read = (await call('modmenu_plugins', { action: 'requests', request_id: self.id })).requests[0];
    assert.equal(read.state, 'done');
    pass(`${plugin} ${older} > ${version} replaced itself from an approved request; pages and MCP still answer; requests reports done after reconnecting`);
  }

  const fatal = docker('logs', name).split('\n').filter((line) => /PHP Fatal|Uncaught/.test(line));
  assert.deepEqual(fatal, []);
  assert.deepEqual(errors, []);
  pass('no PHP fatal, no console or HTTP error from ModMenu' + (harbor ? ' (with Harbor)' : ''));
} catch (error) {
  try { console.error(docker('logs', '--tail', '40', name)); } catch { /* not started */ }
  throw error;
} finally {
  await browser?.close();
  try { docker('rm', '-fv', name); } catch { /* not started */ }
}
