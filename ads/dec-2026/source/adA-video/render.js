// node render.js feed|story  -> frames/<fmt>/f0000.jpg … (30 fps, 10 s)
const { chromium } = require('playwright'); const fs = require('fs');
(async () => {
  const fmt = process.argv[2], h = fmt === 'feed' ? 1350 : 1920, dir = `${process.argv[3]}/${fmt}`;
  fs.mkdirSync(dir, { recursive: true });
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1080, height: h }, deviceScaleFactor: 1 });
  await p.goto('file://' + __dirname + `/${fmt}.html`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000);
  for (let i = 0; i < 300; i++) {
    await p.evaluate(t => window.render(t), i / 30);
    await p.screenshot({ path: `${dir}/f${String(i).padStart(4, '0')}.jpg`, type: 'jpeg', quality: 95 });
  }
  await b.close();
})();
