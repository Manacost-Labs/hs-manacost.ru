import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { LOOK_FIELDS, PROFILE_COVERS, PROFILE_FRAMES, PROFILE_NICKS, SUBSCRIBER_NICKS, visibleNick } from '../profile-look.js';
import { ProfileConflictError, ProfileValidationError, ReaderProfiles } from '../profiles.js';

const plainLook = { cover: null, frame: null, nick: null, title: null, phrase: null, tone: null, effect: null, cards: [] };

function disk() {
  const dir = mkdtempSync(join(tmpdir(), 'reader-profiles-'));
  return { filename: join(dir, 'reader.sqlite'), cleanup: () => rmSync(dir, { recursive: true, force: true }) };
}

function profiles(db, issuer = 'https://hearthpulse.net/identity') {
  return new ReaderProfiles({ db, issuer, now: () => 1_000 });
}

test('profiles have stable public ids, a safe HP fallback, and persist without later identity changes', () => {
  const d = disk();
  try {
    let db = new DatabaseSync(d.filename);
    let store = profiles(db);
    const first = store.getOrCreate('reader-1', '  Алиса\u202e  ');
    assert.match(first.id, /^[0-9a-f]{8}-[0-9a-f]{4}-[4][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i);
    assert.deepEqual(first, { id: first.id, displayName: 'Алиса', bio: '', favoriteClass: null, twitchUrl: null, youtubeUrl: null, version: 1, avatarUrl: null, avatarPreset: null, ...plainLook, number: 1, profileUrl: '/user/1/' });
    db.close();

    db = new DatabaseSync(d.filename);
    store = profiles(db);
    assert.deepEqual(store.getOrCreate('reader-1', 'Совсем другое имя'), first);
    const fallback = store.getOrCreate('reader-2', 'x');
    assert.equal(fallback.displayName, 'Читатель');
    db.close();
  } finally { d.cleanup(); }
});

test('profiles keep issuer and subject ownership isolated and never expose internal identity values', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const a = profiles(db, 'https://hearthpulse.net/identity').getOrCreate('same-subject', 'Алиса');
    const b = profiles(db, 'https://other.example/identity').getOrCreate('same-subject', 'Боб');
    assert.notEqual(a.id, b.id);
    assert.equal(a.displayName, 'Алиса');
    assert.equal(b.displayName, 'Боб');
    assert.equal(JSON.stringify(a).includes('same-subject'), false);
    assert.equal(JSON.stringify(a).includes('identity'), false);
  } finally { db.close(); }
});

test('profiles strictly validate full updates and use optimistic versions for text and avatars', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const store = profiles(db);
    const initial = store.getOrCreate('reader-1', 'Алиса');
    const updated = store.update('reader-1', {
      version: initial.version, displayName: '  Мария  ', bio: '  Люблю\nHearthstone  ', favoriteClass: 'mage',
      twitchUrl: 'https://twitch.tv/Mana_Cost', youtubeUrl: 'https://youtube.com/@Manacost',
    });
    assert.deepEqual(updated, { ...initial, displayName: 'Мария', bio: 'Люблю\nHearthstone', favoriteClass: 'mage', twitchUrl: 'https://www.twitch.tv/mana_cost', youtubeUrl: 'https://www.youtube.com/@Manacost', version: 2 });
    assert.throws(() => store.update('reader-1', { ...updated, surprise: true }), ProfileValidationError);
    assert.throws(() => store.update('reader-1', { version: updated.version, displayName: 'Мария', bio: 'ok\u0000', favoriteClass: 'mage', twitchUrl: null, youtubeUrl: null }), ProfileValidationError);
    assert.throws(() => store.update('reader-1', { version: updated.version, displayName: 'М', bio: '', favoriteClass: 'mage', twitchUrl: null, youtubeUrl: null }), ProfileValidationError);
    assert.throws(() => store.update('reader-1', { version: updated.version, displayName: 'Мария', bio: '', favoriteClass: 'evoker', twitchUrl: null, youtubeUrl: null }), ProfileValidationError);
    assert.throws(() => store.update('reader-1', { version: initial.version, displayName: 'Мария', bio: '', favoriteClass: null, twitchUrl: null, youtubeUrl: null }), ProfileConflictError);

    const withAvatar = store.setAvatar('reader-1', Buffer.from('normalized-avatar'), updated.version);
    assert.equal(withAvatar.version, 3);
    assert.match(withAvatar.avatarUrl, /^\/reader-api\/v1\/profile\/avatar\?v=[A-Za-z0-9_-]+$/);
    assert.deepEqual(store.avatar('reader-1').bytes, Buffer.from('normalized-avatar'));
    assert.throws(() => store.setAvatar('reader-1', null, updated.version), ProfileConflictError);
    const cleared = store.setAvatar('reader-1', null, withAvatar.version);
    assert.equal(cleared.avatarUrl, null);
    assert.equal(store.avatar('reader-1'), null);
  } finally { db.close(); }
});

test('profiles canonicalize only supported HTTPS Twitch and YouTube profile URLs and keep social links for legacy editors', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const store = profiles(db); const initial = store.getOrCreate('reader-1', 'Алиса');
    const saved = store.update('reader-1', {
      version: initial.version, displayName: 'Алиса', bio: '', favoriteClass: null,
      twitchUrl: 'https://www.twitch.tv/Mana_Cost/', youtubeUrl: 'https://m.youtube.com/channel/UCabcdefghijklmnopqrstuv',
    });
    assert.equal(saved.twitchUrl, 'https://www.twitch.tv/mana_cost');
    assert.equal(saved.youtubeUrl, 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv');
    const text = { displayName: 'Алиса', bio: '', favoriteClass: null };
    let { version } = saved;
    // What the share buttons of the apps and the address bar really give.
    for (const [twitchUrl, youtubeUrl, twitch, youtube] of [
      ['http://twitch.tv/mana_cost', 'youtube.com/@Manacost', 'mana_cost', '@Manacost'],
      [' m.twitch.tv/Mana_Cost/videos ', 'https://youtube.com/@Manacost?si=AbC_123-x', 'mana_cost', '@Manacost'],
      ['https://www.twitch.tv/mana_cost/about?tt_content=share#top', 'https://www.youtube.com/@Manacost/videos', 'mana_cost', '@Manacost'],
      ['twitch.tv/abcd', 'https://www.youtube.com/@Манакост/', 'abcd', `@${encodeURIComponent('Манакост')}`],
      ['www.twitch.tv/mana_cost/', `https://youtube.com/@${encodeURIComponent('Манакост'.normalize('NFD'))}/featured`, 'mana_cost', `@${encodeURIComponent('Манакост')}`],
      [null, `https://www.youtube.com/@${encodeURIComponent('Ж'.repeat(30))}`, null, `@${encodeURIComponent('Ж'.repeat(30))}`],
      [null, 'm.youtube.com/channel/UCabcdefghijklmnopqrstuv/videos?view=0', null, 'channel/UCabcdefghijklmnopqrstuv'],
    ]) {
      const next = store.update('reader-1', { version, ...text, twitchUrl, youtubeUrl });
      assert.deepEqual([next.twitchUrl, next.youtubeUrl], [twitch && `https://www.twitch.tv/${twitch}`, `https://www.youtube.com/${youtube}`], youtubeUrl);
      // A stored link is accepted again as it is: a later save sends it back.
      const again = store.update('reader-1', { version: next.version, ...text, twitchUrl: next.twitchUrl, youtubeUrl: next.youtubeUrl });
      assert.equal(again.youtubeUrl, next.youtubeUrl);
      version = again.version;
    }
    const restored = store.update('reader-1', { version, ...text, twitchUrl: saved.twitchUrl, youtubeUrl: saved.youtubeUrl });
    const legacy = store.update('reader-1', { version: restored.version, displayName: 'Алиса 2', bio: '', favoriteClass: 'mage' });
    assert.equal(legacy.twitchUrl, saved.twitchUrl);
    assert.equal(legacy.youtubeUrl, saved.youtubeUrl);
    for (const [twitchUrl, youtubeUrl] of [
      [ 'https://evil.test/mana_cost', null ], [ 'https://twitch.tv.evil.test/mana_cost', null ], [ 'https://twitch.tv/videos/12345', null ], [ 'https://twitch.tv:8443/mana_cost', null ],
      [ 'javascript:alert(1)', null ], [ 'ftp://twitch.tv/mana_cost', null ], [ 'twitch.tv', null ], [ 'twitch.tv/abc', null ], [ '', null ], [ 'https://twitch.tv/имя_канала', null ],
      [ null, 'https://youtube.com/watch?v=not-a-profile' ], [ null, 'https://youtube.com/@ab' ], [ null, 'https://user:pass@youtube.com/@name' ],
      [ null, 'https://youtube.com/@bad%name' ], [ null, 'https://youtube.com/@<b>bold</b>' ], [ null, `https://youtube.com/@name?${'x'.repeat(500)}` ],
    ]) {
      assert.throws(() => store.update('reader-1', { version: legacy.version, displayName: 'Алиса 2', bio: '', favoriteClass: 'mage', twitchUrl, youtubeUrl }), ProfileValidationError);
    }
  } finally { db.close(); }
});

test('a name needs something visible and a pasted description loses only what cannot be shown', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const store = profiles(db);
    const first = store.getOrCreate('reader-1', '\u3164\u3164\u3164');
    assert.equal(first.displayName, 'Читатель', 'an empty-looking HearthPulse name is not copied');
    const text = { bio: '', favoriteClass: null, twitchUrl: null, youtubeUrl: null };
    for (const displayName of ['\u200b\u200b\u200b', '\u3164\u3164', '\u2800\u2800', '\u00a0\u200d\u2060\u00a0', '\u0301\u0301']) {
      assert.throws(() => store.update('reader-1', { version: first.version, displayName, ...text }), ProfileValidationError, escape(displayName));
    }
    let { version } = first;
    for (const displayName of ['Ли', '李小', '🃏🃏', 'Q1', '👨‍👩‍👧']) ({ version } = store.update('reader-1', { version, displayName, ...text }));
    const pasted = store.update('reader-1', { version, displayName: 'Мария', ...text, bio: 'Первая\r\nВторая\tчасть\n\nТретья\n \n\n\n\nКонец' });
    assert.equal(pasted.bio, 'Первая\nВторая часть\n\nТретья\n\nКонец');
    assert.equal(store.update('reader-1', { version: pasted.version, displayName: 'Мария', ...text, bio: `Верх${'\n'.repeat(400)}Низ` }).bio, 'Верх\n\nНиз');
    assert.throws(() => store.update('reader-1', { version: pasted.version + 1, displayName: 'Мария', ...text, bio: 'а\u202eб' }), ProfileValidationError);
  } finally { db.close(); }
});

test('profiles add nullable social columns to a pre-existing Reader database without data loss', () => {
  const db = new DatabaseSync(':memory:');
  try {
    db.exec(`CREATE TABLE reader_profiles (
      id TEXT PRIMARY KEY, issuer TEXT NOT NULL, subject TEXT NOT NULL, display_name TEXT NOT NULL, bio TEXT NOT NULL,
      favorite_class TEXT, version INTEGER NOT NULL, avatar BLOB, avatar_version TEXT, UNIQUE (issuer, subject)
    ); INSERT INTO reader_profiles VALUES ('123e4567-e89b-42d3-a456-426614174000', 'https://hearthpulse.net/identity', 'reader-1', 'Алиса', '', NULL, 1, NULL, NULL)`);
    const store = profiles(db);
    const profile = store.getOrCreate('reader-1', 'Не меняем');
    assert.equal(profile.displayName, 'Алиса');
    assert.equal(profile.twitchUrl, null); assert.equal(profile.youtubeUrl, null);
    assert.equal(profile.cover, null); assert.equal(profile.frame, null);
    const columns = db.prepare('PRAGMA table_info(reader_profiles)').all().map(row => row.name);
    assert.ok(columns.includes('twitch_url')); assert.ok(columns.includes('youtube_url'));
    for (const field of LOOK_FIELDS) assert.ok(columns.includes(field), field);
    assert.deepEqual(profile.cards, []);
  } finally { db.close(); }
});

test('profiles require a nonempty authenticated subject', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const store = profiles(db);
    for (const subject of [undefined, null, '', '   ']) assert.throws(() => store.getOrCreate(subject, 'Алиса'), ProfileValidationError);
  } finally { db.close(); }
});

test('existing profiles get stable public numbers in creation order and new ones continue the sequence', () => {
  const d = disk();
  try {
    let db = new DatabaseSync(d.filename);
    // A table created before public numbers existed.
    db.exec(`CREATE TABLE reader_profiles (id TEXT PRIMARY KEY, issuer TEXT NOT NULL, subject TEXT NOT NULL, display_name TEXT NOT NULL,
      bio TEXT NOT NULL, favorite_class TEXT, version INTEGER NOT NULL CHECK (version > 0), avatar BLOB, avatar_version TEXT, UNIQUE (issuer, subject))`);
    const legacy = db.prepare("INSERT INTO reader_profiles VALUES (?, 'https://hearthpulse.net/identity', ?, ?, '', NULL, 1, NULL, NULL)");
    legacy.run('11111111-1111-4111-8111-111111111111', 'old-b', 'Первый');
    legacy.run('00000000-0000-4000-8000-000000000000', 'old-a', 'Второй');
    let store = profiles(db);
    assert.equal(store.getOrCreate('old-b').number, 1);
    assert.equal(store.getOrCreate('old-a').number, 2);
    assert.deepEqual([store.getOrCreate('new').number, store.getOrCreate('new').profileUrl], [3, '/user/3/']);
    db.close();
    db = new DatabaseSync(d.filename);
    store = profiles(db);
    assert.equal(store.getOrCreate('old-a').number, 2, 'reopening never renumbers');
    assert.equal(store.getOrCreate('newer').number, 4);
    assert.equal(store.publicByNumber(4).display_name, 'Читатель');
    assert.equal(store.publicByNumber(99), null);
    assert.equal(store.publicByNumber(0), null);
    db.close();
  } finally { d.cleanup(); }
});

test('a hero portrait replaces the photo, is versioned and an upload or removal clears the choice', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const store = profiles(db);
    const first = store.getOrCreate('reader', 'Алиса');
    assert.throws(() => store.setAvatarPreset('reader', 'murloc', 1), ProfileValidationError);
    assert.throws(() => store.setAvatarPreset('reader', 'mage', 2), ProfileConflictError);
    const jaina = store.setAvatarPreset('reader', 'mage', first.version);
    assert.equal(jaina.avatarPreset, 'mage');
    assert.match(jaina.avatarUrl, /^\/reader-api\/v1\/profile\/avatar\?v=[A-Za-z0-9_-]{32}$/);
    const bytes = store.avatar('reader').bytes;
    assert.equal(bytes.subarray(8, 12).toString('ascii'), 'WEBP');
    const version = new URL(jaina.avatarUrl, 'https://x.test').searchParams.get('v');
    assert.deepEqual(store.publicAvatar(jaina.number, version), bytes);
    assert.equal(store.publicAvatar(jaina.number, 'x'.repeat(32)), null);
    const uploaded = store.setAvatar('reader', Buffer.from('photo'), jaina.version);
    assert.equal(uploaded.avatarPreset, null);
    const thrall = store.setAvatarPreset('reader', 'shaman', uploaded.version);
    assert.equal(store.setAvatar('reader', null, thrall.version).avatarPreset, null);
  } finally { db.close(); }
});

test('a cover and a frame are saved apart from the text, kept by text edits and limited to the shipped sets', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const store = profiles(db);
    const first = store.getOrCreate('reader', 'Алиса');
    const text = { displayName: 'Мария', bio: 'Играю арену', favoriteClass: 'mage' };
    const named = store.update('reader', { version: first.version, ...text });
    const dressed = store.update('reader', { version: named.version, cover: 'ragnaros', frame: 'fire' });
    assert.deepEqual(dressed, { ...named, cover: 'ragnaros', frame: 'fire', version: named.version + 1 });
    const edited = store.update('reader', { version: dressed.version, ...text, bio: 'Играю дуэли', twitchUrl: null, youtubeUrl: null });
    assert.deepEqual([edited.cover, edited.frame, edited.bio], ['ragnaros', 'fire', 'Играю дуэли']);
    for (const look of [
      { cover: 'murloc', frame: null }, { cover: null, frame: 'ragnaros' }, { cover: '../avatars/mage', frame: null },
      { cover: undefined, frame: null }, { cover: 'ragnaros', frame: ['fire'] }, { cover: 'ragnaros' }, { cover: 'ragnaros', frame: null, bio: '' },
    ]) assert.throws(() => store.update('reader', { version: edited.version, ...look }), ProfileValidationError);
    assert.throws(() => store.update('reader', { version: dressed.version, cover: null, frame: null }), ProfileConflictError);
    const plain = store.update('reader', { version: edited.version, cover: null, frame: 'storm' });
    assert.deepEqual([plain.cover, plain.frame], [null, 'storm']);
    // A key that is no longer shipped must not reach a page as an address.
    db.exec("UPDATE reader_profiles SET cover = 'retired', frame = 'retired'");
    assert.deepEqual([store.getOrCreate('reader').cover, store.getOrCreate('reader').frame], [null, null]);
    assert.equal(new Set(PROFILE_COVERS).size, 24); assert.equal(new Set(PROFILE_FRAMES).size, 20);
    // Readers already wear the frames of the first release: their keys stay.
    for (const frame of ['legend', 'light', 'fire', 'fel', 'frost', 'storm', 'arcane', 'void', 'iron', 'gears', 'wreath', 'winter']) assert.ok(PROFILE_FRAMES.includes(frame), frame);
  } finally { db.close(); }
});

test('the whole look is saved at once, survives a page of the first release and never leaves its lists', () => {
  const db = new DatabaseSync(':memory:');
  try {
    const store = profiles(db);
    const first = store.getOrCreate('reader', 'Алиса');
    const look = { cover: 'xuen', frame: 'dragon', nick: 'fire', title: 'murloc-lord', phrase: 'well-played', tone: 'forest', effect: 'snow', cards: ['EX1_298', 'LOE_011'] };
    const dressed = store.update('reader', { version: first.version, ...look });
    assert.deepEqual(dressed, { ...first, ...look, version: first.version + 1 });
    // A tab opened before this release sends a cover and a frame only: the rest must survive.
    const older = store.update('reader', { version: dressed.version, cover: null, frame: 'fire' });
    assert.deepEqual(older, { ...dressed, cover: null, frame: 'fire', version: dressed.version + 1 });
    for (const wrong of [
      { nick: 'white' }, { nick: 'fire; color:red' }, { title: 'Администратор' }, { phrase: 'Привет' }, { tone: '#ff0000' }, { effect: 'confetti' },
      { nick: undefined }, { cards: null }, { cards: 'EX1_298' }, { cards: ['EX1_298', 'EX1_298'] }, { cards: ['A1', 'B1', 'C1', 'D1'] },
      { cards: ['../secret'] }, { cards: ['x'.repeat(41)] }, { cards: [17] }, { extra: 1 },
    ]) assert.throws(() => store.update('reader', { version: older.version, ...look, ...wrong }), ProfileValidationError, JSON.stringify(wrong));
    const cleared = store.update('reader', { version: older.version, ...plainLook });
    assert.deepEqual(cleared, { ...first, version: older.version + 1 });
    db.exec("UPDATE reader_profiles SET nick='x', title='x', phrase='x', tone='x', effect='x', cards='[\"<b>\"]'");
    assert.deepEqual(store.getOrCreate('reader'), cleared);
    db.exec("UPDATE reader_profiles SET cards='broken'");
    assert.deepEqual(store.getOrCreate('reader').cards, []);
  } finally { db.close(); }
});

test('a subscriber name style shows only with the right to it', () => {
  assert.ok(SUBSCRIBER_NICKS.every(nick => PROFILE_NICKS.includes(nick)));
  assert.deepEqual([visibleNick('golden', true), visibleNick('golden', false), visibleNick('golden', undefined)], ['golden', null, null]);
  assert.deepEqual([visibleNick('fire', false), visibleNick('retired', true), visibleNick(undefined, true)], ['fire', null, null]);
});
