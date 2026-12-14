import { readFileSync } from 'node:fs';
import sharp from 'sharp';
import { AVATAR_PRESETS, avatarPresetBytes } from './avatar-presets.js';

/**
 * Social preview card (og:image) for a public reader profile at /user/<id>/.
 * Built only from public profile fields: name, ID, favourite class, avatar and
 * the published comment count. Rendering is bounded: a small in-memory cache
 * keyed by those fields and at most two renders at a time.
 */
export const CARD_WIDTH = 1200;
export const CARD_HEIGHT = 630;
const AVATAR = 292;
const AVATAR_X = 80;
const AVATAR_Y = 168;
const TEXT_X = 432;
const TEXT_WIDTH = CARD_WIDTH - TEXT_X - 64;
const FONT = "'Golos Text', 'DejaVu Sans', 'Liberation Sans', Arial, sans-serif";
const NAVY = '#061a2c';
const GLOW_WIDTH = 760;
const GOLD = '#d2ad6a';
const CRYSTAL = '#5ed6ec';
const CLASS_NAMES = Object.freeze({
  'death-knight': 'Рыцарь смерти', 'demon-hunter': 'Охотник на демонов', druid: 'Друид', hunter: 'Охотник', mage: 'Маг',
  paladin: 'Паладин', priest: 'Жрец', rogue: 'Разбойник', shaman: 'Шаман', warlock: 'Чернокнижник', warrior: 'Воин',
});
let emblem = null;
const emblemBytes = () => (emblem ??= readFileSync(new URL('./card-assets/emblem.webp', import.meta.url)));

export class ProfileCardBusyError extends Error {
  constructor() { super('profile card rendering busy'); this.name = 'ProfileCardBusyError'; }
}

const escapeXml = value => String(value).replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' })[char]);

function commentsWord(count) {
  const n = Math.abs(count) % 100; const last = n % 10;
  return n > 10 && n < 20 ? 'комментариев' : last === 1 ? 'комментарий' : last >= 2 && last <= 4 ? 'комментария' : 'комментариев';
}

export function commentsLabel(count) { return `${count} ${commentsWord(count)}`; }

/** Fit the name on one line: shrink the font, then cut with an ellipsis. */
export function fitName(name, width = TEXT_WIDTH) {
  const chars = [...String(name).replace(/\s+/g, ' ').trim()];
  const em = 0.66; // generous average advance of a bold Cyrillic glyph
  for (const size of [88, 76, 64, 56]) if (chars.length * size * em <= width) return { text: chars.join(''), size };
  const size = 56; const fit = Math.max(1, Math.floor(width / (size * em)) - 1);
  return { text: `${chars.slice(0, fit).join('').trimEnd()}…`, size };
}

function initial(name) {
  const first = [...String(name).trim()][0] ?? 'М';
  return /\p{L}|\p{N}/u.test(first) ? first.toLocaleUpperCase('ru') : 'М';
}

const backdropSvg = () => `<svg xmlns="http://www.w3.org/2000/svg" width="${CARD_WIDTH}" height="${CARD_HEIGHT}">
<defs><linearGradient id="bg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#0b2c49"/><stop offset="1" stop-color="${NAVY}"/></linearGradient></defs>
<rect width="100%" height="100%" fill="url(#bg)"/></svg>`;

// Fades the ambient glow into the navy text side so the copy stays readable.
const veilSvg = () => `<svg xmlns="http://www.w3.org/2000/svg" width="${CARD_WIDTH}" height="${CARD_HEIGHT}">
<defs><linearGradient id="veil" x1="0" y1="0" x2="1" y2="0">
<stop offset="0" stop-color="${NAVY}" stop-opacity="1"/><stop offset="0.42" stop-color="${NAVY}" stop-opacity="0.92"/>
<stop offset="0.75" stop-color="${NAVY}" stop-opacity="0.55"/><stop offset="1" stop-color="${NAVY}" stop-opacity="0.35"/></linearGradient></defs>
<rect width="100%" height="100%" fill="url(#veil)"/></svg>`;

function foregroundSvg(card, hasAvatar) {
  const name = fitName(card.name);
  const className = CLASS_NAMES[card.favoriteClass] ?? '';
  const cx = AVATAR_X + AVATAR / 2; const cy = AVATAR_Y + AVATAR / 2;
  const nameY = 236 + 18 + Math.round(name.size * 0.8);
  const metaY = nameY + 62;
  const count = Number.isSafeInteger(card.comments) && card.comments > 0 ? card.comments : 0;
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${CARD_WIDTH}" height="${CARD_HEIGHT}">
<text x="148" y="99" font-family="${FONT}" font-size="34" font-weight="700" letter-spacing="2" fill="#ffffff">Манакост<tspan dx="12" font-size="24" font-weight="400" letter-spacing="0" fill="#9db4c8">Hearthstone</tspan></text>
<circle cx="${cx}" cy="${cy}" r="${AVATAR / 2 + 9}" fill="none" stroke="${GOLD}" stroke-width="6"/>
${hasAvatar ? '' : `<circle cx="${cx}" cy="${cy}" r="${AVATAR / 2}" fill="#12395c"/><text x="${cx}" y="${cy + 50}" text-anchor="middle" font-family="${FONT}" font-size="140" font-weight="700" fill="${GOLD}">${escapeXml(initial(card.name))}</text>`}
<text x="${TEXT_X}" y="236" font-family="${FONT}" font-size="24" font-weight="700" letter-spacing="4" fill="${GOLD}">ПРОФИЛЬ ЧИТАТЕЛЯ</text>
<text x="${TEXT_X}" y="${nameY}" font-family="${FONT}" font-size="${name.size}" font-weight="700" fill="#ffffff">${escapeXml(name.text)}</text>
<text x="${TEXT_X}" y="${metaY}" font-family="${FONT}" font-size="32" fill="#c8d6e3"><tspan font-weight="700" fill="${CRYSTAL}">ID ${card.number}</tspan>${className ? `<tspan dx="14" fill="#6f8aa3">·</tspan><tspan dx="14">${escapeXml(className)}</tspan>` : ''}</text>
<rect x="${TEXT_X}" y="${metaY + 36}" width="72" height="4" fill="${GOLD}"/>
${count ? `<text x="${TEXT_X}" y="${metaY + 104}" font-family="${FONT}" font-size="30" fill="#c8d6e3"><tspan font-size="44" font-weight="700" fill="#ffffff">${count}</tspan><tspan dx="12">${commentsWord(count)} в обсуждениях</tspan></text>`
    : `<text x="${TEXT_X}" y="${metaY + 96}" font-family="${FONT}" font-size="30" fill="#c8d6e3">Читает Манакост</text>`}
<text x="${AVATAR_X}" y="578" font-family="${FONT}" font-size="24" fill="#9db4c8">hs-manacost.ru<tspan fill="${CRYSTAL}">/user/${card.number}/</tspan></text>
<rect x="0" y="${CARD_HEIGHT - 10}" width="${CARD_WIDTH}" height="10" fill="${GOLD}"/>
</svg>`;
}

async function circularAvatar(bytes) {
  const mask = Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" width="${AVATAR}" height="${AVATAR}"><circle cx="${AVATAR / 2}" cy="${AVATAR / 2}" r="${AVATAR / 2}"/></svg>`);
  return sharp(bytes, { limitInputPixels: 4_000_000 }).resize(AVATAR, AVATAR, { fit: 'cover' }).composite([{ input: mask, blend: 'dest-in' }]).png().toBuffer();
}

// Transparent on the left edge so the glow has no visible seam.
const featherSvg = () => `<svg xmlns="http://www.w3.org/2000/svg" width="${GLOW_WIDTH}" height="${CARD_HEIGHT}">
<defs><linearGradient id="f" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#fff" stop-opacity="0"/><stop offset="0.5" stop-color="#fff" stop-opacity="1"/></linearGradient></defs>
<rect width="100%" height="100%" fill="url(#f)"/></svg>`;

// A soft colour glow on the right, taken from the avatar or the class hero.
async function ambientGlow(bytes) {
  return sharp(bytes, { limitInputPixels: 4_000_000 }).resize(GLOW_WIDTH + 100, GLOW_WIDTH + 100, { fit: 'cover' }).blur(48).modulate({ brightness: 0.85, saturation: 1.25 })
    .extract({ left: 50, top: 115, width: GLOW_WIDTH, height: CARD_HEIGHT }).ensureAlpha()
    .composite([{ input: Buffer.from(featherSvg()), blend: 'dest-in' }]).png().toBuffer();
}

/** Render one card as JPEG. `card.avatar` is the stored public avatar (WebP) or null. */
export async function renderProfileCard(card) {
  let avatar = null; let glow = null;
  if (card.avatar) {
    try { avatar = await circularAvatar(card.avatar); } catch { avatar = null; }
  }
  const glowSource = avatar ? card.avatar : AVATAR_PRESETS.includes(card.favoriteClass) ? avatarPresetBytes(card.favoriteClass) : null;
  if (glowSource) {
    try { glow = await ambientGlow(glowSource); } catch { glow = null; }
  }
  const layers = [
    ...(glow ? [{ input: glow, left: CARD_WIDTH - GLOW_WIDTH, top: 0 }] : []),
    { input: Buffer.from(veilSvg()), left: 0, top: 0 },
    { input: await sharp(emblemBytes()).resize(52, 52).png().toBuffer(), left: AVATAR_X, top: 58 },
    // Large faint crystal as a brand watermark on the right.
    { input: await sharp(emblemBytes()).resize(420, 420).ensureAlpha(0.09).linear([1, 1, 1, 0.09], [0, 0, 0, 0]).png().toBuffer(), left: 860, top: 250 },
    ...(avatar ? [{ input: avatar, left: AVATAR_X, top: AVATAR_Y }] : []),
    { input: Buffer.from(foregroundSvg(card, Boolean(avatar))), left: 0, top: 0 },
  ];
  return sharp(Buffer.from(backdropSvg()))
    .composite(layers)
    .flatten({ background: NAVY })
    .jpeg({ quality: 88, mozjpeg: true })
    .toBuffer();
}

export function createProfileCards({ render = renderProfileCard, maxEntries = 128, maxActive = 2 } = {}) {
  const cache = new Map();
  const pending = new Map();
  let active = 0;
  return {
    async get(card) {
      const key = JSON.stringify([card.number, card.name, card.favoriteClass ?? null, card.avatarVersion ?? null, card.comments]);
      if (cache.has(key)) { const bytes = cache.get(key); cache.delete(key); cache.set(key, bytes); return bytes; }
      if (pending.has(key)) return pending.get(key);
      if (active >= maxActive) throw new ProfileCardBusyError();
      active += 1;
      const job = render(card).then(bytes => {
        cache.set(key, bytes);
        while (cache.size > maxEntries) cache.delete(cache.keys().next().value);
        return bytes;
      }).finally(() => { active -= 1; pending.delete(key); });
      pending.set(key, job);
      return job;
    },
  };
}
