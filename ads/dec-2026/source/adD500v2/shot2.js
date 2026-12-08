const {chromium}=require('playwright'); const fs=require('fs');
const themes=JSON.parse(fs.readFileSync('themes.json')); const base=fs.readFileSync('ad-theme.html','utf8');
(async()=>{const b=await chromium.launch();
for (const [name,t] of Object.entries(themes)){
 fs.writeFileSync(`v-${name}.html`, base.replace('LOGO',t.logo));
 for (const [h,top,sz] of [[1350,150,'feed'],[1920,420,'story']]){
  const p=await b.newPage({viewport:{width:1080,height:h}});
  await p.goto('file://'+process.cwd()+`/v-${name}.html`);
  const vars=Object.entries(t).filter(([k])=>k!='logo').map(([k,v])=>`--${k}:${v}`).join(';');
  await p.addStyleTag({content:`body{--h:${h}px;--top:${top}px;${vars}}`});
  await p.waitForTimeout(1200); await p.evaluate(()=>document.fonts.ready);
  await p.screenshot({path:`over500-${name}-${sz}.png`}); await p.close(); }}
await b.close();})();
