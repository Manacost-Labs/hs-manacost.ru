"""Editorial access contract, executed in PHP without production data."""
import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
ADAPTER = ROOT / 'wordpress/mu-plugins/hs-manacost-reader/comments-editorial.php'
CONTROL = ROOT / 'wordpress/mu-plugins/hs-manacost-reader/comments-editorial-control.php'
FAVORITE = ADAPTER.with_name('article-favorite.php')


class ReaderCommentsEditorialTests(unittest.TestCase):
    def evaluate(self, code, environment='staging', enabled=True, origin='https://test.hs-manacost.ru', production_gate=False):
        fixture = r'''<?php
define('ABSPATH', '/fixture/');
define('HS_MANACOST_READER_COMMENTS_ENABLED', ENABLED);
define('HS_MANACOST_READER_ALLOW_PRODUCTION_COMMUNITY', PRODUCTION_GATE);
define('HS_MANACOST_READER_COMMENT_POSTS', array(17));
define('HS_MANACOST_READER_EDITORIAL_KEY', str_repeat('x', 43));
function wp_get_environment_type() { return ENVIRONMENT; }
function home_url($path = '') { return ORIGIN . $path; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
class WP_Post { public $ID = 17; public $post_type = 'post'; public $post_status = 'publish'; public $post_password = ''; public $post_title = 'Тестовая статья'; public $post_content = 'Открытая статья'; }
class WP_Error { public function __construct(public $code, public $message, public $data) {} }
function is_wp_error($value) { return $value instanceof WP_Error; }
class WP_REST_Response { public function __construct(public $data, public $status = 200, public $headers = array()) {} }
class WP_REST_Request {
    public $headers = array(); public $body = '{"ids":[17,18]}';
    function get_header($key) { return $this->headers[strtolower($key)] ?? null; }
    function get_body() { return $this->body; }
    function get_method() { return 'POST'; }
    function get_route() { return '/manacost-reader/v1/threads'; }
}
$post = new WP_Post();
$post_18 = clone $post;
$post_18->ID = 18;
$post_18->post_title = 'Вторая статья';
$posts = array(17 => $post, 18 => $post_18);
$comment_meta = array();
function get_post($id) { global $posts; return $posts[$id] ?? null; }
function get_post_meta($post_id, $key, $single = true) { global $comment_meta; return $comment_meta[$post_id][$key] ?? ''; }
$permalink = ORIGIN . '/test-article/';
function get_permalink($post) { global $permalink; return $permalink; }
function wp_strip_all_tags($text) { return strip_tags($text); }
function shortcode_exists($tag) { global $shortcode_tags; return isset($shortcode_tags[$tag]) || in_array($tag, ['закрыто', '42', 'vip_locker', 'hs_bg_game'], true); }
function __($text, $domain = '') { return $text; }
require ADAPTER;
'''.replace('ENABLED);', ('true' if enabled else 'false') + ');').replace('PRODUCTION_GATE);', ('true' if production_gate else 'false') + ');').replace('ENVIRONMENT;', json.dumps(environment) + ';').replace('ORIGIN', json.dumps(origin)).replace('require ADAPTER;', 'require ' + json.dumps(str(ADAPTER)) + '; require ' + json.dumps(str(CONTROL)) + ';')
        result = subprocess.run(['php'], input=fixture + code, text=True, capture_output=True, check=True)
        return json.loads(result.stdout)

    def test_activation_requires_exact_staging_and_explicit_flag(self):
        self.assertTrue(self.evaluate('echo json_encode(hs_reader_comments_enabled());'))
        self.assertFalse(self.evaluate('echo json_encode(hs_reader_comments_enabled());', enabled=False))
        self.assertFalse(self.evaluate('echo json_encode(hs_reader_comments_enabled());', environment='production'))
        self.assertFalse(self.evaluate('echo json_encode(hs_reader_comments_enabled());', environment='production', origin='https://hs-manacost.ru'))
        self.assertTrue(self.evaluate('echo json_encode(hs_reader_comments_enabled());', environment='production', origin='https://hs-manacost.ru', production_gate=True))
        self.assertFalse(self.evaluate('echo json_encode(hs_reader_comments_enabled());', environment='production', origin='https://hs-manacost.com', production_gate=True))

    def test_every_published_public_article_is_eligible_by_default(self):
        result = self.evaluate('echo json_encode(array(hs_reader_comment_article(17), hs_reader_comment_article(18)));')
        self.assertEqual(result, [{'postId': 17, 'allowed': True, 'title': 'Тестовая статья', 'path': '/test-article/'}, {'postId': 18, 'allowed': True, 'title': 'Вторая статья', 'path': '/test-article/'}])
        for mutation in ("$post->post_status='draft';", "$post->post_status='private';", "$post->post_status='future';", "$post->post_password='private';", "$post->post_type='page';"):
            self.assertEqual(self.evaluate(mutation + 'echo json_encode(hs_reader_comment_article(17));'), {'postId': 17, 'allowed': False})
        self.assertTrue(self.evaluate("$post->post_content='[private]Скрытый фрагмент[/private]'; echo json_encode(hs_reader_comment_article(17));")['allowed'])
        self.assertEqual(self.evaluate("$post->post_content='[private]Скрытый фрагмент[/private]'; echo json_encode(hs_reader_favorite_article(17));"), {'postId': 17, 'allowed': False})

    def test_favorites_accept_reviewed_presentation_shortcodes_only(self):
        favorite = "$post->post_content={}; echo json_encode(hs_reader_favorite_article(17));"
        for content in ('[su_note note_color="#f5f5f5"]Совет[/su_note][hs_bg id="1"]Юнит[/hs_bg]',
                        '[gallery ids="1,2"][su_spoiler title="Колода"][hs_deck code="AAE"][/su_spoiler]',
                        '[caption id="a"]<img alt="">Подпись[/caption][su_tabs][su_tab title="1"]Текст[/su_tab][/su_tabs]'):
            self.assertTrue(self.evaluate(favorite.format(repr(content)))['allowed'], content)
        for content in ('[su_note]Совет[/su_note][su_member]Только для своих[/su_member]',
                        '[members_access role="vip"]Платный разбор[/members_access]', '[vip]Платный разбор[/vip]',
                        '[panelvip]Скрыто[/panelvip]', '[vc_raw_html]PHNjcmlwdD4=[/vc_raw_html]',
                        '[SU_NOTE]Регистр не совпадает[/SU_NOTE]', 'Текст [Hearthstone] в скобках', '[su_note]Незакрытая [скобка[/su_note]'):
            self.assertEqual(self.evaluate(favorite.format(repr(content))), {'postId': 17, 'allowed': False}, content)

    def article_actions(self, content, setup=''):
        # The asset loader asks for the discussion first. Even with that cached,
        # the cover and favorites response must agree on which posts are public.
        return self.evaluate('require ' + json.dumps(str(FAVORITE)) + ';' + '''
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function do_shortcode($content) { throw new Exception('Reader must never render the article'); }
''' + '$post->post_content=' + repr(content) + ';' + setup + '''
hs_reader_comment_article(17);
$shell = hs_reader_article_favorite_shell(17);
$response = hs_reader_editorial_favorites(new WP_REST_Request());
echo json_encode([$shell, $response->data['threads'][0]]);
''')

    def article_plugins(self):
        # Use the actual registered handlers and FAQ item selection. Neither
        # the table nor IndexPilot's nested shortcode renderer may run here.
        return r'''
function add_shortcode($name, $handler) { global $shortcode_tags; $shortcode_tags[$name] = $handler; }
function add_action(...$args) {}
function add_filter(...$args) {}
function get_post_field($name, $post_id) { return get_post($post_id)->$name; }
function post_password_required($post) { return $post->post_password !== ''; }
$plugins = ''' + json.dumps(str(ROOT / 'wordpress/plugins')) + r''';
require $plugins . '/koloda-content-shortcodes/modules/tables/tables.php';
foreach (['Settings/Settings', 'Settings/Defaults', 'Meta/MetaKeys', 'Frontend/FaqBlock'] as $name) {
    require $plugins . '/indexpilot/src/' . $name . '.php';
}
(new \IndexPilot\Frontend\FaqBlock(new \IndexPilot\Settings\Settings()))->register();
$comment_meta[17]['_indexpilot_faq'] = [['question'=>'Как играть?', 'answer'=>'Соберите колоду.']];
'''

    def test_open_article_actions_allow_editorial_notes_and_public_embeds(self):
        for content in ('Источник [1], характеристики [3/4], бонус [+2/+2].',
                        'Цена [до обновления] и [Прим. ред.] […]',
                        '[hs_bg_game id="ba83a873"]', '[hs_bg_strategy id="murloc-hand" source="hs" /]',
                        '[su_note][hs_deck_link image_id="31"]Маг [2][/hs_deck_link][/su_note]'):
            with self.subTest(content=content):
                shell, favorite = self.article_actions(content)
                self.assertIn('Сохранить статью', shell)
                self.assertIn('href="#reader-comments"', shell)
                self.assertEqual(favorite, {'postId': 17, 'allowed': True, 'title': 'Тестовая статья', 'path': '/test-article/'})

    def test_article_actions_return_for_reviewed_tables_faq_and_game_labels(self):
        for content in ('[su_note][indexpilot_faq][/su_note]',
                        '[table color="blue"]Заголовок|Описание[row]Маг|Колода[/table]',
                        '[Tier 1] [1 Cost] [2 Cost. Tier 3] [Elemental] [No Minion Type]',
                        '[Tier ?] Карта', '<ul><li>[Hearthstone] Обновление</li></ul>'):
            with self.subTest(content=content):
                shell, favorite = self.article_actions(content, self.article_plugins())
                self.assertIn('Сохранить статью', shell)
                self.assertIn('href="#reader-comments"', shell)
                self.assertEqual(favorite, {'postId': 17, 'allowed': True, 'title': 'Тестовая статья', 'path': '/test-article/'})

    def test_reviewed_embeds_do_not_hide_unknown_or_incomplete_markup(self):
        for content in ('[table]А[row]Б', '[row]', '[/table]', '[table secret="1"]А[/table]',
                        '[table]А[row][vip_locker]Б[/vip_locker][/table]', '[table]А[unknown][/table]',
                        '[table]А[/table][panelVIP]', '[table]А[/table][row]', '[[table]А[/table]]',
                        '[indexpilot_faq custom="1"]', '[indexpilot_faq][private]', '[indexpilot_faq]<!-- wp:svl/locker /-->',
                        '[td_block_raw_css content="Ym9keXt9"]', '[<b>su_note</b>]', '[Tier 1] [unknown',
                        '[Tier 1 role="vip"]', '[Tier 1]]', '[1 Cost. Tier', '[No Access]', '[Elemental id="1"]',
                        '<li>[Hearthstone] [private]</li>', '<li>[OtherGame]</li>'):
            with self.subTest(content=content):
                self.assertEqual(self.article_actions(content, self.article_plugins()), ['', {'postId': 17, 'allowed': False}])

    def test_article_actions_fail_closed_if_shortcode_ownership_changes(self):
        for name, content in (('table', '[table]А[/table]'), ('row', '[table]А[row]Б[/table]'),
                              ('indexpilot_faq', '[indexpilot_faq]'), ('Hearthstone', '<li>[Hearthstone] Игра</li>'),
                              ('Tier', '[Tier ?]'), ('2', '[2 Cost]'), ('No', '[No Minion Type]'), ('Elemental', '[Elemental]')):
            with self.subTest(tag=name):
                setup = self.article_plugins() + f"add_shortcode('{name}', fn() => 'private');"
                self.assertEqual(self.article_actions(content, setup), ['', {'postId': 17, 'allowed': False}])

    def test_faq_requires_visible_plain_questions_and_answers_for_this_post(self):
        for setup in ("unset($comment_meta[17]);", "$comment_meta[17]['_indexpilot_faq'][0]['question']='[private]';",
                      "$comment_meta[17]['_indexpilot_faq'][0]['answer']='[vip_locker';",
                      "$comment_meta[17]['_indexpilot_faq'][]=['question'=>'Вопрос','answer'=>'<!-- wp:svl/locker /-->'];",
                      "$post->post_status='private';", "$post->post_password='protected';"):
            with self.subTest(setup=setup):
                self.assertEqual(self.article_actions('[indexpilot_faq]', self.article_plugins() + setup),
                                 ['', {'postId': 17, 'allowed': False}])

    def test_article_actions_reject_unreviewed_or_nested_gates_without_leaking_metadata(self):
        for content in ('[1][vip_locker]Закрыто[/vip_locker]', '[hs_bg_game id="ba83a873"][panelVIP]Закрыто[/panelVIP]',
                        '<!-- wp:svl/locker {"content":"Закрыто"} /-->', '[hs_bg_game id="ba83a873"]<!-- wp:svl/locker /-->',
                        '[1]<div class="svl-locker">Закрыто</div>',
                        '[hs_deck_link image_id="31"][private]Закрыто[/private][/hs_deck_link]',
                        '[su_note][hs_bg_strategy id="a"][members_access role="vip"]Текст[/members_access][/su_note]',
                        '[su_note title="[vip_locker]"]Скрыто[/su_note]', '[1 [unknown]]', '[закрыто для гостей]',
                        '[42]', '[unknown attr="value"]', '[hs_bg_game_private]', '[hs_deck_link]Текст[/unknown]',
                        'Открытый текст [не закрыто', '[1] [vip_locker', '[[private]]'):
            with self.subTest(content=content):
                self.assertEqual(self.article_actions(content), ['', {'postId': 17, 'allowed': False}])

    def test_public_embed_does_not_override_post_visibility_or_disabled_discussion(self):
        content = '[hs_bg_game id="ba83a873"]'
        for setup in ("$post->post_status='private';", "$post->post_status='draft';",
                      "$post->post_password='protected';", "$post->post_type='attachment';"):
            with self.subTest(setup=setup):
                self.assertEqual(self.article_actions(content, setup), ['', {'postId': 17, 'allowed': False}])
        shell, favorite = self.article_actions(content, "$comment_meta[17]['_hs_reader_comments_disabled']='1';")
        self.assertTrue(favorite['allowed'])
        self.assertIn('Сохранить статью', shell)
        self.assertNotIn('href="#reader-comments"', shell)

    def test_editorial_disable_flag_overrides_the_default_for_one_article(self):
        result = self.evaluate("$comment_meta[17]['_hs_reader_comments_disabled']='1'; echo json_encode(array(hs_reader_comment_article(17), hs_reader_comment_article(18))); ")
        self.assertEqual(result, [{'postId': 17, 'allowed': False}, {'postId': 18, 'allowed': True, 'title': 'Вторая статья', 'path': '/test-article/'}])

    def test_editorial_control_only_saves_an_authorized_explicit_choice(self):
        code = '''
function wp_is_post_autosave($post_id) { return false; }
function wp_is_post_revision($post_id) { return false; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return $value; }
function wp_verify_nonce($nonce, $action) { return 'valid' === $nonce; }
function current_user_can($capability, $post_id) { global $can_edit; return $can_edit; }
function update_post_meta($post_id, $key, $value) { global $comment_meta; $comment_meta[$post_id][$key]=$value; }
function delete_post_meta($post_id, $key) { global $comment_meta; unset($comment_meta[$post_id][$key]); }
$can_edit=true;
$_POST=array('hs_reader_comments_editorial_nonce'=>'valid','hs_reader_comments_disabled'=>'1');
HS_Reader_Comments_Editorial_Control::save_meta_box(17, $post);
$disabled=HS_Reader_Comments_Editorial_Control::is_disabled(17);
$_POST=array('hs_reader_comments_editorial_nonce'=>'valid');
HS_Reader_Comments_Editorial_Control::save_meta_box(17, $post);
$enabled=!HS_Reader_Comments_Editorial_Control::is_disabled(17);
$_POST=array('hs_reader_comments_editorial_nonce'=>'valid','hs_reader_comments_disabled'=>'1'); $can_edit=false;
HS_Reader_Comments_Editorial_Control::save_meta_box(17, $post);
echo json_encode(array($disabled, $enabled, HS_Reader_Comments_Editorial_Control::is_disabled(17)));
'''
        self.assertEqual(self.evaluate(code), [True, True, False])

    def test_editorial_control_uses_the_publish_box_in_the_classic_editor(self):
        code = '''
class Screen { function is_block_editor() { return false; } }
function get_current_screen() { return new Screen(); }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { global $actions; $actions[$hook][] = $callback; }
function add_meta_box($id, $title, $callback, $screen, $context, $priority) { global $meta_boxes; $meta_boxes[$id] = $title; }
function wp_nonce_field($action, $name) { global $nonces; $nonces[] = array($action, $name); echo '<input type="hidden" name="' . $name . '">'; }
function checked($checked, $current = true, $display = true) { $result = $checked === $current ? 'checked="checked"' : ''; if ($display) { echo $result; } return $result; }
function esc_attr($value) { return $value; }
function esc_html__($value, $domain = '') { return $value; }
$actions = array(); $meta_boxes = array(); $nonces = array();
HS_Reader_Comments_Editorial_Control::boot();
foreach ($actions['add_meta_boxes_post'] as $callback) { call_user_func($callback); }
ob_start();
foreach ($actions['post_submitbox_misc_actions'] as $callback) { call_user_func($callback, $post); }
$html = ob_get_clean();
echo json_encode(array($meta_boxes, $nonces, $html));
'''
        meta_boxes, nonces, html = self.evaluate(code)
        self.assertEqual([], meta_boxes)
        self.assertEqual([['hs_reader_comments_editorial_control:17', 'hs_reader_comments_editorial_nonce']], nonces)
        self.assertIn('class="misc-pub-section hs-reader-comments-editorial-control"', html)
        self.assertIn('name="hs_reader_comments_disabled"', html)

    def test_editorial_control_keeps_a_gutenberg_meta_box_fallback(self):
        code = '''
class Screen { function is_block_editor() { return true; } }
function get_current_screen() { return new Screen(); }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { global $actions; $actions[$hook][] = $callback; }
function add_meta_box($id, $title, $callback, $screen, $context, $priority) { global $meta_boxes; $meta_boxes[$id] = $title; }
$actions = array(); $meta_boxes = array();
HS_Reader_Comments_Editorial_Control::boot();
foreach ($actions['add_meta_boxes_post'] as $callback) { call_user_func($callback); }
echo json_encode($meta_boxes);
'''
        self.assertEqual(
            {"hs-reader-comments-editorial-control": "HearthPulse: комментарии"},
            self.evaluate(code),
        )

    def test_signed_batch_is_strict_no_cache_and_does_not_leak_rejected_article(self):
        code = '''$request = new WP_REST_Request();
$time = (string) time();
$request->headers['x-reader-time'] = $time;
$request->headers['x-reader-signature'] = hash_hmac('sha256', "POST\\n/manacost-reader/v1/threads\\n" . $time . "\\n" . $request->body, HS_MANACOST_READER_EDITORIAL_KEY);
echo json_encode(array(hs_reader_editorial_permission($request), hs_reader_editorial_threads($request)));'''
        permitted, response = self.evaluate(code)
        self.assertTrue(permitted)
        self.assertEqual(response['data']['site'], 'test.hs-manacost.ru')
        self.assertEqual(response['headers']['Cache-Control'], 'private, no-store')
        self.assertEqual(response['data']['threads'][1], {'postId': 18, 'allowed': True, 'title': 'Вторая статья', 'path': '/test-article/'})

    def test_production_editorial_response_is_bound_to_the_exact_live_site(self):
        code = '''$request = new WP_REST_Request();
$time = (string) time();
$request->headers['x-reader-time'] = $time;
$request->headers['x-reader-signature'] = hash_hmac('sha256', "POST\\n/manacost-reader/v1/threads\\n" . $time . "\\n" . $request->body, HS_MANACOST_READER_EDITORIAL_KEY);
echo json_encode(array(hs_reader_editorial_permission($request), hs_reader_editorial_threads($request)));'''
        permitted, response = self.evaluate(code, environment='production', origin='https://hs-manacost.ru', production_gate=True)
        self.assertTrue(permitted)
        self.assertEqual(response['data']['site'], 'hs-manacost.ru')
        self.assertEqual(response['data']['threads'][0]['path'], '/test-article/')

    def test_site_authors_are_set_by_user_managers_and_answer_only_the_signed_route(self):
        code = r'''
$meta = array(5 => array('hs_reader_author_number' => 12), 6 => array('hs_reader_author_number' => 7), 8 => array('hs_reader_author_number' => 12));
$writers = array(5, 8); $manager = true; $checked = array();
class WP_User { public function __construct(public $ID) {} }
function get_users($query) { global $meta; return array_map(fn($id) => new WP_User($id), array_keys($meta)); }
function get_user_meta($id, $key, $single) { global $meta; return $meta[$id][$key] ?? ''; }
function update_user_meta($id, $key, $value) { global $meta; $meta[$id][$key] = $value; }
function delete_user_meta($id, $key) { global $meta; unset($meta[$id]); }
function user_can($user, $right) { global $writers; return 'edit_posts' === $right && in_array($user->ID, $writers, true); }
function current_user_can($right) { global $manager; return $manager; }
function check_admin_referer($action) { global $checked; $checked[] = $action; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim($value); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
class Errors extends WP_Error { public $list = array(); public function __construct() {} function add($key, $text) { $this->list[] = $key; } }
require SITE_AUTHORS;
$request = new WP_REST_Request(); $request->body = '{"authors":true}';
$out = array('list' => hs_reader_editorial_threads($request)->data);
$request->body = '{"authors":true,"ids":[17]}';
$out['mixed'] = is_wp_error(hs_reader_editorial_threads($request));
$request->body = '{"authors":true}';
$out['favorites'] = is_wp_error(hs_reader_editorial_favorites($request));
$out['read'] = array_map('hs_reader_author_number', array('', ' 12 ', 'ID 12', 'id12', '/account/id12/', 'https://hs-manacost.ru/account/id12/', '0', '012', '12 13', 'https://evil.test/account/id12/', '-1', '12345678901'));
$save = function ($value) { global $meta; $_POST = array('hs_reader_author_number' => $value); hs_reader_author_save(9); $errors = new Errors(); hs_reader_author_errors($errors); return array($meta[9]['hs_reader_author_number'] ?? null, count($errors->list)); };
$out['saved'] = array($save('ID 31'), $save('мой профиль'), $save(''));
$manager = false; $out['stranger'] = $save('44');
ob_start(); hs_reader_author_field(new WP_User(5)); $out['hidden'] = ob_get_clean();
$manager = true; ob_start(); hs_reader_author_field(new WP_User(5)); $out['field'] = ob_get_clean();
$out['checked'] = array_unique($checked);
echo json_encode($out);'''.replace('SITE_AUTHORS', json.dumps(str(ADAPTER.with_name('site-authors.php'))))
        out = self.evaluate(code)
        # A reader who may no longer write loses the mark; one profile named twice counts once.
        self.assertEqual(out['list'], {'site': 'test.hs-manacost.ru', 'authors': [12]})
        self.assertTrue(out['mixed'])
        self.assertTrue(out['favorites'])
        self.assertEqual(out['read'], [0, 12, 12, 12, 12, 12, None, None, None, None, None, None])
        self.assertEqual(out['saved'], [[31, 0], [31, 1], [None, 0]])
        self.assertEqual(out['stranger'], [None, 0])
        self.assertEqual(out['hidden'], '')
        self.assertIn('value="12"', out['field'])
        self.assertEqual(out['checked'], ['update-user_9'])

    def test_favorites_use_the_same_signed_editorial_boundary(self):
        code = '''class FavoriteRequest extends WP_REST_Request { function get_route() { return '/manacost-reader/v1/favorites'; } }
$request = new FavoriteRequest();
$time = (string) time();
$request->headers['x-reader-time'] = $time;
$request->headers['x-reader-signature'] = hash_hmac('sha256', "POST\\n/manacost-reader/v1/favorites\\n" . $time . "\\n" . $request->body, HS_MANACOST_READER_EDITORIAL_KEY);
echo json_encode(array(hs_reader_editorial_permission($request), hs_reader_editorial_favorites($request)));'''
        permitted, response = self.evaluate(code)
        self.assertTrue(permitted)
        self.assertEqual(response['data']['threads'][0], {'postId': 17, 'allowed': True, 'title': 'Тестовая статья', 'path': '/test-article/'})
        self.assertEqual(response['data']['threads'][1], {'postId': 18, 'allowed': True, 'title': 'Вторая статья', 'path': '/test-article/'})

    def test_false_or_malformed_permalink_is_an_indistinguishable_denial(self):
        for value in ('false', 'null', '17', "'https://evil.test/hidden/'", "'not a URL'"):
            self.assertEqual(self.evaluate('$permalink=' + value + '; echo json_encode(hs_reader_comment_article(17));'), {'postId': 17, 'allowed': False})
        for body in ('{}', '{"ids":[17,17]}', '{"ids":["17"]}', '{"ids":[17],"paid":true}', '{"ids":[]}'):
            result = self.evaluate('$r = new WP_REST_Request(); $r->body=' + json.dumps(body) + '; echo json_encode(hs_reader_editorial_threads($r));')
            self.assertEqual(result['data']['status'], 400)

    def test_discussion_and_favorites_emit_only_canonical_article_paths(self):
        examples = json.loads((ROOT / 'services/reader/test/article-paths.json').read_text())
        allowed = examples['allowed'] + ['/' + 'a' * 1999]
        paths = allowed + examples['denied'] + ['/' + 'a' * 2000]
        result = self.evaluate('$paths = json_decode(' + json.dumps(json.dumps(paths)) + ');' + '''
$result = array();
foreach ($paths as $index => $path) {
    $id = 100 + $index;
    $posts[$id] = clone $post;
    $posts[$id]->ID = $id;
    $permalink = home_url() . $path;
    $result[] = array(hs_reader_comment_article($id), hs_reader_favorite_article($id));
}
echo json_encode($result);''')
        for index, path in enumerate(paths):
            with self.subTest(path=path[:80]):
                expected = {'postId': 100 + index, 'allowed': path in allowed}
                if path in allowed:
                    expected.update(path=path, title='Тестовая статья')
                self.assertEqual(result[index], [expected, expected])

    def test_missing_bad_expired_and_browser_signatures_are_denied(self):
        for headers in ({}, {'x-reader-signature': 'bad'}, {'x-reader-time': '1', 'x-reader-signature': 'a' * 64}, {'origin': 'https://test.hs-manacost.ru'}):
            result = self.evaluate('$r = new WP_REST_Request(); $r->headers = json_decode(' + json.dumps(json.dumps(headers)) + ', true); echo json_encode(hs_reader_editorial_permission($r));')
            self.assertEqual(result['data']['status'], 403)

    def test_loader_limits_template_and_assets_and_never_loads_private_editor_for_public_profile(self):
        loader = json.dumps(str(ROOT / 'wordpress/mu-plugins/hs-manacost-reader.php'))
        community = json.dumps(str(ROOT / 'wordpress/mu-plugins/hs-manacost-reader/comments-loader.php'))
        setup = '''
function add_action(...$args) {} function add_filter(...$args) {}
function get_page_by_path($path) { $page = new WP_Post(); $page->ID=22; $page->post_content='[hs_manacost_reader_account]'; return $page; }
function has_shortcode(...$args) { return true; }
function is_page($id) { global $account; return $account; }
function is_singular($type) { global $account; return !$account; }
function get_the_ID() { global $article_id; return $article_id; }
function content_url($path) { return '/wp-content/' . $path; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return strip_tags($value); }
function wp_enqueue_style($name, ...$args) { global $assets; $assets[]=$name; }
function wp_enqueue_script($name, ...$args) { global $assets, $scripts; if (empty($scripts[$name])) { $scripts[$name]=true; $assets[]=$name; } }
$account=false; $article_id=17; $assets=array(); $scripts=array();
''' + 'require ' + loader + '; require ' + community + ';'
        code = setup + '''
$pilot=hs_reader_comments_template('/native.php'); hs_reader_comments_assets(); $pilot_assets=$assets;
$article_id=18; $assets=array(); $scripts=array(); $second=hs_reader_comments_template('/native.php'); hs_reader_comments_assets(); $second_assets=$assets;
$account=true; $_GET['reader']='123e4567-e89b-42d3-a456-426614174000'; $assets=array(); $scripts=array();
hs_manacost_reader_assets(); hs_reader_comments_assets();
$public_assets=$assets; $_GET['reader']=array('malformed');
echo json_encode(array($pilot, $pilot_assets, $second, $second_assets, $public_assets, hs_reader_public_profile_request(), hs_reader_public_profile_id()));
'''
        pilot, assets, second, second_assets, public_assets, requested, invalid_id = self.evaluate(code)
        self.assertTrue(pilot.endswith('/reader-comments-page.php'))
        self.assertEqual(assets, ['hs-manacost-reader-ui', 'hs-manacost-reader-comments', 'hs-manacost-reader-reactions', 'hs-manacost-reader-favorite', 'hs-manacost-reader-bootstrap', 'hs-manacost-reader-favorite', 'hs-manacost-reader-reactions', 'hs-manacost-reader-community-ui', 'hs-manacost-reader-image-fit', 'hs-manacost-reader-comments'])
        self.assertTrue(second.endswith('/reader-comments-page.php'))
        self.assertEqual(second_assets, ['hs-manacost-reader-ui', 'hs-manacost-reader-comments', 'hs-manacost-reader-reactions', 'hs-manacost-reader-favorite', 'hs-manacost-reader-bootstrap', 'hs-manacost-reader-favorite', 'hs-manacost-reader-reactions', 'hs-manacost-reader-community-ui', 'hs-manacost-reader-image-fit', 'hs-manacost-reader-comments'])
        self.assertEqual(public_assets, ['hs-manacost-reader-ui', 'hs-manacost-reader-profile', 'hs-manacost-reader-profile-look', 'hs-manacost-reader-public-profile'])
        self.assertTrue(requested)
        self.assertEqual(invalid_id, '')
