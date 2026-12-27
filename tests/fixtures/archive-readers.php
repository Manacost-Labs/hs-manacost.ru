<?php
/** Loaded by seo-recovery.php with the normal SEO hooks registered. */
if ('old-pages' === $argv[1]) {
	function wp_safe_redirect($url, $status) { $GLOBALS['redirect'] = [$url,$status]; return false; }
	function get_post($id) { return get_queried_object()->ID === $id ? get_queried_object() : null; }
	$post->post_type = 'page';
	$visit = static function ($path, $method = 'GET', $query = []) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI'] = $path;
		$_GET = $query;
		$GLOBALS['redirect'] = null;
		foreach ($GLOBALS['actions']['template_redirect'] as $callback) {
			if ($callback[0] === HS_Manacost_SEO_Archives::class) $callback();
		}
		return $GLOBALS['redirect'];
	};
	$indexable = static function ($id, $type = 'page') {
		$rules = ['index','follow'];
		$context = (object) ['object_id'=>$id,'type'=>'post','subtype'=>$type];
		foreach ($GLOBALS['robot_filters'] as $callback) $rules = $callback($rules, $context);
		return !in_array('noindex', $rules, true);
	};
	foreach ([7091=>['spisok-vsex-kart','library/wild'],5493=>['o-nas/kollektiv-sajta','jobs'],29854=>['reklama','reklama-na-sajte'],9956=>['dopolneniya-hearthstone','expansions']] as $id=>[$slug,$target]) {
		$type = $post->post_type = 7091 === $id ? 'post' : 'page';
		$queried = $post->ID = $id;
		$post->post_name = $slug;
		$path = "/$slug/";
		foreach (['https://hs-manacost.ru','https://hs-manacost.com'] as $site) {
			check([home_url("/$target/"),301] === $visit($path), "Direct replacement for $path on $site");
			check([home_url("/$target/"),301] === $visit(rtrim($path,'/'),'HEAD'), 'HEAD without trailing slash');
			check(null === $visit($path . 'other/') && null === $visit("/$target/"), 'No redirects on adjacent paths or loops');
		}
		check(!$indexable($id, $type), 'Exclude only redirected URLs from the sitemap');
		$post->post_type = 'page' === $type ? 'post' : 'page';
		check(null === $visit($path) && $indexable($id, $type), 'Preserve an entry converted to another post type');
		$post->post_type = $type;
		$post->post_password = 'protected';
		check(null === $visit($path) && $indexable($id, $type), 'Preserve a protected entry');
		$post->post_password = '';
		check(null === $visit($path,'POST') && null === $visit($path,'GET',['custom'=>1]), 'Preserve nonstandard requests');
		foreach (['preview','feed','ajax','json'] as $guard) {
			$GLOBALS[$guard] = true;
			check(null === $visit($path), "Preserve $guard");
			unset($GLOBALS[$guard]);
		}
		$post->post_name = 'new-location';
		check(null === $visit($path) && $indexable($id, $type), 'Do not claim a moved page');
		$queried = $post->ID = 123;
		check(null === $visit($path) && $indexable(123), 'Do not claim a reused slug');
	}
	foreach ([4867=>'o-nas/nashi-kontakty',37476=>'contacts',5497=>'o-nas/soc-set',5888=>'o-nas/nashi-partnery',
		29855=>'youtube',29602=>'hscafe',29830=>'design',1301=>'strimy',1302=>'strimy/top-strimery-sng',
		12323=>'predstoyashhie-turniry',94689=>'rejting-top-kolod-hearthstone',293745=>'293745-2',1628=>'bazovye-kolody',
		1642=>'arxiv-kolod-ot-manakost-2013-2014',3646=>'pravila-turnira',3806=>'turnir-ok23',9536=>'cg',9868=>'naxx',
		7332=>'gora-1',18162=>'mhl',18313=>'mhl/ladder',24544=>'star-crusade-top-kolody',160973=>'legends-of-runeterra'] as $id=>$slug) {
		$queried = $post->ID = $id;
		$post->post_name = $slug;
		check(null === $visit("/$slug/") && $indexable($id), "Keep /$slug/ available");
	}
} elseif ('adventures' === $argv[1]) {
	$post->post_type = 'page';
	foreach ([9536=>['chernay-gora',5],9868=>['naxx',1]] as $id=>[$category,$count]) {
		$queried = $post->ID = $id;
		$body = '<h2 style="text-align: center;"><a href="http://hs-manacost.ru/category/adventure/' . $category . '/">Прохождение</a></h2>';
		$content = ['HS_Manacost_SEO_Archives','content'];
		$html = $content($body);
		check(!str_contains($html, '/category/adventure/') && $count === substr_count($html, '<a '), 'Link directly to each available walkthrough');
		check($html === $content($html), 'Idempotent repair');
		$preview = true;
		check($body === $content($body), 'Keep the editing preview');
		unset($preview);
		check('Полный текст' === $content('Полный текст'), 'Preserve a new editorial version');
	}
} else {
	define('MINUTE_IN_SECONDS', 60);
	$dir = __DIR__ . '/../../wordpress/mu-plugins/hs-card-library/';
	function content_url($path) { return 'https://example.test/wp-content/' . ltrim($path,'/'); }
	foreach (['renders','art','render','data','render-list'] as $module) require $dir . $module . '.php';
	function wp_upload_dir() { return ['error'=>'no uploads']; }
	class HS_Card_Library_Snapshot {
		public static array $rows = [];
		public static function class_cards($class, $standard) { return $standard ? [] : self::$rows[$class] ?? []; }
	}
	$queried = $post->ID = 39357;
	$post->post_name = 'vse-karty-vecherinki-v-karazhane-45-kart';
	$render = static function ($page) {
		ob_start();
		$level = ob_get_level();
		HS_Manacost_SEO_Archives::prepare();
		echo $page;
		if (ob_get_level() > $level) ob_end_flush();
		return ob_get_clean();
	};
	$render('');
	$groups = [
		'39403,39375,39395' => ['WARLOCK',['KAR_025', 'KAR_205', 'KAR_089']],
		'39391,39386,39384' => ['MAGE',['KAR_009', 'KAR_076', 'KAR_092']],
		'39399,39392,39378' => ['DRUID',['KAR_300', 'KAR_065', 'KAR_075']],
		'39393,39402,39394' => ['PALADIN',['KAR_057', 'KAR_010', 'KAR_077']],
		'39397,39389,39383' => ['WARRIOR',['KAR_028', 'KAR_026', 'KAR_091']],
		'39404,39373,39370' => ['SHAMAN',['KAR_021', 'KAR_063', 'KAR_073']],
		'39407,39369,39366' => ['ROGUE',['KAR_069', 'KAR_070', 'KAR_094']],
		'39396,39377,39380' => ['PRIEST',['KAR_204', 'KAR_035', 'KAR_013']],
		'39405,39368,39398' => ['HUNTER',['KAR_004', 'KAR_005', 'KAR_006']],
		'39406,39401,39400,39390,39381,39382,39385,39387,39388,39379,39376,39374,39372,39363,39364,39365,39367,39371' => ['NEUTRAL',['KAR_030a', 'KAR_033', 'KAR_036', 'KAR_061', 'KAR_702', 'KAR_712', 'KAR_711', 'KAR_029', 'KAR_044', 'KAR_041', 'KAR_011', 'KAR_037', 'KAR_710', 'KAR_062', 'KAR_095', 'KAR_096', 'KAR_097', 'KAR_114']],
	];
	$gallery = static function ($ids, $previous = false, $tag = 'gallery', $type = 'slide') {
		$callback = $GLOBALS['registered']['pre_do_shortcode_tag'] ?? static fn($value)=>$value;
		return $callback($previous, $tag, ['ids'=>$ids,'td_select_gallery_slide'=>$type]);
	};
	foreach ($groups as $ids=>[$class,$cards]) {
		$rows = [['set'=>'OTHER','name'=>'Пропустить']];
		foreach ($cards as $card) {
			$rows[] = ['id'=>$card,'name'=>'Карта <' . $card . '>','set'=>'KARA','class'=>$class,
				'img'=>"https://api.kolodahearthstone.com/uploads/constructed-related/$card.png"];
		}
		HS_Card_Library_Snapshot::$rows[$class] = $rows;
		$html = (string) $gallery($ids);
		foreach ($cards as $card) {
			check(str_contains($html, 'alt="Карта &lt;' . $card . '&gt;"'), "Missing $class card $card");
			check(str_contains($html, '<span>Карта &lt;' . $card . '&gt;</span>'), "No readable name for unavailable $card");
			$path = in_array($card, ['KAR_095','KAR_702'], true) ? "/$card.png" : "/$card/normal.webp";
			check(preg_match('~href="https://[^"]+' . preg_quote($path,'~') . '~', $html), "Open the constructed version of $card");
		}
		check(!str_contains($html, 'Пропустить') && count($cards) === substr_count($html, '<img '), 'No other sets');
	}
	check(false === $gallery('1,2,3') && false === $gallery($ids,false,'other') && false === $gallery($ids,false,'gallery','grid'), 'Ignore new galleries and other tags');
	check('hidden' === $gallery($ids,'hidden'), 'Respect earlier shortcode filters');
	$content = ['HS_Manacost_SEO_Archives','content'];
	$article = '<a href="/category/adventure/karazan/">Обзоры</a><a id="10"></a><h5><a id="10"></a>Нейтральные</h5>'
		. $html . '<a href="#100">Наверх</a>';
	$restored = $content($article);
	check(str_contains($restored, '/tag/vecherinka-v-karazhane/') && str_contains($restored, 'id="100"')
		&& substr_count($restored, 'id="10"') === 1 && $restored === $content($restored), 'Reviews, class and top links work after repeated filters');
	// The original two five-cell tables point to icons which mostly return 404.
	$grid = '';
	foreach ([[10,2,3,4,5],[1,6,7,8,9]] as $line) {
		$grid .= '<div class="hs-table-scroll"><table><tbody><tr>';
		foreach ($line as $i) {
			$grid .= '<td><a href="#' . $i . '" rel="nofollow"><img src="lost-' . $i . '.png"></a></td>';
		}
		$grid .= '</tr></tbody></table></div>';
	}
	$labels = [1=>'Чернокнижник', 'Маг', 'Друид', 'Паладин', 'Воин', 'Шаман', 'Разбойник', 'Жрец', 'Охотник', 'Нейтральные'];
	$sections = '';
	foreach ($labels as $i=>$label) {
		$anchor = '<a id="' . $i . '"></a>';
		$sections .= ($i === 1 ? '<h5>' . $anchor : '<p>' . $anchor . '<img class="wp-image-10782" src="old.png"></p><h5>')
			. '<span>' . mb_strtoupper($label) . '</span></h5>' . $html;
	}
	$indexed = $content($grid . '<p>Обзоры от редакции</p>' . $sections . '<a href="#100">Наверх</a>');
	foreach ($labels as $i=>$label) {
		check(preg_match('~<a [^>]*href="#' . $i . '"[^>]*>(?:<img [^>]+>)?' . $label . '</a>~u', $indexed), "Link remains readable without artwork for $label");
		check(substr_count($indexed, 'id="' . $i . '"') === 1 && preg_match('~<h2 [^>]*id="' . $i . '"[^>]*>' . $label . '</h2>~u', $indexed), "Stable target at the heading for $label");
	}
	check(str_contains($indexed,'/classes/druid.webp') && str_contains($indexed,'/neutral.webp') && !str_contains($indexed,'lost-'), 'Use the library crests including neutral');
	check(!str_contains($indexed,'old.png') && str_contains($content($grid . str_replace('wp-image-10782','wp-image-99000',$sections)),'old.png'), 'Replace original class badges only, leaving new editorial images alone');
	check(str_contains($indexed,'Обзоры от редакции') && str_contains($indexed,'id="100"') && $indexed===$content($indexed), 'Preserve the copy and return link across repeated filters');
	$modified = str_replace('<img src="lost-3.png">', 'Новый текст', $grid);
	check(str_contains($content($modified . $sections), $modified), 'Do not replace an edited navigation table');
	$small = '<header class="td-post-title"><!-- title --><h3 class="entry-title td-module-title"><a>Каражан</a></h3></header>';
	$full = '<header class="td-post-title"><h1 class="entry-title">Каражан</h1></header>';
	$body = '<div class="td-post-content tagdiv-type">' . $content('<h1>Классы</h1>' . $article) . '</div>';
	$compact = $render($small . $body);
	check(str_contains($compact, '<h1 class="entry-title td-module-title"><a>Каражан</a></h1>')
		&& substr_count($compact, '<h1') === 1 && str_contains($compact, '<h2>Классы</h2>'), 'Use the fallback theme title above card sections');
	check($full . $body === $render($full . $body), 'Do not change the full theme heading');
	$preview = true;
	check($small . $body === $render($small . $body), 'Preserve the preview template');
	unset($preview);
	foreach (['preview','feed','json','ajax','other'] as $guard) {
		$GLOBALS[$guard] = true;
		check(false === $gallery($ids), 'Preserve ' . $guard);
		unset($GLOBALS[$guard]);
	}
	$post->post_password = 'protected';
	check(false === $gallery($ids), 'Preserve protected galleries');
	$post->post_password = '';
	$queried = $post->ID = 39358;
	check(false === $gallery($ids), 'Do not replace reused galleries on other articles');
	$queried = $post->ID = 39357;
	HS_Card_Library_Snapshot::$rows = [];
	check(str_contains((string) $gallery($ids), '/library/wild/?set=kara'), 'Give readers a working set link if the snapshot is incomplete');
}
