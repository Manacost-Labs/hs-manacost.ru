import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';
import test from 'node:test';
import { ReaderComments, ReaderCommentError } from '../comments-store.js';
import { guestMark, readerMark } from '../article-reactions.js';
import { ReaderProfiles } from '../profiles.js';

const issuer = 'https://hearthpulse.net/identity';
const kinds = ['like', 'thanks', 'fire', 'laugh', 'wow', 'sad', 'angry', 'dislike'];
const row = (counts, selected = null) => kinds.map(kind => ({ kind, count: counts[kind] ?? 0, selected: kind === selected }));
const denied = (fn, code) => assert.throws(fn, error => error instanceof ReaderCommentError && error.code === code);
function fixture(t) {
  const db = new DatabaseSync(':memory:'); t.after(() => db.close());
  let time = 1_000_000;
  const profiles = new ReaderProfiles({ db, issuer });
  const comments = new ReaderComments({ db, issuer, now: () => time });
  const alice = profiles.getOrCreate('alice', 'Алиса');
  const bob = profiles.getOrCreate('bob', 'Боб');
  const submit = (subject = 'alice', extra = {}) => comments.submit(subject, {
    postId: 17, body: 'Полезный разбор', parentId: null, operationId: randomUUID(),
    profileVersion: profiles.getOrCreate(subject).version, attachmentId: null, ...extra,
  });
  return { db, profiles, comments, alice, bob, submit, tick: n => { time += n; } };
}

test('one persistent reaction per reader/comment: explicit repeat, switch and withdrawal', t => {
  const f = fixture(t); const item = f.submit(); const reactions = f.comments.reactions;
  assert.deepEqual(reactions.set('alice', item.id, 'like'), row({ like: 1 }, 'like'));
  reactions.set('alice', item.id, 'like');
  assert.equal(f.db.prepare('SELECT count(*) n FROM reader_reaction_events').get().n, 1);
  reactions.set('bob', item.id, 'like'); reactions.set('alice', item.id, 'thanks');
  const restarted = new ReaderComments({ db: f.db, issuer });
  assert.deepEqual(restarted.reactions.summaries([item.id], 'alice').get(item.id), row({ like: 1, thanks: 1 }, 'thanks'));
  reactions.set('alice', item.id, null); reactions.set('alice', item.id, null);
  assert.equal(reactions.summaries([item.id]).get(item.id)[0].selected, false);
  denied(() => reactions.set('alice', item.id, 'arbitrary'), 'invalid_input');
  assert.deepEqual(reactions.ownExport('bob').items.map(row => row.kind), ['like']);
});

test('the kinds of 2026-12-28 share the one vote with the first three and leave an earlier release its table', t => {
  const f = fixture(t); const item = f.submit(); const { reactions } = f.comments;
  const stored = () => ['', '_more', '_all'].map(name => f.db.prepare(`SELECT count(*) n FROM reader_comment_reactions${name}`).get().n);
  reactions.set('bob', item.id, 'fire');
  assert.deepEqual(reactions.set('bob', item.id, 'laugh'), row({ laugh: 1 }, 'laugh'));
  assert.deepEqual(stored(), [0, 1, 1]);
  assert.deepEqual(reactions.set('bob', item.id, 'like'), row({ like: 1 }, 'like'));
  assert.deepEqual(stored(), [1, 0, 1]);
  reactions.set('bob', item.id, 'wow');
  assert.deepEqual(reactions.ownExport('bob').items.map(own => own.kind), ['wow']);
  assert.equal(f.comments.publicRecent(f.alice.id)[0].reactions, 1);
  // An earlier release knows only its own table. What it writes wins and is still one vote.
  const old = kind => f.db.prepare('INSERT INTO reader_comment_reactions VALUES (?,?,?,?,?)').run(issuer, item.id, f.bob.id, kind, 1);
  assert.throws(() => old('wow'), /CHECK/, 'the first table takes no new kinds');
  old('thanks');
  assert.deepEqual(reactions.summaries([item.id], 'bob').get(item.id), row({ thanks: 1 }, 'thanks'));
  assert.deepEqual(reactions.set('bob', item.id, null), row({}));
  assert.deepEqual(stored(), [0, 0, 0]);
  reactions.set('bob', item.id, 'sad');
  f.comments.remove('alice', item.id, { version: 1 });
  assert.deepEqual(stored(), [0, 0, 0]);
});

test('the tables of the first release lose their list of kinds and keep every vote', t => {
  const f = fixture(t); const item = f.submit(); const { reactions, articleReactions: votes } = f.comments;
  reactions.set('bob', item.id, 'wow'); reactions.set('alice', item.id, 'like');
  votes.set(17, 'fire', [guestMark('a')]); votes.set(18, 'sad', [readerMark(f.alice.id)]);
  const all = () => ['reader_comment_reactions', 'reader_comment_reactions_more', 'reader_article_reactions'].map(name => f.db.prepare(`SELECT * FROM ${name} ORDER BY 1,2,3`).all());
  const before = all();
  // Exactly what PR #913 has created on production.
  f.db.exec(`DROP VIEW reader_comment_reactions_all;
    CREATE TABLE m AS SELECT * FROM reader_comment_reactions_more; CREATE TABLE a AS SELECT * FROM reader_article_reactions;
    DROP TABLE reader_comment_reactions_more; DROP TABLE reader_article_reactions;
    CREATE TABLE reader_comment_reactions_more (
      issuer TEXT NOT NULL, comment_id TEXT NOT NULL, profile_id TEXT NOT NULL,
      kind TEXT NOT NULL CHECK(kind IN ('laugh','wow','sad')), updated_at INTEGER NOT NULL,
      PRIMARY KEY(issuer,comment_id,profile_id)
    ); CREATE INDEX reader_reactions_more_owner ON reader_comment_reactions_more(issuer,profile_id,comment_id);
    CREATE VIEW reader_comment_reactions_all AS
      SELECT issuer,comment_id,profile_id,kind,updated_at FROM reader_comment_reactions
      UNION ALL SELECT m.issuer,m.comment_id,m.profile_id,m.kind,m.updated_at FROM reader_comment_reactions_more m
        WHERE NOT EXISTS (SELECT 1 FROM reader_comment_reactions r
          WHERE r.issuer=m.issuer AND r.comment_id=m.comment_id AND r.profile_id=m.profile_id);
    CREATE TABLE reader_article_reactions (
      issuer TEXT NOT NULL, post_id INTEGER NOT NULL, who TEXT NOT NULL,
      kind TEXT NOT NULL CHECK(kind IN ('like','thanks','fire','laugh','wow','sad')), updated_at INTEGER NOT NULL,
      PRIMARY KEY(issuer,post_id,who)
    ); CREATE INDEX reader_article_reactions_owner ON reader_article_reactions(issuer,who);
    INSERT INTO reader_comment_reactions_more SELECT * FROM m; INSERT INTO reader_article_reactions SELECT * FROM a; DROP TABLE m; DROP TABLE a;`);
  assert.throws(() => votes.set(17, 'angry', [guestMark('b')]), /CHECK/);
  for (let start = 0; start < 2; start++) new ReaderComments({ db: f.db, issuer });
  assert.deepEqual(all(), before);
  const names = f.db.prepare("SELECT name FROM sqlite_master WHERE name LIKE '%reactions%' AND name NOT LIKE 'sqlite_%' ORDER BY name").all().map(own => own.name);
  assert.deepEqual(names, ['reader_article_reactions', 'reader_article_reactions_owner', 'reader_comment_reactions', 'reader_comment_reactions_all', 'reader_comment_reactions_more', 'reader_reactions_more_owner', 'reader_reactions_owner']);
  assert.deepEqual(reactions.set('bob', item.id, 'dislike'), row({ like: 1, dislike: 1 }, 'dislike'));
  assert.deepEqual(votes.set(17, 'angry', [guestMark('b')]), row({ fire: 1, angry: 1 }, 'angry'));
});

test('an article keeps one vote per visitor; a reader and their browser are the same visitor', t => {
  const f = fixture(t); const votes = f.comments.articleReactions;
  const browser = guestMark('a'), alice = readerMark(f.alice.id);
  assert.deepEqual(votes.summary(17), row({}));
  assert.deepEqual(votes.set(17, 'fire', [browser]), row({ fire: 1 }, 'fire'));
  assert.deepEqual(votes.set(17, 'like', [guestMark('b')]), row({ fire: 1, like: 1 }, 'like'));
  assert.deepEqual(votes.summary(18, [browser]), row({}), 'another article is separate');
  assert.deepEqual(votes.summary(17, [alice, browser]), row({ fire: 1, like: 1 }, 'fire'), 'after sign-in the browser choice stays');
  assert.deepEqual(votes.set(17, 'sad', [alice, browser], () => assert.fail('not a new vote')), row({ sad: 1, like: 1 }, 'sad'));
  assert.deepEqual(f.db.prepare('SELECT who FROM reader_article_reactions ORDER BY who').all().map(own => own.who), [guestMark('b'), alice].sort());
  assert.deepEqual(votes.set(17, null, [alice, browser]), row({ like: 1 }));
  denied(() => votes.set(17, 'love', [alice]), 'invalid_input');
  denied(() => votes.set(17, 'like', []), 'invalid_input');
  assert.throws(() => votes.set(17, 'like', [alice], () => { throw new Error('refused'); }), /refused/);
  assert.deepEqual(votes.summary(17), row({ like: 1 }), 'a refused vote leaves nothing');
});

test('article votes of a reader are exported and erased, those of guests stay without a person', t => {
  const f = fixture(t); const votes = f.comments.articleReactions;
  votes.set(17, 'wow', [readerMark(f.alice.id)]); votes.set(18, 'like', [readerMark(f.alice.id)]);
  votes.set(17, 'like', [readerMark(f.bob.id)]); votes.set(17, 'like', [guestMark('a')]);
  const other = new ReaderComments({ db: f.db, issuer: 'https://other.example' }).articleReactions;
  other.set(17, 'fire', [readerMark(f.alice.id)]);
  assert.deepEqual(votes.ownExport(f.alice.id).map(({ postId, kind }) => [postId, kind]), [[18, 'like'], [17, 'wow']]);
  f.comments.erase('alice');
  assert.deepEqual(votes.ownExport(f.alice.id), []);
  assert.deepEqual(votes.summary(17), row({ like: 2 }));
  assert.deepEqual(other.summary(17), row({ fire: 1 }));
});

test('reactions cannot cross issuers, target pending/deleted comments or expose voters', t => {
  const f = fixture(t); const item = f.submit();
  const other = new ReaderComments({ db: f.db, issuer: 'https://other.example' });
  new ReaderProfiles({ db: f.db, issuer: other.issuer }).getOrCreate('alice');
  denied(() => other.reactions.set('alice', item.id, 'fire'), 'comment_not_found');
  f.comments.reactions.set('bob', item.id, 'fire');
  assert.equal(JSON.stringify(f.comments.reactions.summaries([item.id]).get(item.id)).includes('bob'), false);
  assert.equal(other.reactions.summaries([item.id]).get(item.id)[2].count, 0);
  f.comments.remove('alice', item.id, { version: 1 });
  assert.equal(f.comments.reactions.ownExport('bob').items.length, 0);
  denied(() => f.comments.reactions.set('bob', item.id, 'like'), 'comment_not_found');
  const pending = f.submit();
  f.db.prepare("UPDATE reader_comments SET status='pending' WHERE id=?").run(pending.id);
  denied(() => f.comments.reactions.set('bob', pending.id, 'like'), 'comment_not_found');
});

test('reaction abuse limits persist, same-state retries do not charge quota', t => {
  const f = fixture(t); const item = f.submit();
  for (let i = 0; i < 30; i++) f.comments.reactions.set('bob', item.id, i % 2 ? 'like' : 'thanks');
  f.comments.reactions.set('bob', item.id, 'like');
  denied(() => f.comments.reactions.set('bob', item.id, 'fire'), 'reaction_rate_limited');
  f.tick(60_001);
  f.comments.reactions.set('bob', item.id, 'fire');
  assert.equal(f.comments.reactions.summaries([item.id], 'bob').get(item.id)[2].selected, true);
});

test('versioned commenting ban survives community erasure and can be revoked by ban ID', t => {
  const f = fixture(t); const item = f.submit(); const bans = f.comments.bans;
  const initial = bans.forProfile(f.alice.id);
  assert.equal(initial.version, 0); assert.equal(initial.blocked, false);
  const ban = bans.block(f.alice.id, { version: 0, actor: 'moderator' });
  assert.equal(ban.blocked, true); assert.equal(ban.version, 1);
  denied(() => f.submit(), 'commenting_blocked');
  denied(() => bans.block(f.alice.id, { version: 99, actor: 'moderator' }), 'ban_version_conflict');
  f.comments.erase('alice');
  denied(() => f.submit(), 'commenting_blocked');
  const list = bans.list(); assert.equal(list.items[0].profile, null);
  assert.equal(JSON.stringify(list).includes('alice'), false);
  const unblocked = bans.unblock(ban.id, { version: 1, actor: 'moderator' });
  assert.equal(unblocked.blocked, false); assert.equal(unblocked.version, 2);
  assert.deepEqual(bans.unblock(ban.id, { version: 1, actor: 'moderator' }), unblocked);
  assert.equal(f.submit().status, 'published');
  assert.equal(f.comments.get(item.id).status, 'deleted');
});

test('ban identity is issuer scoped, survives private profile replacement and list is bounded', t => {
  const f = fixture(t); f.submit();
  const ban = f.comments.bans.block(f.alice.id, { version: 0, actor: 'moderator' });
  f.comments.erase('alice');
  f.db.prepare('DELETE FROM reader_profiles WHERE issuer=? AND subject=?').run(issuer, 'alice');
  f.profiles.getOrCreate('alice');
  denied(() => f.submit(), 'commenting_blocked');
  const other = new ReaderComments({ db: f.db, issuer: 'https://other.example' });
  assert.equal(other.bans.isBlocked('alice'), false);
  denied(() => other.bans.unblock(ban.id, { version: 1, actor: 'moderator' }), 'ban_not_found');
  assert.equal(other.bans.list().items.length, 0);
  assert.equal(f.comments.bans.list().items.length, 1);
  denied(() => f.comments.bans.list({ cursor: 'bad' }), 'invalid_input');
});

test('admin deletion covers all states, is idempotent and atomically cleans reactions and audits', t => {
  for (const status of ['published', 'pending', 'rejected']) {
    const f = fixture(t); const item = f.submit(); const reply = f.submit('bob', { parentId: item.id });
    f.comments.reactions.set('bob', item.id, 'thanks');
    f.db.prepare('UPDATE reader_comments SET status=? WHERE id=?').run(status, item.id);
    const result = f.comments.moderatorRemove(item.id, { version: 1, actor: 'server-derived-admin' });
    assert.equal(result.status, status === 'published' ? 'deleted' : 'rejected');
    assert.deepEqual(f.comments.moderatorRemove(item.id, { version: 1, actor: 'server-derived-admin' }), result);
    assert.deepEqual(f.comments.moderatorRemove(item.id, { version: 2, actor: 'server-derived-admin' }), result);
    denied(() => f.comments.moderatorRemove(item.id, { version: 20, actor: 'server-derived-admin' }), 'review_conflict');
    assert.equal(f.comments.reactions.ownExport('bob').items.length, 0);
    assert.equal(f.db.prepare('SELECT count(*) n FROM reader_comment_audit').get().n, 1);
    assert.equal(f.comments.list(17).items.some(row => row.id === reply.id), true);
  }
});

test('erasure removes owned and received reactions but retains bans and foreign issuer rows', t => {
  const f = fixture(t); const aliceComment = f.submit(); const bobComment = f.submit('bob');
  f.comments.reactions.set('alice', bobComment.id, 'like');
  f.comments.reactions.set('bob', aliceComment.id, 'sad');
  f.comments.bans.block(f.alice.id, { version: 0, actor: 'moderator' });
  f.comments.erase('alice');
  assert.equal(f.db.prepare('SELECT count(*) n FROM reader_comment_reactions_all').get().n, 0);
  assert.equal(f.comments.bans.isBlocked('alice'), true);
  assert.equal(f.comments.list(17).items.find(row => row.id === bobComment.id).body, 'Полезный разбор');
});
