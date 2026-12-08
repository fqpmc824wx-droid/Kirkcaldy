const {chromium}=require('playwright');
(async()=>{const b=await chromium.launch();
for (const [h,top,name] of [[1350,150,'feed'],[1920,420,'story']]){
 const p=await b.newPage({viewport:{width:1080,height:h}});
 await p.goto('file://'+process.cwd()+'/ad.html'); await p.addStyleTag({content:`body{--h:${h}px;--top:${top}px}`});
 await p.waitForTimeout(1500); await p.evaluate(()=>document.fonts.ready);
 const bb=await p.evaluate(()=>{const w=document.querySelector('.wrap').getBoundingClientRect();return [w.top,w.bottom]});
 console.log(name,bb); await p.screenshot({path:`over500-v2-${name}.png`}); }
await b.close();})();
