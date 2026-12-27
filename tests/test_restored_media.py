import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class RestoredMediaTest(unittest.TestCase):
    def test_only_canonical_upload_paths_can_receive_staging_credentials(self):
        script = r'''
        import assert from 'node:assert/strict';
        import {readFileSync} from 'node:fs';
        import {mediaUrl} from './ops/performance/restored-media-path.mjs';

        const fixtures = JSON.parse(readFileSync('tests/fixtures/restored-media.json', 'utf8'));
        const prefix = 'https://test.hs-manacost.ru/wp-content/uploads/';
        assert.equal(new Set(fixtures.map(item => item.path)).size, fixtures.length);
        for (const {path, sha256, width, height, mime} of fixtures) {
            assert.equal(decodeURI(mediaUrl(path)), prefix + path);
            assert.match(sha256, /^[0-9a-f]{64}$/);
            assert.ok(width > 0 && height > 0);
            assert.match(mime, /^image\/(?:jpeg|png|gif)$/);
        }
        assert.equal(mediaUrl('2017/03/Карта-2.jpg'), prefix + '2017/03/' + encodeURIComponent('Карта-2.jpg'));
        assert.equal(mediaUrl('2016/07/6-600x360.gif'), prefix + '2016/07/6-600x360.gif');
        for (const bad of ['x.gif.php', 'x.gif?', '../test.jpg', '%2f.jpg', 'x.jpg?y', 'x.jpg#z', 'x.php', 'x.jpg\n', '..', 'a\\b.jpg']) {
            assert.throws(() => mediaUrl('2017/03/' + bad), bad);
        }
        assert.throws(() => mediaUrl('//invalid.example/1.png'));
        assert.throws(() => mediaUrl('2017/13/1.png'));
        '''
        result = subprocess.run(['node', '--input-type=module', '-e', script], cwd=ROOT, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
