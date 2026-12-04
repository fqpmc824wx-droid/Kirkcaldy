// Renders the Facebook community-group post (text only, QR -> ?src=fbgroups) at 2x into this folder.
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch();
  for (const [fmt, out, H] of [['sq', 'post-1080x1080.png', 1080], ['tall', 'post-1080x1350.png', 1350]]) {
    const p = await b.newPage({ viewport: { width: 1080, height: H }, deviceScaleFactor: 2 });
    await p.goto('file://' + __dirname + `/post.html?fmt=${fmt}`, { waitUntil: 'networkidle' });
    console.log(out, JSON.stringify(await p.evaluate(() => window.layout())));
    await p.screenshot({ path: __dirname + '/' + out, clip: { x: 0, y: 0, width: 1080, height: H } });
    await p.close();
  }
  await b.close();
})();
