<?php
define('ABSPATH', '/');
function check($value, $message) { if (!$value) throw new RuntimeException($message); }
function add_action($name, $callable, $priority=10, $args=1) { $GLOBALS['hooks'][$name][$priority][]=$callable; }
function add_filter(...$args) { add_action(...$args); }
function has_shortcode($content, $name) { return str_contains($content, "[$name]"); }
function get_post($id) { return $id === 42 ? $GLOBALS['post'] : null; }
function get_post_datetime($post, $field, $source) {
    check($source === 'gmt', 'Use stored UTC instants');
    $date = $field === 'date' ? $post->published : $post->modified;
    return $date ? new DateTimeImmutable($date) : false;
}
class WP_Post {
    public $post_type='post', $post_status='publish', $post_password='', $ID=42;
    public $published='2015-02-04T20:57:58+03:00', $modified='2015-02-04T22:36:59+03:00';
    public $post_content='Teaser [panelVIP]Private[/panelVIP]';
}
class ArticleGraph {
    public $items=[];
    function add($node) { $this->items[$node['@id']]=$node; }
    function nodes() { return array_values($this->items); }
    function first($type) { return null; }
}
require dirname(__DIR__,2).'/wordpress/mu-plugins/hs-manacost-seo-audit.php';
function render_graph($type='post') {
    $graph=new ArticleGraph();
    foreach (['Article','WebPage','Person'] as $name) {
        $graph->add(['@type'=>$name,'@id'=>'https://hs-manacost.ru/example/#'.strtolower($name),'datePublished'=>'2015-02-04T21:57:58+03:00']);
    }
    $hooks=$GLOBALS['hooks']['indexpilot_schema_graph'];
    ksort($hooks);
    foreach ($hooks as $list) foreach ($list as $fn) $fn($graph,(object)['type'=>$type,'subtype'=>'post','object_id'=>42]);
    return $graph->nodes();
}
$post=new WP_Post();
[$article,$page,$person]=render_graph();
check(($article['isAccessibleForFree']??null)===false, 'Legacy panelVIP missing from schema');
check($article['hasPart']['cssSelector']==='.svl-wrapper' && $article['hasPart']['isAccessibleForFree']===false,'Select real locker');
check(!isset($page['hasPart']) && !isset($person['dateModified']),'Only article is paid');
check($article['datePublished']===$post->published && $page['dateModified']===$post->modified,'Use same dates as tagDiv');
$post->post_content='Teaser [vip_locker]Private[/vip_locker]';
$post->modified='2015-02-04T20:00:00+03:00';
$article=render_graph()[0];
check($article['dateModified']===$post->published && $article['isAccessibleForFree']===false,'Scheduled post and modern lock');
$meta='<meta itemprop="dateModified" content="'.$post->modified.'">';
$want='<meta itemprop="dateModified" content="'.$post->published.'">';
check(HS_Manacost_SEO_Article::repair_modified($meta.$meta,$post->modified,$post->published)===$want.$meta,'Only first matching Newspaper date');
$post->post_content='Free article';
check(!isset(render_graph()[0]['hasPart']),'Ordinary post');
$post->post_content='[panelVIP]Private[/panelVIP]';
$post->post_password='protected';
check(!isset(render_graph()[0]['hasPart']),'Password protected post');
$post->post_password='';
check(!isset(render_graph('term')[0]['hasPart']),'Archive with same numeric ID');

// News sitemap exclusion for paywalled / VIP posts.
$GLOBALS['categories'] = [];
function has_category($cat, $post = null) { return in_array($cat, $GLOBALS['categories'], true); }
$open = new WP_Post();
$open->post_content = 'Open guide text';
check(HS_Manacost_SEO_Article::include_in_news_sitemap(true, $open) === true, 'Open post allowed in news sitemap');
$panel = new WP_Post();
$panel->post_content = 'Teaser [panelVIP]Private[/panelVIP]';
check(HS_Manacost_SEO_Article::include_in_news_sitemap(true, $panel) === false, 'panelVIP excluded from news sitemap');
$locker = new WP_Post();
$locker->post_content = 'Teaser [vip_locker]Private[/vip_locker]';
check(HS_Manacost_SEO_Article::include_in_news_sitemap(true, $locker) === false, 'vip_locker excluded from news sitemap');
$GLOBALS['categories'] = ['vip'];
check(HS_Manacost_SEO_Article::include_in_news_sitemap(true, $open) === false, 'vip category excluded from news sitemap');
$GLOBALS['categories'] = [];
check(HS_Manacost_SEO_Article::include_in_news_sitemap(false, $open) === false, 'Existing exclusion preserved');
check(isset($GLOBALS['hooks']['feed_links_show_comments_feed']), 'Comments feed link filter registered');

// IndexPilot Paywall::has_locked check used directly by NewsProvider.
require dirname(__DIR__,2).'/wordpress/plugins/indexpilot/src/Schema/Paywall.php';
check(IndexPilot\Schema\Paywall::has_locked('Teaser [vip_locker]Private[/vip_locker]') === true, 'Paywall detects vip_locker');
check(IndexPilot\Schema\Paywall::has_locked('Open [quote_block]Quote[/quote_block]') === false, 'Paywall allows quote_block');
echo "PASS\n";
