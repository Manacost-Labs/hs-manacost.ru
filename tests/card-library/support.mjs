// Shared by the card library browser checks (browser.mjs) and the frame budget (perf.mjs).
import { deflateSync } from 'node:zlib';

// Card art comes from two hosts; the test answers with flat PNGs of the real shapes (404×558 renders, 256×388
// Battlegrounds renders, 256×59 tiles), so lazy loading and aspect ratios behave like production without network.
const crcTable = Array.from({ length: 256 }, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
const crc32 = bytes => { let c = 0xffffffff; for (const b of bytes) c = crcTable[(c ^ b) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
const chunk = (type, data) => {
	const head = Buffer.alloc(8); head.writeUInt32BE(data.length, 0); head.write(type, 4, 'ascii');
	const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(Buffer.concat([Buffer.from(type, 'ascii'), data])), 0);
	return Buffer.concat([head, data, crc]);
};
const png = (width, height) => {
	const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(width, 0); ihdr.writeUInt32BE(height, 4); ihdr[8] = 8; ihdr[9] = 2;
	const row = Buffer.alloc(1 + width * 3); for (let x = 0; x < width; x++) row.set([120, 96, 60], 1 + x * 3);
	return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(Buffer.concat(Array(height).fill(row)))), chunk('IEND', Buffer.alloc(0))]);
};
const images = { card: png(404, 558), bg: png(256, 388), bg2: png(512, 776), tile: png(256, 59) };
export const art = { requests: 0 };
export const stubArt = async (context, base) => {
	await context.route(/^https:\/\/(api\.hs-manacost\.ru\/v1\/renders|api\.kolodahearthstone\.com\/uploads|art\.hearthstonejson\.com)\//, route => {
		art.requests++;
		const url = route.request().url();
		const body = url.includes('/tiles/') ? images.tile : url.includes('/bgs/') ? (url.includes('/512x/') ? images.bg2 : images.bg) : images.card;
		return route.fulfill({ status: 200, contentType: 'image/png', body });
	});
	// Nothing else leaves the test site: fonts, ads and counters are not ours.
	await context.route(url => !url.href.startsWith(base) && !/^https:\/\/(api\.hs-manacost\.ru\/v1\/renders|api\.kolodahearthstone\.com\/uploads|art\.hearthstonejson\.com)\//.test(url.href), route => route.abort());
};
