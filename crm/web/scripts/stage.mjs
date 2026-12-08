// Assembles release/ exactly like the Hostinger layout (DESIGN.md §13, CONTRACT §14):
//   release/public_html/  = api/public_html/* (incl. .htaccess, .user.ini, robots.txt, api/, d/, install/) + web/dist/*
//   release/app/ release/config/ release/storage/  = next to public_html, never inside it
// Never copies config/secret.php (the installer writes it on the server) or any log.
// Run: npm run stage   (after npm run build). `node scripts/stage.mjs /some/dir` stages there instead
// (the acceptance run in crm/tests/ uses a temp dir).
import { cpSync, existsSync, readdirSync, rmSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const web = new URL('..', import.meta.url).pathname;
const api = join(web, '..', 'api');
const out = process.argv[2] ? process.argv[2] : join(web, 'release');
const dist = join(web, 'dist');
if (!existsSync(join(dist, 'index.html'))) { console.error('Run npm run build first.'); process.exit(1); }
rmSync(out, { recursive: true, force: true });

const noSecrets = (src) => !/secret\.php$|\.log$|\/storage\/logs\/(?!\.gitkeep$)[^/]+$/.test(src) && !/\/(tests|dev)(\/|$)/.test(src);
cpSync(join(api, 'public_html'), join(out, 'public_html'), { recursive: true, filter: noSecrets });
for (const f of readdirSync(dist)) {
  const dest = join(out, 'public_html', f);
  if (existsSync(dest) && statSync(dest).isFile()) { console.error(`Collision: ${f} exists in api/public_html and web/dist`); process.exit(1); }
  cpSync(join(dist, f), dest, { recursive: true });
}
for (const d of ['app', 'config', 'storage']) cpSync(join(api, d), join(out, d), { recursive: true, filter: noSecrets });

const walk = (d) => readdirSync(d).flatMap((f) => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : [p]; });
const files = walk(out).map((p) => relative(out, p));
const bad = files.filter((f) => /secret\.php$|\.map$|\.json$/.test(f) && !f.startsWith('app/'));
if (bad.length) { console.error('Refusing: ' + bad.join(', ')); process.exit(1); }
console.log(`release/ ready: ${files.length} files`);
console.log('  public_html/ → domains/team.kirkcaldydental.co.uk/public_html/ (include the dotfiles .htaccess and .user.ini)');
console.log('  app/ config/ storage/ → next to public_html (never inside it)');
console.log('  then open /install/ once (it writes config/secret.php and locks itself)');
