// The rollback: with hs_manacost_site_header off the theme's own menus come back and nothing of the header is printed.
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const env = Object.fromEntries(readFileSync('.artifacts/integration/runtime.env', 'utf8').split('\n').filter(l => l.includes('=')).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const html = await (await fetch(`http://127.0.0.1:${env.WP_TEST_PORT}/`)).text();
assert.ok(html.includes('id="td-header-menu"') && html.includes('td-mobile-main-menu'), 'The theme bar and its phone menu are back');
assert.ok(!/<body[^>]+class="[^"]*\bhs-hdr2\b/.test(html), 'No hs-hdr2 body class');
for (const needle of ['id="hs-hdr"', 'id="hs-site-header"', 'site-header.css']) {
	assert.ok(!html.includes(needle), `Nothing of the new header: ${needle}`);
}
console.log('site-header off: PASS (4 checks)');
