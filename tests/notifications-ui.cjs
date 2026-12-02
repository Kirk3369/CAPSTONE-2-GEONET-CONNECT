const {chromium}=require('playwright-core');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe',headless:true});
 try {
  const page=await browser.newPage();let gets=0,posts=0;
  let assigned={id:1,name:'Tech <one>'};
  await page.route('http://notifications.test/**',async route=>{
   if(route.request().url().endsWith('/api/notifications.php')){
    if(route.request().method()==='POST'){
     const body=route.request().postDataJSON();assert.equal(body.csrfToken,'test');assert.equal(body.technicianId,'2');posts++;
     assigned={id:2,name:'Tech two'};
    }else gets++;
    return route.fulfill({json:{ok:true,notifications:[],unread_count:0,assignment_technicians:[{id:1,full_name:'Tech <one>',availability:'available'},{id:2,full_name:'Tech two',availability:'available'}],activity:[
     {id:null,title:'Assigned repair',message:'Needs work',created_at:'2026-11-30T22:00:00',assignment:{kind:'interruption',id:1,assigned:!!assigned},assigned_technician:assigned},
     {id:null,title:'Unassigned repair',message:'Needs assignment',created_at:'2026-11-30T22:00:00',assignment:{kind:'interruption',id:2,assigned:false},assigned_technician:null}
    ]}});
   }
   return route.fulfill({contentType:'text/html',body:'<div data-notification-center data-csrf-token="test"><button class="notification-trigger">Notifications</button><section data-notification-panel hidden></section></div><section class="dashboard-notification-feed"><div data-notification-list></div></section>'});
  });
  await page.goto('http://notifications.test/');await page.addScriptTag({path:'assets/notifications.js'});
  await page.locator('.notification-technician-badge').waitFor();
  assert.equal(await page.locator('.has-assigned-technician').count(),1);
  assert.equal(await page.locator('.notification-technician-badge').textContent(),'Assigned technician: Tech <one>');
  assert.equal(await page.locator('.notification-technician-badge one').count(),0);
  assert.equal(await page.locator('.has-assigned-technician select').inputValue(),'1');
  const initial=gets;await page.evaluate(()=>window.dispatchEvent(new Event('geonet:refresh-notifications')));
  await page.waitForTimeout(150);assert(gets>initial,'preselected technician must not block refresh');
  await page.locator('.has-assigned-technician select').selectOption('2');
  await page.locator('.has-assigned-technician button[type=submit]').click();
  await page.waitForFunction(()=>document.querySelector('.notification-technician-badge').textContent==='Assigned technician: Tech two');
  assert.equal(posts,1);assert.equal(await page.locator('.has-assigned-technician select').inputValue(),'2');
  assigned=null;await page.locator('body').click({position:{x:1,y:1}});
  await page.evaluate(()=>window.dispatchEvent(new Event('geonet:refresh-notifications')));
  await page.waitForFunction(()=>!document.querySelector('.notification-technician-badge'));
  assert.equal(await page.locator('.has-assigned-technician').count(),0);
  console.log('PASS: assigned technician highlighting, safe names, preselection, reassignment and assignment removal');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
