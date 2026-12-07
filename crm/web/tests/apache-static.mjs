// The built front end under the REAL public_html/.htaccess (Apache + TLS, local only, needs root).
// Hostinger runs LiteSpeed, which honours the same .htaccess; this is the closest local check.
// Checks: SPA routes → index.html, the page CSP once (no duplicates), cache rules (shell no-cache,
// hashed assets immutable), MIME types (manifest, woff2, js), denied file types, and a real browser
// load over HTTPS: no CSP errors and the service worker caches the shell only.
// Run: npm run build && npm run stage && node tests/apache-static.mjs
import { createRequire } from 'node:module';
import { execFileSync, execSync } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import https from 'node:https';

const require = createRequire(import.meta.url);
const { chromium } = (() => { try { return require('playwright'); } catch { return require('/opt/node22/lib/node_modules/playwright'); } })();
const web = new URL('..', import.meta.url).pathname;
const rel = join(web, 'release');
if (!existsSync(join(rel, 'public_html/index.html'))) { console.error('Run npm run build && npm run stage first.'); process.exit(1); }
const apache = execSync('command -v apache2 || true').toString().trim();
if (!apache) { console.log('SKIP: apache2 not installed'); process.exit(0); }
const mods = '/usr/lib/apache2/modules';
const php = readdirSync(mods).find((f) => /^libphp8.*\.so$/.test(f));
const tmp = `/tmp/kd-fe-apache-${process.pid}`;
mkdirSync(tmp, { recursive: true });
cpSync(rel, join(tmp, 'site'), { recursive: true });
writeFileSync(join(tmp, 'site/public_html/dump.sql'), 'SELECT 1;');
writeFileSync(join(tmp, 'site/public_html/assets/data.json'), '{"x":1}');
execSync(`openssl req -x509 -newkey rsa:2048 -nodes -subj /CN=127.0.0.1 -days 2 -keyout ${tmp}/key.pem -out ${tmp}/cert.pem 2>/dev/null`);
execSync(`chown -R www-data:www-data ${tmp}`);
const site = join(tmp, 'site/public_html');
writeFileSync(join(tmp, 'httpd.conf'), `ServerRoot "/etc/apache2"
ServerName 127.0.0.1
Listen 127.0.0.1:18543
PidFile "${tmp}/httpd.pid"
ErrorLog "${tmp}/error.log"
LogLevel warn
LoadModule mpm_prefork_module ${mods}/mod_mpm_prefork.so
LoadModule authz_core_module ${mods}/mod_authz_core.so
LoadModule authz_host_module ${mods}/mod_authz_host.so
LoadModule dir_module ${mods}/mod_dir.so
LoadModule mime_module ${mods}/mod_mime.so
LoadModule rewrite_module ${mods}/mod_rewrite.so
LoadModule headers_module ${mods}/mod_headers.so
LoadModule env_module ${mods}/mod_env.so
LoadModule ssl_module ${mods}/mod_ssl.so
LoadModule socache_shmcb_module ${mods}/mod_socache_shmcb.so
${php ? `LoadModule php_module ${mods}/${php}` : ''}
User www-data
Group www-data
TypesConfig /etc/mime.types
SSLSessionCache "shmcb:${tmp}/ssl_cache(512000)"
<Directory />
  AllowOverride None
  Require all denied
</Directory>
<Directory "${site}">
  AllowOverride All
  Require all granted
</Directory>
${php ? '<FilesMatch "\\.php$">\n  SetHandler application/x-httpd-php\n</FilesMatch>' : ''}
<VirtualHost 127.0.0.1:18543>
  DocumentRoot "${site}"
  SSLEngine on
  SSLCertificateFile "${tmp}/cert.pem"
  SSLCertificateKeyFile "${tmp}/key.pem"
</VirtualHost>
`);
execFileSync(apache, ['-f', join(tmp, 'httpd.conf'), '-k', 'start']);
await new Promise((r) => setTimeout(r, 800));
const BASE = 'https://127.0.0.1:18543';
const get = (path) => new Promise((resolve, reject) => {
  https.get(BASE + path, { rejectUnauthorized: false }, (res) => {
    let body = '';
    res.on('data', (c) => { body += c; });
    res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, raw: res.rawHeaders, body }));
  }).on('error', reject);
});
const results = [];
let failed = 0;
const check = (n, ok, extra = '') => { results.push(`${ok ? 'PASS' : 'FAIL'}  ${n}${extra ? ` (${extra})` : ''}`); if (!ok) failed++; };
const count = (r, name) => r.raw.filter((h, i) => i % 2 === 0 && h.toLowerCase() === name).length;
try {
  const root = await get('/');
  check('/ → index.html with the page CSP', root.status === 200 && root.body.includes('<div id="app">') && (root.headers['content-security-policy'] || '').includes("script-src 'self'"));
  check('CSP header sent once', count(root, 'content-security-policy') === 1, String(count(root, 'content-security-policy')));
  check('index.html is no-cache', root.headers['cache-control'] === 'no-cache', root.headers['cache-control']);
  check('HSTS on https', (root.headers['strict-transport-security'] || '').includes('max-age=31536000'));
  for (const p of ['/login', '/invite/AbCdEf123_-']) { // /h (never built) removed, V1.2 C9
    const r = await get(p);
    check(`SPA path ${p} → index.html`, r.status === 200 && r.body.includes('<div id="app">'), String(r.status));
  }
  const js = root.body.match(/src="(\/assets\/app-[^"]+\.js)"/)[1];
  const css = root.body.match(/href="(\/assets\/style-[^"]+\.css)"/)[1];
  const rj = await get(js);
  check('hashed JS: immutable, text/javascript', rj.status === 200 && /immutable/.test(rj.headers['cache-control'] || '') && /javascript/.test(rj.headers['content-type'] || ''), `${rj.headers['cache-control']} ${rj.headers['content-type']}`);
  const rc = await get(css);
  check('hashed CSS: immutable, text/css', rc.status === 200 && /immutable/.test(rc.headers['cache-control'] || '') && /text\/css/.test(rc.headers['content-type'] || ''));
  const font = readdirSync(join(site, 'assets/fonts'))[0];
  const rf = await get(`/assets/fonts/${font}`);
  check('self-hosted woff2: font/woff2, immutable', rf.status === 200 && rf.headers['content-type'] === 'font/woff2' && /immutable/.test(rf.headers['cache-control'] || ''), `${rf.headers['content-type']}`);
  const rm = await get('/manifest.webmanifest');
  check('manifest.webmanifest: application/manifest+json, no-cache', rm.status === 200 && /manifest\+json/.test(rm.headers['content-type'] || '') && rm.headers['cache-control'] === 'no-cache', `${rm.headers['content-type']}`);
  const rs = await get('/sw.js');
  check('sw.js: javascript, no-cache', rs.status === 200 && /javascript/.test(rs.headers['content-type'] || '') && rs.headers['cache-control'] === 'no-cache');
  check('favicon.svg served', (await get('/favicon.svg')).status === 200);
  check('PWA icon served', (await get('/icons/maskable-512.png')).status === 200);
  check('.json is denied', (await get('/assets/data.json')).status === 403);
  check('.sql is denied', (await get('/dump.sql')).status === 403);
  check('dotfiles are denied', (await get('/.htaccess')).status === 403);

  // --ignore-certificate-errors lets Chromium fetch the service-worker script behind the self-signed test
  // certificate (ignoreHTTPSErrors alone covers pages, not SW script fetches), so the SW is checked for real here.
  const browser = await chromium.launch({ args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 }, isMobile: true });
  const outbound = [];
  await ctx.route('**/*', (r) => (r.request().url().startsWith(BASE) ? r.fallback() : (outbound.push(r.request().url()), r.abort())));
  const page = await ctx.newPage();
  const errs = [];
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errs.push(m.text()); });
  page.on('pageerror', (e) => errs.push(e.message));
  await page.goto(BASE + '/');
  await page.waitForTimeout(2500);
  const text = await page.locator('body').innerText();
  check('the app boots under Apache (API not installed here → the server says so)', /not installed yet/.test(text), text.slice(0, 80).replace(/\n/g, ' '));
  const sw = await page.evaluate(async () => {
    const reg = await navigator.serviceWorker.getRegistration();
    await new Promise((r) => setTimeout(r, 1000));
    const urls = [];
    for (const k of await caches.keys()) for (const r of await (await caches.open(k)).keys()) urls.push(new URL(r.url).pathname);
    return { reg: !!reg, urls };
  });
  const certErr = errs.some((e) => /(SSL certificate|unknown) error occurred when fetching the script/.test(e));
  if (certErr && !sw.reg) {
    results.push('SKIP  service worker over https: Chromium refuses SW scripts behind this self-signed test certificate (the SW is checked over 127.0.0.1 in tests/smoke.mjs)');
  } else {
    check('service worker registers over https', sw.reg);
    check('SW cache: the shell only, nothing under /api/', sw.urls.length > 3 && !sw.urls.some((u) => u.startsWith('/api')), `${sw.urls.length} files`);
  }
  const otherErrs = errs.filter((e) => !(certErr && !sw.reg && /(SSL certificate|unknown) error occurred when fetching the script/.test(e)));
  check('no console/CSP errors', otherErrs.length === 0, otherErrs.slice(0, 3).join(' | '));
  check('no request left 127.0.0.1', outbound.length === 0, outbound.join(', '));
  await browser.close();
} catch (e) {
  failed++; results.push('FAIL  exception ' + e.message);
} finally {
  try { execFileSync(apache, ['-f', join(tmp, 'httpd.conf'), '-k', 'stop']); } catch { /* */ }
  await new Promise((r) => setTimeout(r, 500));
  rmSync(tmp, { recursive: true, force: true });
  console.log(results.join('\n'));
  console.log(`\n${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
}
