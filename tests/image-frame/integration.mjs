// The article image frame on a real WordPress + Newspaper article (ops/integration/image-frame.sh):
// upload classification, rendered classes, the WP-CLI backfill and the published page.
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const read = file => readFileSync(`.artifacts/image-frame/${file}`, 'utf8');
const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(line => line.includes('=')).map(line => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
const fixture = JSON.parse(read('fixture.json'));
const before = JSON.parse(read('before.json'));
const after = JSON.parse(read('after.json'));
const ids = fixture.ids;
const base = `http://127.0.0.1:${env.WP_TEST_PORT}`;
const article = `${base}/?p=${fixture.post}`;
const shots = '.artifacts/image-frame/screenshots';
mkdirSync(shots, { recursive: true });

const failures = [];
const check = (condition, message) => { if (!condition) failures.push(message); };
const has = (render, kind, name, cls) => (render[kind][name] || '').split(/\s+/).includes(cls);

// Stored at upload.
check(fixture.stored.screenshot === 'opaque', `upload: screenshot stored ${fixture.stored.screenshot}`);
check(fixture.stored.card === 'transparent', `upload: card stored ${fixture.stored.card}`);
check(fixture.stored.art === '' && fixture.stored.long === '', 'upload: JPEG needs no stored answer');
check(fixture.stored.legacy === '' && fixture.stored.plain === '', 'fixture: older pictures have no stored answer');
check(!/hs-img-(full|probe)|hs-caption-over/.test(fixture.content), 'stored article text is unchanged');

// Rendered by the server before the backfill.
check(has(before, 'images', 'art', 'hs-img-full') && has(before, 'figures', 'art', 'hs-caption-over'), `before: JPEG framed, caption over it (${before.images.art} / ${before.figures.art})`);
check(has(before, 'images', 'screenshot', 'hs-img-full'), `before: opaque PNG framed by the server (${before.images.screenshot})`);
check(!has(before, 'images', 'card', 'hs-img-full') && !has(before, 'images', 'card', 'hs-img-probe') && !has(before, 'figures', 'card', 'hs-caption-over'), 'before: card untouched');
check(has(before, 'images', 'legacy', 'hs-img-probe') && !has(before, 'figures', 'legacy', 'hs-caption-over'), `before: unknown captioned PNG keeps its caption under it (${before.figures.legacy})`);
check(has(before, 'images', 'plain', 'hs-img-probe'), 'before: unknown PNG left to the browser');
check(has(before, 'images', 'long', 'hs-img-full') && !has(before, 'figures', 'long', 'hs-caption-over'), 'before: a long caption stays under its framed picture');
check(!has(before, 'images', 'icon', 'hs-img-full') && !has(before, 'images', 'optout', 'hs-img-full'), 'before: icon and opt-out untouched');
check(has(before, 'images', 'linked', 'hs-img-probe') && !before.images.linked.includes('[crossorigin]'), `before: a picture pasted by URL goes to the browser probe, without CORS on this host (${before.images.linked})`);
check(has(before, 'images', 'youtube', 'hs-video-frame'), `before: the YouTube player is marked (${before.images.youtube})`);
check(before.video === true, 'before: the [video] shortcode rendered');
check(has(before, 'images', 'cdn-gif', 'hs-img-probe') && !before.images['cdn-gif'].includes('[crossorigin]'), `before (WP-CLI, no frame.js): the CDN GIF is probed without CORS (${before.images['cdn-gif']})`);
for (const name of ['card', 'inline', 'external-shortcode']) {
  const classes = before.images[name] || '';
  check(name in before.images && !classes.includes('hs-img-probe') && !classes.includes('hs-img-full') && !classes.includes('[crossorigin]'), `before: ${name} is never marked (${classes})`);
}

// The backfill: counts, applies, then has nothing left.
const dryRun = read('backfill-dry-run.txt');
check(dryRun.includes(`${ids.legacy}\timage/png\tpending`) && !dryRun.includes(`${ids.plain}\t`), `backfill dry run lists only the captioned picture: ${dryRun.trim()}`);
check(/"pending":1\b/.test(dryRun), 'backfill dry run counts one picture');
check(/"pending":0\b/.test(read('backfill-after.txt')), 'backfill --after skips pictures up to that ID');
const applied = read('backfill.txt');
check(applied.includes(`${ids.legacy}\timage/png\topaque`) && /"opaque":1\b/.test(applied), `backfill classifies it: ${applied.trim()}`);
check(applied.includes(`"last":${ids.legacy}`), 'backfill prints the last processed ID for --after');
check(/"pending":0\b/.test(read('backfill-again.txt')), 'a second backfill run has nothing to do');
check(after.stored.legacy === 'opaque' && after.stored.plain === '', `after: stored ${JSON.stringify(after.stored)}`);
check(has(after, 'images', 'legacy', 'hs-img-full') && has(after, 'figures', 'legacy', 'hs-caption-over'), `after: the backfilled picture gets the caption over it (${after.figures.legacy})`);

const browser = await launchFixtureBrowser();
try {
  for (const width of [320, 390, 768, 1024, 1440]) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    const page = await context.newPage();
    // The YouTube player is not needed: only its frame is checked.
    await page.route(/youtube\.com|ytimg\.com|googlevideo\.com/, route => route.abort());
    // Blizzard's CDN, answered locally the way it answers live: with Access-Control-Allow-Origin: *.
    await page.route(/bnetcmsus-a\.akamaihd\.net/, route => route.fulfill({ status: 200, contentType: 'image/gif', headers: { 'Access-Control-Allow-Origin': '*', 'Cache-Control': 'public, max-age=1291' }, body: readFileSync('tests/image-frame/fixtures/clip.gif') }));
    const served = await (await page.request.get(article)).text();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(article, { waitUntil: 'load' });
    // Lazy pictures load as they come into view; scroll through the article.
    await page.evaluate(async () => {
      for (let y = 0; y < document.body.scrollHeight; y += 300) {
        window.scrollTo(0, y);
        await new Promise(resolve => setTimeout(resolve, 40));
      }
    });
    await page.waitForFunction(id => {
      const image = document.querySelector(`img.wp-image-${id}`);
      const linked = document.querySelector('[data-hs-fixture="linked"]');
      const cdn = document.querySelector('[data-hs-fixture="cdn-gif"]');
      return image && !image.classList.contains('hs-img-probe') && linked && !linked.classList.contains('hs-img-probe') && cdn && !cdn.classList.contains('hs-img-probe');
    }, ids.plain, { timeout: 30000 });

    await page.waitForFunction(() => document.querySelector('[data-hs-fixture="lost"]').closest('.hs-lost'), null, { timeout: 30000 })
      .catch(() => failures.push(`${width}px: a picture without a file stays on the page`));
    await page.waitForFunction(() => !document.querySelector('.td-post-content [data-hs-skeleton]'), null, { timeout: 30000 })
      .catch(() => failures.push(`${width}px: a picture the reader passed is still a skeleton`));

    const state = await page.evaluate(ids => {
      const box = element => {
        const rect = element.getBoundingClientRect();
        return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right };
      };
      const describe = name => {
        const element = document.querySelector(`img.wp-image-${ids[name]}`);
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
      const result = {
        stylesheet: !!document.querySelector('link[href*="hs-article-image-frame/frame.css"]'),
        script: !!document.querySelector('script[src*="hs-article-image-frame/frame.js"]'),
        scrollWidth: document.documentElement.scrollWidth,
      };
      for (const name of Object.keys(ids)) result[name] = describe(name);
      const frame = element => element ? (({ borderTopLeftRadius, boxShadow }) => ({ radius: borderTopLeftRadius, shadow: boxShadow }))(getComputedStyle(element)) : null;
      result.linked = { classes: [...document.querySelector('[data-hs-fixture="linked"]').classList] };
      result.components = ['card', 'inline'].map(name => frame(document.querySelector(`[data-hs-fixture="${name}"]`)));
      const cdn = document.querySelector('[data-hs-fixture="cdn-gif"]');
      result.cdn = { classes: [...cdn.classList], crossorigin: cdn.getAttribute('crossorigin'), retried: cdn.hasAttribute('data-hs-frame-retried') };
      result.lost = document.querySelector('[data-hs-fixture="lost"]').closest('p').getBoundingClientRect().height;
      result.videoFrame = frame(document.querySelector('.td-post-content .wp-video'));
      result.youtubeFrame = frame(document.querySelector('[data-hs-fixture="youtube"]'));
      return result;
    }, ids);

    const at = message => `${width}px: ${message}`;
    check(errors.length === 0, at(`page errors ${errors.join('; ')}`));
    check(state.stylesheet && state.script, at('frame assets are on the article'));
    for (const name of ['art', 'screenshot', 'legacy', 'plain', 'long']) {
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
    check(state.long.caption.position === 'static' && state.long.caption.rect.top >= state.long.rect.bottom - 1, at('a long caption stays under its picture'));
    check(!state.card.classes.includes('hs-img-full') && state.card.shadow === 'none' && state.card.radius === '0px', at('card untouched'));
    check(state.card.caption.position === 'static' && state.card.caption.rect.top >= state.card.rect.bottom - 1, at('card caption stays under the card'));
    check(state.icon.shadow === 'none' && state.optout.shadow === 'none', at('icon and opt-out untouched'));
    check(state.linked.classes.includes('hs-img-full'), at(`a picture pasted by URL is framed once it proves opaque (${state.linked.classes})`));
    check(state.components.every(box => box && box.shadow === 'none'), at(`article card and inline picture keep their own look (${JSON.stringify(state.components)})`));
    check(/<img[^>]*data-hs-fixture="cdn-gif"[^>]*crossorigin="anonymous"|<img[^>]*crossorigin="anonymous"[^>]*data-hs-fixture="cdn-gif"/.test(served), at('the article page asks Blizzard\'s CDN in CORS mode'));
    check(state.cdn.classes.includes('hs-img-full') && state.cdn.crossorigin === 'anonymous' && !state.cdn.retried, at(`the CDN GIF is read and framed (${JSON.stringify(state.cdn)})`));
    check(state.lost === 0, at(`a lost picture leaves no hole in the text (${state.lost}px)`));
    const [themeStyles, loadingRules, loadingScript] = ['td-theme-css', 'hs-smooth-loading-inline-css', 'hs-smooth-loading-js-after'].map(id => served.search(new RegExp(`id=['"]${id}['"]`)));
    check(themeStyles > 0 && loadingRules > themeStyles && loadingRules < served.indexOf('</head>'), at('the loading rules stand in the head after the styles of the theme'));
    check(loadingScript > served.search(/<footer\b|tdc-footer/), at('the script that finishes the skeletons stands at the end of the article'));
    check(served.includes('id="hs-lost-images-js"') && served.indexOf('id="hs-lost-images-js"') < served.search(/<img\b/), at('the script for lost pictures stands before the first picture'));
    for (const [name, box] of [['video', state.videoFrame], ['youtube', state.youtubeFrame]]) {
      check(box && box.radius === '6px' && box.shadow === 'rgba(0, 0, 0, 0.9) 5px 5px 18px 0px', at(`${name} player framed (${JSON.stringify(box)})`));
    }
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
