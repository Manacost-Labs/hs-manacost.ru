// Behaviour of hs-manacost-nav-menu/header.js against a minimal fake DOM: menu toggle and the phone sticky bar.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const src = fs.readFileSync(path.join(__dirname, '../../wordpress/mu-plugins/hs-manacost-nav-menu/header.js'), 'utf8');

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

function page({ mode = 'smart_snap_mobile', width = 390, height = 844, ua = 'iPhone', menu } = {}) {
	const doc = {}, win = {}, bar = { classList: classes() }, body = { classList: classes() };
	const on = (store, type, fn) => (store[type] = store[type] || []).push(fn);
	doc.body = body;
	doc.events = {};
	doc.addEventListener = (type, fn) => on(doc.events, type, fn);
	doc.querySelector = sel => ('.td-header-menu-wrap' === sel ? bar : null);
	Object.assign(win, { innerWidth: width, innerHeight: height, pageYOffset: 0, tdAffix: { tds_snap_menu: mode }, tdMobileMenu: menu, events: {} });
	win.addEventListener = (type, fn) => on(win.events, type, fn);
	new Function('window', 'document', 'navigator', src)(win, doc, { userAgent: ua });
	const fire = (store, type, event) => (store[type] || []).forEach(fn => fn(event));
	return {
		win, bar, body,
		ready: () => fire(doc.events, 'DOMContentLoaded'),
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
p = page({ menu: 'disabled' });
p.click(true);
assert.ok(!p.body.classList.contains('td-menu-mob-open-menu'), 'a disabled theme menu stays closed');

// Phone sticky bar: whole bar away on the way down, back on any scroll up, always shown at the top.
p = page();
p.ready();
assert.strictEqual(p.win.tdAffix.tds_snap_menu, 'snap', 'the theme only pins the bar');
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

// Wide screens, iPads and other theme sticky modes keep the theme's behaviour.
p = page({ width: 1280, height: 900 });
p.ready();
p.scroll(10);
assert.strictEqual(p.scroll(600), false, 'desktop bar stays pinned and visible');
p = page({ width: 820, height: 1180, ua: 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X)' });
p.ready();
p.scroll(10);
assert.strictEqual(p.scroll(600), false, 'iPad keeps the bar');
p = page({ mode: 'snap' });
p.ready();
assert.strictEqual(p.win.tdAffix.tds_snap_menu, 'snap');
assert.strictEqual((p.win.events.scroll || []).length, 0, 'no listener for other sticky modes');
p = page({ mode: 'smart_snap_always' });
p.ready();
assert.strictEqual(p.win.tdAffix.tds_snap_menu, 'smart_snap_always', 'other smart modes are left alone');

console.log('PASS');
