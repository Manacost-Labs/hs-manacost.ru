import test from 'node:test';
import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import sharp from 'sharp';
import { childOptions, commentsWord, createChildRenderer, createProfileCards, fitName, lineWidth, ProfileCardBusyError, renderProfileCard } from '../profile-card.js';
import { avatarPresetBytes } from '../avatar-presets.js';

test('comment counts are declined in Russian', () => {
  assert.deepEqual([0, 1, 2, 5, 11, 21, 104, 112].map(commentsWord),
    ['комментариев', 'комментарий', 'комментария', 'комментариев', 'комментариев', 'комментарий', 'комментария', 'комментариев']);
});

test('long names shrink and then end with an ellipsis', () => {
  assert.deepEqual(fitName('Zulut'), { text: 'Zulut', size: 88 });
  const long = fitName('Очень длинное имя читателя Манакоста ab');
  assert.equal(long.size, 56); assert.ok(long.text.endsWith('…')); assert.ok(long.text.length < 40);
});

test('a name of wide letters stays inside its 704 px and a narrow one is not cut without need', async () => {
  for (const name of ['ЩЩЩЩЩЩЩЩЩЩЩЩ', 'ШИРОКОЕ ИМЯ ЖУЖЖАЩЕЕ', 'WWWWWWWWWWWWWWWWWW', '漢字漢字漢字漢字漢字漢字', '😀'.repeat(40)]) {
    const { text, size } = fitName(name);
    assert.ok(lineWidth(text) * size <= 704, `${name}: ${lineWidth(text) * size}`);
    // The card says the same: nothing white is drawn in the right margin.
    const card = await renderProfileCard({ number: 7, name, favoriteClass: null, comments: 0, avatar: null });
    const margin = await sharp(card).extract({ left: 432 + 704 + 2, top: 250, width: 60, height: 90 }).png().toBuffer();
    const { channels } = await sharp(margin).stats();
    assert.ok(channels[0].max < 120, `${name} reaches the edge: ${channels[0].max}`);
  }
  assert.deepEqual(fitName('Иллидан Ярость').text, 'Иллидан Ярость');
  for (const name of ['Әлихан Нұрсұлтан', 'Παναγιώτης', 'محمد عبد الله', 'გიორგი']) assert.equal(fitName(name).text, name, 'a name in another alphabet is not cut without need');
  assert.deepEqual(fitName('i'.repeat(20)), { text: 'i'.repeat(20), size: 88 });
  assert.equal(lineWidth('é'), lineWidth('e'), 'an accent adds no width');
});

test('the card is a 1200×630 JPEG with or without an avatar, and markup in a name is only text', async () => {
  for (const avatar of [null, avatarPresetBytes('mage'), Buffer.from('not an image')]) {
    const bytes = await renderProfileCard({ number: 7, name: '<svg onload=x>&"\'', favoriteClass: 'mage', comments: 3, avatar });
    const meta = await sharp(bytes).metadata();
    assert.deepEqual([meta.format, meta.width, meta.height], ['jpeg', 1200, 630]);
  }
});

test('cards are drawn once per profile state, stored, and rendered one at a time', async () => {
  const db = new DatabaseSync(':memory:');
  let renders = 0; const gates = [];
  const render = () => { renders += 1; const n = renders; return new Promise(resolve => gates.push(() => resolve(Buffer.from([n])))); };
  const cards = createProfileCards({ db, render, maxWaiting: 1 });
  const base = { number: 1, name: 'A', favoriteClass: null, avatarVersion: null, comments: 0 };
  const first = cards.get(base); const same = cards.get(base);
  const queued = cards.get({ ...base, number: 2 });
  await assert.rejects(cards.get({ ...base, number: 3 }), ProfileCardBusyError, 'one render and one waiter at most');
  assert.equal(renders, 1, 'the waiter has not started yet');
  gates.shift()();
  assert.deepEqual([...(await first)], [1]); assert.equal(await same, await first);
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(renders, 2); gates.shift()(); await queued;
  // A restarted service reuses the stored card; a new comment count draws a fresh one.
  const restarted = createProfileCards({ db, render });
  assert.deepEqual([...(await restarted.get(base))], [1]); assert.equal(renders, 2);
  const changed = restarted.get({ ...base, comments: 1 }); await new Promise(resolve => setImmediate(resolve)); gates.shift()(); await changed;
  assert.equal(renders, 3);
  assert.equal(db.prepare('SELECT COUNT(*) AS n FROM reader_profile_cards').get().n, 2, 'one stored card per profile');
});

test('an avatar or a favourite class tints the right side of the card', async () => {
  const right = async card => (await sharp(await renderProfileCard(card)).extract({ left: 900, top: 40, width: 260, height: 200 }).stats()).channels.slice(0, 3).map(c => c.mean);
  const plain = await right({ number: 3, name: 'Без арта', favoriteClass: null, comments: 0, avatar: null });
  const tinted = await right({ number: 3, name: 'С артом', favoriteClass: 'druid', comments: 0, avatar: null });
  const distance = plain.reduce((sum, value, index) => sum + Math.abs(value - tinted[index]), 0);
  assert.ok(distance > 12, `glow missing: ${distance}`);
});

test('the child renderer draws a card in a separate process without service secrets', async () => {
  const options = childOptions({ PATH: '/usr/bin', NODE_ENV: 'production', READER_SESSION_SECRET: 'secret', HEARTHPULSE_CLIENT_SECRET: 'secret' });
  assert.deepEqual(Object.keys(options.env).sort(), ['NODE_ENV', 'PATH', 'VIPS_CONCURRENCY']);
  const render = createChildRenderer({ idleMs: 50, maxRenders: 1 });
  for (const preset of ['rogue', 'mage']) {
    const bytes = await render({ number: 9, name: 'Дочерний', favoriteClass: preset, comments: 2, avatar: avatarPresetBytes(preset) });
    const meta = await sharp(bytes).metadata();
    assert.deepEqual([meta.format, meta.width, meta.height], ['jpeg', 1200, 630]);
  }
});
