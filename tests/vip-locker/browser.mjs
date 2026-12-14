// VIP lock ([vip_locker]) in a real browser: the 4.1 lock for every `theme` value, nothing locked in any
// anonymous response, the whole unlock flow, keyboard and dark scheme, and the editor preview that shows
// the entire lock without scrolling at desktop and phone dialog sizes.
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/vip-locker/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const shots = '.artifacts/vip-locker/screenshots';
mkdirSync(shots, { recursive: true });
const posts = fixture.posts;
const secrets = Object.values(posts).flatMap(post => [post.secret, post.second?.secret].filter(Boolean));
const report = { checks: [], errors: [] };
const check = (condition, message) => { assert.ok(condition, message); report.checks.push(message); };
const browser = await launchFixtureBrowser({ headless: true });

async function text(path) {
  const response = await fetch(`${base}${path}`, { redirect: 'follow' });
  return { status: response.status, body: await response.text() };
}

// 1. Anonymous responses: the new structure for every theme value, and no locked text or code anywhere.
for (const [key, post] of Object.entries(posts)) {
  const { status, body } = await text(new URL(post.url).pathname);
  check(status === 200, `${key}: article answers 200`);
  check(body.includes(`class="svl-wrapper svl-theme-${post.theme}"`), `${key}: theme attribute renders as svl-theme-${post.theme}`);
  for (const part of ['svl-paywall-head', 'svl-paywall-kicker', 'svl-message', 'svl-subscribe-cta', 'svl-bot-login', 'svl-code-panel', 'svl-input', 'svl-btn-submit', 'svl-why', 'svl-content-protector']) {
    check(body.includes(part), `${key}: lock has ${part}`);
  }
  for (const gone of ['class="svl-garland"', 'class="svl-sparkles"', 'subscribe-cta.png', 'subscription-shield.svg']) {
    check(!body.includes(gone), `${key}: retired ${gone} is gone`);
  }
  for (const secret of secrets) check(!body.includes(secret), `${key}: anonymous HTML has no ${secret}`);
  check(!body.includes(post.code), `${key}: the access code is not in the page`);
  const rest = await text(`/wp-json/wp/v2/posts/${post.id}`);
  check(rest.status === 200 && !secrets.some(secret => rest.body.includes(secret)), `${key}: REST post has no locked text`);
  const preview = await text(`/?p=${post.id}&preview=true`);
  check(!secrets.some(secret => preview.body.includes(secret)), `${key}: anonymous preview has no locked text`);
}
for (const path of ['/feed/', '/?s=SVL-SECRET', '/wp-json/wp/v2/search?search=SVL-SECRET', '/wp-json/wp/v2/posts?per_page=50']) {
  const { body } = await text(path);
  check(!secrets.some(secret => body.includes(secret)), `${path} has no locked text`);
}
// The endpoint refuses a wrong code and an anonymous request without a grant.
const unlock = (payload, headers = {}) => fetch(`${base}/wp-json/svl/v1/unlock`, { method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(payload) });
// (429 once this IP has used its 10 attempts per 15 minutes: also a refusal.)
check([403, 429].includes((await unlock({ post_id: posts.default.id, index: 0, code: 'wrong-code' })).status), 'unlock endpoint refuses a wrong code');
check((await unlock({ post_id: posts.default.id, index: 0, code: '' })).status === 403, 'unlock endpoint refuses a request without a grant');

// 2. The lock as readers see it: every theme, computer and phone, light and dark scheme.
async function reader(width, height, { dark = false, reducedMotion = 'no-preference' } = {}) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU', reducedMotion });
  if (dark) await context.addInitScript(() => localStorage.setItem('hs-color-scheme', 'dark'));
  context.setDefaultTimeout(60000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`${width}${dark ? ' dark' : ''}: ${error.message}`.slice(0, 300)));
  return { context, page };
}

const geometry = lock => lock.evaluate(node => {
  const css = (selector, ...props) => { const element = node.querySelector(selector); if (!element) return null; const style = getComputedStyle(element); return Object.fromEntries(props.map(prop => [prop, style[prop]])); };
  const bar = getComputedStyle(node.querySelector('.svl-card'), '::before');
  const card = node.querySelector('.svl-card').getBoundingClientRect();
  return {
    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    cardRight: card.right, viewport: document.documentElement.clientWidth,
    repainted: node.querySelectorAll('[data-hs-light-style]').length + (node.matches('[data-hs-light-style]') ? 1 : 0),
    bar: { height: bar.height, width: bar.width, image: bar.backgroundImage },
    cta: css('.svl-subscribe-cta', 'backgroundColor', 'borderRadius', 'boxShadow', 'color', 'minHeight'),
    head: css('.svl-paywall-head', 'backgroundColor'),
    title: css('.svl-message', 'fontFamily', 'fontWeight', 'color'),
    biggestIcon: Math.max(...[...node.querySelectorAll('.svl-card svg, .svl-card img')].map(icon => Math.max(icon.getBoundingClientRect().width, icon.getBoundingClientRect().height))),
    targets: [...node.querySelectorAll('.svl-card a, .svl-card button, .svl-card input, .svl-card summary')].map(element => Math.round(element.getBoundingClientRect().height)),
  };
});

const navy = 'rgb(7, 32, 53)';
for (const [width, height] of [[1440, 1000], [390, 844]]) {
  for (const dark of [false, true]) {
    const { context, page } = await reader(width, height, { dark });
    for (const key of ['default', 'cream', 'dark', 'minimal', 'gaming', 'sunset', 'teaser']) {
      const post = posts[key];
      await page.goto(post.url);
      const lock = page.locator('.svl-wrapper').first();
      await lock.scrollIntoViewIfNeeded();
      if (dark) await page.waitForFunction(() => document.documentElement.getAttribute('data-hs-theme') === 'dark');
      await page.waitForTimeout(400); // the dark scheme repaints content after load
      const g = await geometry(lock);
      const label = `${key} ${width}${dark ? ' dark' : ''}`;
      check(g.overflow <= 0 && g.cardRight <= g.viewport, `${label}: no horizontal scroll, card inside the viewport`);
      check(g.repainted === 0, `${label}: the dark scheme does not repaint the lock`);
      check(g.bar.height === '4px' && g.bar.image.includes('226, 172, 64'), `${label}: gold top bar of a site block`);
      check(g.cta.backgroundColor === 'rgb(226, 172, 64)' && g.cta.borderRadius === '4px' && g.cta.boxShadow === 'none' && g.cta.color === 'rgb(27, 20, 6)', `${label}: flat gold subscribe button`);
      check(/Roboto/.test(g.title.fontFamily) && g.title.fontWeight === '700', `${label}: title in Roboto 700`);
      if (post.theme === 'minimal') check(g.head.backgroundColor === 'rgba(0, 0, 0, 0)', `${label}: minimal theme has a white header`);
      else check(g.head.backgroundColor === navy && g.title.color === 'rgb(255, 255, 255)', `${label}: navy header with white title`);
      check(g.biggestIcon <= 24, `${label}: no icon is larger than 24px (was a giant shield)`);
      check(g.targets.every(size => size >= 44), `${label}: touch targets are at least 44px (${g.targets.join(',')})`);
      if (['default', 'dark', 'minimal', 'teaser'].includes(key)) {
        await lock.screenshot({ path: `${shots}/lock-${key}-${width}-${dark ? 'dark' : 'light'}.png` });
      }
    }
    await context.close();
  }
}

// 3. Unlock, end to end: wrong code, right code, the grant on the next visit, a second lock stays shut.
{
  const { context, page } = await reader(1440, 1000);
  const post = posts.teaser;
  await page.goto(post.url);
  const lock = page.locator('.svl-wrapper').first();
  check(await lock.locator('.svl-public-teaser').isVisible(), 'teaser shows above the lock');
  check((await lock.locator('.svl-social-proof').textContent()).replace(/\s+/g, ' ').trim() === 'Уже разблокировали 28 человек', 'social proof counts the code\'s unlocks');
  await lock.locator('.svl-input').fill('wrong-code');
  await lock.locator('.svl-btn-submit').click();
  await lock.locator('.svl-error').waitFor({ state: 'visible' });
  check((await lock.locator('.svl-error').textContent()).trim() === 'Неверный код. Проверьте правильность ввода.', 'a wrong code is explained');
  // The script gives the field focus back; Newspaper's grey focus border must not hide the error.
  await lock.locator('.svl-input.svl-error-state').waitFor();
  await page.waitForFunction(() => document.activeElement === document.querySelector('.svl-wrapper .svl-input'));
  await page.waitForFunction(() => getComputedStyle(document.querySelector('.svl-wrapper .svl-input')).borderColor === 'rgb(179, 45, 46)', null, { timeout: 5000 });
  check(true, 'the focused field keeps the red error border');
  await page.screenshot({ path: `${shots}/unlock-wrong-code-1440.png`, clip: await lock.boundingBox() });
  check(!(await page.content()).includes(post.secret), 'a wrong code reveals nothing');
  await lock.locator('.svl-input').fill(post.code);
  await lock.locator('.svl-input').press('Enter');
  await lock.locator('.svl-success').waitFor({ state: 'visible' });
  check((await lock.locator('.svl-success').textContent()).trim() === 'Доступ открыт', 'success is announced');
  await lock.locator('.svl-inner-content').getByText(post.secret).waitFor();
  check(await lock.locator('.svl-card').isHidden(), 'the form gives way to the text');
  check(await lock.locator('.svl-public-teaser').isHidden(), 'the teaser hides once the text is open');
  check(await lock.evaluate(node => getComputedStyle(node).marginTop === '0px'), 'the unlocked text has no lock margin');
  await page.screenshot({ path: `${shots}/unlock-opened-1440.png`, clip: await lock.boundingBox() });
  // Next visit: the signed grant opens the lock without a code.
  await page.goto(post.url);
  await page.locator('.svl-wrapper .svl-inner-content').getByText(post.secret).waitFor();
  check(true, 'the grant cookie opens the lock on the next visit');
  // Two locks: the first code opens the first one only.
  const double = posts.double;
  await page.goto(double.url);
  const first = page.locator('.svl-wrapper').nth(0);
  const second = page.locator('.svl-wrapper').nth(1);
  await first.locator('.svl-input').fill(double.code);
  await first.locator('.svl-btn-submit').click();
  await first.locator('.svl-inner-content').getByText(double.secret).waitFor();
  check(await second.locator('.svl-card').isVisible(), 'the second lock stays closed');
  check(!(await page.content()).includes(double.second.secret), 'the second lock\'s text is not in the page');
  await second.locator('.svl-input').fill(double.second.code);
  await second.locator('.svl-btn-submit').click();
  await second.locator('.svl-inner-content').getByText(double.second.secret).waitFor();
  check(true, 'the second code opens the second lock');
  await context.close();
}

// A used magic link leaves a notice in the lock; it takes the lock's flat message style.
{
  const { context, page } = await reader(390, 844);
  await context.addCookies([{ name: 'vip_magic_status', value: 'invalid', url: base }]);
  await page.goto(posts.minimal.url);
  const badge = page.locator('.svl-wrapper .svl-body > .svl-magic-badge');
  await badge.waitFor();
  const look = await badge.evaluate(node => { const style = getComputedStyle(node); return { image: style.backgroundImage, radius: style.borderTopLeftRadius, line: style.borderLeftWidth }; });
  check(look.image === 'none' && look.radius === '0px' && look.line === '3px', 'magic-link notice is a flat message, not a gradient pill');
  await page.locator('.svl-wrapper').first().screenshot({ path: `${shots}/lock-magic-link-notice-390.png` });
  await context.close();
}

// 4. Keyboard: every action in order, each with a visible focus ring; reduced motion stops transitions.
for (const dark of [false, true]) {
  const { context, page } = await reader(1440, 1000, { dark, reducedMotion: 'reduce' });
  await page.goto(posts.default.url);
  if (dark) await page.waitForFunction(() => document.documentElement.getAttribute('data-hs-theme') === 'dark');
  await page.locator('.svl-wrapper .svl-paywall-note').click(); // start inside the lock, before its first link
  const order = [];
  for (let step = 0; step < 5; step++) {
    await page.keyboard.press('Tab');
    order.push(await page.evaluate(() => {
      const element = document.activeElement;
      const style = getComputedStyle(element);
      return { name: element.className || element.tagName, outline: style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) >= 2, transition: style.transitionDuration };
    }));
  }
  const names = order.map(item => item.name.split(' ')[0]);
  check(JSON.stringify(names) === JSON.stringify(['svl-subscribe-cta', 'svl-bot-login', 'svl-input', 'svl-btn', 'SUMMARY']), `${dark ? 'dark: ' : ''}tab order is subscribe, Telegram, code, open, why (${names.join(', ')})`);
  check(order.every(item => item.outline), `${dark ? 'dark: ' : ''}every focused control shows a focus ring`);
  check(order.filter(item => /svl-(subscribe|bot|btn)/.test(item.name)).every(item => item.transition === '0s'), `${dark ? 'dark: ' : ''}reduced motion turns transitions off`);
  await page.keyboard.press('Enter');
  check(await page.locator('.svl-wrapper details.svl-why').evaluate(details => details.open), `${dark ? 'dark: ' : ''}Enter opens «Почему нужна платная подписка?»`);
  await page.locator('.svl-wrapper .svl-bot-login').focus();
  await page.locator('.svl-wrapper').first().screenshot({ path: `${shots}/lock-keyboard-focus-1440-${dark ? 'dark' : 'light'}.png` });
  await context.close();
}

// 5. Editor preview: the whole lock, scaled to the pane, no scrollbar, for every theme and a teaser.
async function editor(width, height) {
  const context = await browser.newContext({ viewport: { width, height }, locale: 'ru-RU', reducedMotion: 'reduce' });
  context.setDefaultTimeout(60000);
  const page = await context.newPage();
  page.on('pageerror', error => report.errors.push(`editor ${width}: ${error.message}`.slice(0, 300)));
  await page.goto(`${base}/wp-login.php`);
  await page.locator('#user_login').fill(env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL(/\/wp-admin\//);
  await page.goto(`${base}/wp-admin/post.php?post=${posts.default.id}&action=edit`);
  await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
  return { context, page };
}

const previewFit = dialog => dialog.evaluate(node => {
  const frame = node.querySelector('iframe.svl-vip-preview');
  const stage = node.querySelector('.svl-vip-stage');
  const doc = frame.contentDocument;
  const card = doc.querySelector('.svl-card').getBoundingClientRect();
  const wrapper = doc.querySelector('.svl-wrapper').getBoundingClientRect();
  const shown = frame.getBoundingClientRect();
  const box = stage.getBoundingClientRect();
  return {
    sandbox: frame.getAttribute('sandbox'), scripts: doc.scripts.length,
    docScroll: { h: doc.documentElement.scrollHeight - frame.clientHeight, w: doc.documentElement.scrollWidth - frame.clientWidth },
    lockInside: wrapper.top >= 0 && card.bottom <= frame.clientHeight && card.right <= frame.clientWidth,
    frameInStage: shown.left >= box.left - 1 && shown.right <= box.right + 1 && shown.top >= box.top - 1 && shown.bottom <= box.bottom + 1,
    stageFillsLock: Math.abs(box.height - 2 - shown.height) <= 2,
    scale: Number(stage.dataset.scale), readerWidth: frame.clientWidth,
    icons: Math.max(...[...doc.querySelectorAll('.svl-card svg, .svl-card img')].map(icon => icon.getBoundingClientRect().width)),
    dialogOverflow: node.querySelector('.svl-vip-main').scrollWidth - node.querySelector('.svl-vip-main').clientWidth,
  };
});

for (const [width, height] of [[1440, 1000], [390, 844]]) {
  const { context, page } = await editor(width, height);
  await page.locator('#wp-content-editor-container .mce-hs-vip-button button').click();
  const dialog = page.locator('#svl-vip-dialog[open]');
  await dialog.waitFor();
  const frame = dialog.frameLocator('iframe.svl-vip-preview');
  for (const [option, theme] of [['', 'cream'], ['cream', 'cream'], ['dark', 'dark'], ['minimal', 'minimal']]) {
    await dialog.locator('select[name="theme"]').selectOption(option);
    await frame.locator(`.svl-wrapper.svl-theme-${theme}`).waitFor({ timeout: 20000 });
    await page.waitForFunction(() => Number(document.querySelector('#svl-vip-dialog .svl-vip-stage')?.dataset.scale) > 0);
    await page.waitForTimeout(150);
    const fit = await previewFit(dialog);
    const label = `editor ${width} theme ${option || 'default'}`;
    check(fit.sandbox === 'allow-same-origin' && fit.scripts === 0, `${label}: the preview page has no scripts and may not run any`);
    check(fit.docScroll.h <= 0 && fit.docScroll.w <= 0, `${label}: the preview has no inner scroll (${JSON.stringify(fit.docScroll)})`);
    check(fit.lockInside, `${label}: the whole lock is inside the preview`);
    check(fit.frameInStage && fit.stageFillsLock, `${label}: the scaled lock fills the pane exactly`);
    check(fit.readerWidth === (width >= 783 ? 686 : 382), `${label}: laid out at the reader's column width (${fit.readerWidth})`);
    check(fit.icons <= 24, `${label}: no giant icon in the preview`);
    check(fit.dialogOverflow <= 0, `${label}: the dialog does not scroll sideways`);
    if (option === '' || option === 'dark') {
      await dialog.locator('figure').scrollIntoViewIfNeeded();
      await dialog.locator('figure').screenshot({ path: `${shots}/editor-preview-${option || 'default'}-${width}.png` });
    }
  }
  // A teaser updates the preview and the lock still fits.
  await dialog.locator('select[name="theme"]').selectOption('');
  await dialog.locator('textarea[name="teaser"]').fill('Внутри — разбор мулигана и таблица замен по матчапам.');
  await frame.locator('.svl-public-teaser').getByText('разбор мулигана').waitFor({ timeout: 20000 });
  await page.waitForTimeout(300);
  const teaserFit = await previewFit(dialog);
  check(teaserFit.docScroll.h <= 0 && teaserFit.lockInside && teaserFit.frameInStage, `editor ${width}: a teaser keeps the whole lock in view`);
  await dialog.screenshot({ path: `${shots}/editor-dialog-${width}.png` });
  await dialog.getByRole('button', { name: 'Отмена', exact: true }).click();
  await context.close();
}

await browser.close();
check(report.errors.length === 0, `no page errors (${report.errors.join(' | ')})`);
writeFileSync('.artifacts/vip-locker/browser-report.json', JSON.stringify(report, null, 2));
console.log(`VIP locker browser checks: ${report.checks.length} passed`);
