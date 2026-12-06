// The article image frame on a real WordPress + Newspaper article (ops/integration/image-frame.sh).
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { chromium } from 'playwright';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(readFileSync('.artifacts/image-frame/fixture.json', 'utf8'));
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const article = `${base}/?p=${fixture.post}`;
const shots = '.artifacts/image-frame/screenshots';
mkdirSync(shots, { recursive: true });

const failures = [];
const check = (condition, message) => { if (!condition) failures.push(message); };
const has = (name, cls) => (fixture.classes[name] || '').split(/\s+/).includes(cls);

// Stored at upload and rendered by the server, before any JavaScript.
check(fixture.stored.screenshot === 'opaque', `upload: screenshot stored ${fixture.stored.screenshot}`);
check(fixture.stored.card === 'transparent', `upload: card stored ${fixture.stored.card}`);
check(fixture.stored.art === '', 'upload: JPEG needs no stored answer');
check(fixture.stored.legacy === '', 'fixture: legacy picture has no stored answer');
check(has('art', 'hs-img-full'), `render: JPEG framed (${fixture.classes.art})`);
check(has('screenshot', 'hs-img-full'), `render: opaque PNG framed by the server (${fixture.classes.screenshot})`);
check(!has('card', 'hs-img-full') && !has('card', 'hs-img-probe'), `render: card untouched (${fixture.classes.card})`);
check(has('legacy', 'hs-img-probe'), `render: unknown PNG left to the browser (${fixture.classes.legacy})`);
check(!has('icon', 'hs-img-full') && !has('icon', 'hs-img-probe'), 'render: icon untouched');
check(!has('optout', 'hs-img-full'), 'render: opt-out respected');
check(!fixture.content.includes('hs-img-full') && !fixture.content.includes('hs-img-probe'), 'stored article text is unchanged');

const browser = await chromium.launch();
try {
  for (const width of [320, 390, 768, 1024, 1440]) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(article, { waitUntil: 'load' });
    const ids = fixture.ids;
    // Lazy pictures load as they come into view; scroll through the article.
    await page.evaluate(async () => {
      for (let y = 0; y < document.body.scrollHeight; y += 300) {
        window.scrollTo(0, y);
        await new Promise(resolve => setTimeout(resolve, 40));
      }
    });
    await page.waitForFunction(id => {
      const image = document.querySelector(`img.wp-image-${id}`);
      return image && !image.classList.contains('hs-img-probe');
    }, ids.legacy, { timeout: 30000 });

    const state = await page.evaluate(ids => {
      const image = name => document.querySelector(`img.wp-image-${ids[name]}`);
      const box = element => {
        const rect = element.getBoundingClientRect();
        return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right };
      };
      const describe = name => {
        const element = image(name);
        const style = getComputedStyle(element);
        const figure = element.closest('figure');
        const caption = figure?.querySelector('figcaption');
        const captionStyle = caption ? getComputedStyle(caption) : null;
        return {
          classes: [...element.classList],
          radius: style.borderTopLeftRadius,
          shadow: style.boxShadow,
          rect: box(element),
          caption: caption ? { rect: box(caption), position: captionStyle.position, color: captionStyle.color } : null,
          figure: figure ? box(figure) : null,
        };
      };
      return {
        stylesheet: !!document.querySelector('link[href*="hs-article-image-frame/frame.css"]'),
        script: !!document.querySelector('script[src*="hs-article-image-frame/frame.js"]'),
        art: describe('art'),
        screenshot: describe('screenshot'),
        legacy: describe('legacy'),
        card: describe('card'),
        icon: describe('icon'),
        optout: describe('optout'),
        scrollWidth: document.documentElement.scrollWidth,
      };
    }, ids);

    const at = message => `${width}px: ${message}`;
    check(errors.length === 0, at(`page errors ${errors.join('; ')}`));
    check(state.stylesheet && state.script, at('frame assets are on the article'));
    for (const name of ['art', 'screenshot', 'legacy']) {
      check(state[name].classes.includes('hs-img-full'), at(`${name} framed (${state[name].classes})`));
      check(state[name].radius === '6px', at(`${name} radius ${state[name].radius}`));
      check(state[name].shadow === 'rgba(0, 0, 0, 0.9) 5px 5px 18px 0px', at(`${name} shadow ${state[name].shadow}`));
    }
    for (const name of ['art', 'legacy']) {
      const { caption, rect, figure } = state[name];
      check(caption && caption.position === 'absolute', at(`${name} caption on the picture`));
      check(caption && Math.abs(caption.rect.bottom - rect.bottom) <= 1, at(`${name} caption bottom ${caption?.rect.bottom} vs picture ${rect.bottom}`));
      check(caption && caption.rect.top >= rect.top, at(`${name} caption inside the picture`));
      check(caption && caption.color === 'rgba(255, 255, 255, 0.9)', at(`${name} caption colour ${caption?.color}`));
      check(figure && Math.abs(figure.bottom - rect.bottom) <= 1, at(`${name} caption box ends with the picture`));
    }
    check(!state.card.classes.includes('hs-img-full') && state.card.shadow === 'none' && state.card.radius === '0px', at('card untouched'));
    check(state.card.caption.position === 'static' && state.card.caption.rect.top >= state.card.rect.bottom - 1, at('card caption stays under the card'));
    check(state.icon.shadow === 'none' && state.optout.shadow === 'none', at('icon and opt-out untouched'));
    check(state.scrollWidth <= width, at(`horizontal scroll ${state.scrollWidth}`));

    await page.screenshot({ path: `${shots}/article-${width}.png`, fullPage: true });
    await context.close();
  }
} finally {
  await browser.close();
}

writeFileSync('.artifacts/image-frame/report.json', JSON.stringify({ article, failures }, null, 2));
assert.deepEqual(failures, [], failures.join('\n'));
console.log('Image frame integration: OK');
