// Pack the existing format artwork at 2× the size used by the controls.
// Run from the repository root after installing the locked Reader dependencies.
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const sharp = createRequire(new URL('../services/reader/package.json', import.meta.url))('sharp');
const wp = new URL('../wordpress/', import.meta.url);
const size = 52;
const sources = [
    'plugins/wp-manacost-decks_old/assets/images/formats/standard.webp',
    'plugins/wp-manacost-decks_old/assets/images/formats/wild.webp',
    'mu-plugins/hs-assets/images/play-icon-battlegrounds.png',
];
const transparent = { r: 0, g: 0, b: 0, alpha: 0 };
const cells = await Promise.all(sources.map(async (path, i) => ({
    input: await sharp(fileURLToPath(new URL(path, wp)))
        .resize(size, size, { fit: 'contain', background: transparent })
        .png().toBuffer(),
    top: 0,
    left: i * size,
})));
await sharp({ create: { width: size * cells.length, height: size, channels: 4, background: transparent } })
    .composite(cells)
    .webp({ quality: 92, effort: 6 })
    .toFile(fileURLToPath(new URL('mu-plugins/hs-soft-nav/modes.webp', wp)));

// The Brawl tab is on one page only. Its own file keeps the cells of the shared sprite, which browsers hold for a year.
await sharp(fileURLToPath(new URL('mu-plugins/hs-assets/images/play-icon-tavernbrawl.png', wp)))
    .resize(size, size, { fit: 'contain', background: transparent })
    .webp({ quality: 92, effort: 6 })
    .toFile(fileURLToPath(new URL('mu-plugins/hs-soft-nav/mode-brawl.webp', wp)));
