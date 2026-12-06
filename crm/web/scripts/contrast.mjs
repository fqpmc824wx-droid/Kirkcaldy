// Colour check (run by `npm run build`). The owner picked the sage palette with no white anywhere (Dec 2026).
// Fails the build when:
// - a text token is under WCAG AA (4.5:1) on any sage surface (canvas, canvas-2, surface, surface-2, surface-3)
// - a status text is under 4.5:1 on its own soft chip colour
// - a control edge (line-ctl, line-strong) is under 3:1 on any sage surface
// - white text or icons are under 4.5:1 on a fill they sit on (gold, green, red, staff, navy)
// - a stylesheet paints a white or near-white background (white is for text and icons on dark fills only)
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';

const root = new URL('..', import.meta.url).pathname;
const styles = join(root, 'src/styles');
const tokensCss = readFileSync(join(styles, 'tokens.css'), 'utf8');

// The light theme: the first `:root {` block.
const start = tokensCss.indexOf(':root {');
const block = tokensCss.slice(start, tokensCss.indexOf('\n}', start));
const tok = {};
for (const m of block.matchAll(/--([a-z0-9-]+):\s*([^;]+);/gi)) tok[m[1]] = m[2].trim();
const resolve = (v, d = 0) => {
  const m = /^var\(--([a-z0-9-]+)\)$/i.exec(v);
  if (!m || d > 5) return v;
  return resolve(tok[m[1]] ?? v, d + 1);
};
const hex = (name) => {
  const v = name.startsWith('#') ? name : resolve(tok[name] ?? '');
  if (!/^#[0-9a-f]{6}$/i.test(v)) throw new Error(`token --${name} is not a #rrggbb colour (${v})`);
  return v;
};
const lum = (h) => {
  const c = [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16) / 255).map((x) => (x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4));
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
};
const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };

const SURFACES = ['canvas', 'canvas-2', 'surface', 'surface-2', 'surface-3'];
const TEXT = ['ink', 'ink-2', 'ink-3', 'ink-4', 'gold', 'gold-ink', 'gold-num', 'gold-600', 'green', 'red', 'amber', 'blue', 'staff', 'ok', 'warn', 'bad', 'info'];
const ON_SOFT = [['green', 'green-bg'], ['red', 'red-bg'], ['amber', 'amber-bg'], ['blue', 'blue-bg'], ['staff', 'staff-bg'], ['ok', 'ok-soft'], ['warn', 'warn-soft'], ['bad', 'bad-soft'], ['info', 'info-soft'],
  ['gold-ink', 'gold-50'], ['gold-ink', 'gold-100'], ['ink-3', 'gold-50'], ['ink-3', 'staff-bg'], ['ink-4', 'fill'], ['ink', 'gold-100']];
const EDGES = ['line-ctl', 'line-strong'];
const ON_FILL = ['gold', 'gold-600', 'green', 'red', 'stop', 'staff', 'navy', 'green-strong'];

const fail = [];
const rows = [];
const need = (fg, bg, min) => {
  const r = ratio(hex(fg), hex(bg));
  rows.push([fg, bg, r, min]);
  if (r < min) fail.push(`${fg} on ${bg}: ${r.toFixed(2)}:1, needs ${min}:1`);
};
for (const t of TEXT) for (const s of SURFACES) need(t, s, 4.5);
for (const [t, s] of ON_SOFT) need(t, s, 4.5);
for (const e of EDGES) for (const s of SURFACES) need(e, s, 3);
for (const f of ON_FILL) need('#FFFFFF', f, 4.5);
need('on-navy', 'navy', 4.5); need('on-navy-2', 'navy', 4.5);

// No white or near-white background in any stylesheet.
const NEAR_WHITE = /#(?:fff(?:fff)?|fdf9f2|fbf8f2|fffdf9|fffdf8|fbf6ea|f7f3ec)\b|\bwhite\b|rgba\(\s*255\s*,\s*255\s*,\s*255\s*,\s*(?:0?\.[6-9]\d*|1(?:\.0+)?)\s*\)/i;
for (const f of readdirSync(styles).filter((x) => x.endsWith('.css'))) {
  const css = readFileSync(join(styles, f), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
  for (const m of css.matchAll(/(?:^|[;{\s])(background(?:-color)?|--(?:bg|surface[a-z0-9-]*|canvas[a-z0-9-]*|fill))\s*:\s*([^;}]+)/gi)) {
    if (NEAR_WHITE.test(m[2].replace(/url\([^)]*\)/g, ''))) fail.push(`${f}: white background "${m[1]}: ${m[2].trim()}"`);
  }
}

const worst = [...rows].sort((a, b) => a[2] / a[3] - b[2] / b[3]).slice(0, 6);
console.log(`contrast: ${rows.length} pairs checked; closest: ${worst.map(([f, b, r]) => `${f}/${b} ${r.toFixed(2)}`).join(', ')}`);
if (fail.length) {
  console.error('Colour check failed:\n  ' + fail.join('\n  '));
  process.exit(1);
}
