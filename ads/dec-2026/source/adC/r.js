const {chromium}=require('playwright');(async()=>{const b=await chromium.launch();
for (const [f,h] of [['feed',1350],['story',1920]]){const p=await b.newPage({viewport:{width:1080,height:h},deviceScaleFactor:1});await p.goto('file://'+process.cwd()+'/'+f+'.html',{waitUntil:'networkidle'});await p.waitForTimeout(2500);await p.screenshot({path:f+'.png'});}
await b.close();})();
