import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASE = 'https://api.hs-manacost.ru/v1/renders/'


def card(key, v, marked):
    sizes = {}
    for w, h in [(256, 388), (512, 776), (1200, 1819)]:
        suffix = '' if w == 1200 else f'_{w}'
        url = f'{BASE}{key}/normal{suffix}.webp?v={v}'
        sizes[str(w) if suffix else 'full'] = dict(
            width=w, height=h, url=url + ('#frame404' if suffix and marked else ''))
    return dict(id=key, renders={'normal': sizes}, battlegrounds=key.startswith('BG'))


class FrameTest(unittest.TestCase):
    def test_publish_and_rollback(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            lib = root / 'wordpress/mu-plugins/hs-card-library'
            lib.mkdir(parents=True)
            for name in ('hs-soft-nav/controls.php', 'hs-card-data/renders.php', 'hs-card-data/image.php'):
                helper = lib.parent / name
                helper.parent.mkdir(exist_ok=True)
                shutil.copy(ROOT / helper.relative_to(root), helper)
            script = root / 'tests/card-library/render-index.py'
            script.parent.mkdir(parents=True)
            shutil.copy(ROOT / 'tests/card-library/render-index.py', script)
            for name in ['renders', 'art', 'render', 'render-controls', 'seo-meta']:
                shutil.copy(ROOT / lib.relative_to(root) / (name+'.php'), lib)
            def refresh(cards):
                data = dict(data=cards, pagination=dict(has_next=False))
                (root / '1.json').write_text(json.dumps(data))
                return subprocess.run(['python3', script, root], capture_output=True, text=True)
            dictionary = json.loads((ROOT / 'wordpress/plugins/hs-tooltip/hs_dictionary.json').read_text())
            source = dictionary['by_id']['CS2_029']['img']
            for marked, v in [(True, '123456789abc'), (False, 'abcdef012345')]:
                cards = [card('CS2_029', v, marked), card('VAC_446', '123456789aaa', False),
                         card('BG21_025_G', '123456789bbb', False)]
                run = refresh(cards)
                self.assertEqual(run.returncode, 0, run.stderr)
                result = subprocess.check_output(['php', '-r', """
define('ABSPATH', __DIR__);
function esc_attr($s){return htmlspecialchars($s);}
function esc_url($s){return htmlspecialchars($s);}
function wp_parse_url($u,$c){return parse_url($u,$c);}
require 'renders.php'; require 'art.php'; require 'render.php'; require 'seo-meta.php';
$id='CS2_029';
$url=HS_Card_Renders::url($id);
$big=HS_Card_Renders::url($id,512);
$meta=new ReflectionMethod(HS_Card_Library_Meta::class,'card_preview');
echo json_encode([
 HS_Card_Renders::from_image($argv[1]),
 HS_Card_Renders::url($id,0), HS_Card_Renders::url('BG21_025_G'), HS_Card_Renders::url('VAC_446'),
 $meta->invoke(null,['id'=>$id,'name'=>'A']),
 HS_Card_Library_Render::image($url,'A',256,388,false,'',[$url,'legacy.png']),
 HS_Card_Library_Render::image($url,'A',256,388,false,$big,[$url,'legacy.png'])]);
""", source], cwd=lib, text=True)
                tip, full, bg, old, meta, grid, detail = json.loads(result)
                sizes = cards[0]['renders']['normal']
                small, big = [sizes[w]['url'] for w in ('256', '512')]
                self.assertEqual(tip, small)
                self.assertEqual(full, sizes['full']['url'])
                self.assertNotIn('#', bg + old)
                self.assertEqual(meta[:3], [big, 512, 776])
                for html, a, b in [(grid, '256w', '512w'), (detail, '1x', '2x')]:
                    self.assertIn(f'src="{small}"', html)
                    self.assertIn(f'srcset="{small} {a}, {big} {b}"', html)
                    self.assertIn('data-fallback="legacy.png"', html)
                previous = (lib / 'renders.json').read_bytes()
                sizes['512']['url'] = big.split('#')[0] + ('' if marked else '#frame404')
                self.assertNotEqual(refresh(cards).returncode, 0)
                self.assertEqual(previous, (lib / 'renders.json').read_bytes())
