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
    def test_library_can_draw_a_heading_with_cached_page_loaders(self):
        source = ROOT / 'wordpress/mu-plugins/hs-card-library'
        output = subprocess.run(['php', '-r', """
            define('ABSPATH', __DIR__);
            function esc_url($value) { return htmlspecialchars($value); }
            function esc_html($value) { return htmlspecialchars($value); }
            function esc_attr($value) { return htmlspecialchars($value); }
            require 'render.php';
            echo HS_Card_Library_Render::banner('Library', [['Cards','/']], [700=>'/test.webp'], ['Fact']);
        """], cwd=source, text=True, capture_output=True, timeout=10)
        self.assertEqual(0, output.returncode, output.stderr)
        for content in ('Library', '/test.webp', 'Fact'):
            self.assertIn(content, output.stdout)

    def test_one_render_index_when_the_library_entry_is_still_cached(self):
        # A request may see an older implementation at the original require_once path.
        source = ROOT / 'wordpress/mu-plugins'
        with tempfile.TemporaryDirectory() as tmp:
            mu = Path(tmp)
            for path in (source / 'hs-card-tile.php', *source.glob('hs-card-tile/*.php'),
                         *source.glob('*card-data/*.php')):
                target = mu / path.relative_to(source)
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copy(path, target)
            library = mu / 'hs-card-library'
            library.mkdir()
            (library / 'renders.php').write_text('''<?php final class HS_Card_Renders {
                public static function url($id) { return "/cached/" . $id; }
            }''')
            for first, second in [('hs-card-tile.php', 'hs-card-library/renders.php'),
                                  ('hs-card-library/renders.php', 'hs-card-tile.php')]:
                with self.subTest(first=first):
                    output = subprocess.run(['php', '-r', """
                        define('ABSPATH', __DIR__);
                        function add_action(...$args) {}
                        require_once $argv[1];
                        require_once $argv[2];
                        echo HS_Card_Renders::url('BG21_025');
                    """, first, second], cwd=mu, text=True, capture_output=True, timeout=10)
                    self.assertEqual(0, output.returncode, output.stderr)
                    self.assertEqual('/cached/BG21_025', output.stdout)

    def test_publish_and_rollback(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            lib = root / 'wordpress/mu-plugins/hs-card-library'
            lib.mkdir(parents=True)
            for name in ('hs-soft-nav/controls.php', 'common-card-data/renders.php', 'common-card-data/image.php',
                         'common-virtual-page/masthead.php', 'common-static-assets/version.php'):
                helper = lib.parent / name
                helper.parent.mkdir(exist_ok=True)
                shutil.copy(ROOT / helper.relative_to(root), helper)
            script = root / 'tests/card-library/render-index.py'
            script.parent.mkdir(parents=True)
            shutil.copy(ROOT / 'tests/card-library/render-index.py', script)
            for name in ['renders', 'art', 'art-frames', 'render', 'render-controls', 'seo-meta']:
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
                self.assertEqual(meta[:3], [big.split('#', 1)[0], 512, 776])
                for html, a, b in [(grid, '256w', '512w'), (detail, '1x', '2x')]:
                    self.assertIn(f'src="{small}"', html)
                    self.assertIn(f'srcset="{small} {a}, {big} {b}"', html)
                    self.assertIn('data-fallback="legacy.png"', html)
                previous = (lib / 'renders.json').read_bytes()
                sizes['512']['url'] = big.split('#')[0] + ('' if marked else '#frame404')
                self.assertNotEqual(refresh(cards).returncode, 0)
                self.assertEqual(previous, (lib / 'renders.json').read_bytes())
