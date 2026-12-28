/**
 * Everything readers can pick for the look of a profile. Pictures, names and
 * styles live in wordpress/mu-plugins/hs-manacost-reader; the service stores
 * only the key. Keep the lists equal to profile-look.php (a test compares them).
 */
export const PROFILE_COVERS = Object.freeze([
  'diablo', 'metal-deathwing', 'mecha-cthun', 'ragnaros', 'brukan', 'sinestra', 'patches', 'uther', 'finley',
  'mecha-krush', 'hakkar', 'yogg-saron', 'xuen', 'sargeras', 'nzoth', 'celestial-dragon', 'ice-fairy', 'tyrande',
  'talanji', 'illidan', 'aranna', 'metal-king', 'arfas', 'jailer',
]);

export const PROFILE_FRAMES = Object.freeze([
  'legend', 'dragon', 'light', 'fire', 'fel', 'frost', 'storm', 'arcane', 'void', 'death', 'iron', 'hunter',
  'wreath', 'pirate', 'gears', 'tavern', 'battlegrounds', 'murloc', 'mana', 'winter',
]);

export const PROFILE_NICKS = Object.freeze([
  'gold', 'ruby', 'emerald', 'sapphire', 'amethyst', 'rose', 'teal',
  'card', 'fire', 'frost', 'fel', 'light', 'storm',
  'golden', 'diamond', 'rainbow', 'arcane', 'void',
]);

/** Name styles of Boosty subscribers. The key stays stored when a subscription ends and shows again with a new one. */
export const SUBSCRIBER_NICKS = Object.freeze(['golden', 'diamond', 'rainbow', 'arcane', 'void']);

export const PROFILE_TITLES = Object.freeze([
  'ladder-legend', 'tavern-regular', 'murloc-lord', 'arena-master', 'topdeck-master', 'collector', 'yogg-favourite',
  'turn-five-combo', 'control-player', 'out-of-dust', 'patch-waiter',
]);

export const PROFILE_PHRASES = Object.freeze(['greetings', 'well-played', 'thanks', 'wow', 'oops', 'threaten', 'murloc']);

export const PROFILE_TONES = Object.freeze(['black', 'burgundy', 'forest', 'violet', 'sea', 'oak', 'steel']);

export const PROFILE_EFFECTS = Object.freeze(['snow', 'ember', 'bubble', 'leaf', 'rune', 'fly', 'star']);

export const MAX_PROFILE_CARDS = 3;
const CARD_ID = /^[A-Za-z0-9_]{2,40}$/;

const LISTS = Object.freeze({
  cover: PROFILE_COVERS, frame: PROFILE_FRAMES, nick: PROFILE_NICKS, title: PROFILE_TITLES,
  phrase: PROFILE_PHRASES, tone: PROFILE_TONES, effect: PROFILE_EFFECTS,
});

/** Fields of the first release; pages opened before this one still send only these two. */
export const BASIC_LOOK_FIELDS = Object.freeze(['cover', 'frame']);
export const LOOK_FIELDS = Object.freeze([...Object.keys(LISTS), 'cards']);

const known = (field, value) => (LISTS[field].includes(value) ? value : null);

const isCards = value => Array.isArray(value) && value.length <= MAX_PROFILE_CARDS
  && value.every(id => typeof id === 'string' && CARD_ID.test(id)) && new Set(value).size === value.length;

/** WordPress names the cards and skips ids its library does not have. */
function storedCards(value) {
  if (typeof value !== 'string') return [];
  try { const cards = JSON.parse(value); return isCards(cards) ? cards : []; } catch { return []; }
}

/** A stored key that left its list reads as "not chosen". */
export const profileLook = row => ({
  ...Object.fromEntries(Object.keys(LISTS).map(field => [field, known(field, row[field])])),
  cards: storedCards(row.cards),
});

/** What other readers see: a subscriber's name style needs the right that opened it. */
export const visibleNick = (nick, entitled) => {
  const style = known('nick', nick);
  return SUBSCRIBER_NICKS.includes(style) && entitled !== true ? null : style;
};

/** Validate exactly the given fields. */
export const isProfileLook = (look, fields = LOOK_FIELDS) => fields.every(field => (field === 'cards' ? isCards(look.cards)
  : look[field] === null || LISTS[field].includes(look[field])));
