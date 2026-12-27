import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdtemp,writeFile,readFile,mkdir} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {chromium,expect} from '@playwright/test';
const scratch=await mkdtemp(path.join(tmpdir(),'zulors-packaged-test-'));
const env={...process.env,APP_ENV:'testing',APP_KEY:'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',APP_URL:'https://zulors.com',DB_CONNECTION:'sqlite',DB_DATABASE:path.join(scratch,'database.sqlite'),AD_BUILDER_TEST_DIR:scratch,CACHE_STORE:'array',SESSION_DRIVER:'array',BROADCAST_CONNECTION:'null',QUEUE_CONNECTION:'sync',BACKUP_EMAIL:'tests@example.test',MAIL_FROM_ADDRESS:'tests@example.test',MAIL_MAILER:'array'};
await writeFile(env.DB_DATABASE,'');
const setupOutput=execFileSync('php',['tests/browser/packaged-shell-fixture.php'],{env,stdio:'pipe'});
if(setupOutput.toString().includes('Exception'))throw new Error(setupOutput.toString());
const fixture=JSON.parse(await readFile(path.join(scratch,'shell-fixture.json'),'utf8'));
const root=path.resolve('android/LocalAndroidPreview/build/packaged-web');
const browser=await chromium.launch({executablePath:'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'});
const reports=[];
try {
 for(const scenario of ['cached-offline','verified','viewer-changed','policy-changed','disabled','unsupported','storage-denied','empty-cache','blocked','guest','recover-online','legacy-provider','dark']) {
  const context=await browser.newContext({viewport:{width:393,height:851},deviceScaleFactor:1,isMobile:true});
  const page=await context.newPage();const errors=[];const native=[];const api=[];
  page.on('pageerror',e=>{errors.push(e.message);console.log('PAGE_ERROR',scenario,e.message);});
  page.on('console',message=>{if(message.type()==='error') console.log('CONSOLE',scenario,message.text());});
  await page.exposeFunction('recordNative', (name,detail)=>native.push({name,detail}));
  let release;const gate=new Promise(resolve=>release=resolve);
  const config=structuredClone(fixture.configuration);
  if(scenario==='viewer-changed') config.auth.user.id+=1000;
  if(scenario==='policy-changed') config.feed_policy_version+='-changed';
  if(scenario==='disabled')config.enabled=false;
  if(scenario==='guest')config.auth={status:false,user:null};
  let configurationRequests=0;
  const snapshot={schema:1,timestamp:Date.now(),viewer:String(fixture.configuration.auth.user.id),user:fixture.configuration.auth.user,policy:fixture.configuration.feed_policy_version,embeds:structuredClone(fixture.configuration.embeds),realtime:fixture.configuration.realtime,posts:[fixture.post]};
  if(scenario==='dark'){snapshot.embeds.theme='dark';snapshot.embeds.theme_preference='dark';config.embeds.theme='dark';config.embeds.theme_preference='dark';}
  await page.addInitScript(({snapshot,denied,empty,legacy})=>{
   if(legacy)AbortSignal.timeout=undefined;
   if(!empty)localStorage.setItem('zulors.android.shell.v1',JSON.stringify(snapshot));
   if(denied)Object.defineProperty(window,'localStorage',{get(){throw new Error('Storage denied');}});
   window.ZulorsStartup={launchContext:()=> 'cold_home',performanceContext:()=> '{}',firstVisualReady:d=>window.recordNative('visual',JSON.parse(d)),homeContentReady:()=>{},homeInteractiveReady:d=>window.recordNative('interactive',JSON.parse(d)),setPackagedShellEnabled:e=>window.recordNative('enabled',e),packagedShellFallback:r=>window.recordNative('fallback',r)};
  },{snapshot,denied:scenario==='storage-denied',empty:scenario==='empty-cache',legacy:scenario==='legacy-provider'});
  await page.route('**/*',async route=>{
   const url=new URL(route.request().url());
   if(url.pathname.startsWith('/__zulors_app__/')) {
    const name=decodeURIComponent(url.pathname.slice('/__zulors_app__/'.length));const file=path.resolve(root,name);
    if(!file.startsWith(root+path.sep))return route.fulfill({status:404});
    const type={'.js':'application/javascript','.css':'text/css','.html':'text/html','.json':'application/json','.ttf':'font/ttf','.png':'image/png'}[path.extname(file)]||'application/octet-stream';
    return route.fulfill({body:await readFile(file),contentType:type});
   }
   if(url.pathname==='/api/bootstrap/app-shell') {
    configurationRequests++;
    if(['cached-offline','verified','recover-online','legacy-provider','dark'].includes(scenario) && configurationRequests===1)await gate;
    if(scenario==='cached-offline' || (scenario==='recover-online' && configurationRequests===1))return route.abort();
    return route.fulfill({status:scenario==='unsupported'?404:(scenario==='blocked'?403:200),json:{data:config}});
   }
   api.push(url.pathname);
   if(url.pathname.startsWith('/api/'))return route.fulfill({json:{data:[],meta:{has_more:false}}});
   return route.fulfill({status:200,contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"/>'});
  });
  await page.goto('https://zulors.com/__zulors_app__/index.html',{waitUntil:'domcontentloaded'});
  if(['cached-offline','verified','recover-online','legacy-provider','dark'].includes(scenario)) {
   try { await expect(page.getByText('Packaged cached Home fixture',{exact:true})).toBeVisible({timeout:15000}); } catch(e) {console.log('DEBUG',JSON.stringify({native,errors,api,body:await page.locator('body').innerText()}));throw e;}
   await expect(page.locator('[data-zulors-home]')).toHaveAttribute('aria-label','Home feed ready',{timeout:15000});
   assert.equal(api.filter(x=>x.startsWith('/api/')).length,0,'Private requests must wait for session verification');
   assert.ok(native.some(x=>x.name==='interactive'));
   if(scenario==='dark')assert.equal(await page.locator('html').getAttribute('data-theme'),'dark');
   release();
   if(scenario==='recover-online') {
    await expect.poll(()=>page.evaluate(()=>window.__zulorsPackaged.session)).toBe('unavailable');
    await page.evaluate(()=>window.dispatchEvent(new Event('online')));
    await expect.poll(()=>page.evaluate(()=>window.__zulorsPackaged.session)).toBe('verified');
   }
   if(scenario==='verified') {
    await expect.poll(()=>native.some(x=>x.name==='enabled')).toBeTruthy();
    await page.locator('.mobile-safe-navbar button[aria-label="Home"]').click();
    await page.getByRole('button',{name:'Reels',exact:true}).click();
    await page.waitForURL(url=>url.pathname.startsWith('/explore/reels'));
    await expect(page.locator('.mobile-reels-viewport')).toBeVisible();
    const reelsButton=page.getByRole('button',{name:'Reels',exact:true});
    await expect(reelsButton).toHaveAttribute('aria-current','page');
    const reelsPath=page.url();
    await reelsButton.click();
    assert.equal(page.url(),reelsPath,'Packaged shell reselect preserves Reels');
    await page.locator('.mobile-safe-navbar button[aria-label="Home"]').click();
   }
  } else {
   release();
   if(scenario==='empty-cache')await expect.poll(()=>native.some(x=>x.name==='visual'),{timeout:10000}).toBeTruthy();
   else if(scenario==='guest')await expect.poll(()=>native.some(x=>x.name==='fallback') || page.url().includes('/auth/login'),{timeout:10000}).toBeTruthy();
   else await expect.poll(()=>native.some(x=>x.name==='fallback'),{timeout:10000}).toBeTruthy();
  }
  assert.deepEqual(errors,[],scenario+': no uncaught browser errors');
  reports.push({scenario,passed:true,events:native.map(x=>x.name)});
  console.log('PASSED',scenario);
  await context.close();
 }
 await mkdir('android/LocalAndroidPreview/build/device-startup-check',{recursive:true});
 await writeFile('android/LocalAndroidPreview/build/device-startup-check/packaged-browser.json',JSON.stringify(reports,null,2));
 console.log(JSON.stringify(reports,null,2));
} finally {await browser.close();}
