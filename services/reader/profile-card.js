import { fork } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import sharp from 'sharp';
import { AVATAR_PRESETS, avatarPresetBytes } from './avatar-presets.js';

/**
 * Social preview card (og:image) for a public reader profile at /account/id<number>/.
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

// Characters XML forbids (e.g. U+FFFE) would make the SVG unparsable: drop them.
const XML_INVALID = /[^\u0009\u000A\u000D\u0020-\uD7FF\uE000-\uFFFD\u{10000}-\u{10FFFF}]/gu;
const escapeXml = value => String(value).replace(XML_INVALID, '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' })[char]);

export function commentsWord(count) {
  const n = Math.abs(count) % 100; const last = n % 10;
  return n > 10 && n < 20 ? 'комментариев' : last === 1 ? 'комментарий' : last >= 2 && last <= 4 ? 'комментария' : 'комментариев';
}

// Advances of DejaVu Sans Bold in hundredths of the font size, rounded up. This is the font the server draws with.
const ADVANCES = new Map([
  [38, " '\\/|,.IJІЇijlії·"], [48, ':;-f!()[]t'], [60, '_`r–"*гґт?zзcsсэє'], [66, 'LвьГҐxхя«»vyу'], [70, 'kaeаекEFToочЕТ$0123456789бнп'],
  [75, 'иbdghnpqu{}рЗSYZCPлРСЭЄц'], [81, 'ъBБВЬAKRVXАУХЯдЧ'], [86, 'UмКG#+<=>DHN^~ИЛНПOQО'], [94, '&ДыwЦЪ'], [101, 'ю@MжфМФ—…%ҢΜ'], [111, 'ЫmшWщæÆ'], [121, 'Ю№'], [133, 'ЖШЩ'],
].flatMap(([advance, chars]) => [...chars].map(char => [char, advance / 100])));
// Letters of other alphabets: Greek, Kazakh, Georgian, Arabic and accented Latin are on average 0.6–0.8.
const OTHER_LETTER = 0.87;
// Hieroglyphs and emoji come from other fonts; none of them is wider than this.
const WIDEST = 1.35;
const EAST_ASIAN = /[\p{Script=Han}\p{Script=Hangul}\p{Script=Hiragana}\p{Script=Katakana}]/u;

function advance(char) {
  if (/[\p{M}\p{Cf}]/u.test(char)) return 0;
  return ADVANCES.get([...char.normalize('NFD')][0]) ?? (/[\p{L}\p{N}]/u.test(char) && !EAST_ASIAN.test(char) ? OTHER_LETTER : WIDEST);
}

/** Width of a bold line in font sizes. */
export const lineWidth = value => [...value].reduce((sum, char) => sum + advance(char), 0);

/** Fit the name on one line: shrink the font, then cut with an ellipsis. */
export function fitName(name, width = TEXT_WIDTH) {
  const chars = [...String(name).replace(/\s+/g, ' ').trim()];
  const text = chars.join('');
  for (const size of [88, 76, 64, 56]) if (lineWidth(text) * size <= width) return { text, size };
  const size = 56;
  while (chars.length > 1 && lineWidth(`${chars.join('')}…`) * size > width) chars.pop();
  return { text: `${chars.join('').trimEnd()}…`, size };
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
<text x="${AVATAR_X}" y="578" font-family="${FONT}" font-size="24" fill="#9db4c8">hs-manacost.ru<tspan fill="${CRYSTAL}">/account/id${card.number}/</tspan></text>
<rect x="0" y="${CARD_HEIGHT - 10}" width="${CARD_WIDTH}" height="10" fill="${GOLD}"/>
</svg>`;
}

async function circularAvatar(bytes) {
  const mask = Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" width="${AVATAR}" height="${AVATAR}"><circle cx="${AVATAR / 2}" cy="${AVATAR / 2}" r="${AVATAR / 2}"/></svg>`);
  return sharp(bytes, { limitInputPixels: 4_000_000 }).resize(AVATAR, AVATAR, { fit: 'cover' }).composite([{ input: mask, blend: 'dest-in' }]).png().toBuffer();
}

// A soft colour glow on the right in the avatar's (or class hero's) dominant
// colour. Drawn as SVG gradients: no large raster buffers per card.
async function glowColours(bytes) {
  const { data } = await sharp(bytes, { limitInputPixels: 4_000_000 }).resize(8, 8, { fit: 'cover' }).removeAlpha().raw().toBuffer({ resolveWithObject: true });
  const pixels = [];
  for (let i = 0; i + 2 < data.length; i += 3) {
    const [r, g, b] = [data[i], data[i + 1], data[i + 2]]; const max = Math.max(r, g, b);
    pixels.push({ r, g, b, score: (max - Math.min(r, g, b)) * max });
  }
  pixels.sort((a, b) => b.score - a.score);
  // Brighten to full value so dark art still lights the card.
  const vivid = ({ r, g, b }) => { const k = 230 / Math.max(r, g, b, 1); return `rgb(${Math.round(r * k)},${Math.round(g * k)},${Math.round(b * k)})`; };
  const second = pixels.find(pixel => Math.abs(pixel.r - pixels[0].r) + Math.abs(pixel.g - pixels[0].g) + Math.abs(pixel.b - pixels[0].b) > 90) ?? pixels[1] ?? pixels[0];
  return [vivid(pixels[0]), vivid(second)];
}

const glowSvg = ([first, second]) => `<svg xmlns="http://www.w3.org/2000/svg" width="${CARD_WIDTH}" height="${CARD_HEIGHT}">
<defs><radialGradient id="g1" cx="0.5" cy="0.5" r="0.5"><stop offset="0" stop-color="${first}" stop-opacity="0.34"/><stop offset="1" stop-color="${first}" stop-opacity="0"/></radialGradient>
<radialGradient id="g2" cx="0.5" cy="0.5" r="0.5"><stop offset="0" stop-color="${second}" stop-opacity="0.26"/><stop offset="1" stop-color="${second}" stop-opacity="0"/></radialGradient></defs>
<ellipse cx="1020" cy="150" rx="440" ry="330" fill="url(#g1)"/><ellipse cx="1130" cy="560" rx="360" ry="280" fill="url(#g2)"/></svg>`;

// Layers that never change are built once per process.
let staticLayers = null;
function layersOnce() {
  staticLayers ??= (async () => {
    const backdrop = await sharp(Buffer.from(backdropSvg())).png().toBuffer();
    const overlay = await sharp(Buffer.from(veilSvg())).composite([
      { input: await sharp(emblemBytes()).resize(52, 52).png().toBuffer(), left: AVATAR_X, top: 58 },
      // Large faint crystal as a brand watermark on the right.
      { input: await sharp(emblemBytes()).resize(420, 420).ensureAlpha(0.09).linear([1, 1, 1, 0.09], [0, 0, 0, 0]).png().toBuffer(), left: 860, top: 250 },
    ]).png().toBuffer();
    return { backdrop, overlay };
  })().catch(error => { staticLayers = null; throw error; });
  return staticLayers;
}

/** Render one card as JPEG. `card.avatar` is the stored public avatar (WebP) or null. */
export async function renderProfileCard(card) {
  const { backdrop, overlay } = await layersOnce();
  let avatar = null; let glow = null;
  if (card.avatar) {
    try { avatar = await circularAvatar(card.avatar); } catch { avatar = null; }
  }
  const glowSource = avatar ? card.avatar : AVATAR_PRESETS.includes(card.favoriteClass) ? avatarPresetBytes(card.favoriteClass) : null;
  if (glowSource) {
    try { glow = Buffer.from(glowSvg(await glowColours(glowSource))); } catch { glow = null; }
  }
  const layers = [
    { input: overlay, left: 0, top: 0 },
    ...(glow ? [{ input: glow, left: 0, top: 0 }] : []),
    ...(avatar ? [{ input: avatar, left: AVATAR_X, top: AVATAR_Y }] : []),
    { input: Buffer.from(foregroundSvg(card, Boolean(avatar))), left: 0, top: 0 },
  ];
  return sharp(backdrop)
    .composite(layers)
    .flatten({ background: NAVY })
    .jpeg({ quality: 88, mozjpeg: true })
    .toBuffer();
}

const CHILD_SCRIPT = fileURLToPath(new URL('./profile-card-worker.js', import.meta.url));

/** Fork options for the renderer: no service secrets, one libvips thread, small heap. */
export function childOptions(environment = process.env) {
  return {
    serialization: 'advanced', stdio: ['ignore', 'ignore', 'inherit', 'ipc'],
    env: { PATH: environment.PATH ?? '/usr/bin:/bin', NODE_ENV: environment.NODE_ENV ?? 'production', VIPS_CONCURRENCY: '1' },
    execArgv: ['--max-old-space-size=64'],
  };
}

/**
 * Render in a short-lived child process. libvips keeps native memory after a
 * render; in a child that memory goes back to the system when it exits. The
 * child gets no service secrets: only PATH and NODE_ENV.
 */
export function createChildRenderer({ idleMs = 3000, maxRenders = 8, timeoutMs = 15000 } = {}) {
  let child = null; let served = 0; let idleTimer = null; let seq = 0;
  const calls = new Map();
  // At most one child exists: a new one starts only after the old one exited.
  let exited = Promise.resolve();
  // ref() so the event loop stays up until the retired child has exited.
  const retire = target => { if (child === target) child = null; target?.ref(); target?.kill(); };
  const start = () => {
    const worker = fork(CHILD_SCRIPT, [], childOptions());
    exited = new Promise(resolve => worker.once('exit', resolve));
    worker.on('message', message => {
      const call = calls.get(message?.id);
      if (!call) return;
      calls.delete(message.id); clearTimeout(call.timer);
      if (typeof message.error === 'string' || !message.bytes) call.reject(new Error(message.error ?? 'card render failed'));
      else call.resolve(Buffer.from(message.bytes));
    });
    worker.on('exit', () => {
      if (child === worker) child = null;
      for (const [id, call] of calls) if (call.worker === worker) { calls.delete(id); clearTimeout(call.timer); call.reject(new Error('card renderer exited')); }
    });
    worker.on('error', () => retire(worker));
    return worker;
  };
  return async card => {
    clearTimeout(idleTimer);
    // Renders are serialised by createProfileCards, so recycling never cuts a running call.
    if (child && served >= maxRenders && !calls.size) retire(child);
    if (!child) { await exited; child ??= start(); served = 0; }
    served += 1;
    const worker = child; const id = ++seq;
    worker.ref(); worker.channel?.ref?.();
    try {
      return await new Promise((resolve, reject) => {
        const timer = setTimeout(() => { calls.delete(id); retire(worker); reject(new Error('card render timed out')); }, timeoutMs);
        calls.set(id, { resolve, reject, timer, worker });
        worker.send({ id, card: { ...card, avatar: card.avatar ?? null } });
      });
    } finally {
      if (child === worker && !calls.size) {
        worker.unref(); worker.channel?.unref?.();
        idleTimer = setTimeout(() => { if (!calls.size) retire(worker); }, idleMs);
        idleTimer.unref();
      }
    }
  };
}

// Bump when the card design changes so stored cards are drawn again.
const CARD_DESIGN = 4;

/**
 * Cards are drawn once per profile state and stored (in SQLite when a database
 * is given), so anonymous traffic cannot make the service render repeatedly:
 * a new render happens only after the owner changes the name, avatar or class,
 * or a comment changes the count. Renders run one at a time; a few requests
 * may wait their turn, the rest get ProfileCardBusyError (503).
 */
export function createProfileCards({ db = null, render = createChildRenderer(), maxActive = 1, maxWaiting = 4, now = Date.now } = {}) {
  const memory = new Map();
  let select = null; let upsert = null;
  if (db) {
    db.exec('CREATE TABLE IF NOT EXISTS reader_profile_cards (number INTEGER PRIMARY KEY, card_key TEXT NOT NULL, image BLOB NOT NULL, updated_at INTEGER NOT NULL)');
    select = db.prepare('SELECT image FROM reader_profile_cards WHERE number = ? AND card_key = ?');
    upsert = db.prepare('INSERT INTO reader_profile_cards (number, card_key, image, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT(number) DO UPDATE SET card_key = excluded.card_key, image = excluded.image, updated_at = excluded.updated_at');
  }
  const stored = (number, key) => {
    if (!db) return memory.get(number)?.key === key ? memory.get(number).bytes : null;
    const row = select.get(number, key);
    return row ? Buffer.from(row.image) : null;
  };
  const store = (number, key, bytes) => { if (db) upsert.run(number, key, bytes, now()); else memory.set(number, { key, bytes }); };
  const pending = new Map();
  const waiting = [];
  let active = 0;
  const release = () => { active -= 1; const next = waiting.shift(); if (next) { active += 1; next(); } };
  return {
    async get(card) {
      const key = JSON.stringify([CARD_DESIGN, card.name, card.favoriteClass ?? null, card.avatarVersion ?? null, card.comments]);
      const ready = stored(card.number, key);
      if (ready) return ready;
      const slot = `${card.number}:${key}`;
      if (pending.has(slot)) return pending.get(slot);
      if (active >= maxActive && waiting.length >= maxWaiting) throw new ProfileCardBusyError();
      const turn = active < maxActive ? (active += 1, Promise.resolve()) : new Promise(resolve => waiting.push(resolve));
      const job = turn.then(() => render(card)).then(bytes => { store(card.number, key, bytes); return bytes; })
        .finally(() => { pending.delete(slot); release(); });
      pending.set(slot, job);
      return job;
    },
  };
}
