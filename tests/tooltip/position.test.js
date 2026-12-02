const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const script = resolve(__dirname, '../../wordpress/plugins/hs-tooltip/assets/hs-tooltip-v115.js');
const CARD = { width: 240, height: 364 };
const LOADER = { width: 240, height: 60 };

/**
 * Minimal DOM: the tooltip box has no size while hidden (display: none), the loader size while the
 * card image loads and the card size once the image has loaded — like the real page.
 */
function setup({ innerWidth = 1280, innerHeight = 720 } = {}) {
  const listeners = {};
  let box = null;
  let image = null;
  function createElement(tag) {
    const attributes = {};
    const element = {
      tag, style: {}, children: [], className: '',
      classList: { add() {}, remove() {}, contains: () => false },
      appendChild(child) { this.children.push(child); },
      setAttribute(key, value) { attributes[key] = value; },
      getAttribute: key => attributes[key],
      removeAttribute(key) { delete attributes[key]; },
      querySelector() { return null; },
      getBoundingClientRect() {
        if (this !== box || this.style.display !== 'block') return { width: 0, height: 0 };
        return image && image.loaded ? CARD : LOADER;
      },
    };
    if (tag === 'div' && !box) box = element;
    if (tag === 'img') image = element;
    return element;
  }
  const target = {
    getAttribute: name => (name === 'data-image' ? '/card.png' : null),
    setAttribute() {},
    getBoundingClientRect: () => ({ left: 0, right: 100, top: 0, bottom: 20, width: 100, height: 20 }),
  };
  const context = {
    window: { innerWidth, innerHeight, requestIdleCallback() {}, matchMedia: () => ({ matches: true }) },
    navigator: {},
    Date,
    requestAnimationFrame: callback => callback(),
    setTimeout: () => 0,
    clearTimeout() {},
    Image: class { set src(url) {} },
    document: {
      readyState: 'complete',
      body: { addEventListener(type, callback) { listeners[type] = callback; }, appendChild() {} },
      documentElement: { appendChild() {} },
      createElement,
      querySelectorAll: () => [],
      getElementsByClassName: () => [target],
      addEventListener() {},
    },
  };
  runInNewContext(readFileSync(script, 'utf8'), context);
  const point = (x, y) => ({ target: { nodeType: 1, closest: selector => (selector === '.hs-card-tooltip' ? target : null) }, clientX: x, clientY: y });
  return {
    hover(x, y) { listeners.mouseover(point(x, y)); },
    loadImage() { image.loaded = true; image.onload(); },
    rect() {
      const size = box.getBoundingClientRect();
      const left = parseFloat(box.style.left), top = parseFloat(box.style.top);
      return { left, top, right: left + size.width, bottom: top + size.height };
    },
  };
}

test('a card opened near the bottom-right corner stays on screen, before and after its image loads', () => {
  const tip = setup({ innerWidth: 1280, innerHeight: 720 });
  tip.hover(1200, 700);
  let r = tip.rect();
  assert.ok(r.right <= 1280 && r.bottom <= 720 && r.left >= 0 && r.top >= 0, `loading box off screen: ${JSON.stringify(r)}`);
  // The image arrives while the pointer rests: the taller card must be re-placed without a mousemove.
  tip.loadImage();
  r = tip.rect();
  assert.ok(r.right <= 1280 && r.bottom <= 720 && r.left >= 0 && r.top >= 0, `card off screen: ${JSON.stringify(r)}`);
});

test('a card taller than the space above and below is clamped inside a short window', () => {
  const tip = setup({ innerWidth: 1176, innerHeight: 400 });
  tip.hover(300, 200);
  tip.loadImage();
  const r = tip.rect();
  // Neither below (215 + 364) nor above (200 - 15 - 364) fits: pin to the top edge.
  assert.equal(r.top, 0, `card not clamped: ${JSON.stringify(r)}`);
  assert.ok(r.bottom <= 400);
});

test('a card opened in free space still follows the pointer with the usual offset', () => {
  const tip = setup();
  tip.hover(100, 100);
  tip.loadImage();
  const r = tip.rect();
  assert.equal(r.left, 115);
  assert.equal(r.top, 115);
});
