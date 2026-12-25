// Shared by the browser parts of the API gallery suite: the fixture, the image stubs and one administrator page.
// Every part is a process with a browser of its own.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';
import {revealEditorButton} from '../support/editor-menus.mjs';
import {oneLoginAtATime} from '../support/one-login.mjs';
export const env=Object.fromEntries(readFileSync('.artifacts/integration/runtime.env','utf8').split('\n').filter(l=>l.includes('=')).map(l=>[l.slice(0,l.indexOf('=')),l.slice(l.indexOf('=')+1)]));
export const fixture=JSON.parse(readFileSync('.artifacts/api-gallery/integration-report.json','utf8'));
export const base=`http://127.0.0.1:${env.WP_TEST_PORT}`;
export const browser=await launchFixtureBrowser({headless:true});
// Capture static layouts; animated navigation has its own Chromium/WebKit suite.
const context=await browser.newContext({viewport:{width:1440,height:1000},reducedMotion:'reduce'});
// Stub only external image transport; the picker, media import, SQL and editor run unchanged.
export async function providerImages(target) {
 await target.route('https://api.kolodahearthstone.com/uploads/hs-gallery-fixture/*',route=>route.fulfill({status:200,contentType:'image/png',body:readFileSync('.artifacts/integration/site/wp-content/uploads/hs-gallery-fixture.png')}));
 await target.route('https://hearthstone.wiki.gg/wiki/Special:Redirect/file/TEST_DIAMOND_*',route=>route.fulfill({status:301,headers:{location:route.request().url().replace('/wiki/Special:Redirect/file/','/images/'),'cross-origin-resource-policy':'same-origin'}}));
 await target.route('https://hearthstone.wiki.gg/images/TEST_DIAMOND_*',route=>route.fulfill({status:200,contentType:'image/png',body:readFileSync('.artifacts/integration/site/wp-content/uploads/hs-gallery-fixture.png')}));
}
await providerImages(context);
export const page=await context.newPage();
export const report={errors:[],layouts:[],request_errors:[]};
mkdirSync('.artifacts/api-gallery/screenshots',{recursive:true});
page.on('pageerror',e=>report.errors.push(e.message.slice(0,200)));
export function observeResponses(target) {
 target.on('response',async response=>{
  if(response.status()>=400&&response.url().includes('/admin-ajax.php')) {
   let message='';try{message=(await response.json()).data?.message||'';}catch{}
   report.request_errors.push({status:response.status(),message:message.slice(0,160)});
  }
 });
}
observeResponses(page);
export const initialized=()=>page.waitForFunction(()=>window.tinymce?.get('content')?.initialized);

// Opens the test article with a loaded picker, where both parts start.
export async function openPicker() {
 await page.goto(`${base}/wp-login.php`);
 await page.waitForFunction(()=>document.activeElement?.id==='user_login');
 await page.getByLabel('Username or Email Address').fill(env.WP_TEST_ADMIN_USER);
 await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
 await oneLoginAtATime(async()=>{
  await page.getByRole('button',{name:'Log In',exact:true}).click();
  await page.waitForURL(/\/wp-admin\//);
 });
 await page.goto(`${base}/wp-admin/post.php?post=${fixture.post_id}&action=edit`);
 await initialized();
 await (await revealEditorButton(page.getByRole('button',{name:'Создать галерею из API',exact:true}))).click();
 await page.locator('#hs-api-gallery-results input[type=checkbox]').first().waitFor();
 await page.getByText('Найдено: 2',{exact:true}).waitFor();
 assert.equal(await page.locator('#hs-api-gallery-more').isVisible(),false,'No redundant pagination after last page');
}
