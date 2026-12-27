// Exercise the real session indicator and card controls without a live account.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { launchFixtureBrowser } from '../support/fixture-browser.cjs';

const browser = await launchFixtureBrowser();
const base = 'https://fixture.invalid';
const api = 'https://api.hs-manacost.ru/v1/';
const mu = 'wordpress/mu-plugins/';
const headers = { 'Access-Control-Allow-Origin': '*' };
const card = '<li class="hscl-card" data-download-id="TTN_920"><a class="hscl-card__link" href="/card">Карта</a></li>';
try {
	for (const width of [1440, 320, 390, 767, 768, 1018, 1019, 1024, 1140, 1141]) {
		const touch = width < 768;
		const page = await browser.newPage({ viewport: { width, height: 800 }, hasTouch: touch });
		page.setDefaultTimeout(2500);
		let allowed = false;
		const files = [];
		await page.route(base + '/library/', route => route.fulfill({ contentType: 'text/html',
			body: '<meta charset="utf-8"><a data-mc-reader-entry href="/account/">Кабинет</a><main id="hs-card-library"><ul class="hscl-grid">' + card + '</ul></main>' }));
		await page.route(base + '/reader-api/v1/me', route => route.fulfill({ json: {
			user: { displayName: 'Читатель' }, canDownloadCards: allowed,
		} }));
		await page.route(api + '**', route => {
			const path = route.request().url().slice(api.length);
			if (path === 'cards/TTN_920') {
				const renders = {};
				for (const kind of ['normal', 'golden', 'signature', 'diamond']) {
					renders[kind] = { full: { url: api + 'renders/TTN_920/' + kind + '.webp?v=abc' } };
				}
				return route.fulfill({ headers, json: { data: { id: 'TTN_920', renders } } });
			}
			files.push(path);
			return route.fulfill({ headers, contentType: 'image/webp', body: 'original-' + path });
		});
		await page.context().addCookies([{ url: base, name: 'mc_reader_signed_in', value: '1' }]);
		const load = async () => {
			await page.goto(base + '/library/');
			await page.addStyleTag({ path: mu + 'hs-card-library/library.css' });
			await page.addScriptTag({ path: mu + 'hs-card-library/versions.js' });
			await page.addScriptTag({ path: mu + 'hs-manacost-reader/header-session.js' });
		};
		const trigger = page.getByRole('button', { name: /Скачать/ });
		await load();
		await page.getByText('Читатель').waitFor();
		assert.equal(await trigger.count(), 0);
		allowed = true;
		await load();
		if (!touch) await page.getByRole('link', { name: 'Карта' }).hover();
		await trigger.waitFor();
		for (const [kind, label] of [['normal', 'Обычная'], ['golden', 'Золотая'], ['signature', 'Сигнатурная']]) {
			if (touch) await trigger.tap();
			else await trigger.press('Enter');
			const choice = page.getByRole('button', { name: label });
			await choice.waitFor();
			assert.equal(await page.getByText('Алмазная').count(), 0);
			assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
			const download = page.waitForEvent('download');
			await choice.click();
			const file = await download;
			assert.equal(file.suggestedFilename(), 'TTN_920-' + kind + '.webp');
			assert.equal(readFileSync(await file.path(), 'utf8'), 'original-renders/TTN_920/' + kind + '.webp?v=abc');
			assert.equal(page.url(), base + '/library/');
		}
		assert.ok(files.length >= 3);
		await trigger.press('Enter');
		await page.keyboard.press('Escape');
		assert.equal(await page.getByRole('button', { name: 'Обычная' }).isVisible(), false);
		await page.evaluate(() => {
			const grid = document.querySelector('ul');
			grid.replaceChildren(grid.firstElementChild.cloneNode(true));
			document.dispatchEvent(new Event('hscl:navigated'));
		});
		await trigger.press('Enter');
		await page.getByRole('button', { name: 'Золотая' }).waitFor();
		await page.close();
	}
	console.log('Card downloads passed');
} finally {
	await browser.close();
}
