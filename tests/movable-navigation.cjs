const {chromium}=require('playwright-core');
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const root=path.join(__dirname,'..');
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe',headless:true});
 try{
  const page=await browser.newPage();
  await page.route('http://navigation.test/**',r=>r.fulfill({contentType:'text/html',body:'<html><body></body></html>'}));await page.goto('http://navigation.test/');
  async function load(account){
   const css=['app.css','design-system.css'].map(f=>fs.readFileSync(path.join(root,'assets',f),'utf8')).join('\n');
   await page.setContent(`<style>${css}</style><div class="app"><aside class="sidebar"><nav class="nav"><a class="nav-item" href="#profile">Profile</a><a class="nav-item" href="#jobs">Jobs</a><a class="nav-item" href="#logs">Logs</a></nav></aside><main class="main">Content</main></div>`);
   await page.evaluate(({account,code})=>{const s=document.createElement('script');s.dataset.account=account;s.textContent=code;document.body.append(s);},{account,code:fs.readFileSync(path.join(root,'assets/movable-navigation.js'),'utf8')});
  }
  const order=()=>page.locator('.nav-item').evaluateAll(items=>items.map(i=>i.dataset.menuLabel));
  await load('admin');
  const sidebar=await page.locator('.sidebar').boundingBox();
  const start=await page.locator('.navigation-item-handle').first().boundingBox(),end=await page.locator('.nav-item').nth(2).boundingBox();
  await page.mouse.move(start.x+12,start.y+12);await page.mouse.down();await page.mouse.move(end.x+end.width/2,end.y+end.height-5,{steps:8});await page.mouse.up();
  assert.deepEqual(await order(),['Jobs','Logs','Profile'],'drag reorders buttons');
  assert.deepEqual(await page.locator('.sidebar').boundingBox(),sidebar,'navbar stays in place');
  await load('admin');assert.deepEqual(await order(),['Jobs','Logs','Profile'],'saved order restored');
  await load('technician');assert.deepEqual(await order(),['Profile','Jobs','Logs'],'accounts are independent');
  await page.locator('.navigation-item-handle').first().focus();await page.keyboard.press('ArrowDown');assert.deepEqual(await order(),['Jobs','Profile','Logs'],'keyboard reorders');
  await page.getByRole('button',{name:'Reset menu order'}).click();assert.deepEqual(await order(),['Profile','Jobs','Logs'],'reset restores order');
  await page.setViewportSize({width:390,height:844});await load('subscriber');
  await page.locator('.navigation-item-handle').first().evaluate(handle=>{
   handle.setPointerCapture=()=>{};const a=handle.getBoundingClientRect(),b=document.querySelectorAll('.nav-item')[1].getBoundingClientRect();
   handle.dispatchEvent(new PointerEvent('pointerdown',{bubbles:true,pointerId:3,pointerType:'touch',isPrimary:true,button:0,clientX:a.x+5,clientY:a.y+5}));
   document.dispatchEvent(new PointerEvent('pointermove',{bubbles:true,pointerId:3,pointerType:'touch',clientX:b.right-3,clientY:b.y+10}));
   document.dispatchEvent(new PointerEvent('pointerup',{bubbles:true,pointerId:3,pointerType:'touch'}));
  });assert.deepEqual(await order(),['Jobs','Profile','Logs'],'mobile touch events reorder');
  await page.locator('.nav-item').first().click({position:{x:15,y:15}});assert.equal(new URL(page.url()).hash,'#jobs','links still navigate');
  console.log('PASS: button drag, fixed navbar location, persistence, account isolation, keyboard, reset, mobile touch events, links');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
