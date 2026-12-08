// Renders the v2 Meta creatives at 2x into this folder.
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch();
  for (const v of ['text','map','family']) for (const [fmt,H,tag] of [['feed',1350,'feed-4x5'],['story',1920,'story-9x16']]) {
    const p = await b.newPage({ viewport: { width: 1080, height: H }, deviceScaleFactor: 2 });
    await p.goto('file://' + __dirname + `/ad2.html?v=${v}&fmt=${fmt}`, { waitUntil: 'networkidle' });
    console.log(v, fmt, JSON.stringify(await p.evaluate(() => window.layout())));
    await p.screenshot({ path: __dirname + `/v2-${v}-${tag}.png`, clip: { x: 0, y: 0, width: 1080, height: H } });
    await p.close();
  }
  await b.close();
})();
