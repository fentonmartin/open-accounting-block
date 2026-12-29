import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile, readdir, stat } from 'node:fs/promises';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname, join, relative, extname } from 'node:path';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = (p) => readFile(join(ROOT, p), 'utf8');
const pkg = JSON.parse(await read('package.json'));
const pages = JSON.parse(await read('docs-src/pages.json'));
const exists = (p) => stat(join(ROOT, p)).then(() => true, () => false);

async function walk(dir, out = []) {
  for (const e of await readdir(join(ROOT, dir), { withFileTypes: true })) {
    if (['node_modules', '.git', 'local'].includes(e.name)) continue;
    const rel = dir ? `${dir}/${e.name}` : e.name;
    if (e.isDirectory()) await walk(rel, out);
    else out.push(rel);
  }
  return out;
}

test('version: package.json, CHANGELOG and every page footer agree', async () => {
  assert.match(pkg.version, /^\d{2}\.\d+\.\d+$/);
  assert.match(await read('CHANGELOG.md'), new RegExp(`^## ${pkg.version.replace(/\./g, '\\.')}$`, 'm'));
  for (const f of [...pages.map((p) => `docs/${p.slug}.html`), 'docs/404.html', 'php/public/index.html']) {
    assert.match(await read(f), new RegExp(`&middot; v${pkg.version.replace(/\./g, '\\.')}</p>`), `${f} footer version`);
  }
});

test('docs: built files are up to date with their sources', () => {
  const r = spawnSync(process.execPath, [join(ROOT, 'scripts', 'build-docs.mjs'), '--check'], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stdout + r.stderr);
});

test('docs: every page has the standard footer, a strict CSP, no inline script or style, no remote resources', async () => {
  for (const f of [...pages.map((p) => `docs/${p.slug}.html`), 'docs/404.html', 'php/public/index.html']) {
    const h = await read(f);
    assert.equal((h.match(/<footer class="oss-foot">/g) || []).length, 1, `${f}: one footer`);
    assert.match(h, /<p class="oss-title">Open source<\/p>/);
    assert.match(h, /Open source under the MIT License\. Full source code available to inspect, self-host, and build upon freely\./);
    assert.match(h, /href="https:\/\/github\.com\/fentonmartin\/open-accounting-block"/);
    assert.match(h, /href="https:\/\/fen\.my\.id"/);
    assert.match(h, /http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'self'; style-src 'self'/);
    assert.doesNotMatch(h, /<script(?![^>]*\ssrc=)[^>]*>/, `${f}: inline script`);
    assert.doesNotMatch(h, /<style[\s>]/, `${f}: style element`);
    assert.doesNotMatch(h, /\sstyle="/, `${f}: style attribute`);
    assert.doesNotMatch(h, /\son[a-z]+="/, `${f}: event handler attribute`);
    assert.doesNotMatch(h, /<(script|link|img|iframe)[^>]+(src|href)="https?:/, `${f}: remote resource`);
    assert.equal((h.match(/<h1[ >]/g) || []).length, 1, `${f}: exactly one h1`);
    const ids = [...h.matchAll(/\sid="([^"]+)"/g)].map((m) => m[1]);
    assert.equal(new Set(ids).size, ids.length, `${f}: duplicate ids`);
  }
});

test('docs: every internal link and anchor resolves', async () => {
  const known = new Map();
  for (const f of [...pages.map((p) => `${p.slug}.html`)]) {
    const h = await read(`docs/${f}`);
    known.set(f, new Set([...h.matchAll(/\sid="([^"]+)"/g)].map((m) => m[1])));
  }
  for (const [f] of known) {
    const h = await read(`docs/${f}`);
    for (const m of h.matchAll(/(?:href|src)="([^"]+)"/g)) {
      const u = m[1];
      if (/^(https?:|mailto:)/.test(u)) continue;
      const [path, hash] = u.split('#');
      const target = path === '' || path === './' ? (path === '' ? f : 'index.html') : path;
      assert.ok(await exists(`docs/${target}`), `${f}: broken link ${u}`);
      if (hash) {
        const t = known.get(target);
        if (t) assert.ok(t.has(hash), `${f}: missing anchor ${u}`);
      }
    }
  }
});

test('docs: only github.com, the owner site and the project page are linked externally', async () => {
  const ok = /^https:\/\/(github\.com\/fentonmartin\/open-accounting-block|fen\.my\.id|fentonmartin\.github\.io\/open-accounting-block)/;
  for (const p of pages) {
    const h = await read(`docs/${p.slug}.html`);
    for (const m of h.matchAll(/href="(https?:[^"]+)"/g)) assert.match(m[1], ok, `${p.slug}: unexpected external link ${m[1]}`);
  }
});

test('features: ids are unique, statuses are valid, the available ones exist in the repository', async () => {
  const groups = JSON.parse(await read('spec/features.json'));
  const ids = new Set();
  for (const g of groups) for (const f of g.features) {
    assert.ok(!ids.has(f.id), `duplicate feature id ${f.id}`);
    ids.add(f.id);
    assert.ok(['available', 'planned'].includes(f.status), `${f.id}: status`);
    assert.ok(f.name && f.what, `${f.id}: name and what`);
  }
  // An available feature must name a proof: a path that exists. A planned feature must not claim one.
  for (const g of groups) for (const f of g.features) {
    if (f.status === 'available') {
      assert.ok(f.proof, `${f.id} is available but names no proof`);
      assert.ok(await exists(f.proof), `${f.id}: proof ${f.proof} is missing`);
    } else assert.ok(!f.proof, `${f.id} is planned but names a proof`);
  }
});

test('ai: every prompt has front matter and no leftover placeholder; the skill carries every rule of the contract', async () => {
  const files = (await readdir(join(ROOT, 'ai', 'prompts'))).filter((f) => f.endsWith('.md'));
  assert.equal(files.length, 11);
  for (const f of files) {
    const s = (await read(`ai/prompts/${f}`)).replace(/\r\n/g, '\n');
    const m = s.match(/^---\ntitle: .+\nuse: .+\nneeds: .+\n---\n([\s\S]+)$/);
    assert.ok(m, `${f}: front matter`);
    assert.doesNotMatch(m[1], /\{\{|TODO|XXX/, `${f}: leftover placeholder`);
  }
  const contract = (await read('ai/agent-contract.md')).replace(/\r\n/g, '\n');
  const skill = (await read('ai/hermes-skill/SKILL.md')).replace(/\r\n/g, '\n');
  for (const rule of contract.match(/^\d+\. .+$/gm)) assert.ok(skill.includes(rule), `skill is missing: ${rule.slice(0, 60)}`);
  assert.match(contract, /status": "draft"/);
});

test('repository: no brand or identity beyond the standard footer and licence lines', async () => {
  // Built from pieces so this file does not trip its own scan.
  const banned = [['ber', 'ani'], ['fayo', 'lex'], ['pakar', 'talenta'], ['kred', 'ledger'], ['nat', 'indonesia'], ['whats', 'app'], ['wa', '.me']].map((p) => p.join(''));
  const files = (await walk('')).filter((f) => !f.startsWith('docs/fonts/') && !f.endsWith('.woff2') && !f.startsWith('.git/'));
  const re = new RegExp(banned.join('|'), 'i');
  for (const f of files) {
    if (!['.md', '.json', '.js', '.mjs', '.html', '.css', '.yml', '.svg', '.txt', ''].includes(extname(f))) continue;
    const s = await read(f);
    const m = s.match(re);
    assert.ok(!m, `${f} mentions "${m && m[0]}"`);
  }
});

test('repository: no secrets or real contact data', async () => {
  const files = (await walk('')).filter((f) => !f.startsWith('docs/fonts/') && !f.endsWith('.woff2'));
  for (const f of files) {
    if (!['.md', '.json', '.js', '.mjs', '.html', '.yml'].includes(extname(f))) continue;
    const s = await read(f);
    assert.doesNotMatch(s, /-----BEGIN [A-Z ]*PRIVATE KEY-----/, f);
    assert.doesNotMatch(s, /\bgh[pousr]_[A-Za-z0-9]{30,}\b/, f);
    assert.doesNotMatch(s, /\bsk-[A-Za-z0-9]{20,}\b/, f);
    assert.doesNotMatch(s, /\+62\d{8,}/, f);
  }
  assert.ok(relative(ROOT, ROOT) === '');
});

test('reference: lists every refusal code the engine can throw, and nothing else', async () => {
  const src = (await read('php/src/Ledger.php')) + (await read('php/src/Money.php')) + (await read('php/src/ChartMaps.php')) + (await read('php/src/PostingPolicy.php')) + (await read('php/src/Companies.php')) + (await read('php/src/Consolidation.php')) + (await read('php/src/Rates.php')) + (await read('php/src/Documents.php')) + (await read('php/src/Sale.php')) + (await read('php/src/BankAccounts.php')) + (await read('php/src/Reconciliation.php')) + (await read('php/src/Approvals.php'));
  const inCode = new Set([...src.matchAll(/new LedgerException\('([a-z_]+)'/g)].map((m) => m[1]));
  const html = await read('docs/reference.html');
  const table = html.slice(html.indexOf('id="codes"'));
  const inDocs = new Set([...table.matchAll(/<tr><td><code>([a-z_]+)<\/code><\/td>/g)].map((m) => m[1]));
  for (const c of inCode) assert.ok(inDocs.has(c), `code ${c} is thrown but not documented`);
  for (const c of inDocs) assert.ok(inCode.has(c), `code ${c} is documented but never thrown`);
});

test('docs: every page is listed in the nav of every other page', async () => {
  for (const p of pages) {
    const h = await read(`docs/${p.slug}.html`);
    for (const q of pages) assert.ok(h.includes(`>${q.nav.replace(/&/g, '&amp;')}</a>`), `${p.slug}: nav is missing ${q.nav}`);
  }
});

test('readme: carries the standard badges and links every docs page that exists', async () => {
  const r = await read('README.md');
  for (const b of ['img.shields.io/github/v/release/fentonmartin/open-accounting-block', 'license-MIT', 'actions/workflows/test.yml/badge.svg', 'php-%3E%3D8.1', 'node-%3E%3D18', 'no%20dependencies', 'status-early']) {
    assert.ok(r.includes(b), `README is missing badge ${b}`);
  }
  assert.match(r, /^# Open Accounting Block/m);
  assert.match(r, /Part of \*\*open-\\\*\*/);
  for (const p of pages) if (p.slug !== 'index') assert.ok(r.includes(`/${p.slug}.html`), `README does not link ${p.slug}`);
  assert.ok(await exists('docs/screenshot.png'));
});

test('docs samples: the PHP setup sample in README, install and reference runs as written', { skip: spawnSync('php', ['-r', 'echo extension_loaded("pdo_sqlite") ? "ok" : "no";'], { encoding: 'utf8' }).stdout !== 'ok' && 'PHP with pdo_sqlite is not installed' }, async () => {
  const { mkdtemp, writeFile } = await import('node:fs/promises');
  const { tmpdir } = await import('node:os');
  const { join: j } = await import('node:path');
  const root = ROOT;
  const unesc = (t) => t.replace(/&gt;/g, '>').replace(/&lt;/g, '<').replace(/&amp;/g, '&');
  const sources = {
    readme: (await readFile(j(root, 'README.md'), 'utf8')).match(/```php\r?\n([\s\S]*?)```/)[1],
    install: unesc((await readFile(j(root, 'docs-src/pages/install.html'), 'utf8')).match(/<pre><code>(require 'php\/src\/load\.php';[\s\S]*?)<\/code>/)[1]),
    reference: unesc((await readFile(j(root, 'docs-src/pages/reference.html'), 'utf8')).match(/<pre><code>(require 'php\/src\/load\.php';[\s\S]*?)<\/code>/)[1]),
  };
  const dir = await mkdtemp(j(tmpdir(), 'oab-sample-'));
  for (const [name, code] of Object.entries(sources)) {
    const body = code.replace(/sqlite:[^']*books\.sqlite/, 'sqlite::memory:');
    const file = j(dir, `${name}.php`);
    const loader = ROOT.split(String.fromCharCode(92)).join('/') + '/php/src/load.php';
    await writeFile(file, '<?php ' + body.split('php/src/load.php').join(loader));
    const r = spawnSync('php', [file], { encoding: 'utf8' });
    assert.equal(r.status, 0, `${name}: ${r.stdout}${r.stderr}`);
    assert.ok(!/Warning|Fatal|Notice|Deprecated/.test(r.stdout + r.stderr), `${name}: ${r.stdout}${r.stderr}`);
  }
});
