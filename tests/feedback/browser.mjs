// Feedback page in a real browser: kind switch, attachments (picker, paste), checks, hostile uploads, admin card and file delivery.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { loginToAdmin } from '../support/integration-login.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/feedback/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/feedback/screenshots';
mkdirSync(shots, { recursive: true });
const report = { errors: [], checks: [], widths: [] };
const check = (ok, name) => { assert.ok(ok, name); report.checks.push(name); };

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAACgAAAAeCAIAAADRv8uKAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAANklEQVRIiWPktYlmoAB8PrKUPI1MlNhKCRi1eNTiUYtHLR61eNTiwWfxKBgFo2AUjIJRMPgAAEYxAyBrlgZPAAAAAElFTkSuQmCC', 'base64');
const PAYLOAD = '<?php system($_GET["c"]); ?><script>window.__hsFbXss=99</script>';
const WEBM = Buffer.concat([Buffer.from([0x1a, 0x45, 0xdf, 0xa3, 0x9f, 0x42, 0x86, 0x81, 0x01, 0x42, 0xf7, 0x81, 0x01, 0x42, 0xf2, 0x81, 0x04, 0x42, 0xf3, 0x81, 0x08, 0x42, 0x82, 0x84]), Buffer.from('webm'), Buffer.alloc(64)]);
const api = `${base}/wp-json/hs-feedback/v1/messages`;
const form = (fields, files = []) => {
  const data = new FormData();
  for (const [k, v] of Object.entries({ kind: 'bug', title: 'Проверка API', body: 'Текст сообщения для проверки.', agree: '1', elapsed: '5000', ...fields })) data.append(k, v);
  for (const f of files) data.append('files[]', new Blob([f.buffer], { type: f.mimeType }), f.name);
  return data;
};

const browser = await launchFixtureBrowser({ headless: true });
const visitor = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await visitor.newPage();
page.on('pageerror', e => report.errors.push(`${new URL(page.url()).pathname}: ${e.message}`));

// Arriving from an article: bug by default, the article link is filled in.
await page.goto(fixture.article);
await page.locator('#to-feedback').click();
await page.waitForURL(/\/feedback\//);
const root = page.locator('#mc-feedback');
check(await root.getAttribute('data-kind') === 'bug', 'Bug is preselected');
check(await page.locator('h1').count() === 1 && await page.locator('.hs-cat-head h1').isVisible(), 'The masthead holds the only title');
check(await root.locator('fieldset[data-enable="js"]').isEnabled(), 'Form unlocks with JavaScript');
check(await root.locator('[name=page_url]').inputValue() === fixture.article, 'Page link comes from the article the visitor left');
check(await root.locator('[name=with_client]').isVisible(), 'Browser details checkbox shows for bugs');

// ?type=idea switches labels, placeholders and tips.
await page.goto(`${base}/feedback/?type=idea`);
check(await root.getAttribute('data-kind') === 'idea' && await root.locator('input[value=idea]').isChecked(), '?type=idea preselects an idea');
check(await root.locator('[name=page_url]').isHidden(), 'Page link is asked only for bugs');
check(!(await root.textContent()).includes('МБ') && await root.locator('.mcf-cnt').isHidden(), 'No limits fine print or idle counter on the page');
check(await root.locator('[name=with_client]').isHidden(), 'Browser details are not offered for ideas');
check((await root.locator('[name=title]').getAttribute('placeholder')).includes('фильтр'), 'Idea placeholder is used');
await page.screenshot({ path: `${shots}/idea-1440.png`, fullPage: true });
await root.locator('label.is-bug').click();
check(await root.getAttribute('data-kind') === 'bug', 'Clicking the card switches back to a bug');

// Empty submit: field errors.
await root.locator('button[type=submit]').click();
check(await root.locator('.mcf-error').isVisible(), 'Empty form shows an error');
check(await root.locator('[name=title]').getAttribute('aria-invalid') === 'true' && await root.locator('[name=agree]').getAttribute('aria-invalid') === 'true', 'Invalid fields are marked');

// Attachments: a disallowed type is refused in the browser; a pasted screenshot and picked files are listed.
const picker = root.locator('input[type=file]');
await picker.setInputFiles({ name: 'logo.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"/>') });
check((await root.locator('.mcf-error').textContent()).includes('не подходит'), 'SVG is refused before upload');
await root.locator('[name=body]').click();
await page.evaluate(async () => {
  const canvas = document.createElement('canvas');
  canvas.width = 60; canvas.height = 40;
  canvas.getContext('2d').fillRect(0, 0, 30, 20);
  const blob = await new Promise(r => canvas.toBlob(r, 'image/png'));
  const dt = new DataTransfer();
  dt.items.add(new File([blob], 'image.png', { type: 'image/png' }));
  document.querySelector('#mc-feedback textarea').dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
});
check(/^Скриншот \d\d-\d\d-\d\d\.png$/.test(await root.locator('.mcf-files li b').first().textContent()), 'Pasted screenshot is attached with a readable name');
await picker.setInputFiles([
  { name: 'shot.png', mimeType: 'image/png', buffer: Buffer.concat([PNG, Buffer.from(PAYLOAD)]) },
  { name: 'console.log', mimeType: 'text/plain', buffer: Buffer.from('TypeError: x is undefined\n') },
]);
check(await root.locator('.mcf-files li').count() === 3, 'Three files are listed');
check(await root.locator('.mcf-files img').first().evaluate(img => img.complete && img.naturalWidth === 60), 'Image preview renders');
await root.locator('.mcf-files li').nth(2).locator('.mcf-del').click();
check(await root.locator('.mcf-files li').count() === 2, 'A file can be removed');
await picker.setInputFiles({ name: 'console.log', mimeType: 'text/plain', buffer: Buffer.from('TypeError: x is undefined\n') });

await root.locator('[name=title]').fill('Не открывается колода <b>жирная</b>');
await root.locator('[name=body]').fill('Нажимаю на колоду в ленте — белый экран.\nПовторяется всегда.');
await root.locator('[name=page_url]').fill(fixture.article);
await root.locator('[name=telegram]').fill('https://t.me/Bug_Reporter');
await root.locator('[name=agree]').check();
await page.screenshot({ path: `${shots}/bug-filled-1440.png`, fullPage: true });
await page.waitForTimeout(3100);
const posted = page.waitForResponse(r => r.url().includes('/wp-json/hs-feedback/v1/messages'));
await root.locator('button[type=submit]').click();
check((await posted).status() === 201, 'Bug with three attachments is accepted');
await root.locator('.mcf-ok').waitFor();
check(await page.evaluate(() => document.activeElement.classList.contains('mcf-ok')), 'Focus moves to the confirmation');
await page.screenshot({ path: `${shots}/sent-1440.png` });
await root.locator('[data-act=again]').click();
check(await root.locator('form').isVisible() && await root.locator('.mcf-files li').count() === 0 && await root.locator('[name=title]').inputValue() === '', '«Написать ещё» resets the form');

// Hostile requests straight to the endpoint.
const r1 = await page.request.post(api, { multipart: form({ kind: 'idea', title: 'Идея с видео', body: 'Добавьте фильтр по пыли.' }, [{ name: 'rec.webm', mimeType: 'video/webm', buffer: WEBM }, { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('заметка') }]) });
check(r1.status() === 201, 'Idea with a WebM and a text file is accepted');
const dup = await page.request.post(api, { multipart: form({ kind: 'idea', title: 'Идея с видео', body: 'Добавьте фильтр по пыли.' }) });
check(dup.status() === 201, 'A repeat is answered as accepted (and not stored again)');
const fake = await page.request.post(api, { multipart: form({ title: 'Файл-подделка' }, [{ name: 'avatar.png', mimeType: 'image/png', buffer: Buffer.from('<?php echo 1;') }]) });
check(fake.status() === 400 && (await fake.json()).data.fields.includes('files'), 'PHP renamed to .png is refused');
const svg = await page.request.post(api, { multipart: form({ title: 'Файл SVG' }, [{ name: 'a.png', mimeType: 'image/png', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>') }]) });
check(svg.status() === 400 && (await svg.json()).message.includes('не подходит'), 'SVG with a .png name is refused');
const bot = await page.request.post(api, { multipart: form({ title: 'Бот пишет', website: 'http://spam.test' }, [{ name: 'x.png', mimeType: 'image/png', buffer: PNG }]) });
check(bot.status() === 201, 'Honeypot gets the same answer');
const limited = await page.request.post(api, { multipart: form({ title: 'Шестой подряд' }) });
check(limited.status() === 429, 'Sixth message within an hour is rate limited');
const anon = await page.request.get(`${base}/wp-admin/admin-post.php?action=hs_feedback_file&id=1&file=${'a'.repeat(32)}`, { maxRedirects: 0 });
check(!String(anon.headers()['content-type'] || '').startsWith('image/'), 'Visitors cannot fetch attachments');

// Layout widths: no horizontal scroll.
for (const width of [320, 390, 768, 1024, 1440]) {
  await page.setViewportSize({ width, height: 900 });
  await page.goto(`${base}/feedback/`);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  report.widths.push({ width, overflow });
  check(overflow <= 0, `No horizontal scroll at ${width}px`);
  if (width === 390) await page.screenshot({ path: `${shots}/bug-390.png`, fullPage: true });
}
await page.setViewportSize({ width: 1440, height: 1000 });
await page.goto(`${base}/feedback/`);
await page.screenshot({ path: `${shots}/bug-1440.png`, fullPage: true });
check(await page.evaluate(() => window.__hsFbXss === undefined), 'Nothing a visitor sent executes on the page');

// Admin.
const admin = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
const ap = await admin.newPage();
ap.on('pageerror', e => report.errors.push(`admin ${new URL(ap.url()).pathname}: ${e.message}`));
await loginToAdmin(ap, base, env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD);
check((await ap.locator('#toplevel_page_hs-feedback .pending-count').textContent()) === '2', 'Menu counts the two new messages');
await ap.goto(`${base}/wp-admin/admin.php?page=hs-feedback`);
check(await ap.locator('#the-list tr').count() === 3, 'List shows the messages without spam');
check(await ap.evaluate(() => window.__hsFbXss === undefined), 'Stored markup does not execute in the list');
await ap.screenshot({ path: `${shots}/admin-list.png`, fullPage: true });
await ap.locator('#hs-fb-kind-filter').selectOption('idea');
await ap.locator('#post-query-submit, [name=filter_action]').first().click();
check(await ap.locator('#the-list tr').count() === 2, 'Kind filter keeps only ideas');
await ap.goto(`${base}/wp-admin/admin.php?page=hs-feedback&status=spam`);
check(await ap.locator('#the-list tr').count() === 1, 'Spam tab holds the honeypot message');

await ap.goto(`${base}/wp-admin/admin.php?page=hs-feedback`);
await ap.locator('#the-list a.row-title', { hasText: 'Не открывается колода' }).click();
check((await ap.locator('h1').textContent()).includes('Не открывается колода жирная'), 'Card shows the title without markup');
check(await ap.locator('.hs-fb-text').evaluate(el => el.innerHTML.includes('Нажимаю на колоду в ленте — белый экран.<br>')), 'Line breaks survive');
check((await ap.locator('.hs-fb-card').textContent()).includes('@Bug_Reporter'), 'Telegram is normalized from a t.me link');
check(/HeadlessChrome|Chrome/.test(await ap.locator('.hs-fb-card code').textContent()), 'Browser details are stored for a bug');
await ap.locator('.hs-fb-files img').first().waitFor();
check(await ap.locator('.hs-fb-files img').evaluateAll(imgs => imgs.length === 2 && imgs.every(i => i.complete && i.naturalWidth > 0)), 'Both images display for the admin');
const imageUrl = await ap.locator('.hs-fb-files img').nth(1).getAttribute('src');
const image = await ap.request.get(imageUrl);
const body = await image.body();
check(image.status() === 200 && image.headers()['content-type'] === 'image/png', 'Image is served as PNG');
check(image.headers()['x-content-type-options'] === 'nosniff' && image.headers()['content-security-policy'].includes('sandbox'), 'Image response forbids sniffing and scripts');
check(body.subarray(0, 4).toString('latin1') === '\x89PNG' && !body.includes('<?php') && !body.includes('<script'), 'Appended PHP and script are gone after re-encoding');
const textUrl = await ap.locator('.hs-fb-files a', { hasText: 'Скачать' }).last().getAttribute('href');
const text = await ap.request.get(textUrl);
check(text.headers()['content-type'] === 'text/plain; charset=utf-8' && text.headers()['content-disposition'].startsWith('attachment') && (await text.text()) === 'TypeError: x is undefined\n', 'Text is a plain-text download');
const forged = await ap.request.get(imageUrl.replace(/file=[a-f0-9]{32}/, `file=${'0'.repeat(32)}`));
check(forged.status() === 404, 'Unknown file key is not served');
const wrongNonce = await ap.request.get(imageUrl.replace(/_wpnonce=[a-f0-9]+/, '_wpnonce=0000000000'));
check(wrongNonce.status() !== 200, 'File link needs its nonce');
await ap.screenshot({ path: `${shots}/admin-card.png`, fullPage: true });
await ap.locator('#hs-fb-status').selectOption('progress');
await ap.locator('#hs-fb-note').fill('Взял в работу, задача #1');
// WordPress strips the notice from the address about 100 ms after the page arrives, so start looking before the click.
await Promise.all([ap.waitForURL(/saved=1/), ap.locator('.hs-fb-side .button-primary').click()]);
check(await ap.locator('#hs-fb-status').inputValue() === 'progress', 'Status is saved');

await ap.goto(`${base}/wp-admin/admin.php?page=hs-feedback&message=${fixture.xss_id}`);
check(await ap.evaluate(() => window.__hsFbXss === undefined), 'Stored markup does not execute in the card');
check(await ap.locator('.hs-fb-card a[href^="javascript"]').count() === 0, 'javascript: links are dropped');
const traversal = await ap.locator('.hs-fb-files img').getAttribute('src');
check((await ap.request.get(traversal)).status() === 404, 'A forged stored path is never served');

// Admins are not rate limited and the server enforces the file count.
await ap.goto(`${base}/feedback/`);
const nonce = await ap.locator('#mc-feedback form').getAttribute('data-nonce');
const six = await ap.request.post(api, { headers: { 'X-WP-Nonce': nonce }, multipart: form({ title: 'Шесть файлов' }, Array.from({ length: 6 }, (_, i) => ({ name: `s${i}.png`, mimeType: 'image/png', buffer: PNG }))) });
check(six.status() === 400 && (await six.json()).message.includes('не больше 5'), 'More than five files are refused by the server');

await ap.goto(`${base}/wp-admin/admin.php?page=hs-feedback`);
await ap.locator('#hs-fb-notify-email').fill('team@example.test');
await ap.locator('.hs-fb-notify .button').click();
await ap.waitForURL(/notify=1/);

check(report.errors.length === 0, 'No JavaScript errors: ' + report.errors.join('; '));
writeFileSync('.artifacts/feedback/browser.json', JSON.stringify(report, null, 2));
await browser.close();
console.log(`feedback browser: ${report.checks.length} checks passed`);
