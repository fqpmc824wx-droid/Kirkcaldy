const {chromium}=require('playwright');(async()=>{const b=await chromium.launch();const p=await b.newPage({viewport:{width:2160,height:2700}});
await p.goto('file://'+__dirname+'/feed.html');await p.evaluate(()=>document.fonts.ready);
await p.screenshot({path:'../../D2-new-dental-practice-4x5.png'});await b.close()})();
