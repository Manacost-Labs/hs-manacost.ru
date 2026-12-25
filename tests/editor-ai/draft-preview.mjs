import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { resizeEditorViewport } from '../support/editor-menus.mjs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

assert.equal(process.env.HS_EDITOR_AI_TEST_DISPOSABLE, '1');
const port = process.env.WP_TEST_PORT ?? '8888';
assert.match(port, /^\d+$/);
const base = `http://127.0.0.1:${port}`;
const post = Number(process.env.HS_DRAFT_PREVIEW_TEST_POST);
const foreign = Number(process.env.HS_EDITOR_AI_TEST_POST);
assert.ok(post > 0 && foreign > 0 && post !== foreign);

const browser = await launchFixtureBrowser();
try {
	const author = await browser.newContext({ viewport: { width: 1440, height: 900 } });
	const guest = await browser.newContext();
	for (const context of [author, guest]) {
		await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
	}
	const editor = await author.newPage();
	await editor.goto(`${base}/wp-login.php`);
	await editor.waitForFunction(() => document.activeElement?.id === 'user_login'); // see integration-login.mjs
	await editor.locator('#user_login').fill('ai-preview-author');
	await editor.locator('#user_pass').fill(process.env.WP_TEST_ADMIN_PASSWORD);
	await editor.locator('#wp-submit').click();
	await editor.waitForURL('**/wp-admin/edit.php');
	await editor.goto(`${base}/wp-admin/post.php?post=${post}&action=edit`);
	await expect(editor.getByRole('button', { name: 'ИИ-помощник' })).toBeVisible();
	const box = editor.locator('#hs-draft-preview');
	const create = box.getByRole('button', { name: 'Создать ссылку' });
	const field = box.getByLabel('Ссылка на предпросмотр');
	await create.click({ timeout: 5000 });
	await expect(field).not.toHaveValue('');
	const link = new URL(await field.inputValue());
	assert.equal(link.origin, base);
	const viewer = await guest.newPage();
	const rendered = viewer.waitForResponse(response => response.request().method() === 'POST');
	await viewer.goto(link.href);
	const read = await rendered;
	const secret = link.hash.slice(1);
	assert.equal(secret.length, 48);
	assert.equal(read.url().includes(secret), false, 'bearer is not sent in the request URL');
	const endpoint = new URL(link);
	endpoint.hash = '';
	const previewPost = (url, bearer) => guest.request.post(url, {
		maxRedirects: 0, form: { hs_draft_preview: bearer }
	});
	assert.equal(read.status(), 200);
	assert.match(read.headers()['cache-control'], /no-store/);
	assert.match(read.headers()['x-robots-tag'], /noindex/);
	assert.equal(read.headers()['referrer-policy'], 'no-referrer');
	assert.match(await read.text(), /Shared draft fixture body/);
	assert.equal((await guest.request.get(`${base}/?p=${post}&preview=true`, { maxRedirects: 0 })).status(), 404);
	assert.equal((await previewPost(endpoint.href, 'invalid')).status(), 404);
	const changed = new URL(endpoint);
	changed.searchParams.set('p', String(foreign));
	assert.equal((await previewPost(changed.href, secret)).status(), 404);
	const rejected = await author.request.post(`${base}/wp-admin/admin-ajax.php`, { form: {
		action: 'hs_draft_preview', post_id: String(foreign), nonce: await box.getAttribute('data-nonce')
	} });
	assert.equal(rejected.status(), 403);
	await resizeEditorViewport(editor, { width: 390, height: 844 });
	await box.getByRole('button', { name: 'Отозвать ссылку' }).focus();
	await editor.keyboard.press('Enter');
	await expect(box.getByRole('status')).toHaveText('Ссылка отозвана.');
	assert.equal((await previewPost(endpoint.href, secret)).status(), 404);
	console.log('Author desktop AI, anonymous draft rendering, no-store/noindex, foreign denial and mobile keyboard revoke: PASS');
} finally {
	await browser.close();
}
