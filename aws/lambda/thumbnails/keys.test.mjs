import assert from 'node:assert/strict';
import { test } from 'node:test';
import { keyFromEvent, prefixesFrom, skipReason, thumbKey, UPLOAD_PREFIXES } from './keys.mjs';

test('event keys are URL-decoded, with + as a space', () => {
  assert.equal(keyFromEvent('lead/7/my+photo%281%29.jpg'), 'lead/7/my photo(1).jpg');
  assert.equal(keyFromEvent('form/12/Kedai%20Kopi_12-1-1700000000.JPG'), 'form/12/Kedai Kopi_12-1-1700000000.JPG');
});

test('photos under the upload folders get a thumbnail', () => {
  for (const key of ['lead/1/a.jpg', 'task/2/b.JPEG', 'ife/3/c.png', 'form/4/d.webp']) {
    assert.equal(skipReason(key), null, key);
  }
});

test('thumbnails, other folders, other files and folders are skipped', () => {
  assert.equal(skipReason('thumbs/lead/1/a.jpg'), 'already a thumbnail');
  assert.equal(skipReason('exports/report.png'), 'not an upload folder');
  assert.equal(skipReason('lead/1/menu.pdf'), 'not a photo');
  assert.equal(skipReason('task/2/clip.mp4'), 'not a photo');
  assert.equal(skipReason('lead/1/'), 'folder');
  assert.equal(skipReason(''), 'folder');
});

test('the thumbnail sits at thumbs/<same key>', () => {
  assert.equal(thumbKey('ife/3/c.png'), 'thumbs/ife/3/c.png');
});

test('prefixes can be overridden, with or without the slash', () => {
  assert.deepEqual(prefixesFrom(undefined), UPLOAD_PREFIXES);
  assert.deepEqual(prefixesFrom(' lead , task/ '), ['lead/', 'task/']);
});
