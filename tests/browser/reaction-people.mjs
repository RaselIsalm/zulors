import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { mkdtemp, readFile, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { build, preview } from 'vite';
import vue from '@vitejs/plugin-vue';
import { chromium } from 'playwright';

const root = fileURLToPath(new URL('../../', import.meta.url));
const scratch = await mkdtemp(path.join(tmpdir(), 'zulors-reaction-people-'));
await mkdir(path.join(root,'.local/reaction-people'),{recursive:true});
const manifest = JSON.parse(await readFile(path.join(root, 'public/build/manifest.json'), 'utf8'));
const legacyManifest = process.env.REACTION_LEGACY_CSS === '1'
    ? JSON.parse(await readFile(path.join(root, 'public/build/legacy-css.json'), 'utf8'))
    : null;
await build({configFile:false, envFile:false, publicDir:false, root, plugins:[vue()], resolve:{dedupe:['vue'],alias:{'@':path.join(root,'resources/js/spa'),'@M':path.join(root,'resources/js/spa/apps/mobile')}}, build:{outDir:scratch,rollupOptions:{input:path.join(root,'tests/browser/reaction-people.html')}},logLevel:'error'});
const server = await preview({configFile:false,envFile:false,root,build:{outDir:scratch},preview:{host:'127.0.0.1',port:0}});
let browser;
const image = 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48"><rect width="48" height="48" fill="teal"/></svg>';
try {
    browser = await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH ? {executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH} : {})});
    let cases = 0;
    for (const [width,height] of [[320,568],[390,844],[430,932],[768,600],[1280,800],[390,440],[844,390]]) {
        for (const dark of [false,true]) {
            const page = await browser.newPage({viewport:{width,height},hasTouch:width<1024,isMobile:width<1024});
            const errors = []; page.on('pageerror', e => errors.push(e.message));
            const requests = []; let followed = false;
            await page.route('**/emoji/*.png', async route => route.fulfill({contentType:'image/png',body:await readFile(path.join(root,'public/assets/emoji/img-apple-64/1f44d.png'))}));
            const person = i => ({id:i+2,name:i===0?'বাংলা নাম এবং একটি অনেক বড় নাম '.repeat(3):`Person ${i}`,username:`person_${i}`,avatar_url:image,verified:i===0,reactions:['1f44d'],relationship:{following:i===1 || i===2 || (i===0 && followed),requested:i===3,can_follow:i!==4,observed_at:Date.now()},permissions:{can_follow:i!==4,can_message:i===1 || (i===0 && followed)},story:i===0?{uuid:'visible-story',is_seen:false,expires_at:Math.floor(Date.now()/1000)+3600}:null});
            await page.route('**/api/timeline/post/fixture/reactions*', async route => {
                const q = new URL(route.request().url()).searchParams; requests.push(q.toString());
                let data = Array.from({length:65},(_,i)=>person(i));
                if(q.get('user_id')) data = data.filter(p=>p.id===Number(q.get('user_id')));
                if(q.get('q')) data = data.filter(p=>p.username.includes(q.get('q')));
                const count=data.length, offset=Number(q.get('cursor')||0); data=data.slice(offset,offset+30);
                await route.fulfill({json:{data,meta:{people_count:65,matching_count:count,reactions:[{unified_id:'1f44d',image_url:image,total:65}],test_count:5,next_cursor:offset+30<count?String(offset+30):null}}});
            });
            await page.route('**/api/relations/follow/user', route => { followed = !followed; return route.fulfill({json:{data:{relationship:{follow:{following:followed,requested:false,observed_at:Date.now()}}}}}); });
            await page.route('**/api/messenger/chats/create', route => route.fulfill({json:{data:{chat_id:'existing-chat'}}}));
            if(width===390 && height===844 && !dark) await page.route('**/ReactionPeopleList-*.js', async route => { await new Promise(resolve=>setTimeout(resolve,800)); await route.continue(); });
            await page.goto(`http://127.0.0.1:${server.httpServer.address().port}/tests/browser/reaction-people.html`);
            const stylesheet = legacyManifest
                ? legacyManifest[dark ? 'resources/css/spa/apps/mobile/dark/main.css' : 'resources/css/spa/apps/mobile/main.css']
                : manifest['resources/css/spa/apps/mobile/main.css'].file;
            await page.addStyleTag({path:path.join(root,'public/build',stylesheet)});
            if (legacyManifest) await page.locator('html').evaluate(element => element.classList.add('zulors-android-app'));
            await page.evaluate(dark=>{ document.documentElement.dataset.theme=dark?'dark':'light'; document.body.dataset.theme=dark?'dark':'light'; },dark);
            await page.addStyleTag({content:'html,body{margin:0}'});
            await page.locator('.reaction-people-trigger').first().click();
            if(width===390 && height===844 && !dark) {
                await page.locator('.reaction-people-pending').waitFor();
                await page.getByRole('button',{name:'Close',exact:true}).click();
                assert.equal(await page.getByRole('dialog').count(),0,'Slow module loading remains closeable');
                await page.locator('.reaction-people-trigger').first().click();
            }
            await page.getByRole('dialog').waitFor();
            await page.getByRole('button',{name:'Follow',exact:true}).first().waitFor();
            assert.equal(await page.evaluate(()=>window.reactionToggles),0,'Count click must not toggle reactions');
            assert.equal(await page.locator('.reaction-people-row').count(),30);
            const rows = page.locator('.reaction-people-row');
            assert.equal(await rows.nth(1).getByRole('button',{name:'Message',exact:true}).count(),1,'Fresh followed user exposes Message despite stale cached state');
            assert.equal(await rows.nth(2).getByRole('button',{name:'Message',exact:true}).count(),0,'Privacy-denied follows must not expose Message');
            assert.equal(await rows.nth(3).getByRole('button',{name:'Requested',exact:true}).count(),1,'Pending approval remains requested');
            assert.equal(await rows.nth(4).locator('.reaction-people-action button').count(),0,'Own row has no Follow or Message');
            assert.equal(await rows.first().locator('.reaction-people-identity img').count(),0,'Identity stays compact without reaction details');
            const labelCenter = await rows.first().locator('.reaction-people-action button').evaluate(button => {
                const a=button.getBoundingClientRect(), b=button.querySelector('span').getBoundingClientRect();
                return Math.abs(a.y+a.height/2-b.y-b.height/2);
            });
            assert.ok(labelCenter<=2,`Follow label vertically centered (${labelCenter}px)`);
            await page.waitForTimeout(180);
            assert.ok(await page.locator('.reaction-people-close svg').evaluate(el=>el.innerHTML.length>20),'Existing close SVG renders');
            assert.ok(await page.locator('.reaction-people-search svg').evaluate(el=>el.innerHTML.length>20),'Existing search SVG renders');
            const bounds = await page.getByRole('dialog').boundingBox();
            assert.ok(bounds.x>=-1&&bounds.y>=-1&&bounds.x+bounds.width<=width+1&&bounds.y+bounds.height<=height+1,`Dialog fits ${width}x${height}: ${JSON.stringify(bounds)}`);
            const overflow = await page.evaluate(()=>document.querySelector('.reaction-people-dialog').scrollWidth-document.querySelector('.reaction-people-dialog').clientWidth);
            assert.ok(overflow<=1,'No horizontal overflow');
            const spacing = await page.locator('.reaction-people-dialog').evaluate(dialog => {
                const header = dialog.querySelector('.reaction-people-header');
                const rows = dialog.querySelector('.reaction-people-rows');
                const search = dialog.querySelector('.reaction-people-search');
                return { header: parseFloat(getComputedStyle(header).paddingLeft), rows: parseFloat(getComputedStyle(rows).paddingLeft), search: parseFloat(getComputedStyle(search).paddingLeft) };
            });
            assert.ok(spacing.header >= 12 && spacing.rows >= 12 && spacing.search >= 10,
                `Reaction sheet keeps its side spacing: ${JSON.stringify(spacing)}`);
            if(width===390 && height===440) {
                await page.addStyleTag({content:'html{font-size:200%}'});
                await page.getByRole('button',{name:'Close',exact:true}).scrollIntoViewIfNeeded();
                const closeBounds=await page.getByRole('button',{name:'Close',exact:true}).boundingBox();
                assert.ok(closeBounds.y>=0 && closeBounds.y+closeBounds.height<=height,'Close reachable at 200% font');
            }
            if(width===390 && height===844) await page.screenshot({path:path.join(root,`.local/reaction-people/${dark?'dark':'light'}.png`)});
            await page.getByRole('searchbox').fill('person_64');
            await page.waitForFunction(()=>document.querySelectorAll('.reaction-people-row').length===1);
            assert.ok((await page.locator('.reaction-people-row').innerText()).includes('person_64'));
            await page.getByRole('searchbox').fill('does-not-exist');
            await page.getByText('No matching people found.').waitFor();
            await page.getByRole('searchbox').fill('');
            await page.waitForFunction(()=>document.querySelectorAll('.reaction-people-row').length===30);
            await page.locator('.reaction-people-scroll').evaluate(el=>el.scrollTop=el.scrollHeight);
            await page.waitForFunction(()=>document.querySelectorAll('.reaction-people-row').length>=60);
            await page.getByRole('button',{name:'Close',exact:true}).click();
            assert.equal(await page.getByRole('dialog').count(),0);
            await page.locator('.reel-trigger button').click();
            await page.getByRole('button',{name:'Message',exact:true}).first().waitFor();
            await page.keyboard.press('Escape');
            assert.equal(await page.getByRole('dialog').count(),0);
            assert.deepEqual(await page.evaluate(()=>window.visibilityEvents),width===390 && height===844 && !dark ? [true,false,true,false,true,false] : [true,false,true,false]);
            assert.deepEqual(errors,[]); assert.deepEqual(await page.evaluate(()=>window.fixtureErrors),[]);
            assert.ok(requests.some(q=>q.includes('cursor=30')));
            if (width === 390 && height === 844 && !dark) {
                await page.locator('.reel-trigger button').click();
                await page.locator('.reaction-people-row').first().getByRole('button',{name:'Follow',exact:true}).click();
                await page.locator('.reaction-people-row').first().getByRole('button',{name:'Message',exact:true}).waitFor();
                await page.getByRole('button',{name:'Message',exact:true}).first().click();
                await page.waitForFunction(()=>window.fixtureRoute==='/messenger/c/existing-chat');
                await page.locator('.reel-trigger button').click();
                await page.locator('.reaction-people-row').first().locator('.reaction-people-avatar').click();
                await page.waitForFunction(()=>window.fixtureRoute==='/@person_0');
                for (const part of ['.reaction-people-name','.reaction-people-identity > span:nth-child(2)']) {
                    await page.locator('.reel-trigger button').click();
                    await page.locator('.reaction-people-row').first().locator(part).click();
                    await page.waitForFunction(()=>window.fixtureRoute==='/@person_0');
                    assert.equal(await page.getByRole('dialog').count(),0,'Identity link closes list and opens profile');
                }
                const emoji = page.locator('button[aria-label="1f44d"] img').first();
                await emoji.click();
                assert.equal(await page.evaluate(()=>window.reactionToggles),1,'Emoji tap toggles once');
                const box=await emoji.boundingBox();
                await page.mouse.move(box.x+box.width/2,box.y+box.height/2);
                await page.mouse.down(); await page.waitForTimeout(420); await page.mouse.up();
                assert.equal(await page.evaluate(()=>window.reactionPickerOpens),1,'Long press opens picker');
                assert.equal(await page.evaluate(()=>window.reactionToggles),1,'Long press release does not toggle');
                await page.mouse.down(); await page.mouse.move(box.x+box.width/2,box.y+box.height/2+24); await page.waitForTimeout(420); await page.mouse.up();
                assert.equal(await page.evaluate(()=>window.reactionPickerOpens),1,'Scrolling cancels long press');
                const counter=await page.locator('.reel-trigger button').boundingBox();
                await page.mouse.move(counter.x+counter.width/2,counter.y+counter.height/2);
                await page.mouse.down(); await page.waitForTimeout(420); await page.mouse.up();
                await page.locator('.reaction-people-row').first().waitFor();
                await page.getByRole('button',{name:'Close',exact:true}).click();
            }
            await page.close(); cases++;
        }
    }
    console.log(`Reaction people: ${cases} viewport/theme cases passed; count/toggle separation, search, empty state, pagination, fit, close and Reels trigger.`);
} finally { await browser?.close(); await new Promise(resolve=>server.httpServer.close(resolve)); await rm(scratch,{recursive:true,force:true}); }
