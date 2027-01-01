import { createHmac, randomBytes, randomUUID } from 'node:crypto';
import { validPublicArticlePath } from './community-clients.js';
import { fail, isUUID, transaction } from './community-errors.js';
import { decrypt, encrypt } from './core.js';

function foldTitle(value) {
  return value.toLowerCase().replaceAll('ё', 'е');
}

function validSubject(subject) {
  return typeof subject === 'string' && subject.length > 0 && subject.length <= 512;
}

function article(input) {
  if (!input || Object.getPrototypeOf(input) !== Object.prototype
    || !Number.isSafeInteger(input.postId) || input.postId < 1
    || typeof input.title !== 'string' || !input.title.trim() || input.title.length > 1000
    || !validPublicArticlePath(input.path)) fail(400, 'invalid_input');
  return { postId: input.postId, title: input.title.trim(), path: input.path };
}

function dto(row) {
  return { id: row.id, postId: row.post_id, title: row.title, path: row.path, createdAt: row.created_at };
}

// Never expose a withdrawn bookmark's UUID or timestamp in the continuation URL.
function encodeCursor(row, key, owner) {
  const { iv, tag, ciphertext } = encrypt(JSON.stringify([row.created_at, row.id]), key, owner);
  return 'v1.' + Buffer.concat([iv, tag, ciphertext]).toString('base64url');
}

function decodeCursor(cursor, key, owner) {
  if (typeof cursor !== 'string' || !/^v1\.[A-Za-z0-9_-]{1,128}$/.test(cursor)) fail(400, 'invalid_cursor');
  const bytes = Buffer.from(cursor.slice(3), 'base64url');
  if (bytes.length <= 28 || bytes.toString('base64url') !== cursor.slice(3)) fail(400, 'invalid_cursor');
  try {
    const position = decrypt({ iv: bytes.subarray(0, 12), tag: bytes.subarray(12, 28), ciphertext: bytes.subarray(28) }, key, owner);
    const [createdAt, id] = JSON.parse(position);
    if (Number.isSafeInteger(createdAt) && createdAt >= 0 && isUUID(id)) return [createdAt, id];
  } catch { /* Invalid tokens and another reader's tokens have the same response. */ }
  fail(400, 'invalid_cursor');
}

/** Private article shortcuts backed by the independent Reader profile, not WP users. */
export class ReaderArticleFavorites {
  #cursorKey;

  constructor({ db, issuer, now = Date.now, cursorKey = randomBytes(32) } = {}) {
    if (!db?.exec || !db?.prepare || typeof issuer !== 'string' || !issuer || typeof now !== 'function'
      || !Buffer.isBuffer(cursorKey) || cursorKey.length !== 32) fail(500, 'configuration_error');
    this.#cursorKey = createHmac('sha256', cursorKey).update('reader-article-favorites:v1').digest();
    this.db = db;
    db.function('reader_fold_title', { deterministic: true }, foldTitle);
    this.issuer = issuer;
    this.now = now;
    db.exec('BEGIN IMMEDIATE');
    try {
      db.exec(`CREATE TABLE IF NOT EXISTS reader_article_favorites (
        id TEXT PRIMARY KEY, issuer TEXT NOT NULL, subject TEXT NOT NULL, profile_id TEXT NOT NULL,
        post_id INTEGER NOT NULL, title TEXT NOT NULL, path TEXT NOT NULL, created_at INTEGER NOT NULL,
        UNIQUE(issuer, profile_id, post_id)
      ); CREATE INDEX IF NOT EXISTS reader_article_favorites_list
        ON reader_article_favorites(issuer, subject, profile_id, created_at DESC, id DESC);
      CREATE INDEX IF NOT EXISTS reader_article_favorites_status
        ON reader_article_favorites(issuer, subject, profile_id, post_id);`);
      db.exec('COMMIT');
    } catch (error) {
      try { db.exec('ROLLBACK'); } catch {}
      throw error;
    }
  }

  assertReader(subject, profileId) {
    if (!validSubject(subject) || !isUUID(profileId)) fail(401, 'authentication_required');
  }

  save(subject, profileId, rawArticle) {
    this.assertReader(subject, profileId);
    const value = article(rawArticle);
    return transaction(this.db, () => {
      const previous = this.db.prepare(`SELECT * FROM reader_article_favorites
        WHERE issuer=? AND subject=? AND profile_id=? AND post_id=?`).get(this.issuer, subject, profileId, value.postId);
      if (previous) {
        this.db.prepare(`UPDATE reader_article_favorites SET title=?,path=?
          WHERE id=? AND issuer=? AND subject=? AND profile_id=? AND post_id=?`).run(
          value.title, value.path, previous.id, this.issuer, subject, profileId, value.postId,
        );
        return dto({ ...previous, title: value.title, path: value.path });
      }
      const row = { id: randomUUID(), ...value, createdAt: this.now() };
      this.db.prepare(`INSERT INTO reader_article_favorites
        (id,issuer,subject,profile_id,post_id,title,path,created_at) VALUES (?,?,?,?,?,?,?,?)`).run(
        row.id, this.issuer, subject, profileId, row.postId, row.title, row.path, row.createdAt,
      );
      return dto({ id: row.id, post_id: row.postId, title: row.title, path: row.path, created_at: row.createdAt });
    });
  }

  /** Refresh stored display metadata only after a fresh editorial allow decision. */
  reconcile(subject, profileId, id, rawArticle) {
    this.assertReader(subject, profileId);
    if (!isUUID(id)) fail(400, 'invalid_input');
    const value = article(rawArticle);
    const changed = this.db.prepare(`UPDATE reader_article_favorites SET title=?,path=?
      WHERE id=? AND issuer=? AND subject=? AND profile_id=? AND post_id=?`).run(
      value.title, value.path, id, this.issuer, subject, profileId, value.postId,
    );
    if (changed.changes !== 1) return null;
    const row = this.db.prepare(`SELECT * FROM reader_article_favorites
      WHERE id=? AND issuer=? AND subject=? AND profile_id=?`).get(id, this.issuer, subject, profileId);
    return row ? dto(row) : null;
  }

  status(subject, profileId, postId) {
    this.assertReader(subject, profileId);
    if (!Number.isSafeInteger(postId) || postId < 1) fail(400, 'invalid_input');
    return Boolean(this.db.prepare(`SELECT 1 FROM reader_article_favorites
      WHERE issuer=? AND subject=? AND profile_id=? AND post_id=?`).get(this.issuer, subject, profileId, postId));
  }

  remove(subject, profileId, postId, expectedId = null) {
    this.assertReader(subject, profileId);
    if (!Number.isSafeInteger(postId) || postId < 1 || (expectedId !== null && !isUUID(expectedId))) fail(400, 'invalid_input');
    this.db.prepare(`DELETE FROM reader_article_favorites
      WHERE issuer=? AND subject=? AND profile_id=? AND post_id=? AND (? IS NULL OR id=?)`).run(
      this.issuer, subject, profileId, postId, expectedId, expectedId,
    );
    return { postId, saved: false };
  }

  list(subject, profileId, { cursor = null, limit = 20, search = '' } = {}) {
    this.assertReader(subject, profileId);
    if (!Number.isSafeInteger(limit) || limit < 1 || limit > 50) fail(400, 'invalid_input');
    if (typeof search !== 'string' || search.length > 120) fail(400, 'invalid_input');
    const scope = [this.issuer, subject, profileId];
    const owner = JSON.stringify(scope);
    let position = [];
    if (isUUID(cursor)) {
      // Old clients send a bookmark ID. It is meaningful only in this reader's list.
      const row = this.db.prepare(`SELECT created_at FROM reader_article_favorites
        WHERE id=? AND issuer=? AND subject=? AND profile_id=?`).get(cursor, ...scope);
      if (!row) fail(400, 'invalid_cursor');
      position = [row.created_at, cursor];
    } else if (cursor !== null) {
      position = decodeCursor(cursor, this.#cursorKey, owner);
    }
    const rows = this.db.prepare(`SELECT * FROM reader_article_favorites
      WHERE issuer=? AND subject=? AND profile_id=?
      ${position.length ? 'AND (created_at,id) < (?,?)' : ''}
      ${search ? 'AND instr(reader_fold_title(title), ?) > 0' : ''}
      ORDER BY created_at DESC,id DESC LIMIT ?`).all(...scope, ...position, ...(search ? [foldTitle(search)] : []), limit + 1);
    const nextCursor = rows.length > limit ? encodeCursor(rows[limit - 1], this.#cursorKey, owner) : null;
    return { items: rows.slice(0, limit).map(dto), nextCursor };
  }
}
