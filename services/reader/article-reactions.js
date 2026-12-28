import { KINDS } from './comment-reactions.js';
import { fail, transaction } from './community-errors.js';

const MAX_PER_ARTICLE = 50_000;
export const readerMark = profileId => `reader:${profileId}`;
export const guestMark = digest => `guest:${digest}`;

/**
 * One reaction per visitor and article. `who` lists the marks of one visitor, the strongest first:
 * a signed-in reader and what the same browser chose before signing in are one vote.
 */
export class ReaderArticleReactions {
  constructor({ db, issuer, now = Date.now }) { Object.assign(this, { db, issuer, now }); }

  #mine(postId, who) {
    for (const mark of who) {
      const row = this.db.prepare('SELECT kind FROM reader_article_reactions WHERE issuer=? AND post_id=? AND who=?').get(this.issuer, postId, mark);
      if (row) return row.kind;
    }
    return null;
  }

  summary(postId, who = []) {
    const counts = new Map(this.db.prepare('SELECT kind,count(*) n FROM reader_article_reactions WHERE issuer=? AND post_id=? GROUP BY kind')
      .all(this.issuer, postId).map(row => [row.kind, row.n]));
    const mine = this.#mine(postId, who);
    return KINDS.map(kind => ({ kind, count: counts.get(kind) ?? 0, selected: kind === mine }));
  }

  /** `admit` is asked only for a vote that was not there before: it may refuse by throwing. */
  set(postId, kind, who, admit = () => {}) {
    if (!who.length || (kind !== null && !KINDS.includes(kind))) fail(400, 'invalid_input');
    return transaction(this.db, () => {
      if (kind !== null && this.#mine(postId, who) === null) {
        const { n } = this.db.prepare('SELECT count(*) n FROM reader_article_reactions WHERE issuer=? AND post_id=?').get(this.issuer, postId);
        if (n >= MAX_PER_ARTICLE) fail(429, 'reaction_limit_reached');
        admit();
      }
      for (const mark of who) this.db.prepare('DELETE FROM reader_article_reactions WHERE issuer=? AND post_id=? AND who=?').run(this.issuer, postId, mark);
      if (kind !== null) this.db.prepare('INSERT INTO reader_article_reactions VALUES (?,?,?,?,?)').run(this.issuer, postId, who[0], kind, this.now());
      return this.summary(postId, who);
    });
  }

  /** The cookie lives a year. After that nobody can prove the vote is theirs, so even its digest goes. */
  cleanup() {
    // The service calls every few seconds; a look at all guest votes once an hour is enough.
    if (this.now() - (this.cleaned ?? -Infinity) < 3_600_000) return 0;
    this.cleaned = this.now();
    return this.db.prepare(`UPDATE reader_article_reactions SET who='past:'||lower(hex(randomblob(16)))
      WHERE issuer=? AND who>='guest:' AND who<'guest;' AND updated_at<=?`).run(this.issuer, this.now() - 366 * 86_400_000).changes;
  }

  /** Called inside the erasure transaction of the reader's discussion data. */
  erase(profileId) {
    this.db.prepare('DELETE FROM reader_article_reactions WHERE issuer=? AND who=?').run(this.issuer, readerMark(profileId));
  }

  ownExport(profileId) {
    return this.db.prepare('SELECT post_id,kind,updated_at FROM reader_article_reactions WHERE issuer=? AND who=? ORDER BY post_id DESC LIMIT 1000')
      .all(this.issuer, readerMark(profileId)).map(row => ({ postId: row.post_id, kind: row.kind, updatedAt: row.updated_at }));
  }
}
