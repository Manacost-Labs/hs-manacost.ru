import test from 'node:test';
import assert from 'node:assert/strict';
import sharp from 'sharp';
import { commentsLabel, createProfileCards, fitName, ProfileCardBusyError, renderProfileCard } from '../profile-card.js';
import { avatarPresetBytes } from '../avatar-presets.js';

test('comment counts are declined in Russian', () => {
  assert.deepEqual([0, 1, 2, 5, 11, 21, 104, 112].map(commentsLabel),
    ['0 комментариев', '1 комментарий', '2 комментария', '5 комментариев', '11 комментариев', '21 комментарий', '104 комментария', '112 комментариев']);
});

test('long names shrink and then end with an ellipsis', () => {
  assert.deepEqual(fitName('Zulut'), { text: 'Zulut', size: 88 });
  const long = fitName('Очень длинное имя читателя Манакоста ab');
  assert.equal(long.size, 56); assert.ok(long.text.endsWith('…')); assert.ok(long.text.length < 40);
});

test('the card is a 1200×630 JPEG with or without an avatar, and markup in a name is only text', async () => {
  for (const avatar of [null, avatarPresetBytes('mage'), Buffer.from('not an image')]) {
    const bytes = await renderProfileCard({ number: 7, name: '<svg onload=x>&"\'', favoriteClass: 'mage', comments: 3, avatar });
    const meta = await sharp(bytes).metadata();
    assert.deepEqual([meta.format, meta.width, meta.height], ['jpeg', 1200, 630]);
  }
});

test('cards are cached by their public fields and rendering is bounded', async () => {
  let renders = 0; const gates = [];
  const cards = createProfileCards({ maxActive: 1, maxEntries: 2, render: () => { renders += 1; return new Promise(resolve => gates.push(() => resolve(Buffer.from([renders])))); } });
  const base = { number: 1, name: 'A', favoriteClass: null, avatarVersion: null, comments: 0 };
  const first = cards.get(base); const same = cards.get(base);
  await assert.rejects(cards.get({ ...base, number: 2 }), ProfileCardBusyError);
  gates.shift()();
  assert.equal(await first, await same); assert.equal(renders, 1);
  await cards.get(base); assert.equal(renders, 1, 'a cached card is not rendered again');
  const changed = cards.get({ ...base, comments: 1 }); gates.shift()(); await changed;
  assert.equal(renders, 2, 'a new comment count renders a fresh card');
});

test('an avatar or a favourite class tints the right side of the card', async () => {
  const right = async card => (await sharp(await renderProfileCard(card)).extract({ left: 900, top: 40, width: 260, height: 200 }).stats()).channels.slice(0, 3).map(c => c.mean);
  const plain = await right({ number: 3, name: 'Без арта', favoriteClass: null, comments: 0, avatar: null });
  const tinted = await right({ number: 3, name: 'С артом', favoriteClass: 'druid', comments: 0, avatar: null });
  const distance = plain.reduce((sum, value, index) => sum + Math.abs(value - tinted[index]), 0);
  assert.ok(distance > 12, `glow missing: ${distance}`);
});
