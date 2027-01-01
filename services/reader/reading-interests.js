import { randomBytes } from 'node:crypto';
import { fail, transaction } from './community-errors.js';

const classes = new Set([
  'warrior-hearthstone', 'druid-hearthstone', 'zhrec', 'mage-hearthstone', 'hunter-hearthstone',
  'oxotnik-na-demonov', 'paladin-hearthstone', 'rogue-hearthstone', 'deathknight-hearthstone',
  'lock-hearthstone', 'shaman-hearthstone',
]);
const topics = new Set(['polya-srazhenij', 'volnyj-rezhim', 'arena-hearthstone', 'top-decks-article', 'pot', 'novosti', 'meta-game']);
const day = 86400000;
const retainedDays = 45;
export const retentionMs = retainedDays * day;
const utcDay = now => Math.floor(now / day);
const firstDay = now => utcDay(now) - retainedDays + 1;

// Keep existing opt-in data readable without recording automatic defaults as consent.
// Both signal stores expire with the same history rows. No history is copied at upgrade.
export function createInterestTables(db) {
  // SQLite folds ASCII letters only. Nicknames are mostly Cyrillic.
  db.function('reader_lower', { deterministic: true }, value => value.toLowerCase());
  db.exec(`
    CREATE TABLE IF NOT EXISTS reader_active_days (
      profile_id TEXT NOT NULL REFERENCES reader_profiles(id) ON DELETE CASCADE,
      utc_day INTEGER NOT NULL, seconds INTEGER NOT NULL, last_at INTEGER NOT NULL,
      PRIMARY KEY(profile_id, utc_day)
    );
    CREATE INDEX IF NOT EXISTS reader_active_expiry ON reader_active_days(utc_day);
    CREATE TABLE IF NOT EXISTS reader_interest_consent (
      profile_id TEXT PRIMARY KEY REFERENCES reader_profiles(id) ON DELETE CASCADE,
      granted_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS reader_report_preferences (
      profile_id TEXT PRIMARY KEY REFERENCES reader_profiles(id) ON DELETE CASCADE,
      started_at INTEGER
    );
  `);
  for (const [table, parent] of [
    ['reader_interest_signals', 'reader_interest_consent'],
    ['reader_report_signals', 'reader_report_preferences'],
  ]) db.exec(`CREATE TABLE IF NOT EXISTS ${table} (
      profile_id TEXT NOT NULL REFERENCES ${parent}(profile_id) ON DELETE CASCADE,
      post_id INTEGER NOT NULL, read_key TEXT NOT NULL UNIQUE,
      hero TEXT, topic TEXT, seconds INTEGER NOT NULL DEFAULT 0,
      PRIMARY KEY(profile_id, post_id),
      FOREIGN KEY(profile_id, post_id) REFERENCES reader_reading_history(profile_id, post_id) ON DELETE CASCADE
    );
  `);
}

// A missing preference is the default. A stored NULL is a durable account-wide refusal.
function reportState(db, profileId) {
  const preference = db.prepare('SELECT started_at FROM reader_report_preferences WHERE profile_id=?').get(profileId);
  if (preference) return { table: 'reader_report_signals', since: preference.started_at };
  const legacy = db.prepare('SELECT granted_at FROM reader_interest_consent WHERE profile_id=?').get(profileId);
  return legacy ? { table: 'reader_interest_signals', since: legacy.granted_at } : { since: undefined };
}

export function activityEnabled(db, profileId) {
  return reportState(db, profileId).since !== null;
}

export function clearActivity(db, profileId) {
  db.prepare('DELETE FROM reader_active_days WHERE profile_id=?').run(profileId);
}

export function expireActivity(db, now) {
  db.prepare(`DELETE FROM reader_active_days WHERE rowid IN (
    SELECT rowid FROM reader_active_days WHERE utc_day<? ORDER BY utc_day LIMIT 1000)`).run(firstDay(now));
}

export function recordActivity(db, profileId, seconds, now) {
  transaction(db, () => {
    if (!activityEnabled(db, profileId)) fail(403, 'activity_disabled');
    // Serialize across all sessions. Only credit whole seconds after the last accepted interval.
    const last = db.prepare(`SELECT last_at FROM reader_active_days
      WHERE profile_id=? ORDER BY utc_day DESC LIMIT 1`).get(profileId);
    const elapsed = last ? Math.floor((now - last.last_at) / 1000) : seconds;
    const credit = Math.min(seconds, elapsed);
    if (credit <= 0) return;
    const add = db.prepare(`INSERT INTO reader_active_days(profile_id, utc_day, seconds, last_at)
      VALUES (?,?,?,?) ON CONFLICT(profile_id, utc_day) DO UPDATE SET
      seconds=seconds+excluded.seconds, last_at=excluded.last_at`);
    const today = utcDay(now);
    const midnight = today * day;
    const current = Math.min(credit, Math.floor((now - midnight) / 1000));
    if (credit > current) add.run(profileId, today - 1, credit - current, current ? midnight : now);
    if (current) add.run(profileId, today, current, now);
  });
}

export function setInterests(db, profileId, enabled, now) {
  transaction(db, () => {
    if (enabled) {
      if (reportState(db, profileId).since != null) return;
      db.prepare('INSERT OR REPLACE INTO reader_report_preferences VALUES (?,?)').run(profileId, now);
    } else {
      clearActivity(db, profileId);
      db.prepare('DELETE FROM reader_interest_consent WHERE profile_id=?').run(profileId);
      // REPLACE cascades to all signals and invalidates outstanding keys.
      db.prepare('INSERT OR REPLACE INTO reader_report_preferences VALUES (?,NULL)').run(profileId);
    }
  });
}

// In the transaction that verified and recorded this read.
export function startInterest(db, profileId, postId, now) {
  const state = reportState(db, profileId);
  if (state.since === null) return undefined;
  if (!state.table) db.prepare('INSERT INTO reader_report_preferences VALUES (?,?)').run(profileId, now);
  const key = randomBytes(16).toString('hex');
  db.prepare(`INSERT INTO ${state.table ?? 'reader_report_signals'}(profile_id,post_id,read_key) VALUES (?,?,?)`)
    .run(profileId, postId, key);
  return key;
}

export function trackInterest(db, profileId, signal, now) {
  const { key, hero, topic, seconds } = signal ?? {};
  if (typeof key !== 'string' || !/^[a-f0-9]{32}$/.test(key) || ![15, 60].includes(seconds)
    || (hero !== null && !classes.has(hero)) || (topic !== null && !topics.has(topic))
    || !(hero || topic) || Object.keys(signal).length !== 4) fail(400, 'invalid_input');
  // A delayed tab cannot restore cleared history, transfer a read or change its subjects.
  const { table, since } = reportState(db, profileId);
  if (since == null) fail(404, 'not_found');
  const result = db.prepare(`UPDATE ${table} SET hero=?, topic=?, seconds=max(seconds,?)
    WHERE profile_id=? AND read_key=? AND (seconds=0 OR (hero IS ? AND topic IS ?))
    AND EXISTS (SELECT 1 FROM reader_reading_history h WHERE h.profile_id=${table}.profile_id
      AND h.post_id=${table}.post_id AND h.read_at>?)`)
    .run(hero, topic, seconds, profileId, key, hero, topic, now - retentionMs);
  if (!result.changes) fail(404, 'not_found');
}

function qualifiedReads(db, profileId, now, { table, since }) {
  return db.prepare(`SELECT s.post_id, s.hero, s.topic, s.seconds, h.read_at, f.post_id IS NOT NULL AS saved
    FROM ${table} s JOIN reader_reading_history h USING(profile_id,post_id)
    JOIN reader_profiles p ON p.id=s.profile_id
    LEFT JOIN reader_article_favorites f ON f.issuer=p.issuer AND f.subject=p.subject
      AND f.profile_id=s.profile_id AND f.post_id=s.post_id
      AND f.created_at>=?
    WHERE s.profile_id=? AND s.seconds IN (15,60) AND h.read_at>? AND h.read_at>=?
    ORDER BY h.read_at DESC, h.rowid DESC LIMIT 100`)
    .all(since, profileId, now - retentionMs, since);
}

function summarize(rows, now) {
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
  const state = reportState(db, profileId);
  const enabled = state.since !== null;
  if (state.since == null) return { enabled, weights: {} };
  const report = summarize(qualifiedReads(db, profileId, now, state), now);
  const items = [...report.classes, ...report.topics];
  const scale = 10 / Math.max(10, ...items.map(item => item.score));
  return { enabled, weights: Object.fromEntries(items.map(item => [item.tag, Math.round(item.score * scale)]).filter(([, n]) => n)) };
}

// Operator-only entry point. Never expose a profile selector on the web.
export function teamReport(db, number, now = Date.now()) {
  if (!Number.isSafeInteger(number) || number < 1) return null;
  const profile = db.prepare('SELECT id, favorite_class FROM reader_profiles WHERE public_number=?').get(number);
  if (!profile) return null;
  const state = reportState(db, profile.id);
  if (state.since == null) return null;
  return { favoriteClass: profile.favorite_class, ...summarize(qualifiedReads(db, profile.id, now, state), now) };
}

function dailyActivity(rows) {
  const days = new Map();
  for (const row of rows) {
    const date = new Date(row.read_at).toISOString().slice(0, 10);
    const item = days.get(date) ?? { date, reads: 0, longReads: 0, saved: 0 };
    item.reads++;
    item.longReads += Number(row.seconds >= 60);
    item.saved += row.saved;
    days.set(date, item);
  }
  return [...days.values()].reverse();
}

// Only for the signed local endpoint. Never include IDs in CLI or account responses.
export function adminReport(db, issuer, number, now) {
  const profile = db.prepare('SELECT id, display_name, avatar_version, favorite_class FROM reader_profiles WHERE issuer=? AND public_number=?').get(issuer, number);
  if (!profile) return null;
  const state = reportState(db, profile.id);
  if (state.since == null) return null;
  const rows = qualifiedReads(db, profile.id, now, state);
  if (!rows.length) return null;
  // Exclude even brief opens, but never consult history from outside the enabled period.
  const readIds = db.prepare(`SELECT s.post_id FROM ${state.table} s JOIN reader_reading_history h USING(profile_id,post_id)
    WHERE s.profile_id=? AND h.read_at>? AND h.read_at>=? ORDER BY h.read_at DESC, h.rowid DESC LIMIT 100`)
    .all(profile.id, now - retentionMs, state.since).map(row => row.post_id);
  const reading = rows.map(row => ({ postId: row.post_id, date: new Date(row.read_at).toISOString().slice(0, 10),
    seconds: row.seconds, saved: Boolean(row.saved) }));
  const activeDays = db.prepare(`SELECT date(utc_day * 86400, 'unixepoch') AS date, seconds
    FROM reader_active_days WHERE profile_id=? AND utc_day BETWEEN ? AND ? ORDER BY utc_day`)
    .all(profile.id, firstDay(now), utcDay(now)).map(({ date, seconds }) => ({ date, seconds }));
  const activeSeconds = activeDays.reduce((sum, item) => sum + item.seconds, 0);
  return { activeSeconds, activeDays, number, nickname: profile.display_name, avatarVersion: profile.avatar_version,
    favoriteClass: profile.favorite_class,
    ...summarize(rows, now), activity: dailyActivity(rows), readIds, reading };
}

// Accepts 42, №42, #42, id42 and the address of a public profile: /account/id42/ or /user/42/.
function numberIn(search) {
  const match = /^(?:[№#] ?|id)?(\d{1,15})$|\/(?:account\/id|user\/)(\d{1,15})\/?(?:[?#].*)?$/i.exec(search);
  return Number(match?.[1] ?? match?.[2] ?? 0);
}

// Apply recency after aggregation so shorter filters never shrink the 45-day totals.
export function adminDirectory(db, issuer, { page, hero, days, sort, search }, now) {
  const size = 20;
  const text = search.trim();
  const rows = db.prepare(`WITH readers AS (
    SELECT p.public_number AS number, p.display_name AS nickname, p.avatar_version AS avatarVersion,
      p.favorite_class AS favoriteClass, count(*) AS articles, count(f.post_id) AS saved,
      count(DISTINCT h.read_at / 86400000) AS days, max(h.read_at) AS lastRead,
      coalesce((SELECT sum(a.seconds) FROM reader_active_days a
        WHERE a.profile_id=p.id AND a.utc_day BETWEEN ? AND ?), 0) AS activeSeconds
    FROM reader_reading_history h JOIN reader_profiles p ON p.id=h.profile_id
    LEFT JOIN reader_report_preferences r ON r.profile_id=p.id
    LEFT JOIN reader_interest_consent c ON c.profile_id=p.id AND r.profile_id IS NULL
    LEFT JOIN reader_report_signals s ON s.profile_id=p.id AND s.post_id=h.post_id AND r.started_at IS NOT NULL
    LEFT JOIN reader_interest_signals l ON l.profile_id=p.id AND l.post_id=h.post_id AND c.granted_at IS NOT NULL
    LEFT JOIN reader_article_favorites f ON f.issuer=p.issuer AND f.subject=p.subject
      AND f.profile_id=p.id AND f.post_id=h.post_id AND f.created_at>=coalesce(r.started_at,c.granted_at)
    WHERE p.issuer=? AND (?='' OR p.favorite_class=?)
      AND (?='' OR instr(reader_lower(p.display_name), ?) OR p.public_number=?) AND h.read_at>?
      AND h.read_at>=coalesce(r.started_at,c.granted_at) AND coalesce(s.seconds,l.seconds) IN (15,60)
    GROUP BY p.id HAVING max(h.read_at)>?)
    SELECT *, count(*) OVER () AS total, sum(articles) OVER () AS allArticles,
      sum(saved) OVER () AS allSaved, sum(activeSeconds) OVER () AS allSeconds
    FROM readers ORDER BY CASE ? WHEN 'articles' THEN articles WHEN 'saved' THEN saved
      WHEN 'days' THEN days WHEN 'time' THEN activeSeconds ELSE lastRead END DESC,
      number LIMIT ? OFFSET ?`)
    .all(firstDay(now), utcDay(now), issuer, hero, hero, text, text.toLowerCase(), numberIn(text),
      now - retentionMs, now - days * day, sort, size, (page - 1) * size);
  const [{ total, allArticles, allSaved, allSeconds } = { total: 0, allArticles: 0, allSaved: 0, allSeconds: 0 }] = rows;
  return {
    readers: rows.map(({ number, nickname, avatarVersion, favoriteClass, articles, saved, days: readDays, lastRead, activeSeconds }) => ({
      number, nickname, avatarVersion, favoriteClass, articles, saved, days: readDays, activeSeconds,
      lastDate: new Date(lastRead).toISOString().slice(0, 10),
    })),
    total, sums: { articles: allArticles, saved: allSaved, activeSeconds: allSeconds },
  };
}
