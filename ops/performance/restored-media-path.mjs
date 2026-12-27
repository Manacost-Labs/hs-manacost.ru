import assert from 'node:assert/strict';

export const origin = 'https://test.hs-manacost.ru';

export function mediaUrl(path) {
  assert.equal(typeof path, 'string');
  assert.match(path, /^\d{4}\/(?:0[1-9]|1[0-2])\/[\p{L}\d_.–’-]+\.(?:png|jpe?g|gif)$/iu);
  return origin + '/wp-content/uploads/' + encodeURI(path);
}
