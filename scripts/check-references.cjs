// Consistency check between the app items and the origin folder
// ("מסמכי DOCx מוכנים לפרסום", Kira's shared folder "מסמכים מוכנים לפרסום").
//
//   node scripts/check-references.cjs
//
// Reports:
//   1. Origin files whose code is missing, written oddly, or used twice.
//   2. Items whose code or title does not match their origin file name.
//   3. Published items whose origin is not ready (draft folder, "להשלים", "אצל …")
//      or sits outside the shared folder, or that have no origin at all.
//   4. (to check) References inside published items (codes such as O-44) that point to an item
//      that does not exist, is not published, or whose origin is not ready.
// Errors are what agents would see wrongly; the app never links to an unpublished item, so
// references to one are listed to fix in the source documents, not as errors.
// Exit code 1 when there is an error, so it can run before every commit or release.

const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const originDir = path.join(root, 'מסמכי DOCx מוכנים לפרסום');
const html = fs.readFileSync(path.join(root, 'index.html'), 'utf8');

// Top-level folders of Kira's shared folder (checked against SharePoint on 3.12.2026).
// A local folder that is not here is outside the shared folder.
const SHARED_TOP = ['00 - חול', '10- בעיות קליטה בארץ', '30 - גלישה בארץ', '40 - קבלת והוצאת שיחות',
  '50 - SIM & Esim', '60 - הודעות טקסט', 'קירה - מסמכים חדשים', 'שחר - מסמכים חדשים או תיקונים'];

const CODE_RE = /([MROESTIH])[-‐‑‒–](\d{2,3})(?!\d)/g;
const plain = s => String(s || '').replace(/<[^>]+>/g, ' ');
const norm = s => plain(s).replace(/[_\-–—·"״׳'()]/g, ' ').replace(/\s+/g, ' ').trim().toLowerCase();

// ── Origin files ────────────────────────────────────────────────────────────
function walk(dir) {
  return fs.readdirSync(dir).flatMap(n => {
    const p = path.join(dir, n);
    return fs.statSync(p).isDirectory() ? walk(p) : (/\.docx$/i.test(n) && !n.startsWith('~$') ? [p] : []);
  });
}
// The code in a file name, also when written "O 55", "R43" or "אצל דקלR-06".
function fileCode(name) {
  const m = /(?:^|[^A-Za-z])([MROESTIH])\s*[-‐‑‒–_]?\s*(\d{2,3})(?!\d)/.exec(name.replace(/\.docx$/i, ''));
  return m ? `${m[1]}-${m[2]}` : '';
}
const origins = walk(originDir).map(p => {
  const rel = path.relative(originDir, p).split(path.sep);
  const name = rel[rel.length - 1];
  const dir = rel.slice(0, -1).join('/');
  let state = 'ready';
  if (/טיוטה/.test(dir)) state = 'draft folder';
  else if (/להשלים/.test(name)) state = 'marked להשלים';
  else if (/^אצל\s/.test(name)) state = 'still with its writer ("אצל")';
  if (!SHARED_TOP.includes(rel[0])) state = 'outside the shared folder';
  return { name, dir, code: fileCode(name), state, strict: /^[MROESTIH]-\d{2,3}\b/.test(name.trim()) };
});

// ── App items ───────────────────────────────────────────────────────────────
const items = [];
for (const m of html.matchAll(/window\.dynamicDocs\['([^']+)'\] = (\{[^\n]*\});/g)) {
  const d = JSON.parse(m[2]);
  const t = /^([A-Z]-\d{2,3})(?!\d)\s*[·\-–—:]?\s*(.*)$/.exec(plain(d.topic).trim());
  items.push({ id: m[1], d, code: t ? t[1] : '', title: t ? t[2] : plain(d.topic) });
}
const byCode = {};
items.forEach(i => { if (i.code) (byCode[i.code] = byCode[i.code] || []).push(i); });

const errors = [], warnings = [];
const err = (s) => errors.push(s), warn = (s) => warnings.push(s);

// 1. Origin file names
const seen = {};
for (const o of origins) {
  if (!o.code) { warn(`origin with no code in its name: ${o.dir}/${o.name}`); continue; }
  if (seen[o.code]) warn(`code ${o.code} used by two origin files: "${seen[o.code]}" and "${o.dir}/${o.name}"`);
  seen[o.code] = `${o.dir}/${o.name}`;
}

// Word overlap between an item title and a file name (0..1, of the title's words).
function overlap(title, fileName) {
  const tw = norm(title).split(' ').filter(w => w.length > 1);
  const fw = new Set(norm(fileName.replace(/\.docx$/i, '')).split(' '));
  if (!tw.length) return 1;
  return tw.filter(w => fw.has(w) || [...fw].some(f => f.length > 2 && (f.includes(w) || w.includes(f)))).length / tw.length;
}

// 2 + 3. Items against their origins
const originOf = {};
for (const i of items) {
  const { d } = i;
  const published = d.status === 'published';
  if (byCode[i.code] && byCode[i.code].length > 1 && byCode[i.code][0] === i)
    err(`code ${i.code} is used by ${byCode[i.code].length} items: ${byCode[i.code].map(x => x.id).join(', ')}`);
  if (!d.originName) { if (published && i.code) err(`${i.code} (${i.id}) is published but has no origin document`); continue; }
  // An item built from two origin files lists both ("a.docx + b.docx").
  const parts = d.originName.split(/\s\+\s/).map(s => s.trim());
  const found = parts.map(n => origins.find(x => x.name === n));
  const o = found[0] || null;
  originOf[i.id] = found.find(x => x && x.state !== 'ready') || o;
  const missing = parts.filter((n, k) => !found[k]);
  if (missing.length) { (published ? err : warn)(`${i.code || i.id}: origin "${missing.join('", "')}" is not in the origin folder`); continue; }
  const notReady = found.find(x => x.state !== 'ready');
  if (published && notReady && notReady !== o) err(`${i.code} is published, but one of its origins is ${notReady.state}: ${notReady.dir}/${notReady.name}`);
  if (o.code && i.code && o.code !== i.code) err(`${i.code} (${i.id}): its origin "${o.name}" has code ${o.code}`);
  const ov = overlap(i.title, o.name);
  if (ov < 0.5) warn(`${i.code}: title "${i.title}" differs from its origin name "${o.name}" (${Math.round(ov * 100)}% of the words match)`);
  if (published && o.state !== 'ready') err(`${i.code} is published, but its origin is ${o.state}: ${o.dir}/${o.name}`);
}
// Ready origins with no item
for (const o of origins) if (o.state === 'ready' && o.code && !byCode[o.code]) warn(`ready origin with no item in the app: ${o.dir}/${o.name}`);

// 4. References in published items
for (const i of items) {
  if (i.d.status !== 'published') continue;
  const text = JSON.stringify([i.d.stages, i.d.body, i.d.desc]);
  const refs = new Set();
  for (const m of text.matchAll(CODE_RE)) refs.add(`${m[1]}-${m[2]}`);
  refs.delete(i.code);
  for (const code of refs) {
    const targets = byCode[code] || [];
    const t = targets.find(x => x.d.status === 'published');
    if (!targets.length) { warn(`${i.code} refers to ${code}, which has no item (shown as plain text "to complete")`); continue; }
    if (!t) { warn(`${i.code} refers to ${code} (${targets[0].title}), which is not published (${targets[0].d.status}; shown as plain text "to complete")`); continue; }
    const o = originOf[t.id];
    if (o && o.state !== 'ready') warn(`${i.code} refers to ${code}, whose origin is ${o.state}`);
  }
}

console.log(`${origins.length} origin documents, ${items.length} items.\n`);
if (errors.length) console.log(`ERRORS (${errors.length}):\n  ` + errors.join('\n  ') + '\n');
if (warnings.length) console.log(`To check (${warnings.length}):\n  ` + warnings.join('\n  ') + '\n');
if (!errors.length && !warnings.length) console.log('All consistent.');
process.exitCode = errors.length ? 1 : 0;
