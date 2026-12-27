<?php
/** Public page guards and markup. Every case gets a fresh request. */
function plugin_dir_url($file) { return 'https://example.test/wp-content/mu-plugins/' . basename(dirname($file)) . '/'; }
ob_start();
require __DIR__ . '/seo-audit.php';
ob_end_clean();
require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-ad-slots/places.php';
class WP_Post {
	public $post_content = '', $post_parent = 0, $ID = 123, $post_status = 'publish', $post_password = '', $post_name = '', $post_title = 'Пример', $post_type = 'post';
}
$post = new WP_Post();
function get_queried_object() { return $GLOBALS['post']; }
function get_queried_object_id() { return $GLOBALS['queried'] ?? 123; }
function get_the_ID() { return $GLOBALS['other'] ?? get_queried_object_id(); }
function is_main_query() { return true; }
function in_the_loop() { return true; }
function is_page($slug) { return get_queried_object()->post_name === $slug; }
function is_singular($type = '') { return $type === get_queried_object()->post_type; }
function doing_filter($filter) { return false; }
function is_admin() { return false; }
function is_preview() { return !empty($GLOBALS['preview']); }
function is_customize_preview() { return false; }
function is_feed() { return !empty($GLOBALS['feed']); }
function wp_doing_ajax() { return !empty($GLOBALS['ajax']); }
function wp_is_json_request() { return !empty($GLOBALS['json']); }
function post_password_required() { return false; }
function get_query_var($name, $default = '') { return $GLOBALS['qvars'][$name] ?? $default; }
function add_filter(...$args) {
	if ('indexpilot_robots' === $args[0]) $GLOBALS['robot_filters'][] = $args[1];
	$GLOBALS['registered'][$args[0]] = $args[1];
}
function add_action(...$args) { $GLOBALS['actions'][$args[0]][] = $args[1]; }
function has_filter($tag) { return !empty($GLOBALS['values'][$tag]); }
function has_action($tag) { return false; }
function nocache_headers() { $GLOBALS['no_cache'] = true; }
function sanitize_key($v) { return strtolower($v); }
function wp_unslash($s) { return $s; }
function esc_url($s) { return htmlspecialchars($s); }
function esc_attr($s) { return htmlspecialchars($s); }
function esc_html($s) { return htmlspecialchars($s); }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function wp_date($format, $time) { return gmdate($format, $time); }
function apply_filters($name, $value) { return $GLOBALS['values'][$name] ?? $value; }
function get_posts($args) {
	if ('pagination' === $GLOBALS['argv'][1]) {
		check('ids' === $args['fields'] && $args['numberposts'] === 1 && !$args['suppress_filters'] && 'publish' === $args['post_status'], 'filtered ID lookup');
		return $args['offset'] < $GLOBALS['listed'] ? [42] : [];
	}
	check(count($args['post__in']) <= 5 && $args['post_status'] === 'publish', 'bounded published query');
	return $GLOBALS['decks'];
}
function wp_html_split($s) { return preg_split('~(<[^>]+>)~', $s, -1, PREG_SPLIT_DELIM_CAPTURE); }
function get_the_title($p) { return $p->post_title; }
function get_permalink($p) { return home_url($p->post_name ? '/' . $p->post_name . '/' : '/deck/' . $p->ID . '/'); }
function get_post_meta($id, $key) { return $GLOBALS['metadata'][$key] ?? ''; }
function get_the_terms($p, $tax) { return [(object) ['slug' => 'deck_mode' === $tax ? 'standart' : 'tempo-' . $p->ID]]; }

if (in_array($argv[1], ['old-pages','adventures','karazhan'], true)) {
	require __DIR__ . '/archive-readers.php';
} elseif ('modes' === $argv[1]) {
	function is_tax($type) { return 'deck_archetype' === $type; }
	foreach (['Graph', 'VideoData', 'IdFactory', 'GraphBuilder'] as $file) {
		require __DIR__ . '/../../wordpress/plugins/indexpilot/src/Schema/' . $file . '.php';
	}
	require __DIR__ . '/../../wordpress/plugins/indexpilot/src/Game/DeckSchema.php';
	$base = home_url('/deck-archetype/pig-warlock/');
	$_SERVER['REQUEST_URI'] = '/deck-archetype/pig-warlock/';
	$crumbs = [['name'=>'Главная', 'url'=>home_url('/')], ['name'=>'Кабан Чернокнижник', 'url'=>$base]];
	$context = (object) ['type'=>'term','subtype'=>'deck_archetype','object_id'=>123];
	$schema = HS_Manacost_SEO_Decks_Schema::class;
	foreach (['standart', 'volnyj', ''] as $mode) {
		$_GET['hs_mode'] = 'untrusted';
		$url = $values['indexpilot_canonical'] = $base . ($mode ? '?hs_mode=' . $mode : '');
		$graph = (new IndexPilot\Schema\GraphBuilder())->build([
			'site' => ['url' => home_url('/')],
			'page' => ['type' => 'CollectionPage', 'url' => $schema::filter_indexpilot_own_url($base, $context)],
			'breadcrumbs' => $schema::filter_indexpilot_breadcrumbs($crumbs, $context),
		]);
		IndexPilot\Game\DeckSchema::add_deck_list($graph, $url, [
			['name' => 'Mixed list', 'url' => home_url('/deck/hidden/')],
		]);
		$visible = $mode ? [['name' => 'Deck for ' . $mode, 'url' => home_url('/deck/' . $mode . '/')]] : [];
		$values['hs_decks_archetype_schema_items'] = $visible;
		$schema::filter_class_schema_graph($graph, $context);
		$list = $graph->node($url . '#decks');
		check(($list['numberOfItems'] ?? 0) === count($visible)
			&& array_column($list['itemListElement'] ?? [], 'url') === array_column($visible, 'url') && !$graph->dangling(),
			'The graph must list only the visible archive items even when this format is empty');
		$page = $graph->first('CollectionPage');
		$trail = $graph->first('BreadcrumbList');
		check($url === $page['url'] && $url . '#webpage' === $page['@id'], 'The deck mode is part of the archive URL');
		check(count($trail['itemListElement']) === 3 && $url === $trail['itemListElement'][2]['item'] && home_url('/') === $trail['itemListElement'][0]['item'] && home_url('/hearthstone-top-decks/') === $trail['itemListElement'][1]['item'] && $page['breadcrumb']['@id'] === $trail['@id'], 'Breadcrumb links to the same mode');
	}
	$values['indexpilot_canonical'] = home_url('/different/');
	$context->object_id = 124;
	check($base === $schema::filter_indexpilot_own_url($base, $context), 'Keep other terms in the same request intact');
	$context->object_id = 123;
	$context->subtype = 'category';
	check($base === $schema::filter_indexpilot_own_url($base, $context) && $crumbs === $schema::filter_indexpilot_breadcrumbs($crumbs, $context), 'Unrelated canonicals do not change the object URL');
} elseif ('forms' === $argv[1]) {
	$theme = '<div class="td-page-header">' . "\n" . '<h1 class="entry-title td-page-title"><span>Название</span></h1></div>';
	$render = static function ($html) {
		ob_start();
		$level = ob_get_level();
		HS_Manacost_SEO_Article::prepare();
		echo $html;
		if (ob_get_level() > $level) ob_end_flush();
		return ob_get_clean();
	};
	$post->post_type = 'page';
	$post->post_modified_gmt = $post->post_date_gmt = '2026-01-01 10:00:00';
	foreach (['jobs', 'feedback'] as $slug) {
		$post->post_name = $slug;
		$body = '<div class="td-page-content tagdiv-type"><div id="mc-' . $slug . '" data-view="list"><header><h1>Форма</h1></header></div></div>';
		check($render($theme . $body) === $body, 'Keep the visible H1 of the ' . $slug . ' form');
		$missing = str_replace(['<h1>', '</h1>'], ['<h2>', '</h2>'], $body);
		check($render($theme . $missing) === $theme . $missing, 'Retain the theme fallback');
		$GLOBALS['preview'] = true;
		check($render($theme . $body) === $theme . $body, 'Preview is unchanged');
		unset($GLOBALS['preview']);
		$post->post_name = 'other';
		check($render($theme . $body) === $theme . $body, 'Leave unrelated pages intact');
	}
} elseif ('library' === $argv[1]) {
	function get_post($id) { return $GLOBALS['library'][$id] ?? null; }
	function url_to_postid($url) { return home_url('/biblioteka-kart/') === $url ? $GLOBALS['owner'] : 0; }
	$owner = 295404;
	foreach ([295404 => 'page', 298279 => 'post'] as $id => $type) {
		$library[$id] = new WP_Post();
		$library[$id]->ID = $id;
		$library[$id]->post_type = $type;
		$library[$id]->post_name = 'biblioteka-kart';
	}
	$context = static fn($id, $type) => (object) ['type'=>'post','object_id'=>$id,'subtype'=>$type];
	$rules = ['index','nofollow','max-image-preview:large'];
	$filter = static function ($rules, $context) {
		foreach ($GLOBALS['robot_filters'] as $callback) $rules = $callback($rules, $context);
		return $rules;
	};
	$visible = static fn() => array_keys(array_filter($library, static fn($p) =>
		!in_array('noindex', $filter($rules, $context($p->ID, $p->post_type)), true)));
	check([295404] === $visible(), 'the card library belongs only in the page sitemap');
	$demo = $library[299979] = new WP_Post();
	$demo->ID = 299979;
	$demo->post_type = 'page';
	$demo->post_name = 'svezhie-novosti';
	$demo->post_content = '<!DOCTYPE html><html>Hearthstone News в статичной вёрстке</html>';
	$news = $context(299979, 'page');
	$closed = $filter($rules, $news);
	check(in_array('noindex', $closed, true) && !in_array('index', $closed, true) && in_array('nofollow', $closed, true), 'close only the static news mockup');
	check($closed === $filter($closed, $news), 'no duplicate noindex');
	$demo->post_name = 'other';
	check($rules === $filter($rules, $news), 'leave a moved page alone');
	$demo->post_name = 'svezhie-novosti';
	$demo->post_content = '<p>Новости редакции</p>';
	check($rules === $filter($rules, $news), 'reopen a real editorial replacement');
	$duplicate = $context(298279, 'post');
	$hidden = $filter($rules, $duplicate);
	check(!in_array('index', $hidden, true) && in_array('nofollow', $hidden, true) && in_array('max-image-preview:large', $hidden, true), 'preserve other directives');
	check($hidden === $filter($hidden, $duplicate), 'idempotent');
	foreach ([$context(298279,'page'), $context(123,'post'), null] as $unrelated) {
		check($rules === $filter($rules, $unrelated), 'only the shadowed post');
	}
	$owner = 298279;
	check($rules === $filter($rules, $duplicate), 'respect a routing change');
	$owner = 295404;
	$library[295404]->post_status = 'draft';
	check($rules === $filter($rules, $duplicate), 'page no longer public');
	$library[295404]->post_status = 'publish';
	$library[298279]->post_name = 'moved';
	check($rules === $filter($rules, $duplicate), 'post now has its own address');
} elseif ('pagination' === $argv[1]) {
	function is_page_template($name) { return 'page-pagebuilder-latest.php' === $name; }
	function is_user_logged_in() { return false; }
	function get_option($key) { return 'posts_per_page' === $key ? '15' : false; }
	function wp_count_posts() { return (object)['publish'=>$GLOBALS['published']]; }
	function status_header($status) { $GLOBALS['status']=$status; }
	function remove_action($hook,$name) { $GLOBALS['removed'][]=$name; }
	$post->post_type='page';
	foreach ([['mhl/ladder',18313,'10',832],['predstoyashhie-turniry',12323,null,555]] as [$slug,$id,$limit,$last]) {
		$post->ID=$id;
		$post->post_name=basename($slug);
		$metadata=['td_homepage_loop'=>$limit ? ['limit'=>$limit] : ''];
		$listed=$published=8318;
		foreach ([1,2,$last-1,$last,$last+1,9999] as $n) {
			$registered=[]; $status=null;
			$wp_query=new class { public $missing=false; public function set_404() { $this->missing=true; } };
			$_SERVER['REQUEST_METHOD']='GET';
			$_SERVER['REQUEST_URI']="/$slug/page/$n/";
			$qvars=['paged'=>$n];
			HS_Manacost_SEO_Pagination::resolve();
			check($wp_query->missing === ($n>$last) && $status === ($n>$last ? 404 : null), 'pagination range '.$n);
			foreach (['indexpilot_canonical','get_canonical_url'] as $name) {
				if ($n>1 && $n<=$last) {
					check(isset($registered[$name]) && $registered[$name]('old',$post) === home_url($_SERVER['REQUEST_URI']), 'independent paged URL');
				} else {
					check(!isset($registered[$name]), 'no canonical override for first/empty page');
				}
			}
		}
		$listed=($last-1)*(int)($limit ?: 15);
		$qvars=['paged'=>$last];
		$_SERVER['REQUEST_URI']="/$slug/page/$last/";
		foreach ([$listed+1,0] as $published) {
			$status=null;
			$registered=[];
			HS_Manacost_SEO_Pagination::resolve();
			check(404 === $status && !$registered, 'link-only and empty loops cannot create a last page');
		}
		$metadata['td_homepage_loop']=['offset'=>20];
		$status=null;
		HS_Manacost_SEO_Pagination::resolve();
		check(null === $status, 'leave filtered loops alone');
		$metadata=[];
		$_SERVER['REQUEST_URI']='/different/page/9999/';
		HS_Manacost_SEO_Pagination::resolve();
		check(null === $status, 'leave unrelated paths alone');
	}
} elseif ('attachments' === $argv[1]) {
	function is_attachment() { return 'attachment' === get_queried_object()->post_type; }
	function get_option($key) { return false; }
	function get_post($id) { return $GLOBALS['targets'][$id] ?? null; }
	function wp_safe_redirect($url, $status) { $GLOBALS['redirect'] = [$url,$status]; return false; }
	function status_header($code) { $GLOBALS['status'] = $code; }
	function remove_action($hook,$name) { $GLOBALS['removed'][] = $name; }
	$wp_query = new class { public $missing = false; public function set_404() { $this->missing = true; } };
	$targets = [];
	$post->post_type = 'attachment';
	$post->post_status = 'inherit';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$handler = ['HS_Manacost_SEO_Attachments', 'resolve'];
	check(is_callable($handler), 'missing attachment resolver');
	$cases = [
		['top-decks',22933,0,77308],
		['hearthstone-meta',122469,0,77308],
		['random-v-hearthstone/random-hearthstone-2',42506,42484,42484],
		['boss-novogo-dopolneniya-chernaya-gora/1-boss-hs-manacost',4975,4973,4973],
		['luchshie-kolody-s-mexa-ktunom/ktun-chernoknizhnik',91494,91490,91490],
		['kolody-volnogo-rezhima-ijul/wild',36488,36470,36470],
		['kolody-tretego-dnya-rastaxanovyx-igrishh/odd-paladin-hs-replay',102231,102207,102207],
		['podborka-volniy-proekt-bumnogo-dnya/zhrec-na-predsmertnyx-xripax',92978,92969,92969],
		['podborka-interesnyh-kolod-kik/jogg-saron-mag-ot-valash',77104,77101,77101],
		['meta-ot-tempostorm-standard/tempo-meta-2',34223,34217,34217],
		['obzor-izmenenij-kucha/1-619',33415,33235,33235],
		['top-kolody-volnogo-1/volnyyreg1',50309,50268,50268],
	];
	foreach ($cases as [$path,$id,$parent,$target]) {
		$p = new WP_Post();
		$p->ID = $target;
		$p->post_type = $parent ? 'post' : 'page';
		$p->post_name = $parent ? dirname($path) : 'hearthstone-top-decks';
		$targets[$target] = $p;
		$_SERVER['REQUEST_URI'] = '/' . $path . '/';
		$post->ID = $id;
		$post->post_parent = $parent;
		$post->post_name = basename($path);
		$redirect = null;
		$handler();
		check($redirect === [home_url('/'.$targets[$target]->post_name.'/'),301], 'direct target '.$path);
		if ('hearthstone-meta' === $path) {
			$redirect = null;
			$_SERVER['REQUEST_URI'] = '/hearthstone-meta?utm_source=test';
			$handler();
			check($redirect === [home_url('/hearthstone-top-decks/'),301], 'slashless meta path');
			$_SERVER['REQUEST_URI'] = '/hearthstone-meta/';
		}
		$redirect = null;
		$targets[$target]->post_password = 'protected';
		$handler();
		$targets[$target]->post_password = '';
		$_SERVER['REQUEST_URI'] .= 'subpage/';
		$handler();
		$_SERVER['REQUEST_URI'] = '/' . $path . '/';
		$post->ID++;
		$handler();
		check(null === $redirect, 'do not redirect protected, nested or replaced pages');
	}
	foreach (['0-1'=>24871,'10-fan-kolod-hearthstone'=>24935] as $slug=>$id) {
		$wp_query->missing=false;
		$post->ID=$id;
		$post->post_parent=0;
		$post->post_name=$slug;
		$_SERVER['REQUEST_URI']='/'.$slug.'/';
		$handler();
		check($wp_query->missing && 404 === $status && in_array('redirect_canonical',$removed,true) && !$redirect, 'orphan must not lead to S3');
	}
	foreach ([
		['/tavern-brawl/', 23467, 0, '/category/pot/'],
		['/meta-bg/', 21629, 0, '/battleground/strategies/'],
		['/priest/', 1334, 0, '/hearthstone-top-decks/zhrec/'],
		['/top-kolody/top-kolody-maga/secret-mag/', 60675, 1833, '/hearthstone-top-decks/mag/'],
	] as [$att_path, $att_id, $att_parent, $att_target]) {
		$post->ID = $att_id;
		$post->post_parent = $att_parent;
		$post->post_name = basename($att_path);
		$_SERVER['REQUEST_URI'] = $att_path;
		$redirect = null;
		$handler();
		check($redirect === [home_url($att_target), 301], 'verified orphan/legacy attachment target ' . $att_path);
	}
} elseif ('feed' === $argv[1]) {
	function wp_get_environment_type() { return 'local'; }
	class HS_Archetypes_Data {
		const CLASSES = ['mage'=>'Маг'];
		public static function extra($format, $slug) { return ['decks'=>[['wr'=>55.5, 'games'=>333, 'url'=>'/deck/mage/']]]; }
		public static function leaders($format = 'standard') {
			$row = ['url'=>home_url('/archetypes/mage/'), 'class'=>'mage', 'name'=>'Маг <тест>', 'wr'=>54.2, 'games'=>1478, 'slug'=>'mage'];
			return ['top'=>[$row], 'by_class'=>['mage'=>$row]];
		}
	}
	$post->post_name = 'hearthstone-top-decks';
	$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/';
	$render = static function ($filters, $atts = []) {
		ob_start();
		HS_Manacost_SEO_Decks_Routes::render_class_header($filters, $atts);
		return ob_get_clean();
	};
	foreach (['ajax', 'preview', 'feed', 'json', 'other'] as $guard) {
		$GLOBALS[$guard] = true;
		check('' === $render([]), 'feed guard ' . $guard);
		unset($GLOBALS[$guard]);
	}
	check('' === $render([], ['class' => 'mag']), 'embedded class');
	HS_Manacost_SEO_Feed::header();
	check(!defined('DONOTCACHEPAGE') && empty($no_cache), 'normal feed cache policy');
	$values['hs_decks_current_patch'] = '0.1';
	$values['hs_decks_editorial_picks'] = [['deck_id' => 123, 'why' => 'Тест', 'format' => 'standart', 'patch' => '0.1', 'reviewed_at' => time() - 60, 'expires_at' => time() + 90, 'author' => 'Автор']];
	HS_Manacost_SEO_Feed::header();
	check(!defined('DONOTCACHEPAGE') && empty($no_cache), 'feed stays cacheable after picks removal');
	check(!class_exists('HS_Manacost_SEO_Ladder'), 'ladder picks pilot class removed');
	check(['home', 'hs-decks-feed'] === ($GLOBALS['registered']['body_class'])(['home']), 'the main feed marks its body for the banner spacing');
	class HS_Meta_Page {
		public static bool $off = false;
		public static function disabled() { return self::$off; }
		public const PATHS = ['standard' => '/meta/', 'wild' => '/meta/wild/'];
	}
	$html = $render(['page' => 1, 'updated' => 1796480000]);
	check(str_contains($html, 'href="' . home_url('/meta/') . '">Мета по рангам</a>'), 'Direct link from the catalog to the live meta table');
	check(str_contains($html, 'Топ колоды Hearthstone</h1>'), 'main H1 missing');
	check(!str_contains($html, 'hs-decks-picks') && !str_contains($html, 'Лучшие колоды текущего патча'), 'picks card is not rendered on the deck feed');
	check(str_ends_with($html, '</section>') && !str_contains($html, 'hs-decks-leaders') && !str_contains($html, 'hs-decks-feed-heading'), 'no insert above search');
	ob_start();
	HS_Manacost_SEO_Decks_Routes::render_class_nav(['page'=>1], []);
	HS_Manacost_SEO_Feed::finish(['page'=>1]);
	$method = ob_get_clean();
	$expectedHeadings = htmlspecialchars(json_encode(HS_Manacost_SEO_Decks_Routes::class_headings(), JSON_UNESCAPED_UNICODE));
	check($method === '<div class="hs-decks-class-header hs-decks-head" data-class-headings="' . $expectedHeadings . '"></div>', 'finish emits only the AJAX banner hook with class headings and without SEO prose or bottom class nav');
	check(!str_contains($method, 'hs-decks-class-nav') && !str_contains($method, 'Топ колоды по классам') && !str_contains($method, 'hs-decks-leaders') && !str_contains($method, 'hs-decks-method') && !str_contains($method, 'Как читать статистику') && !str_contains($method, '#hs-patches'), 'no bottom class nav, SEO prose or leaders block below deck feed');
	$art = 'https://example.test/wp-content/mu-plugins/hs-manacost-category-archive/art/ragnaros-';
	check(str_starts_with($html, '<section class="hs-decks-top td-container-wrap"><div class="hs-decks-head__banner"><picture><source media="(max-width: 480px)" srcset="' . $art . '700.webp"><img class="hs-decks-head__art" src="' . $art . '700.webp"'), 'use compact banner art even on a narrow high-density screen');
	check(str_contains($html, $art . '1400.webp 1400w"') && str_contains($html, 'fetchpriority="high"') && str_contains($html, '</picture><div class="td-container hs-decks-head__in"><div class="hs-decks-head__text">'), 'keep full-width high-priority banner and text on wide screens');
	$top = '<section class="hs-decks-top td-container-wrap"><h1>T</h1></section>';
	$page = '<div class="td-header-wrap">H</div><aside class="site-partnership" data-interval="4000"><div class="site-partnership__inner"></div></aside><div class="td-main-content-wrap td-container-wrap"><p>x</p>' . $top . '<div class="hs-decks-class-header hs-decks-head"></div></div>';
	check(HS_Manacost_SEO_Feed::lift($page) === '<div class="td-header-wrap">H</div>' . $top . '<aside class="site-partnership" data-interval="4000"><div class="site-partnership__inner"></div></aside><div class="td-main-content-wrap td-container-wrap"><p>x</p><div class="hs-decks-class-header hs-decks-head"></div></div>', 'the banner goes above the partner ad');
	$bare = '<div class="td-header-wrap">H</div><div class="td-main-content-wrap td-container-wrap"><p>x</p>' . $top . '</div>';
	check(HS_Manacost_SEO_Feed::lift($bare) === '<div class="td-header-wrap">H</div>' . $top . '<div class="td-main-content-wrap td-container-wrap"><p>x</p></div>', 'without the ad, the banner goes above the content');
	$untitled = '<section class="hs-decks-top td-container-wrap"><div class="hs-decks-head__text"><nav class="hs-decks-head__crumbs">C</nav><p>D</p></div></section>';
	$theme = '<div class="td-header-wrap">H</div><div class="td-main-content-wrap td-container-wrap"><div class="td-page-header">' . "\n\t" . '<h1 class="entry-title td-page-title">' . "\n\t" . '<span>Топ колоды Hearthstone</span>' . "\n" . '</h1>' . "\n" . '</div><div class="td-page-content">' . $untitled . '</div></div>';
	check(HS_Manacost_SEO_Feed::lift($theme) === '<div class="td-header-wrap">H</div><section class="hs-decks-top td-container-wrap"><div class="hs-decks-head__text"><nav class="hs-decks-head__crumbs">C</nav><h1 class="hs-decks-class-heading">' . "\n\t" . '<span>Топ колоды Hearthstone</span>' . "\n" . '</h1><p>D</p></div></section><div class="td-main-content-wrap td-container-wrap"><div class="td-page-content"></div></div>', 'the theme page title moves into the lifted banner');
	$late = '<div>' . $top . '</div><aside class="site-partnership"></aside>';
	check(HS_Manacost_SEO_Feed::lift($late) === $late && HS_Manacost_SEO_Feed::lift('<p>no banner</p>') === '<p>no banner</p>', 'nothing moves down or without a banner');
	check(str_contains($html, 'aria-label="Вы здесь"><a href=') && str_contains($html, '<span aria-current="page">Колоды</span></nav><h1'), 'breadcrumbs before the title');
	check(str_contains($html, '<ul class="hs-decks-context hs-decks-head__stats"><li>Все режимы</li><li>Последняя колода <b><time data-feed-updated="1796480000"'), 'counters in the banner');
	check('' === $render([]), 'duplicate main header');
	$logo = '<h1 class="td-logo"><a href="/">Манакост</a></h1><h1>Название</h1>';
	check(HS_Manacost_SEO_Feed::logo($logo) === '<div class="td-logo"><a href="/">Манакост</a></div><h1>Название</h1>', 'logo only');
	foreach (HS_Manacost_SEO_Audit::CLASSES as $slug => $info) {
		$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/' . $slug . '/';
		$html = $render(['class' => $slug, 'page' => 1, 'updated' => 1796480000]);
		check(str_contains($html, 'hs-decks-top') && str_contains($html, 'hs-decks-head__art') && strpos($html, '<h1') < strpos($html, '</section>'), 'Shared banner for ' . $slug);
		check(str_contains($html, 'href="' . home_url('/meta/') . '"') && str_contains($html, 'Последняя колода') && str_contains($html, gmdate('c', 1796480000)), 'Class date and meta link ' . $slug);
		check(substr_count($html, '<h1') === 1 && str_contains($html, $info[1]) && str_contains($html, 'Все классы'), $slug);
	}
	$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/mag/';
	$wild = $render(['class' => 'mag', 'mode' => 'volnyj', 'page' => 2, 'updated' => 1796480000]);
	check(!str_contains($wild, 'Последняя колода') && str_contains($wild, 'href="' . home_url('/meta/wild/') . '"'), 'Wild meta and no misleading latest date on page two');
	check(str_contains($wild, '<a class="hs-decks-context" href="' . home_url('/meta/wild/') . '"'), 'Changing class filters hides a link that belongs to the initial format');
	foreach (['druid' => 'arena', 'mag' => 'tavern'] as $class => $mode) {
		$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/' . $class . '/';
		$unsupported = $render(['class' => $class, 'mode' => $mode]);
		check(str_contains($unsupported, 'Все классы') && !str_contains($unsupported, '/meta/'), 'Do not offer a constructed meta in ' . $mode);
	}
	HS_Meta_Page::$off = true;
	$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/zhrec/';
	check(!str_contains($render(['class' => 'zhrec']), '/meta/'), 'Skip disabled meta section');
	$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/mag/?hs_class=';
	$reset = $render(['class' => '']);
	ob_start();
	HS_Manacost_SEO_Feed::finish(['class' => '']);
	$reset .= ob_get_clean();
	check(substr_count($reset, 'hs-decks-class-header') === 1 && str_contains($reset, 'hs-decks-top'), 'Class reset retains AJAX hook');
	check(!str_contains($reset, 'hs-decks-leaders') && !str_contains($reset, 'hs-decks-method'), 'Class reset stays free of SEO blocks');
} elseif (in_array($argv[1], ['composer', 'composer-class', 'composer-title'], true)) {
	class td_global {
		public static function is_page_builder_content() { return true; }
	}
	function is_page_template($template) { return 'default' === $template && 'composer-title' !== $GLOBALS['argv'][1]; }
	$post->post_name = 'hearthstone-top-decks';
	$slug = 'composer' === $argv[1] ? '' : 'mag';
	$heading = $slug ? 'Топ колоды Мага Hearthstone' : 'Топ колоды Hearthstone';
	$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/' . ($slug ? $slug . '/' : '');
	// Both templates look up the title. Only the explicit title template prints it.
	$title = HS_Manacost_SEO_Feed::page_title('Лента', 123);
	ob_start();
	if ('composer-title' === $argv[1]) {
		echo '<h1>' . $title . '</h1>';
	}
	HS_Manacost_SEO_Decks_Routes::render_class_header(['class' => $slug], []);
	$html = ob_get_clean();
	check(substr_count($html, '<h1') === 1 && str_contains($html, $heading . '</h1>'), 'one Composer H1 for ' . $_SERVER['REQUEST_URI']);
} elseif ('deck-sections' === $argv[1]) {
	require __DIR__ . '/../../wordpress/mu-plugins/hs-archetypes/render-parts.php';
	require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/archive.php';
	function has_shortcode($text, $tag) { return str_contains($text, '[' . $tag); }
	function wp_enqueue_style($handle) { $GLOBALS['styles'][] = $handle; }
	$render = static function ($html) {
		ob_start();
		$level = ob_get_level();
		HS_Manacost_SEO_Feed::header();
		echo $html;
		if (ob_get_level() > $level) ob_end_flush();
		return ob_get_clean();
	};
	$post->post_title = 'Контроль & Маг';
	$ad = '<aside class="site-partnership">Ad</aside>';
	$lead = '<div class="td-main-content-wrap">';
	foreach (['page','hs_deck'] as $type) {
		$post->post_type = $type;
		$post->post_content = 'page' === $type ? '[hs_arena_decks]' : 'Deck';
		$post->post_name = 'page' === $type ? 'arena-decks' : 'mage-deck';
		$meta = '<div class="td-module-meta-info">Keep metadata</div>';
		$heading = 'page' === $type ? '<div class="td-page-header"><h1 class="entry-title td-page-title"><span>Контроль &amp; Маг</span></h1></div>'
			: '<header class="td-post-title"><h1 class="entry-title">Контроль &amp; Маг</h1>' . $meta . '</header>';
		$body = $ad . $lead . $heading . 'Content</div>';
		$ready = $render($body);
		check(substr_count($ready, '<h1') === 1 && str_contains($ready, 'hs-cat-head__art') && str_contains($ready, 'Контроль &amp; Маг</h1>'), 'A single illustrated section heading for ' . $type);
		check(substr_count($ready, $ad) === 1 && str_contains($ready, 'Content</div>') && ('page' === $type || str_contains($ready, $meta)), 'Preserve ad, body and deck metadata');
		check($render($ready) === $ready && $render($heading) === $heading, 'Never duplicate or discard a title when markup changes');
		$preview = true;
		check($render($body) === $body, 'Leave previews intact');
		unset($preview);
		$post->post_password = 'protected';
		check($render($body) === $body, 'Leave protected pages intact');
		$post->post_password = '';
	}
} elseif ('article-meta' === $argv[1]) {
	function get_the_date($format, $post) { return 'j F Y' === $format && $post->ID === 123 ? '23 декабря 2026' : 'Дек 23, 2026'; }
	$post->post_modified_gmt = $post->post_date_gmt = '2026-12-23 09:33:00';
	$preview = true;
	HS_Manacost_SEO_Article::prepare();
	check(!isset($registered['get_the_time']), 'Leave previews unchanged');
	unset($preview);
	HS_Manacost_SEO_Article::prepare();
	check(isset($registered['get_the_time']), 'Date filter on a published post');
	$date = $registered['get_the_time'];
	check('23 декабря 2026' === $date('Дек 23, 2026', 'M j, Y', $post), 'Russian article date');
	check(123456 === $date(123456, 'U', $post), 'Never reformat timestamps');
	$another = clone $post;
	$another->ID = 456;
	check('Дек 22, 2026' === $date('Дек 22, 2026', 'M j, Y', $another), 'Leave sidebar dates alone');
	$render = static function ($html) {
		ob_start();
		$depth = ob_get_level();
		HS_Manacost_SEO_Article::prepare();
		echo $html;
		while (ob_get_level() > $depth) ob_end_flush();
		return ob_get_clean();
	};
	$dk = '<p class="td-post-sub-title">одами этот контроль переживал всех, но не знал, чем закончить партию.</p>';
	$season = 'в новом 15-м сезоне Полей сражений «Искаженная таверна»';
	$description = '<meta name="description" content="Знакомьтесь с изменениями всех карт ' . $season . '"><p class="td-post-sub-title">Знакомьтесь с изменениями всех карт ' . $season . '</p>';
	$queried = $post->ID = 327522;
	$fixed = $render($dk . $description);
	check($fixed === str_replace('>одами', '>Годами', $dk) . $description && $render($fixed) === $fixed, 'Restore the initial letter once on the blood DK guide only');
	$queried = $post->ID = 322301;
	check($render($description) === str_replace('Искаженная таверна', 'Искаженная Империя', $description), 'Show the same season name in the subtitle and metadata');
	$preview = true;
	check($description === $render($description), 'Preserve unpublished subtitle edits');
	unset($preview);
	$body = '<p>Квест Жрец держится полагается на двух существ: <span class="hs-card-tooltip">Жлезенорожденную с передовой</span></p>';
	$fixed = str_replace(['держится полагается', 'Жлезенорожденную'], ['полагается', 'Железнорожденную'], $body);
	$article = [HS_Manacost_SEO_Archives::class, 'content'];
	check($body === $article($body), 'No replacements in other posts');
	$queried = $post->ID = 319755;
	check($fixed === $article($body) && $fixed === $article($fixed), 'Fix only the two typos, preserving card tooltip markup');
	$post->post_password = 'protected';
	check($body === $article($body), 'No copy edits inside protected posts');
	$post->post_password = '';
	$queried = $post->ID = 317560;
	$release = '<p>Выход дополнения состоится <span style="text-decoration: underline;"><strong>20 октября</strong><strong> в 20:00 (МСК)</strong></span>.</p>';
	check($article($release) === str_replace(['Выход дополнения состоится', '20 октября'], ['Дата выхода дополнения —', '20 октября 2026 года'], $release), 'Date the archived announcement without losing its time or emphasis');
	$edited = str_replace('20 октября', '21 октября', $release);
	check($edited === $article($edited), 'Leave revised dates alone');
} elseif ('newspaper' === $argv[1]) {
	$post->post_name = 'hearthstone-top-decks';
	$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/mag/';
	$_GET['hs_class'] = 'zhrec';
	check(HS_Manacost_SEO_Feed::page_title('Лента', 123) === 'Топ колоды Жреца Hearthstone', 'GET overrides clean class');
	$_GET['hs_class'] = '';
	check(HS_Manacost_SEO_Feed::page_title('Лента', 123) === 'Топ колоды Hearthstone', 'GET resets clean class');
	unset($_GET['hs_class']);
	check(HS_Manacost_SEO_Feed::page_title('Страница', 999) === 'Страница', 'other page title');
	check(HS_Manacost_SEO_Feed::page_title('Лента', 123) === 'Топ колоды Мага Hearthstone', 'theme title');
	ob_start();
	HS_Manacost_SEO_Decks_Routes::render_class_header(['class' => 'mag'], []);
	$html = ob_get_clean();
	check(!str_contains($html, '<h1') && str_contains($html, 'Все классы'), 'do not repeat theme heading');
} elseif ('archives' === $argv[1]) {
	$body = '<figure><p>Фото</p></figure><p>Введение</p><h1 id="one">Первая</h1><h2 id="two">Подраздел</h2>';
	$filter = ['HS_Manacost_SEO_Archives', 'content'];
	foreach (['5-absolyutno-novyh-silnyh-strategij-polej-srazhenij', 'luchshie-i-xudshie-geroi-polej-srazhenij', '10-strategij-iz-rannego-dostupa-15-go-sezona-polej-srazhenij'] as $i => $slug) {
		$post->post_name = $slug;
		$html = $filter($body);
		check(substr_count($html, 'hs-season-note') === 1 && $html === $filter($html), 'one notice per article');
		foreach (['games', 'heroes'] as $target) {
			check(substr_count($html, '/battleground/' . $target . '/') === 1, 'two direct links');
		}
		check(substr_count($html, '/battleground/strategies/') === ($i === 1 ? 0 : 1), 'Only the two build articles point to the tier list');
		check(substr_count($html, 'data-tool="strategies" href="' . home_url('/battleground/strategies/') . '"') === ($i === 1 ? 0 : 1), 'Both strategy links identify their analytics target');
		check(strpos($html, '<aside') < strpos($html, 'id="one"'), 'before the old rankings');
		$header = '<header class="td-post-title"><h3 class="entry-title td-module-title"><a>Пример</a></h3></header>';
		$page = HS_Manacost_SEO_Archives::title($header . $filter('<p>Введение</p>'));
		check(str_contains($page, '<h1 class="entry-title td-module-title"><a>Пример</a></h1>') && substr_count($page, 'Пример') === 1, 'promote existing title');
		if (0 === $i) {
			check(str_contains($html, '<h2 id="one">Первая</h2><h3 id="two">Подраздел</h3>'), 'preserve anchors');
			check(str_contains($html, 'Введение</p><aside'), 'after intro');
			check(str_contains($html, '14-му сезону') && str_contains($html, 'среднему месту'), 'distinguish historical builds from current stats');
		}
		if (1 === $i) {
			$post->ID = 135059;
			check($body === $filter($body), 'do not label the updated hero tier list as a March archive');
			$post->ID = 123;
			$plain = $filter('<p>Рейтинг</p>');
			$existing = '<h1>Заголовок</h1>' . $plain;
			check($existing === HS_Manacost_SEO_Archives::title($existing), 'keep template title');
			check(str_contains(HS_Manacost_SEO_Archives::title($plain), '<h1 class="entry-title">Пример</h1>'), 'title fallback');
		}
		$ad = '<aside class="hs-ad hs-ad--banner hs-ad--article_lead">Реклама</aside>';
		check(str_contains($filter('<p>Текст</p>' . $ad . '<table></table>'), '<p>Текст</p>' . $ad . '<aside'), 'keep ad next to the first paragraph');
		foreach (['ajax', 'preview', 'feed', 'json', 'other'] as $guard) {
			$GLOBALS[$guard] = true;
			check($body === $filter($body), 'archive guard ' . $guard);
			unset($GLOBALS[$guard]);
		}
	}
	foreach (['3-novyx-strategij-na-polyax-srazhenij-v-patche-34-6','elemental-cherez-pogloshhenie-char-absolyutno-novaya-strategiya-13-sezona-polej-srazhenij'] as $old) {
		$post->post_name = $old;
		$linked = $filter($body);
		check(substr_count($linked, '/battleground/strategies/') === 1 && !str_contains($linked, '14-му сезону'), 'correct context for earlier guides');
	}
	$post->post_name = 'other';
	check($body === $filter($body), 'unrelated article');
	$post->ID = 12336;
	check('<h2>Введение</h2>' === $filter('<h1>Введение</h1>'), 'keep one page title for the introduction');
	$post->ID = 79576;
	$legacy = '<h1 id="cards"><strong>135/135 карт</strong></h1><h1 style="text-align:center"><img src="witchwood.jpg"></h1><h1></h1><h2>Раздел</h2>';
	$fixed = '<h2 id="cards"><strong>135/135 карт</strong></h2><div style="text-align:center"><img src="witchwood.jpg"></div><div></div><h2>Раздел</h2>';
	check($fixed === $filter($legacy) && $fixed === $filter($fixed), 'retain links and images without extra headings or notices');
	foreach ([316460, 66834, 319201, 57069, 315284, 309802, 316437, 320424, 311009, 65692] as $id) {
		$post->ID = $id;
		check($fixed === $filter($legacy), 'Body sections below the main template heading on ' . $id);
	}
	$post->post_password = 'protected';
	check($legacy === $filter($legacy), 'keep protected content intact');
	$post->post_password = '';
	$GLOBALS['preview'] = true;
	check($legacy === $filter($legacy), 'keep preview intact');
}
echo "PASS\n";
