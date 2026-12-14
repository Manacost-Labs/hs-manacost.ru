<?php
// IndexPilot emits the index and page XML at parse_request priority 1, including on cache hits.
define('ABSPATH', '/');
define('DAY_IN_SECONDS', 86400);
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function wp_unslash($value) { return $value; }
function wp_get_environment_type() { return $GLOBALS['env'] ?? 'production'; }
function home_url($path='') { return ($GLOBALS['site'] ?? 'https://hs-manacost.ru').$path; }
function get_option($key) { return $GLOBALS['public'] ?? '1'; }
function is_user_logged_in() { return !empty($GLOBALS['user']); }
function is_preview() { return false; }
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key,$value,$ttl) { $GLOBALS['cache'][$key]=$value; ++$GLOBALS['writes']; }
function get_post_modified_time($format,$gmt,$post) { return $post->modified; }
function get_post_time($format,$gmt,$post) { return $post->published; }
require __DIR__.'/../../wordpress/mu-plugins/hs-manacost-seo-audit/class-feed-sitemap.php';
$class = 'HS_Manacost_SEO_Feed_Sitemap';
$writes = 0;
$deck = '/hearthstone-top-decks/';
$news = '/lenta-sajta-hearthstone/';
$map = '/sitemap-pt-page-1.xml';
$old = '2024-01-10T10:00:00+00:00';
$first = '2025-01-11T12:00:00+00:00';
$last = '2025-01-12T12:00:00+00:00';
$entry = static fn($path) => "<url><loc>https://hs-manacost.ru$path</loc>\n\t<lastmod>$old</lastmod><image:image/></url>";
$xml = '<urlset>'.$entry($deck).$entry($news).$entry('/other/').'</urlset>';
$index = "<sitemapindex><sitemap><loc>https://hs-manacost.ru$map</loc><lastmod>$old</lastmod></sitemap></sitemapindex>";
$render = static function($path,$body) use($class) {
	$_SERVER['REQUEST_URI']=$path;
	ob_start();
	$level=ob_get_level();
	$class::start();
	echo $body;
	if(ob_get_level()>$level) ob_end_flush();
	return ob_get_clean();
};
check($xml===$render($map,$xml),'cold cache');
foreach ([$deck.'?hs_mode=wild',$deck.'mag/','/'] as $path) {
	$_SERVER['REQUEST_URI']=$path;
	$class::deck(strtotime($last));
}
$_SERVER['REQUEST_URI']=$deck;
$user=true;
$class::deck(strtotime($last));
$user=false;
$class::deck(time()+600);
check(0===$writes,'skip variants, users and future dates');
$class::deck(strtotime($first));
$class::deck(strtotime($first));
check(1===$writes,'unchanged requests do not rewrite cache');
$_SERVER['REQUEST_URI']=$news;
$class::news([(object)['post_password'=>'','modified'=>strtotime($last),'published'=>strtotime($first)],(object)['post_password'=>'x','modified'=>time(),'published'=>time()]]);
$expected = '<urlset>'.str_replace($old,$first,$entry($deck)).str_replace($old,$last,$entry($news)).$entry('/other/').'</urlset>';
check($expected===$render($map,$xml),'only feed dates change');
check($expected===$render($map,$expected),'idempotent');
check(str_replace($old,$last,$index)===$render('/sitemap.xml',$index),'parent reflects latest change');
$newer = str_replace($old,'2025-12-01T10:00:00+00:00',$xml);
check($newer===$render($map,$newer),'preserve newer editorial dates');
check($xml===$render('/sitemap-pt-post-1.xml',$xml),'other files');
$site='https://hs-manacost.com';
check($xml===$render($map,$xml),'mirror');
unset($site);
$env='staging';
check($xml===$render($map,$xml),'staging');
$env='production';
$public='0';
check($xml===$render($map,$xml),'private');
echo "PASS\n";
