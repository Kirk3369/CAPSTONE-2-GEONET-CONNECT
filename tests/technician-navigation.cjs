const {chromium}=require('playwright-core');
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe',headless:true});
 try{
 const page=await browser.newPage();
 await page.route('http://navigation.test/**',route=>route.fulfill({contentType:'text/html',body:'<html><body></body></html>'}));
 await page.goto('http://navigation.test/technician.php#logs');
 await page.setContent('<nav><a class="active" data-tech-view="jobs" href="#jobs" aria-current="page">My jobs</a><a data-tech-view="logs" href="#logs">Ticket logs</a><a data-tech-view="profile" href="#profile">Profile</a></nav><div class="content"><section class="view active" id="view-jobs"></section><section class="view" id="view-logs"></section><section class="view" id="view-profile"></section></div><script>window.GEONET_LOAD=new Promise(()=>{});</script>');
 await page.addScriptTag({content:fs.readFileSync(path.join(__dirname,'../assets/technician-navigation.js'),'utf8')});
 const active=()=>page.locator('[data-tech-view].active').getAttribute('data-tech-view');
 assert.equal(await active(),'logs','direct Ticket logs URL does not wait for data');
 assert.equal(await page.locator('.content .active').getAttribute('id'),'view-logs');
 await page.getByText('My jobs',{exact:true}).click();assert.equal(await active(),'jobs');
 await page.getByText('Ticket logs',{exact:true}).click();assert.equal(await active(),'logs');
 assert.equal(await page.locator('[aria-current="page"]').count(),1);
 await page.evaluate(()=>location.hash='#profile');await page.waitForFunction(()=>document.querySelector('[data-tech-view="profile"]').classList.contains('active'));
 assert.equal(await active(),'profile');
 await page.evaluate(()=>location.hash='#subscription-request-2');await page.waitForFunction(()=>document.querySelector('[data-tech-view="jobs"]').classList.contains('active'));
 console.log('PASS: direct logs URL, immediate tab clicks with pending data, active accessibility state, hash changes, request links');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
