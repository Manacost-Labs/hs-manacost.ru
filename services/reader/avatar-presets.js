import { readFileSync } from 'node:fs';

/** Classic hero portraits readers can pick instead of uploading a photo. */
export const AVATAR_PRESETS = Object.freeze([
  'warrior', 'shaman', 'rogue', 'paladin', 'hunter', 'druid',
  'warlock', 'mage', 'priest', 'demon-hunter', 'death-knight',
]);

const cache = new Map();

/** 256×256 WebP bytes of a bundled portrait, read once per process. */
export function avatarPresetBytes(preset) {
  if (!AVATAR_PRESETS.includes(preset)) throw new TypeError('unknown avatar preset');
  if (!cache.has(preset)) cache.set(preset, readFileSync(new URL(`./avatar-presets/${preset}.webp`, import.meta.url)));
  return cache.get(preset);
}
