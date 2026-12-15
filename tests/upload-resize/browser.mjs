// Oversized photos shrink in the browser before upload; smaller ones are sent byte for byte.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const dir = '.artifacts/upload-resize';
const report = { uploads: {}, errors: [] };
const browser = await launchFixtureBrowser({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
context.setDefaultTimeout(90000);
const page = await context.newPage();
page.on('pageerror', error => report.errors.push(error.message.slice(0, 200)));
const sent = {};
page.on('request', request => {
  if (!request.url().includes('async-upload.php') || request.method() !== 'POST') return;
  const body = request.postDataBuffer();
  const name = body && /filename="([^"]+)"/.exec(body.toString('latin1'))?.[1];
  if (name) sent[name] = body.length;
});
await page.goto(`${base}/wp-login.php`);
await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
await page.locator('#wp-submit').click();
await page.waitForURL(/\/wp-admin\//);
await page.goto(`${base}/wp-admin/post-new.php`);
await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
const settings = await page.evaluate(() => window._wpPluploadSettings?.defaults?.resize);
assert.deepEqual(settings, { width: 2560, height: 2560, preserve_headers: true }, 'uploader shrinks oversized images, small ones untouched');

await page.locator('#insert-media-button').click();
const modal = page.locator('.media-modal:visible');
await modal.waitFor();
if (await modal.locator('#menu-item-upload').isVisible()) await modal.locator('#menu-item-upload').click();
for (const name of ['phone-portrait.jpg', 'phone-upside-down.jpg', 'small-rotated.jpg', 'small-photo.jpg', 'large-graphic.png']) {
  const local = readFileSync(`${dir}/${name}`);
  await modal.locator('input[type="file"]').setInputFiles(`${dir}/${name}`);
  const stem = name.replace(/\.(jpg|png)$/, '');
  await page.waitForFunction(stem => {
    const items = window.wp.media.frame?.state()?.get('library')?.models || [];
    return items.some(model => (model.get('filename') || '').startsWith(stem) && model.get('id') && !model.get('uploading'));
  }, stem, { timeout: 90000 });
  const attachment = await page.evaluate(stem => {
    const model = window.wp.media.frame.state().get('library').models.find(item => (item.get('filename') || '').startsWith(stem) && item.get('id'));
    return { id: model.get('id'), width: model.get('width'), height: model.get('height'), bytes: model.get('filesizeInBytes'), url: model.get('url'), original: model.get('originalImageURL') || '' };
  }, stem);
  const stored = attachment.original || attachment.url;
  const storedBytes = Buffer.from(await (await page.request.get(stored)).body());
  report.uploads[name] = { local_bytes: local.length, sent_bytes: sent[name] ?? null, ...attachment, stored_sha_equal: createHash('sha256').update(storedBytes).digest('hex') === createHash('sha256').update(local).digest('hex') };
}
writeFileSync(`${dir}/report.json`, JSON.stringify(report, null, 2));
const phone = report.uploads['phone-portrait.jpg'];
assert.ok(phone.sent_bytes && phone.sent_bytes < phone.local_bytes * 0.6, `oversized photo leaves the browser smaller (${phone.sent_bytes} of ${phone.local_bytes} bytes)`);
assert.equal(Math.max(phone.width, phone.height), 2560, 'longest edge is 2560 px');
assert.ok(phone.height > phone.width, `EXIF portrait stays portrait (${phone.width}x${phone.height})`);
const flipped = report.uploads['phone-upside-down.jpg'];
assert.ok(flipped.sent_bytes < flipped.local_bytes * 0.6 && Math.max(flipped.width, flipped.height) === 2560 && flipped.width > flipped.height, `upside-down landscape shrinks and stays landscape (${flipped.width}x${flipped.height})`);
const smallRotated = report.uploads['small-rotated.jpg'];
// Untouched files go out as the native File, which Playwright cannot read back; the stored copy proves it.
assert.ok(smallRotated.stored_sha_equal && smallRotated.height > smallRotated.width, `small rotated photo is stored byte for byte and shown upright (${smallRotated.width}x${smallRotated.height})`);
const small = report.uploads['small-photo.jpg'];
assert.equal(`${small.width}x${small.height}`, '1200x800', 'smaller photo keeps its size');
assert.ok(small.stored_sha_equal, 'smaller photo is stored byte for byte');
const graphic = report.uploads['large-graphic.png'];
assert.ok(graphic.stored_sha_equal && graphic.width === 3000, `a 3000 px PNG graphic is stored untouched (${graphic.width}x${graphic.height})`);
await browser.close();
assert.deepEqual(report.errors, [], 'no page errors');
writeFileSync(`${dir}/report.json`, JSON.stringify(report, null, 2));
console.log(JSON.stringify(report));
