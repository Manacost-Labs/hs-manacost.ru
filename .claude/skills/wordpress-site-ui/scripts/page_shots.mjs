// Снимки живых страниц для сравнения оформления. Счётчики, реклама, REST и admin-ajax не запрашиваются.
// node page_shots.mjs <папка> <https-адрес>...   Playwright берётся из node_modules текущего worktree.
import { createRequire } from 'node:module';
import { existsSync, mkdirSync } from 'node:fs';
import { join, resolve } from 'node:path';

const HOSTS = [ 'hs-manacost.ru', 'hs-manacost.com' ];
const ART = [ 'api.hs-manacost.ru', 'art.hearthstonejson.com', 'api.kolodahearthstone.com' ];
const VIEWS = [
	{ tag: 'desktop', viewport: { width: 1440, height: 900 } },
	{ tag: 'mobile', viewport: { width: 390, height: 844 } },
	{ tag: 'dark', viewport: { width: 1440, height: 900 }, dark: true },
];

const [ folder, ...addresses ] = process.argv.slice( 2 );
const pages = addresses.map( ( address ) => new URL( address ) );
if ( ! folder || ! pages.length || pages.some( ( url ) => url.protocol !== 'https:' || ! HOSTS.includes( url.host ) ) ) {
	console.error( 'Нужны папка и адреса https://hs-manacost.ru/... или https://hs-manacost.com/...' );
	process.exit( 2 );
}

let chromium;
try {
	( { chromium } = createRequire( resolve( 'package.json' ) )( '@playwright/test' ) );
} catch {
	console.error( 'Playwright не установлен. Выполните npm ci --ignore-scripts в корне worktree.' );
	process.exit( 2 );
}

mkdirSync( folder, { recursive: true } );
const chrome = '/usr/bin/google-chrome';
const browser = await chromium.launch( existsSync( chrome ) ? { executablePath: chrome } : {} );
let failed = 0;
for ( const view of VIEWS ) {
	const context = await browser.newContext( { viewport: view.viewport, serviceWorkers: 'block' } );
	await context.addInitScript( ( dark ) => localStorage.setItem( 'hs-color-scheme', dark ? 'dark' : 'light' ), !! view.dark );
	for ( const url of pages ) {
		const page = await context.newPage();
		await page.route( '**/*', ( route ) => {
			const request = route.request();
			const target = new URL( request.url() );
			const asset = target.host === url.host && /^\/wp-(content|includes)\//.test( target.pathname );
			const allowed = request.url() === url.href || asset || ART.includes( target.host );
			return 'GET' === request.method() && allowed ? route.continue() : route.abort();
		} );
		const mirror = url.host === HOSTS[ 1 ] ? 'com-' : '';
		const name = `${ mirror }${ url.pathname.replace( /^\/|\/$/g, '' ).replace( /[^\w-]+/g, '-' ) || 'home' }-${ view.tag }.png`;
		try {
			const answer = await page.goto( url.href, { waitUntil: 'load', timeout: 45000 } );
			// Первое движение мыши запускает отложенные скрипты WP Rocket.
			await page.mouse.move( 200, 300 );
			await page.waitForTimeout( 1500 );
			// Прокрутка догружает ленивые картинки. Фон закрытого меню темы иначе наезжает на полный снимок.
			await page.evaluate( async () => {
				for ( let top = 0; top < document.body.scrollHeight; top += innerHeight ) {
					scrollTo( { top, behavior: 'instant' } );
					await new Promise( ( next ) => setTimeout( next, 150 ) );
				}
				scrollTo( { top: 0, behavior: 'instant' } );
				const loading = [ ...document.images ].filter( ( image ) => image.checkVisibility() && ! image.complete );
				const loaded = loading.map( ( image ) => new Promise( ( next ) => {
					image.addEventListener( 'load', next, { once: true } );
					image.addEventListener( 'error', next, { once: true } );
				} ) );
				await Promise.race( [ Promise.all( loaded ), new Promise( ( next ) => setTimeout( next, 10000 ) ) ] );
			} );
			await page.addStyleTag( { content: '.td-menu-background,.td-search-background{display:none!important}' } );
			await page.waitForTimeout( 1000 );
			await page.screenshot( { path: join( folder, name ), fullPage: true } );
			console.log( `${ answer.status() } ${ join( folder, name ) }` );
		} catch ( error ) {
			failed += 1;
			console.error( `${ name }: ${ error.message.split( '\n' )[ 0 ] }` );
		}
		await page.close();
	}
	await context.close();
}
await browser.close();
process.exit( failed ? 1 : 0 );
