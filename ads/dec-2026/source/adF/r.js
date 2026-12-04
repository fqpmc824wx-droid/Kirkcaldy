const {chromium}=require('playwright');(async()=>{const b=await chromium.launch();
const p=await b.newPage({viewport:{width:1080,height:1350},deviceScaleFactor:1});await p.goto('file://'+process.cwd()+'/feed.html',{waitUntil:'networkidle'});await p.waitForTimeout(2500);await p.screenshot({path:'feed.png'});
await b.close();})();
