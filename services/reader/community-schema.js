/**
 * The first release of the newer tables listed the allowed kinds in a CHECK, so every new kind would have needed
 * another table. The list now lives only in comment-reactions.js. An earlier release reads and writes the rebuilt
 * tables as before and does not show the kinds it does not know.
 */
function dropKindList(db, table, columns) {
  const made = db.prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?").get(table)?.sql;
  if (!made?.includes('CHECK(kind IN')) return;
  db.exec(`DROP VIEW IF EXISTS reader_comment_reactions_all; ALTER TABLE ${table} RENAME TO ${table}_old;
    CREATE TABLE ${table} (${columns}); INSERT INTO ${table} SELECT * FROM ${table}_old; DROP TABLE ${table}_old;`);
}
const COMMENT_COLUMNS = `issuer TEXT NOT NULL, comment_id TEXT NOT NULL, profile_id TEXT NOT NULL,
    kind TEXT NOT NULL, updated_at INTEGER NOT NULL, PRIMARY KEY(issuer,comment_id,profile_id)`;
const ARTICLE_COLUMNS = `issuer TEXT NOT NULL, post_id INTEGER NOT NULL, who TEXT NOT NULL,
    kind TEXT NOT NULL, updated_at INTEGER NOT NULL, PRIMARY KEY(issuer,post_id,who)`;

/** Repeatable schema. The caller holds the existing community migration transaction. */
export function migrateCommunityControls(db) {
  dropKindList(db, 'reader_comment_reactions_more', COMMENT_COLUMNS);
  dropKindList(db, 'reader_article_reactions', ARTICLE_COLUMNS);
  db.exec(`CREATE TABLE IF NOT EXISTS reader_comment_reactions (
    issuer TEXT NOT NULL, comment_id TEXT NOT NULL, profile_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK(kind IN ('like','thanks','fire')), updated_at INTEGER NOT NULL,
    PRIMARY KEY(issuer,comment_id,profile_id)
  ); CREATE INDEX IF NOT EXISTS reader_reactions_owner ON reader_comment_reactions(issuer,profile_id,comment_id);
  -- The kinds of 2026-12-28 stand beside the first three: the table above and its CHECK stay as they are,
  -- so an earlier release keeps working on the same file. One reaction per reader holds for both together.
  CREATE TABLE IF NOT EXISTS reader_comment_reactions_more (${COMMENT_COLUMNS}); CREATE INDEX IF NOT EXISTS reader_reactions_more_owner ON reader_comment_reactions_more(issuer,profile_id,comment_id);
  CREATE VIEW IF NOT EXISTS reader_comment_reactions_all AS
    SELECT issuer,comment_id,profile_id,kind,updated_at FROM reader_comment_reactions
    UNION ALL SELECT m.issuer,m.comment_id,m.profile_id,m.kind,m.updated_at FROM reader_comment_reactions_more m
      WHERE NOT EXISTS (SELECT 1 FROM reader_comment_reactions r
        WHERE r.issuer=m.issuer AND r.comment_id=m.comment_id AND r.profile_id=m.profile_id);
  CREATE TABLE IF NOT EXISTS reader_article_reactions (${ARTICLE_COLUMNS}); CREATE INDEX IF NOT EXISTS reader_article_reactions_owner ON reader_article_reactions(issuer,who);
  CREATE TABLE IF NOT EXISTS reader_reaction_events (
    issuer TEXT NOT NULL, rate_key TEXT NOT NULL, created_at INTEGER NOT NULL
  ); CREATE INDEX IF NOT EXISTS reader_reaction_events_owner ON reader_reaction_events(issuer,rate_key,created_at);
  CREATE TABLE IF NOT EXISTS reader_comment_bans (
    id TEXT PRIMARY KEY, issuer TEXT NOT NULL, reader_key TEXT NOT NULL, profile_id TEXT,
    blocked INTEGER NOT NULL CHECK(blocked IN (0,1)), version INTEGER NOT NULL CHECK(version > 0),
    updated_at INTEGER NOT NULL, UNIQUE(issuer,reader_key)
  ); CREATE INDEX IF NOT EXISTS reader_bans_listing ON reader_comment_bans(issuer,blocked,id);
  CREATE TABLE IF NOT EXISTS reader_community_audit (
    id TEXT PRIMARY KEY, issuer TEXT NOT NULL, target_id TEXT NOT NULL, actor_key TEXT NOT NULL,
    action TEXT NOT NULL CHECK(action IN ('ban','unban')), created_at INTEGER NOT NULL
  );`);
}
