import { transaction } from './community-errors.js';
import { clearActivity, expireActivity, createInterestTables, startInterest, retentionMs } from './reading-interests.js';

const maxPosts = 100;

export class ReaderReadingHistory {
  constructor({ db, now = Date.now }) {
    this.db = db;
    this.now = now;
    transaction(db, () => {
      db.exec(`
        CREATE TABLE IF NOT EXISTS reader_reading_history (
          profile_id TEXT NOT NULL REFERENCES reader_profiles(id) ON DELETE CASCADE,
          post_id INTEGER NOT NULL, read_at INTEGER NOT NULL,
          UNIQUE(profile_id, post_id)
        );
        CREATE INDEX IF NOT EXISTS reader_history_expiry ON reader_reading_history(read_at);
      `);
      createInterestTables(db);
    });
  }

  list(profileId) {
    return this.db.prepare(`SELECT post_id FROM reader_reading_history
      WHERE profile_id=? AND read_at>? ORDER BY read_at DESC, rowid DESC LIMIT ?`)
      .all(profileId, this.now() - retentionMs, maxPosts).map(row => row.post_id);
  }

  record(profileId, postId) {
    return transaction(this.db, () => {
      const now = this.now();
      // A replacement gets a fresh rowid even for rereads within the same millisecond.
      this.db.prepare('INSERT OR REPLACE INTO reader_reading_history(profile_id, post_id, read_at) VALUES (?,?,?)')
        .run(profileId, postId, now);
      this.db.prepare(`DELETE FROM reader_reading_history WHERE rowid IN (
        SELECT rowid FROM reader_reading_history WHERE profile_id=?
        ORDER BY read_at DESC, rowid DESC LIMIT -1 OFFSET ?)`).run(profileId, maxPosts);
      return startInterest(this.db, profileId, postId, now);
    });
  }

  clear(profileId) {
    transaction(this.db, () => {
      clearActivity(this.db, profileId);
      this.db.prepare('DELETE FROM reader_reading_history WHERE profile_id=?').run(profileId);
    });
  }

  cleanup() {
    expireActivity(this.db, this.now());
    this.db.prepare(`DELETE FROM reader_reading_history WHERE rowid IN (
      SELECT rowid FROM reader_reading_history WHERE read_at<=? ORDER BY read_at LIMIT 1000)`)
      .run(this.now() - retentionMs);
  }
}
