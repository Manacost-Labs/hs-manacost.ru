import { randomBytes } from 'node:crypto';
import { fail } from './community-errors.js';

const classes = new Set([
  'warrior-hearthstone', 'druid-hearthstone', 'zhrec', 'mage-hearthstone', 'hunter-hearthstone',
  'oxotnik-na-demonov', 'paladin-hearthstone', 'rogue-hearthstone', 'deathknight-hearthstone',
  'lock-hearthstone', 'shaman-hearthstone',
]);
const topics = new Set(['polya-srazhenij', 'volnyj-rezhim', 'arena-hearthstone', 'top-decks-article', 'pot', 'novosti', 'meta-game']);
const day = 86400000;
export const retentionMs = 45 * day;

// Both foreign keys matter: forgetting history and withdrawing consent independently erase signals.
export function createInterestTables(db) {
  db.exec(`
    CREATE TABLE IF NOT EXISTS reader_interest_consent (
      profile_id TEXT PRIMARY KEY REFERENCES reader_profiles(id) ON DELETE CASCADE,
      granted_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS reader_interest_signals (
      profile_id TEXT NOT NULL REFERENCES reader_interest_consent(profile_id) ON DELETE CASCADE,
      post_id INTEGER NOT NULL, read_key TEXT NOT NULL UNIQUE,
      hero TEXT, topic TEXT, seconds INTEGER NOT NULL DEFAULT 0,
      PRIMARY KEY(profile_id, post_id),
      FOREIGN KEY(profile_id, post_id) REFERENCES reader_reading_history(profile_id, post_id) ON DELETE CASCADE
    );
  `);
}

export function setInterests(db, profileId, enabled, now) {
  if (enabled) db.prepare('INSERT OR IGNORE INTO reader_interest_consent VALUES (?,?)').run(profileId, now);
  else db.prepare('DELETE FROM reader_interest_consent WHERE profile_id=?').run(profileId);
}

// Called in the same transaction as the verified history record. No key for earlier or unconsented reads.
export function startInterest(db, profileId, postId) {
  const key = randomBytes(16).toString('hex');
  const result = db.prepare(`INSERT INTO reader_interest_signals(profile_id,post_id,read_key)
    SELECT profile_id,?,? FROM reader_interest_consent WHERE profile_id=?`).run(postId, key, profileId);
  return result.changes ? key : undefined;
}

export function trackInterest(db, profileId, signal, now) {
  const { key, hero, topic, seconds } = signal ?? {};
  if (typeof key !== 'string' || !/^[a-f0-9]{32}$/.test(key) || ![15, 60].includes(seconds)
    || (hero !== null && !classes.has(hero)) || (topic !== null && !topics.has(topic))
    || !(hero || topic) || Object.keys(signal).length !== 4) fail(400, 'invalid_input');
  // A delayed tab cannot restore cleared history, transfer a read or change its subjects.
  const result = db.prepare(`UPDATE reader_interest_signals SET hero=?, topic=?, seconds=max(seconds,?)
    WHERE profile_id=? AND read_key=? AND (seconds=0 OR (hero IS ? AND topic IS ?))
    AND EXISTS (SELECT 1 FROM reader_reading_history h WHERE h.profile_id=reader_interest_signals.profile_id
      AND h.post_id=reader_interest_signals.post_id AND h.read_at>?)`)
    .run(hero, topic, seconds, profileId, key, hero, topic, now - retentionMs);
  if (!result.changes) fail(404, 'not_found');
}

function summarize(db, profileId, now) {
  const rows = db.prepare(`SELECT s.hero, s.topic, s.seconds, h.read_at, f.post_id IS NOT NULL AS saved
    FROM reader_interest_signals s JOIN reader_reading_history h USING(profile_id,post_id)
    JOIN reader_interest_consent c ON c.profile_id=s.profile_id
    LEFT JOIN reader_article_favorites f ON f.profile_id=s.profile_id AND f.post_id=s.post_id
      AND f.created_at>=c.granted_at
    WHERE s.profile_id=? AND s.seconds>0 AND h.read_at>? ORDER BY h.read_at DESC LIMIT 100`)
    .all(profileId, now - retentionMs);
  function rank(field) {
    const groups = new Map();
    for (const row of rows) {
      const tag = row[field];
      if (!tag) continue;
      const item = groups.get(tag) ?? { tag, reads: 0, longReads: 0, saved: 0, score: 0, days: new Set() };
      item.days.add(Math.floor(row.read_at / day));
      item.reads++;
      item.longReads += Number(row.seconds >= 60);
      item.saved += row.saved;
      const age = Math.max(0, Math.floor((now - row.read_at) / day));
      item.score += (2 + 2 * Number(row.seconds >= 60) + 4 * row.saved) * 2 ** (-age / 14);
      groups.set(tag, item);
    }
    return [...groups.values()].map(item => ({ ...item, days: item.days.size, score: Math.round(item.score * 100) / 100 }))
      .sort((a, b) => b.score - a.score || b.reads - a.reads || a.tag.localeCompare(b.tag));
  }
  return { articles: rows.length, classes: rank('hero'), topics: rank('topic') };
}

export function interestSettings(db, profileId, now) {
  const enabled = !!db.prepare('SELECT 1 FROM reader_interest_consent WHERE profile_id=?').get(profileId);
  if (!enabled) return { enabled, weights: {} };
  const report = summarize(db, profileId, now);
  const items = [...report.classes, ...report.topics];
  const scale = 10 / Math.max(10, ...items.map(item => item.score));
  return { enabled, weights: Object.fromEntries(items.map(item => [item.tag, Math.round(item.score * scale)]).filter(([, n]) => n)) };
}

// Operator-only entry point. Never expose a profile selector on the web.
export function teamReport(db, number, now = Date.now()) {
  if (!Number.isSafeInteger(number) || number < 1) return null;
  const profile = db.prepare(`SELECT id, favorite_class FROM reader_profiles
    JOIN reader_interest_consent ON profile_id=id WHERE public_number=?`).get(number);
  return profile ? { favoriteClass: profile.favorite_class, ...summarize(db, profile.id, now) } : null;
}
