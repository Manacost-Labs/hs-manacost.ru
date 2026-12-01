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
	Object.assign(win, { innerWidth: width, innerHeight: height, pageYOffset: 0, hsSmartSnap: smart, tdMobileMenu: menu, events: {} });
	win.addEventListener = (type, fn) => on(win.events, type, fn);
	new Function('window', 'document', 'navigator', src)(win, doc, { userAgent: ua });
	const fire = (store, type, event) => (store[type] || []).forEach(fn => fn(event));
	return {
		win, bar, body,
		ready: () => fire(doc.events, 'DOMContentLoaded'),
		pageshow: persisted => fire(win.events, 'pageshow', { persisted }),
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

console.log('PASS');
