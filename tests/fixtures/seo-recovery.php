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
function get_queried_object_id() { return 123; }
function get_the_ID() { return $GLOBALS['other'] ?? 123; }
function is_main_query() { return true; }
function in_the_loop() { return true; }
function is_page($slug) { return get_queried_object()->post_name === $slug; }
function is_singular($type = '') { return 'post' === $type; }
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
function add_action(...$args) {}
function has_filter($tag) { return !empty($GLOBALS['values'][$tag]); }
function has_action($tag) { return false; }
function nocache_headers() { $GLOBALS['no_cache'] = true; }
function sanitize_key($v) { return strtolower($v); }
function wp_unslash($s) { return $s; }
function esc_url($s) { return htmlspecialchars($s); }
function esc_attr($s) { return htmlspecialchars($s); }
function esc_html($s) { return htmlspecialchars($s); }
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

if ('library' === $argv[1]) {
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
	check(!defined('DONOTCACHEPAGE'), 'normal feed cache policy');
	$values['hs_decks_current_patch'] = '0.1';
	HS_Manacost_SEO_Feed::header();
	check(DONOTCACHEPAGE && !empty($no_cache), 'editorial source may expire independently of grid');
	check(['home', 'hs-decks-feed'] === ($GLOBALS['registered']['body_class'])(['home']), 'the main feed marks its body for the banner spacing');
	$html = $render(['page' => 1, 'updated' => 1796480000]);
	check(str_contains($html, 'Топ колоды Hearthstone</h1>'), 'main H1 missing');
	ob_start();
	HS_Manacost_SEO_Feed::finish(['page'=>1]);
	HS_Manacost_SEO_Feed::finish(['page'=>1]);
	$method = ob_get_clean();
	check(substr_count($method, '/archetypes/') === 1 && substr_count($method, '/category/meta-game/') === 1, 'one link to each meta resource');
	check(str_starts_with($html, '<section class="hs-decks-top td-container-wrap"><div class="hs-decks-head__banner"><img class="hs-decks-head__art" src="https://example.test/wp-content/mu-plugins/hs-manacost-category-archive/art/ragnaros-700.webp"') && str_contains($html, '<div class="td-container hs-decks-head__in"><div class="hs-decks-head__text">'), 'full-width banner with the decks category art');
	check(str_contains($html, '</section><div class="hs-decks-class-header hs-decks-head">'), 'the picks header stays in the content after the banner');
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
	check(str_contains($html, '<ul class="hs-decks-context hs-decks-head__stats"><li>Патч <b>0.1</b></li><li>Все режимы</li><li>Последняя колода <b><time data-feed-updated="1796480000"'), 'counters in the banner');
	check('' === $render([]), 'duplicate main header');
	$logo = '<h1 class="td-logo"><a href="/">Манакост</a></h1><h1>Название</h1>';
	check(HS_Manacost_SEO_Feed::logo($logo) === '<div class="td-logo"><a href="/">Манакост</a></div><h1>Название</h1>', 'logo only');
	foreach (HS_Manacost_SEO_Audit::CLASSES as $slug => $info) {
		$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/' . $slug . '/';
		$html = $render(['class' => $slug]);
		check(substr_count($html, '<h1') === 1 && str_contains($html, $info[1]) && str_contains($html, 'Все классы'), $slug);
	}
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
	$post->post_name = 'other';
	check($body === $filter($body), 'unrelated article');
	$post->ID = 12336;
	check('<h2>Введение</h2>' === $filter('<h1>Введение</h1>'), 'keep one page title for the introduction');
	$post->ID = 79576;
	$legacy = '<h1 id="cards"><strong>135/135 карт</strong></h1><h1 style="text-align:center"><img src="witchwood.jpg"></h1><h1></h1><h2>Раздел</h2>';
	$fixed = '<h2 id="cards"><strong>135/135 карт</strong></h2><div style="text-align:center"><img src="witchwood.jpg"></div><div></div><h2>Раздел</h2>';
	check($fixed === $filter($legacy) && $fixed === $filter($fixed), 'retain links and images without extra headings or notices');
	$post->post_password = 'protected';
	check($legacy === $filter($legacy), 'keep protected content intact');
	$post->post_password = '';
	$GLOBALS['preview'] = true;
	check($legacy === $filter($legacy), 'keep preview intact');
} else {
	$post->post_type = 'hs_deck';
	$post->post_title = 'Маг <тест>';
	$decks = [$post];
	$metadata = ['_deck_code' => 'code'];
	$now = time();
	$pick = ['deck_id' => 123, 'why' => 'Тест <script>', 'format' => 'standart', 'patch' => '37.2', 'reviewed_at' => $now - 60, 'expires_at' => $now + 90, 'author' => 'Автор'];
	$picks = static fn($row) => HS_Manacost_SEO_Feed::picks([$row], '37.2', $now);
	check(str_contains($picks($pick), '/deck/123/') && !str_contains($picks($pick), '<script>'), 'valid public deck, escaped text');
	$card = $picks($pick);
	check(str_starts_with($card, '<section class="hs-decks-picks"') && str_contains($card, '<h2 class="hs-decks-picks__title" id="hs-decks-picks-title">Лучшие колоды текущего патча</h2>') && str_contains($card, '<span class="hs-decks-picks__by">Автор · ') && 1 === substr_count($card, 'hs-decks-picks__by'), 'one shared signature in the card head');
	check(str_contains($card, '<li class="hs-decks-picks__item" data-expires="' . ($now + 90) . '">') && str_contains($card, '<a class="hs-decks-picks__name" data-pick-id="123" data-patch="37.2"') && str_contains($card, '<span class="hs-decks-picks__mode">Стандарт</span>') && str_contains($card, '<p class="hs-decks-picks__why">Тест &lt;script&gt;</p>') && str_contains($card, 'data-deck-code="code"'), 'pick: name, mode, reason, copy button; script hooks kept');
	$second = clone $post;
	$second->ID = 124;
	$decks = [$post, $second];
	$both = HS_Manacost_SEO_Feed::picks([$pick, ['deck_id' => 124, 'author' => 'Редакция'] + $pick], '37.2', $now);
	check(2 === substr_count($both, '<li class="hs-decks-picks__item"') && !str_contains($both, '</h2><span class="hs-decks-picks__by">') && str_contains($both, '<span class="hs-decks-picks__by">Автор · ') && str_contains($both, '<span class="hs-decks-picks__by">Редакция · '), 'different signatures go under each pick');
	$decks = [$post];
	foreach (['expires_at' => $now, 'reviewed_at' => $now + 1, 'patch' => '37.1', 'format' => 'volnyj', 'deck_id' => 0] as $key => $value) {
		check('' === $picks([$key => $value] + $pick), 'invalid pick ' . $key);
	}
	$signed = $pick + ['code_sha256' => hash('sha256','code')];
	check(str_contains($picks($signed), '/deck/123/'), 'exact reviewed code');
	$metadata['_deck_code'] = ['invalid'];
	check('' === $picks($signed), 'malformed metadata');
	$metadata['_deck_code'] = 'new code';
	check('' === $picks($signed), 'a changed deck needs another review');
	$metadata['_deck_code'] = 'code';
	$metadata['_hide_from_feed'] = '1';
	check('' === $picks($pick), 'hidden deck');
	unset($metadata['_hide_from_feed']);
	$hooked = HS_Manacost_SEO_Feed::picks([['why' => 'Быстрый старт: 14 карт за одну ману.'] + $pick], '37.2', $now);
	check(str_contains($hooked, '<p class="hs-decks-picks__why"><b class="hs-decks-picks__hook">Быстрый старт:</b> 14 карт за одну ману.</p>'), 'a short lead before the colon is set in bold');
	$pilot = 'HS_Manacost_SEO_Ladder';
	$review = 1797115200;
	$current = $pilot::reviewed('37.2.2', $review);
	check(count($current) === 3 && count(array_unique(array_column($current,'deck_id'))) === 3, 'three different lists');
	foreach ($current as $row) {
		check(1 === preg_match('/^[А-ЯЁ][а-яё ]{3,18}: \\S.{8,48}\\.$/u', $row['why']), 'one short pattern «Lead: fact.» for every pick: ' . $row['why']);
	}
	check([] === $pilot::reviewed('37.2.3', $review), 'stop after a patch');
	check([] === $pilot::reviewed('37.2.2', $review - 1), 'before review');
	check([] === $pilot::reviewed('37.2.2', $review + 3 * DAY_IN_SECONDS), 'stop after 72h');
	check('' === $pilot::patch('37.2.2', '37.2.1', $review, $review, $review), 'patch sources disagree');
	check('' === $pilot::patch('37.2.2', '37.2.2', $review - DAY_IN_SECONDS, $review, $review), 'stale source');
	check('37.2.2' === $pilot::patch('37.2.2', '37.2.2', $review - 60, $review - 120, $review), 'fresh sources');
	check('' === $pilot::patch('37.2.2', '37.2.2', $review, $review - DAY_IN_SECONDS, $review), 'failed sync cannot renew old games');

}
echo "PASS\n";
