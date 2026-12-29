// Builds the documentation site (docs/) from docs-src/, spec/features.json and ai/. No dependencies.
//   npm run build:docs            write the files
//   node scripts/build-docs.mjs --check   write nothing; exit 1 if a built file is missing or stale (used by the tests)
// docs/ is what GitHub Pages serves. The built files are committed, so the site never needs a build on the server.
import { readFile, writeFile, readdir, mkdir } from 'node:fs/promises';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const p = (...a) => join(ROOT, ...a);
const read = async (...a) => (await readFile(p(...a), 'utf8')).replace(/\r\n/g, '\n');
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
// inline `code` in feature text
const inline = (s) => esc(s).replace(/`([^`]+)`/g, '<code>$1</code>');

const CHECK = process.argv.includes('--check');
const stale = [];
async function emit(rel, data) {
  const buf = Buffer.isBuffer(data) ? data : Buffer.from(data);
  if (CHECK) {
    const cur = await readFile(p(rel)).catch(() => null);
    const norm = (b) => (b ? b.toString('latin1').replace(/\r\n/g, '\n') : null);
    if (norm(cur) !== norm(buf)) stale.push(rel);
    return;
  }
  await mkdir(dirname(p(rel)), { recursive: true });
  await writeFile(p(rel), buf);
}

const pkg = JSON.parse(await read('package.json'));
const version = pkg.version;
const pages = JSON.parse(await read('docs-src', 'pages.json'));
const layout = await read('docs-src', 'layout.html');

// ---- features ----
const groups = JSON.parse(await read('spec', 'features.json'));
const pill = (s) => `<span class="pill${s === 'available' ? ' available' : ''}">${esc(s)}</span>`;

function featuresHtml() {
  return groups.map((g) => `<section class="sec wrap" id="${esc(g.id)}">
  <span class="eyebrow">${g.features.length} ${g.features.length === 1 ? 'feature' : 'features'}</span>
  <h2 class="sec-h">${esc(g.name)}</h2>
${g.intro ? `  <p class="group-intro">${esc(g.intro)}</p>\n` : ''}  <div class="feat-list">
${g.features.map((f) => `    <div class="feat" id="f-${esc(f.id)}">
      <div class="feat-top"><h3><span class="id">${esc(f.id)}</span>${esc(f.name)}</h3>${pill(f.status)}</div>
      <p>${inline(f.what)}</p>
${f.why ? `      <p class="why"><b>Why.</b> ${inline(f.why)}</p>\n` : ''}    </div>`).join('\n')}
  </div>
</section>`).join('\n');
}
const featuresToc = groups.map((g) => `<a href="#${esc(g.id)}">${esc(g.name)}</a>`).join('');

function featuresMd() {
  const out = ['# Features', '', 'Generated from `spec/features.json` by `npm run build:docs`. Do not edit by hand.', '',
    'Status: `available` works today. `planned` is specified and not built.', ''];
  for (const g of groups) {
    out.push(`## ${g.name}`, '');
    if (g.intro) out.push(g.intro, '');
    out.push('| ID | Feature | Status | What | Why |', '|---|---|---|---|---|');
    for (const f of g.features) out.push(`| ${f.id} | ${f.name} | ${f.status} | ${f.what.replace(/\|/g, '\\|')} | ${(f.why || '').replace(/\|/g, '\\|')} |`);
    out.push('');
  }
  return out.join('\n');
}

// ---- AI pack ----
function parsePrompt(src) {
  const m = src.match(/^---\n([\s\S]*?)\n---\n([\s\S]*)$/);
  if (!m) throw new Error('prompt file without front matter');
  const meta = Object.fromEntries(m[1].split('\n').map((l) => [l.slice(0, l.indexOf(':')).trim(), l.slice(l.indexOf(':') + 1).trim()]));
  return { ...meta, body: m[2].trim() };
}
const promptFiles = (await readdir(p('ai', 'prompts'))).filter((f) => f.endsWith('.md')).sort();
const prompts = [];
for (const f of promptFiles) prompts.push({ file: f, ...parsePrompt(await read('ai', 'prompts', f)) });

function promptsHtml() {
  return prompts.map((x, i) => {
    const id = `prompt-${i + 1}`;
    return `<div class="prompt" id="${id}-card">
  <div class="prompt-head"><div><h3>${i + 1}. ${esc(x.title)}</h3>
  <p class="meta"><b>Use when:</b> ${esc(x.use)}<br><b>Attach:</b> ${esc(x.needs)}</p></div>
  <button class="btn btn-sm" type="button" data-copy="${id}">Copy</button></div>
  <pre id="${id}">${esc(x.body)}</pre>
</div>`;
  }).join('\n');
}
async function contractHtml() {
  const src = await read('ai', 'agent-contract.md');
  const m = src.match(/```text\n([\s\S]*?)```/);
  if (!m) throw new Error('agent-contract.md has no text block');
  return `<div class="prompt"><div class="prompt-head"><div><h3>Agent contract</h3><p class="meta"><b>Use when:</b> at the start of any chat that touches the ledger.</p></div><button class="btn btn-sm" type="button" data-copy="contract-text">Copy</button></div><pre id="contract-text">${esc(m[1].trim())}</pre></div>`;
}

// ---- pages ----
const nav = (current) => pages.map((pg) => `      <a href="${pg.slug === 'index' ? './' : pg.slug + '.html'}"${pg.slug === current ? ' class="current" aria-current="page"' : ''}>${esc(pg.nav)}</a>`).join('\n');
const vars = { features: featuresHtml(), features_toc: featuresToc, prompts: promptsHtml(), contract: await contractHtml(), version };

for (const pg of pages) {
  let content = await read('docs-src', 'pages', pg.slug + '.html');
  for (const [k, v] of Object.entries(vars)) content = content.split(`{{${k}}}`).join(v);
  let html = layout;
  const map = { title: esc(pg.title), description: esc(pg.desc), nav: nav(pg.slug), content, version };
  for (const [k, v] of Object.entries(map)) html = html.split(`{{${k}}}`).join(v);
  const left = html.match(/\{\{[a-z_]+\}\}/);
  if (left) throw new Error(`${pg.slug}: unreplaced placeholder ${left[0]}`);
  await emit(`docs/${pg.slug}.html`, html);
}

// 404 and Pages housekeeping
const notFound = layout
  .replace('{{title}}', 'Page not found · Open Accounting Block').replace('{{description}}', 'Page not found.')
  .replace('{{nav}}', nav('')).replace('{{version}}', version)
  .replace('{{content}}', '<section class="tool-hero"><div class="wrap"><h1>Page not found</h1><p class="hero-sub">That page does not exist. Try the <a href="./">overview</a>.</p></div></section>');
await emit('docs/404.html', notFound);
// the web app page shell (served by php/public, not by GitHub Pages): same footer, version from package.json
await emit('php/public/index.html', (await read('docs-src', 'app.html')).replace(/{{version}}/g, version));
await emit('docs/.nojekyll', '');

// downloads
const dl = [
  ['spec/schema/exchange-1.schema.json', 'exchange-1.schema.json'],
  ['spec/fixtures/minimal-shop.json', 'minimal-shop.json'],
  ['ai/agent-contract.md', 'agent-contract.md'],
  ['ai/hermes-skill/SKILL.md', 'hermes-SKILL.md'],
];
for (const f of promptFiles) dl.push([`ai/prompts/${f}`, `prompt-${f}`]);
for (const [from, to] of dl) await emit(`docs/downloads/${to}`, await readFile(p(from)));

await emit('spec/features.md', featuresMd());
if (CHECK) {
  if (stale.length) { console.error('stale or missing built files:\n  ' + stale.join('\n  ') + '\nrun: npm run build:docs'); process.exit(1); }
  console.log('docs are up to date');
} else console.log(`built ${pages.length} pages + 404, ${dl.length} downloads, version ${version}`);
