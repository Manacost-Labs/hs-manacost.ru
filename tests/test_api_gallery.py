"""Executable catalog policy: no network, remote paths or unsafe image hosts."""
import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]


class ApiGalleryPolicy(unittest.TestCase):
    def evaluate(self, expression, setup=''):
        source = "<?php define('ABSPATH', '/unused/'); function __($s,$d=''){return $s;} function wp_parse_url($s){return parse_url($s);} function wp_strip_all_tags($s){return strip_tags($s);} "
        source += "require 'wordpress/mu-plugins/hs-api-gallery/class-catalog.php'; "
        source += setup
        source += "echo json_encode(" + expression + ");"
        result = subprocess.run(['php'], input=source, text=True, capture_output=True, cwd=ROOT)
        self.assertEqual(result.returncode, 0, result.stderr)
        return json.loads(result.stdout)

    def test_only_known_libraries(self):
        self.assertEqual(self.evaluate("count(Manacost\\ApiGallery\\Catalog::libraries())"), 14)

    def test_whole_cards_come_from_our_server(self):
        images = {name: f'https://api.kolodahearthstone.com/uploads/{name}.png' for name in ('card', 'golden', 'signature', 'art')}
        setup = "require 'wordpress/mu-plugins/common-card-data/renders.php'; "
        def row(card, pictures):
            data = json.dumps({'card_id': card, 'name_ru': 'Карта', 'images': pictures}, ensure_ascii=False)
            return self.evaluate(f"Manacost\\ApiGallery\\Catalog::normalize(json_decode('{data}', true))['images']", setup)
        ours = row('EDR_856', images)
        for name, kind in (('card', 'normal'), ('golden', 'golden'), ('signature', 'signature')):
            self.assertRegex(ours[name], rf'^https://api\.hs-manacost\.ru/v1/renders/EDR_856/{kind}_512\.webp\?v=[a-f0-9]{{12}}')
        self.assertEqual(ours['art'], images['art'])
        self.assertEqual(row('ZZZ_404', images), images)
        # The golden picture of a Battlegrounds card is stored under its triple.
        self.assertIn('/BG21_025_G/golden_512.webp?v=', row('BG21_025', {'card': images['card'], 'golden': None})['golden'])

    def test_picker_is_loaded_only_with_an_authorized_classic_editor(self):
        setup = r'''
        require 'wordpress/mu-plugins/hs-api-gallery/class-admin.php';
        class WP_Post { public $ID = 5, $post_type = 'post'; }
        class Screen {
            public $base = 'post', $block = false;
            function is_block_editor() { return $this->block; }
        }
        $post = new WP_Post();
        $screen = new Screen();
        function get_current_screen() { return $GLOBALS['screen']; }
        function current_user_can($permission, $id = 0) {
            return $permission !== $GLOBALS['denied'] && ('upload_files' === $permission || 5 === $id);
        }
        function wp_enqueue_media($options) { $GLOBALS['assets']['post'] = $options['post']; }
        function wp_enqueue_script($key) { $GLOBALS['assets']['script'] = $key; }
        function wp_enqueue_style($key) { $GLOBALS['assets']['style'] = $key; }
        function wp_add_inline_script($key) { $GLOBALS['assets']['settings'] = $key; }
        function wp_create_nonce($key) { return 'fixture'; }
        function wp_json_encode($value) { return json_encode($value); }
        function admin_url($path) { return $path; }
        function plugins_url($path) { return $path; }
        function esc_attr($value) { return htmlspecialchars($value); }
        function esc_html($value) { return htmlspecialchars($value); }
        function esc_html__($value) { return $value; }
        function esc_html_e($value) { echo esc_html($value); }
        function esc_attr_e($value) { echo esc_attr($value); }
        function picker($type, $block, $deny = '') {
            global $assets, $screen, $post, $denied;
            $screen->block = $block;
            $post->post_type = $type;
            $denied = $deny;
            $assets = [];
            ob_start();
            Manacost\ApiGallery\Admin::assets();
            Manacost\ApiGallery\Admin::button('content');
            Manacost\ApiGallery\Admin::dialog();
            $ui = ob_get_clean();
            return [$assets, str_contains($ui, 'id="hs-api-gallery-open"'), str_contains($ui, 'id="hs-api-gallery-dialog"')];
        }
        '''
        results = self.evaluate("""[picker('post', false), picker('page', false), picker('post', true),
            picker('page', true), picker('book', false), picker('post', false, 'upload_files'),
            picker('post', false, 'edit_post')]""", setup)
        enabled = [{'post': 5, **dict.fromkeys(('script', 'style', 'settings'), 'hs-api-gallery-editor')}, True, True]
        self.assertEqual([enabled, enabled] + [[[], False, False]] * 5, results)

    def test_constructed_search_uses_provider_without_loading_the_library(self):
        setup = '''
        function is_wp_error($value){return false;}
        class Manacost_Koloda_API {
            public static $query;
            public static function get($path,$query){
                self::$query=$query;
                return ['data'=>['data'=>[], 'pagination'=>['has_next'=>true]],'stale'=>false];
            }
        }
        Manacost\\ApiGallery\\Catalog::page('constructed-cards',2,'standard',' Ритуал ');
        '''
        self.assertEqual(self.evaluate('Manacost_Koloda_API::$query', setup),
                         {'page': 2, 'per_page': 50, 'format': 'standard', 'q': 'Ритуал'})

    def test_overlong_search_is_rejected_before_transport(self):
        setup = '''
        class WP_Error { public function __construct($code,$message){} }
        class Manacost_Koloda_API {
            public static function get($path,$query){throw new RuntimeException('Unexpected transport');}
        }
        '''
        self.assertTrue(self.evaluate(
            "Manacost\\ApiGallery\\Catalog::page('constructed-cards',1,'standard',str_repeat('я',101)) instanceof WP_Error",
            setup))

    def test_strict_https_image_sources(self):
        for url in ['http://api.kolodahearthstone.com/uploads/a.png', 'https://localhost/a.png',
                    'https://api.kolodahearthstone.com.evil.test/a.png',
                    'https://user@api.kolodahearthstone.com/a.png',
                    'https://api.kolodahearthstone.com:8443/a.png', 'file:///etc/passwd']:
            with self.subTest(url=url):
                self.assertFalse(self.evaluate('Manacost\\ApiGallery\\Catalog::image_url(' + json.dumps(url) + ')'))

    def test_wiki_redirects_use_embeddable_static_image(self):
        url = 'https://hearthstone.wiki.gg/wiki/Special:Redirect/file/VAC_446_Premium2.png'
        self.assertEqual(self.evaluate('Manacost\\ApiGallery\\Catalog::image_url(' + json.dumps(url) + ')'),
                         'https://hearthstone.wiki.gg/images/VAC_446_Premium2.png')
        for filename in ['%2e%2e%2fprivate.png', 'folder/card.png', 'card%5cprivate.png', 'card%00.png', 'ю' * 600 + '.png']:
            candidate = 'https://hearthstone.wiki.gg/wiki/Special:Redirect/file/' + filename
            self.assertFalse(self.evaluate('Manacost\\ApiGallery\\Catalog::image_url(' + json.dumps(candidate) + ')'))

    def test_api_image_variants_are_not_arbitrary_urls(self):
        row = {'card_id': 'TEST_1', 'name': {'ru': 'Тест'}, 'images': {
            'golden': 'https://api.kolodahearthstone.com/uploads/gold.png',
            'full_art_source': 'https://evil.test/not-an-image',
            'card': 'https://api.kolodahearthstone.com/uploads/test.png'}}
        data = self.evaluate('Manacost\\ApiGallery\\Catalog::normalize(' +
                             'json_decode(' + json.dumps(json.dumps(row)) + ',true))')
        self.assertEqual(data['name'], 'Тест')
        self.assertEqual(list(data['images']), ['card', 'golden'])


if __name__ == '__main__':
    unittest.main()
