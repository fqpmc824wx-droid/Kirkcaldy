// Post-build checks (run by `npm run build`). Fails the build when:
// - JS + CSS over 82 KB gzipped (DESIGN.md §13; 80 KB until 16 Nov, 82 KB until 2 Dec, raised to 90 KB for the owner-requested simple desk while the old screens stay for the owner; 94 KB from 6 Dec for the approved
//   Calls redesign while the old call screen still serves ?dial= links; 106 KB from 6 Dec for the Calls drawers (design-mocks
//   02–06) while the old sheets still serve the person page and the old screens; 113 KB from 6 Dec for People, Numbers v2
//   and the phone Calls card (design-mocks 07–09); 118 KB from 6 Dec for the review fixes that bring back the Board, the owner's
//   Overview and the Numbers v1 panels and My day (they had dropped out of the redesign); 120 KB from 6 Dec for sort and
//   filters on Calls and People, the two family tabs, They asked on Calls and the family member's relationship and phone;
//   121 KB from 6 Dec for Pick, the sage dropdown that replaces every native <select> (the iPhone picker is white);
//   122 KB from 7 Dec for "What they've told us" (V1.2 F1-F3: the per-channel note, its inline editor and the old tracker's checks);
//   125 KB from 7 Dec for the V1.2 Calls fixes (section A: the dial + on-call timer, the "Next:" step, Take details' name,
//   family rows and discard check, the They asked pop-over, Skip for now / Delete my details in More, the why-now line);
//   127 KB from 7 Dec for V1.2 section B (the Hold switch and pill, Add someone's live duplicate check, the person header's
//   one status / sign-up / family line, the one Text rule, the People "Filtered" banner) and the V1.2 shell fixes
//   (sections C and D: the automation bar, 24-hour time pickers, the Call-backs page's missed list, the Board's slim
//   lanes and greyed move, the laptop readability rules, sign-out that always works);

//   130 KB from 7 Dec for the V1.2 patient file (section E: Open questions with Answered, Form answers, family slot hints,
//   132 KB from 7 Dec evening for the "What they've told us" cards (status, last message, Gave/Asked/Said rows, the red Waiting-on-us bar).
//   the owner's old tracker notes toggle, the best-time prompt, the Dentally link) on top of B, C and D merged together:
//   back down when the old person page and call screen retire)
// - dist has a .json or .map file (public_html denies both; CONTRACT §14)
// - index.html has an inline <script> or a style="" attribute (CSP: script-src/style-src 'self')
// - a gold FILL token (--gold, -hi, -lo, -hover, -press, --shadow-jewel) is used outside .btn-primary, .ring-next-card,
//   .handset-call; a gold ACCENT token (--gold-ink, -num, -line, -on-chrome) is used as a background; any other --gold-* token
//   (DESIGN.md §11.1 "one gold fill, fine gold accents"; web/GOLD.md)
// - front-end copy contains banned patient-facing wording outside a "never say" line (owner, 14 Nov)
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { gzipSync } from 'node:zlib';

const root = new URL('..', import.meta.url).pathname;
const dist = join(root, 'dist');
const fail = [];
const walk = (d) => readdirSync(d).flatMap((f) => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : [p]; });

const files = walk(dist);
let js = 0, css = 0, fonts = 0, raw = 0;
const rows = [];
for (const f of files) {
  const rel = relative(dist, f);
  if (/\.(json|map)$/i.test(rel)) fail.push(`dist contains ${rel} (public_html denies .json and .map)`);
  const buf = readFileSync(f);
  if (/\.(js|css)$/.test(rel) && rel !== 'sw.js') {
    const gz = gzipSync(buf, { level: 9 }).length;
    raw += buf.length;
    if (rel.endsWith('.js')) js += gz; else css += gz;
    rows.push([rel, buf.length, gz]);
  }
  if (rel.endsWith('.woff2')) fonts += buf.length;
}
const total = js + css;
const kb = (n) => (n / 1024).toFixed(1) + ' KB';
for (const [r, b, g] of rows) console.log(`  ${r.padEnd(40)} ${kb(b).padStart(9)} raw  ${kb(g).padStart(8)} gzip`);
console.log(`  JS ${kb(js)} + CSS ${kb(css)} = ${kb(total)} gzipped (budget 132 KB) · fonts ${kb(fonts)} · sw.js ${kb(statSync(join(dist, 'sw.js')).size)}`);
if (total > 132 * 1024) fail.push(`JS+CSS ${kb(total)} gzipped is over the 132 KB budget`);

const html = readFileSync(join(dist, 'index.html'), 'utf8');
if (/<script(?![^>]*\bsrc=)[^>]*>/i.test(html)) fail.push('index.html has an inline <script>');
if (/\sstyle\s*=/i.test(html)) fail.push('index.html has a style="" attribute');
if (/https?:\/\//i.test(html.replace(/xmlns="[^"]+"/g, ''))) fail.push('index.html references an external URL');

// Gold lint over the source CSS (GOLD.md §8). (a) Fill tokens only in rules whose every selector is a main action.
// (b) Accent tokens anywhere except background / background-color / background-image (and never aliased into another
// custom property). (c) No other --gold-* token.
const FILL = /var\(--(?:gold(?:-hi|-lo|-hover|-press)?|shadow-jewel)\s*[,)]/;
const ACCENT = /var\(--gold-(?:ink|num|line|on-chrome)\s*[,)]/;
// The approved redesign's design system (src/styles/ds.css, design-mocks/style.css) uses gold as its style guide
// sets out (primary button, tab underline, needs rings, nav marker); (a) and (b) apply to the older app.css only.
const DS_GOLD = /^var\(--gold(-50|-100|-300|-600|-tint-line)$/;
for (const f of walk(join(root, 'src/styles'))) {
  const ds = f.endsWith('ds.css');
  const text = readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
  const re = /([^{}]+)\{([^{}]*)\}/g;
  let m;
  while ((m = re.exec(text))) {
    const sel = m[1].trim(), where = `"${sel}" in ${relative(root, f)}`;
    for (const t of m[2].match(/var\(--gold[\w-]*/g) || []) if (!/^var\(--gold(-hi|-lo|-hover|-press|-ink|-num|-line|-on-chrome)?$/.test(t) && !(ds && DS_GOLD.test(t))) fail.push(`unknown gold token ${t.slice(4)}: ${where}`);
    if (ds) continue;
    if (FILL.test(m[2]) && !sel.split(',').every((s) => /\.(btn-primary|ring-next-card|handset-call)\b/.test(s))) fail.push(`gold fill outside the main-action selectors: ${where}`);
    // An accent may not be copied into another custom property either (that would let it reach a background by alias).
    for (const d of m[2].split(';')) if (/^\s*(background(-color|-image)?|--[\w-]+)\s*:/.test(d) && ACCENT.test(d)) fail.push(`gold accent used as a background or aliased (${d.trim()}): ${where}`);
  }
}
for (const f of walk(join(root, 'src')).filter((f) => /\.(tsx?|css)$/.test(f) && !f.includes('/styles/'))) {
  if (/var\(--gold/.test(readFileSync(f, 'utf8'))) fail.push(`gold used in ${relative(root, f)} (only the three CSS selectors may)`);
}

// Wording lint (the owner's 14 Nov rule). A line that quotes the rule itself ("never …") is allowed.
const banned = [/NHS patients welcome/i, /taking on (new )?(NHS )?patients/i, /accepting (new )?(NHS )?patients/i, /registering (new )?NHS patients/i,
  /get you registered/i, /limited (places|spaces)/i, /first come,? first served/i, /find an NHS dentist/i, /NHS waiting list/i, /£\s?\d/, /\bopening (on|in) (jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/i];
for (const f of walk(join(root, 'src')).filter((f) => /\.tsx?$/.test(f) && !f.endsWith('.gen.ts'))) {
  readFileSync(f, 'utf8').split('\n').forEach((line, i) => {
    if (/\bnever\b|banned|lint/i.test(line)) return; // a line that quotes the rule ("Never …")
    if (line.includes('`£${')) return; // owner-only money formatting in Overview
    for (const b of banned) if (b.test(line)) fail.push(`wording: ${relative(root, f)}:${i + 1} matches ${b}`);
  });
}

if (fail.length) { console.error('\nBUILD CHECKS FAILED:\n- ' + fail.join('\n- ')); process.exit(1); }
console.log('  checks ok: budget, no .json/.map, no inline script/style, gold lint (one fill, accents never a background), wording lint');
