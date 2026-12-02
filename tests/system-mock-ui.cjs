const {chromium}=require('playwright-core');const assert=require('node:assert/strict');
(async()=>{
 const base=process.env.SYSTEM_MOCK_TEST_BASE;if(!/^http:\/\/127\.0\.0\.1:\d+$/.test(base||''))throw new Error('Use isolated test runner.');
 const browser=await chromium.launch({executablePath:process.env.CHROME_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe',headless:true});
 try{
  const context=await browser.newContext();await context.addCookies([{name:'PHPSESSID',value:process.env.SYSTEM_MOCK_TEST_SESSION,url:base}]);const page=await context.newPage();const errors=[];page.on('pageerror',e=>errors.push(e.message));
  let mockToken=null;page.on('request',request=>{const token=request.headers()['x-geonet-mock'];if(token)mockToken=token;});
  await page.route('**/tile.openstreetmap.org/**',route=>route.abort());
  await page.goto(base+'/dashboard.php#settings');await page.locator('#napMockToggle').check();await page.locator('#systemMockBar').waitFor();
  await page.waitForFunction(()=>document.getElementById('napMockToggle').checked);
  await page.goto(base+'/announcements.php');await page.locator('#announcementForm [name=title]').fill('Browser mock announcement');await page.locator('#announcementForm [name=body]').fill('Temporary content');await page.getByRole('button',{name:'Send announcement',exact:true}).click();await page.getByRole('heading',{name:'Browser mock announcement',exact:true}).waitFor();
  const options=await page.locator('#systemMockAccount option').evaluateAll(options=>options.map(o=>({id:o.value,text:o.textContent})));
  const tech=options.find(o=>o.text.includes('Mock Technician'));const sub=options.find(o=>o.text.includes('Subscriber')&&o.text.includes('Mock '));assert(tech&&sub);
  await page.locator('#systemMockAccount').selectOption(tech.id);await page.getByRole('button',{name:'Open selected account',exact:true}).click();await page.waitForURL(base+'/technician.php');await page.locator('#systemMockBar').waitFor();
  await page.locator('#systemMockAccount').selectOption(sub.id);await page.getByRole('button',{name:'Open selected account',exact:true}).click();await page.waitForURL(base+'/subscriber.php');await page.locator('#systemMockBar').waitFor();
  await page.locator('#systemMockAccount').selectOption('guest');await page.getByRole('button',{name:'Open selected account',exact:true}).click();await page.waitForURL(base+'/signup.php');await page.locator('#systemMockBar').waitFor();
  await page.getByRole('button',{name:'Exit mock mode and discard changes',exact:true}).click();await page.waitForURL(base+'/dashboard.php#settings');await page.waitForFunction(()=>!document.getElementById('systemMockBar'));
  assert(mockToken,'mock pages attach their environment identity to requests');
  const late=await context.request.post(base+'/api/announcements.php',{headers:{'X-Geonet-Mock':mockToken},data:{title:'Late mock draft',body:'Must not reach live data',audience:'all',status:'published',csrfToken:'test-csrf'}});assert.equal(late.status(),409,'late mock requests cannot write to live data after exit');
  assert(!(await page.locator('#napMockToggle').isChecked()));
  await page.goto(base+'/announcements.php');await page.waitForFunction(()=>document.getElementById('announcementList').getAttribute('aria-busy')==='false');assert.equal(await page.getByRole('heading',{name:'Browser mock announcement',exact:true}).count(),0);
  await page.goto(base+'/dashboard.php#settings');await page.locator('#napMockToggle').check();await page.locator('#systemMockBar').waitFor();
  await page.waitForFunction(()=>document.getElementById('napMockToggle').checked);
  await page.getByRole('button',{name:'Exit mock mode and discard changes',exact:true}).click();
  await page.waitForFunction(()=>!document.getElementById('systemMockBar'));
  assert(!(await page.locator('#napMockToggle').isChecked()),'exit from the same dashboard URL reloads live settings');
  assert.deepEqual(errors,[]);console.log('PASS: full mock toggle, editable announcements, technician/subscriber previews and complete discard');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
