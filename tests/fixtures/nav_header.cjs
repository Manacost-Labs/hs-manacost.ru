// Behaviour of hs-manacost-nav-menu/header.js against a minimal fake DOM: menu toggle and the phone sticky bar.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const src = fs.readFileSync(path.join(__dirname, '../../wordpress/mu-plugins/hs-manacost-nav-menu/header.js'), 'utf8');
const php = fs.readFileSync(path.join(__dirname, '../../wordpress/mu-plugins/hs-manacost-nav-menu.php'), 'utf8');
const snap = php.match(/wp_add_inline_script\( 'td-site-min', "(.*?)", 'before' \)/)[1];

// The inline script before the theme's: only "smart snap on phones" becomes plain pinning plus header.js.
for (const [mode, after, flag] of [['smart_snap_mobile', 'snap', 1], ['snap', 'snap', undefined], ['smart_snap_always', 'smart_snap_always', undefined], ['', '', undefined]]) {
	const win = { tds_snap_menu: mode };
	new Function('window', snap)(win);
	assert.strictEqual(win.tds_snap_menu, after, 'theme mode ' + mode);
	assert.strictEqual(win.hsSmartSnap, flag, 'flag for ' + mode);
}

function classes() {
	const set = new Set();
	return {
		contains: c => set.has(c),
		add: c => set.add(c),
		remove: c => set.delete(c),
		toggle: (c, force) => {
			const on = undefined === force ? !set.has(c) : force;
			on ? set.add(c) : set.delete(c);
			return on;
		},
	};
}

function page({ smart = 1, width = 390, height = 844, ua = 'iPhone', menu, scrollHeight = 5000 } = {}) {
	const doc = {}, win = {}, bar = { classList: classes() }, body = { classList: classes() };
	const on = (store, type, fn) => (store[type] = store[type] || []).push(fn);
	doc.body = body;
	doc.documentElement = { scrollHeight };
	doc.events = {};
	doc.addEventListener = (type, fn) => on(doc.events, type, fn);
	doc.querySelector = sel => ('.td-header-menu-wrap' === sel ? bar : null);
	doc.sheet = [{ style: { transition: '' }, seen: [] }, { style: { transition: '' }, seen: [] }];
	doc.querySelectorAll = sel => ('#td-mobile-nav, .td-menu-background' === sel ? doc.sheet : []);
	Object.assign(win, { innerWidth: width, innerHeight: height, pageYOffset: 0, hsSmartSnap: smart, tdMobileMenu: menu, events: {} });
	win.addEventListener = (type, fn) => on(win.events, type, fn);
	// Records the transition each sheet element had when its style was resolved after the class change.
	win.getComputedStyle = el => (el.seen.push([el.style.transition, body.classList.contains('td-menu-mob-open-menu')]), { opacity: '0' });
	new Function('window', 'document', 'navigator', src)(win, doc, { userAgent: ua });
	const fire = (store, type, event) => (store[type] || []).forEach(fn => fn(event));
	return {
		win, bar, body,
		ready: () => fire(doc.events, 'DOMContentLoaded'),
		pageshow: persisted => fire(win.events, 'pageshow', { persisted }),
		sheet: doc.sheet,
		// The theme pins the bar (td-affix) as soon as the page leaves the top.
		scroll: y => {
			win.pageYOffset = y;
			y > 0 ? bar.classList.add('td-affix') : bar.classList.remove('td-affix');
			fire(win.events, 'scroll');
			return bar.classList.contains('hs-hdr-away');
		},
		click: hit => {
			const calls = [];
			const target = { closest: sel => (calls.push(sel), hit ? {} : null) };
			fire(doc.events, 'click', { target, preventDefault: () => calls.push('prevent'), stopPropagation: () => calls.push('stop') });
			return calls;
		},
	};
}

// Menu toggle works before DOM ready, cancels the "#" jump and keeps the theme's own toggle from undoing it.
let p = page();
let calls = p.click(true);
assert.ok(calls[0].includes('#td-top-mobile-toggle a') && calls[0].includes('.td-mobile-close span'), 'toggle and close are handled');
assert.ok(calls.includes('prevent') && calls.includes('stop'), 'navigation and the theme handler are stopped');
assert.ok(p.body.classList.contains('td-menu-mob-open-menu'), 'first tap opens');
p.click(true);
assert.ok(!p.body.classList.contains('td-menu-mob-open-menu'), 'second tap closes');
assert.deepStrictEqual(p.click(false).filter(c => 'prevent' === c || 'stop' === c), [], 'other clicks are untouched');
p.click(true);
p.pageshow(false);
assert.ok(p.body.classList.contains('td-menu-mob-open-menu'), 'a normal page show keeps the state');
p.pageshow(true);
assert.ok(!p.body.classList.contains('td-menu-mob-open-menu'), 'back/forward cache restores the page with the menu closed');
p.sheet.forEach(el => {
	assert.deepStrictEqual(el.seen, [['none', false]], 'closed without the fade-out');
	assert.strictEqual(el.style.transition, '', 'transitions are back for the next open');
});
p = page({ menu: 'disabled' });
p.click(true);
assert.ok(!p.body.classList.contains('td-menu-mob-open-menu'), 'a disabled theme menu stays closed');

// Phone sticky bar: whole bar away on the way down, back on any scroll up, always shown at the top.
p = page();
p.ready();
assert.strictEqual(p.scroll(8), false, 'a small first scroll keeps the bar');
assert.strictEqual(p.scroll(308), true, 'scrolling down tucks it away');
assert.strictEqual(p.scroll(302), false, 'six pixels up bring it back');
assert.strictEqual(p.scroll(312), false, 'jitter down keeps it');
assert.strictEqual(p.scroll(330), true, 'a real scroll down hides it again');
p.body.classList.add('td-menu-mob-open-menu');
assert.strictEqual(p.scroll(600), false, 'never hidden while the menu sheet is open');
p.body.classList.remove('td-menu-mob-open-menu');
assert.strictEqual(p.scroll(900), true);
assert.strictEqual(p.scroll(0), false, 'shown at the top');
assert.strictEqual(p.scroll(400), true);
assert.strictEqual(p.scroll(-30), false, 'iOS overscroll above the top shows it');
p = page({ scrollHeight: 2000 });
p.ready();
p.scroll(10);
assert.strictEqual(p.scroll(1156), true, 'at the bottom (2000 - 844)');
p.scroll(1190);
assert.strictEqual(p.scroll(1156), true, 'the iOS bounce back from bottom overscroll keeps it tucked');
assert.strictEqual(p.scroll(1140), false, 'a real scroll up from the bottom shows it');

// Wide screens, iPads and other theme sticky modes keep the theme's behaviour.
p = page({ width: 1280, height: 900 });
p.ready();
p.scroll(10);
assert.strictEqual(p.scroll(600), false, 'desktop bar stays pinned and visible');
p = page({ width: 820, height: 1180, ua: 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X)' });
p.ready();
p.scroll(10);
assert.strictEqual(p.scroll(600), false, 'iPad keeps the bar');
p = page({ smart: 0 });
p.ready();
assert.strictEqual((p.win.events.scroll || []).length, 0, 'no listener for other sticky modes');

// Menu sections: height, padding and gap move between the two stylesheet states, from wherever the section is.
function sections({ reduced = false } = {}) {
	const doc = {}, win = {}, events = {}, calls = [];
	let observer;
	const menu = { animate() {} };
	const make = (parent) => {
		const li = { parentNode: parent, classList: classes() };
		const sub = { li, hsMove: null };
		sub.animate = (frames, opts) => {
			const move = { frames, opts, cancelled: false, cancel() { this.cancelled = true; } };
			calls.push(move);
			return move;
		};
		li.querySelector = sel => (':scope > .sub-menu' === sel ? sub : null);
		return { li, sub };
	};
	doc.body = { classList: classes() };
	doc.addEventListener = (type, fn) => (events[type] = events[type] || []).push(fn);
	doc.querySelector = sel => ('#td-mobile-nav .td-mobile-main-menu' === sel ? menu : null);
	Object.assign(win, {
		innerWidth: 390, innerHeight: 844, pageYOffset: 0, addEventListener() {},
		matchMedia: () => ({ matches: reduced }),
		// Open sections are 120px tall with 6px padding and gap; a running move reports its current 60px.
		getComputedStyle: el => {
			const v = el.hsMove && !el.hsMove.cancelled ? '60px' : el.li.classList.contains('td-sub-menu-open') ? '120px' : '0px';
			const pad = '0px' === v ? '0px' : '6px';
			return { height: v, paddingTop: pad, paddingBottom: pad, marginTop: pad };
		},
		MutationObserver: function (cb) {
			observer = { cb, takeRecords: () => [], observe: (node, opts) => { observer.node = node; observer.opts = opts; } };
			return observer;
		},
	});
	new Function('window', 'document', 'navigator', src)(win, doc, { userAgent: 'iPhone' });
	(events.DOMContentLoaded || []).forEach(fn => fn());
	const toggle = (li, on) => {
		const old = li.classList.contains('td-sub-menu-open') ? 'menu-item td-sub-menu-open' : 'menu-item';
		li.classList.toggle('td-sub-menu-open', on);
		observer.cb([{ target: li, oldValue: old }]);
	};
	return { menu, make, toggle, calls, observer: () => observer };
}

let m = sections();
assert.ok(m.observer().opts.subtree && m.observer().opts.attributeOldValue, 'watches section classes');
let top = m.make(m.menu);
m.toggle(top.li, true);
assert.strictEqual(m.calls.length, 1, 'opening animates');
assert.strictEqual(m.calls[0].frames[0].height, '0px');
assert.strictEqual(m.calls[0].frames[1].height, '120px');
assert.strictEqual(m.calls[0].frames[1].marginTop, '6px');
assert.strictEqual(m.calls[0].opts.duration, 420);
top.sub.hsMove = m.calls[0];
m.toggle(top.li, false);
assert.ok(m.calls[0].cancelled, 'a tap mid-way replaces the running move');
assert.strictEqual(m.calls[1].frames[0].height, '60px', 'and continues from where the section is');
assert.strictEqual(m.calls[1].frames[1].height, '0px');
assert.strictEqual(m.calls[1].opts.duration, 300);
top.sub.hsMove = null;
m.toggle(top.li, true);
assert.strictEqual(top.sub.hsMove, m.calls[2], 'the running move is remembered');
m.calls[1].onfinish && m.calls[1].onfinish();
assert.strictEqual(top.sub.hsMove, m.calls[2], 'a replaced move finishing late does not forget the new one');
m.calls[2].onfinish();
assert.strictEqual(top.sub.hsMove, null, 'a finished move is forgotten');
m.calls.length = 0;
m.toggle(top.li, false);
assert.strictEqual(m.calls[0].frames[0].height, '120px', 'closing starts from the open height');
const nested = m.make({});
m.calls.length = 0;
m.toggle(nested.li, true);
assert.strictEqual(m.calls.length, 0, 'nested lists keep the stylesheet behaviour');
m.toggle(top.li, false);
assert.strictEqual(m.calls.length, 0, 'unrelated class changes are ignored');
m = sections({ reduced: true });
top = m.make(m.menu);
m.toggle(top.li, true);
assert.strictEqual(m.calls.length, 0, 'reduced motion: no animation');

// Desktop dropdown cards: the pointer (or focus) reaching the menu bar loads their lazy images once.
{
	const events = {}, doc = {}, imgs = [{ loading: 'lazy' }, { loading: 'lazy' }], listeners = {};
	const bar = {
		addEventListener: (type, fn) => (listeners[type] = fn),
		removeEventListener: (type, fn) => listeners[type] === fn && delete listeners[type],
		querySelectorAll: sel => ('.hs-nav-latest-card img[loading="lazy"]' === sel ? imgs.filter(i => 'lazy' === i.loading) : []),
	};
	doc.body = { classList: classes() };
	doc.addEventListener = (type, fn) => (events[type] = events[type] || []).push(fn);
	doc.querySelector = sel => ('#td-header-menu' === sel ? bar : null);
	const win = { innerWidth: 1440, innerHeight: 900, pageYOffset: 0, addEventListener() {} };
	new Function('window', 'document', 'navigator', src)(win, doc, { userAgent: 'Chrome' });
	(events.DOMContentLoaded || []).forEach(fn => fn());
	assert.deepStrictEqual(imgs.map(i => i.loading), ['lazy', 'lazy'], 'nothing loads before the pointer reaches the bar');
	listeners.pointerover();
	assert.deepStrictEqual(imgs.map(i => i.loading), ['eager', 'eager'], 'pointer on the bar loads the cards');
	assert.ok(!listeners.pointerover && !listeners.focusin, 'warms only once');
}

// Keyboard use: Tab marks the page (hs-nav-kbd) so header dropdowns stay open while focus is inside them (CSS
// :focus-within); any pointer press ends it, so a link clicked and left focused does not hold its panel open.
{
	const events = {};
	const doc = { body: { classList: classes() }, documentElement: { classList: classes() }, querySelector: () => null, querySelectorAll: () => [] };
	doc.addEventListener = (type, fn, capture) => (events[type] = events[type] || []).push([fn, capture]);
	new Function('window', 'document', 'navigator', src)({ addEventListener() {} }, doc, { userAgent: 'Chrome' });
	const fire = (type, event) => (events[type] || []).forEach(([fn]) => fn(event));
	assert.ok((events.keydown || []).every(([, capture]) => true === capture) && (events.pointerdown || []).every(([, capture]) => true === capture), 'listeners run before the theme can stop the event');
	assert.ok(!doc.documentElement.classList.contains('hs-nav-kbd'), 'a fresh page is in pointer mode');
	fire('keydown', { key: 'a' });
	fire('keydown', { key: 'Enter' });
	assert.ok(!doc.documentElement.classList.contains('hs-nav-kbd'), 'typing and Enter do not switch to keyboard mode');
	fire('keydown', { key: 'Tab', shiftKey: true });
	assert.ok(doc.documentElement.classList.contains('hs-nav-kbd'), 'Tab (also Shift+Tab) switches to keyboard mode');
	fire('pointerdown', {});
	assert.ok(!doc.documentElement.classList.contains('hs-nav-kbd'), 'a pointer press ends keyboard mode');
}

console.log('PASS');
