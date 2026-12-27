<?php
// Site feed rules, SQL building and markup escaping; WordPress boundaries are stubbed.
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return preg_match( '#^(https?:)?/#', (string) $v ) ? htmlspecialchars( (string) $v, ENT_QUOTES ) : ''; }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_trim_words( $text, $num, $more ) { $w = preg_split( '/\s+/u', trim( $text ) ); return count( $w ) > $num ? implode( ' ', array_slice( $w, 0, $num ) ) . $more : implode( ' ', $w ); }
function add_filter( $hook, $callback ) { $GLOBALS['filters'][ $hook ] = $callback; }
function add_action( $hook, $callback ) { $GLOBALS['actions'][ $hook ][] = $callback; }
function do_action( $hook, ...$args ) {
	// Core unwraps a single object in the first array argument for PHP 4 compatibility.
	if ( is_array( $args[0] ?? null ) && count( $args[0] ) === 1 && is_object( $args[0][0] ?? null ) ) {
		$args[0] = $args[0][0];
	}
	do_action_ref_array( $hook, $args );
}
function do_action_ref_array( $hook, $args ) { foreach ( $GLOBALS['actions'][ $hook ] ?? array() as $callback ) { $callback( ...$args ); } }
function has_category( $slug, $post ) { return in_array( $slug, $post->slugs, true ); }
function is_page( $slug ) { return $GLOBALS['feed_page'] ?? false; }
function is_feed() { return false; }
function is_preview() { return false; }
function get_option( $key ) { return 'blog_public' === $key ? '1' : false; }
function wp_get_environment_type() { return 'production'; }
function is_user_logged_in() { return false; }
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][ $key ] = $value; }
function wp_unslash( $value ) { return $value; }
function plugin_dir_url( $file ) { return '/mu-plugins/' . basename( dirname( $file ) ) . '/'; }
function home_url( $path = '' ) { return ( $GLOBALS['home'] ?? 'https://example.test' ) . $path; }
function apply_filters( $hook, $value, ...$args ) {
	if ( 'hs_ad_slot_html' === $hook && 'lenta_tile' === $args[0] ) {
		$GLOBALS['tile_calls'] = ( $GLOBALS['tile_calls'] ?? 0 ) + 1;
	}
	return $GLOBALS['slot_html'][ $args[0] ?? '' ] ?? $value;
}
function wp_cache_get() { return false; }
function wp_cache_set() { return true; }
function wp_date( $format, $ts ) { return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( new DateTimeZone( 'Europe/Moscow' ) )->format( $format ); }
function get_the_title( $post ) { return $post->post_title; }
function get_permalink( $post ) { return 'https://example.test/p/' . $post->ID . '/'; }
function get_post_time( $f, $gmt, $post ) { return $post->ts; }
function get_post_modified_time( $f, $gmt, $post ) { return $GLOBALS['modified'][ $post->ID ] ?? $post->ts; }
function get_the_terms( $post, $tax ) { return array_map( static fn( $s ) => new WP_Term( $s ), $post->slugs ); }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function get_post_thumbnail_id( $post ) { return $post->ID; }
function wp_get_attachment_image( $id, $size, $icon, $attr ) { return '<img src="/i/' . (int) $id . '.jpg" loading="' . $attr['loading'] . '" alt="">'; }
function wp_get_attachment_image_url( $id, $size ) { return '/i/vip.jpg'; }
function get_terms( $args ) { if ( ! isset( $args['slug'] ) ) { return []; } $map = array( 'pot' => 5, 'meta-game' => 6, 'top-decks-article' => 7, 'novosti' => 8, 'bluepost' => 9, 'new-dopolnenie' => 10, 'vip' => 11 ); return array_values( array_intersect_key( $map, array_flip( $args['slug'] ) ) ); }
class WP_Term { public $slug; public $count = 1; public function __construct( $slug ) { $this->slug = $slug; } }
class WP_Post {
	public $post_password = ''; public $ID; public $post_title; public $post_content = ''; public $post_excerpt = ''; public $post_modified_gmt = '2026-11-30 10:00:00'; public $slugs; public $ts;
	public function __construct( $id, $title, $slugs, $ts, $content = '' ) { $this->ID = $id; $this->post_title = $title; $this->slugs = $slugs; $this->ts = $ts; $this->post_content = $content; }
}
function update_post_thumbnail_cache( $query ) {}
class WP_Query {
	private $vars;
	public $posts = array();
	public function __construct( $vars = array() ) {
		$this->vars = $vars;
		if ( isset( $vars['tax_query'] ) ) {
			$pool = array_filter( $GLOBALS['vip_pool'], static fn( $p ) => ! in_array( $p->ID, $vars['post__not_in'] ?? array(), true ) );
			$this->posts = array_slice( $pool, 0, $vars['posts_per_page'] );
		}
	}
	public function get( $key ) { return $this->vars[ $key ] ?? ''; }
}
class FakeDb {
	public $posts = 'wp_posts'; public $term_relationships = 'wp_tr';
	public function esc_like( $v ) { return addcslashes( $v, '_%\\' ); }
	public function prepare( $sql, ...$args ) { foreach ( $args as $a ) { $sql = preg_replace( '/%s/', "'" . addslashes( $a ) . "'", $sql, 1 ); } return $sql; }
}
$GLOBALS['wpdb'] = new FakeDb();

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-site-feed';
require dirname( $root ) . '/hs-archetypes/render-parts.php';
require dirname( $root ) . '/hs-manacost-category-archive/archive.php';
require dirname( $root ) . '/hs-manacost-category-archive/data.php';
require dirname( $root ) . '/hs-manacost-category-archive/view.php';
require $root . '/model.php';
require $root . '/query.php';
require $root . '/render.php';

// Request arguments only take allowlisted values.
$r = HS_Site_Feed_Model::parse_request( array( 'tip' => 'gaidy', 'klass' => 'mage', 'str' => '3' ) );
check( array( 'tip' => 'gaidy', 'klass' => 'mage', 'rubrika' => '', 'page' => 3 ) === $r, 'valid request' );
$r = HS_Site_Feed_Model::parse_request( array( 'tip' => '<script>', 'klass' => 'mage', 'str' => '0' ) );
check( array( 'tip' => '', 'klass' => '', 'rubrika' => '', 'page' => 1 ) === $r, 'unknown filter, class outside guides, zero page' );
$r = HS_Site_Feed_Model::parse_request( array( 'tip' => 'gaidy', 'klass' => 'mage', 'rubrika' => 'duels', 'str' => '2' ), array( 'duels', 'novosti' ) );
check( array( 'tip' => '', 'klass' => '', 'rubrika' => 'duels', 'page' => 2 ) === $r, 'category replaces tab and class' );
check( '' === HS_Site_Feed_Model::parse_request( array( 'rubrika' => 'nope' ), array( 'duels' ) )['rubrika'], 'unknown category ignored' );
check( '' === HS_Site_Feed_Model::parse_request( array( 'rubrika' => array( 'duels' ) ), array( 'duels' ) )['rubrika'], 'array category ignored' );
check( 9999 === HS_Site_Feed_Model::parse_request( array( 'str' => '9999' ) )['page'], 'large page kept for a 404' );
check( 1 === HS_Site_Feed_Model::parse_request( array( 'str' => '10000' ) )['page'], 'five digits ignored' );
check( 1 === HS_Site_Feed_Model::parse_request( array( 'str' => array( '2' ) ) )['page'], 'array page ignored' );
check( 1 === HS_Site_Feed_Model::parse_request( array( 'str' => '2abc' ) )['page'], 'non-numeric page ignored' );

// Classification follows the order brawl, meta, decks, news, guide.
check( 'meta' === HS_Site_Feed_Model::type( array( 'vip', 'gajdy-hearthstone' ), 'Мета замедляется. Vicious Syndicate #362' ), 'meta by title' );
check( 'meta' === HS_Site_Feed_Model::type( array( 'vip', 'arena-hearthstone' ), 'Артас возглавил мету. Мета-отчет по Арене #8' ), 'meta by title е' );
check( 'brawl' === HS_Site_Feed_Model::type( array( 'pot', 'meta-game' ), 'Потасовка недели' ), 'brawl first' );
check( 'Подборка колод' === HS_Site_Feed_Model::type_label( array( 'top-decks-article' ), 'Топ-10' ), 'decks label' );
check( 'Патч' === HS_Site_Feed_Model::type_label( array( 'novosti', 'polya-srazhenij' ), 'Обновление 37.2: 15-й сезон' ), 'patch label' );
check( 'Блюпост' === HS_Site_Feed_Model::type_label( array( 'bluepost', 'polya-srazhenij' ), 'Дизайн 15-го сезона' ), 'bluepost label' );
check( 'Новости' === HS_Site_Feed_Model::type_label( array( 'novosti' ), 'Таверна теперь во власти' ), 'news label' );
check( 'Аналитика' === HS_Site_Feed_Model::type_label( array( 'analitika-hearthstone' ), '10 легендарок' ), 'analytics label' );
check( 'Гайд' === HS_Site_Feed_Model::type_label( array( 'gajdy-hearthstone', 'mage-hearthstone' ), 'Берн Маг' ), 'guide label' );
check( 'Все режимы' === HS_Site_Feed_Model::mode_label( array( 'novosti', 'polya-srazhenij', 'arena-hearthstone', 'volnyj-rezhim' ), 'Тизер патча' ), 'all modes' );
check( 'Поля сражений' === HS_Site_Feed_Model::mode_label( array( 'polya-srazhenij', 'gajdy-polja-srazhenij' ), 'Тир-лист' ), 'bg mode' );
check( 'Стандарт' === HS_Site_Feed_Model::mode_label( array( 'gajdy-hearthstone' ), 'Гайд' ), 'standard for guides' );
check( '' === HS_Site_Feed_Model::mode_label( array( 'novosti' ), 'Новость' ), 'no mode for news' );
check( 'warlock' === HS_Site_Feed_Model::class_key( array( 'gajdy-hearthstone', 'lock-hearthstone' ) ), 'warlock slug' );
check( '' === HS_Site_Feed_Model::class_key( array( 'novosti' ) ), 'no class' );

// Numbers.
check( '950' === HS_Site_Feed_Model::views_label( 950 ), 'views < 1000' );
check( '1,5 тыс.' === HS_Site_Feed_Model::views_label( 1500 ), 'views 1,5' );
check( '3 тыс.' === HS_Site_Feed_Model::views_label( 2953 ), 'views 3' );
check( '10,9 тыс.' === HS_Site_Feed_Model::views_label( 10874 ), 'same rounding as a category' );
check( '1 млн' === HS_Site_Feed_Model::views_label( 1008000 ), 'views in millions' );
check( 1 === HS_Site_Feed_Model::read_minutes( 40 ) && 8 === HS_Site_Feed_Model::read_minutes( 1563 ), 'minutes' );
check( 0 === HS_Site_Feed_Model::offset( 1 ) && 15 === HS_Site_Feed_Model::offset( 2 ), 'offsets (pinned posts are excluded, not skipped)' );
check( 1 === HS_Site_Feed_Model::page_count( 0 ) && 2 === HS_Site_Feed_Model::page_count( 30 ) && 3 === HS_Site_Feed_Model::page_count( 31 ), 'page count' );
check( array( 1, 2, 3, 4, 400 ) === HS_Site_Feed_Model::pager_numbers( 1, 400 ), 'pager at the start' );
check( array( 1, 2, 3, 4, 400 ) === HS_Site_Feed_Model::pager_numbers( 3, 400 ), 'pager on page 3' );
check( array( 1, 49, 50, 51, 400 ) === HS_Site_Feed_Model::pager_numbers( 50, 400 ), 'pager in the middle' );
check( array( 1, 397, 398, 399, 400 ) === HS_Site_Feed_Model::pager_numbers( 400, 400 ), 'pager at the end' );
check( array( 1, 2 ) === HS_Site_Feed_Model::pager_numbers( 2, 2 ), 'pager of two pages' );
check( array( 1, 2, 3, 4, 5, 400 ) === HS_Site_Feed_Model::pager_numbers( 4, 400 ), 'no «…» hiding a single page at the start' );
check( array( 1, 396, 397, 398, 399, 400 ) === HS_Site_Feed_Model::pager_numbers( 397, 400 ), 'no «…» hiding a single page at the end' );
check( array( 1, 4, 5, 6, 400 ) === HS_Site_Feed_Model::pager_numbers( 5, 400 ), 'gap of two pages stays a «…»' );

// Type filters become SQL built from integer ids and prepared title patterns only.
$where = HS_Site_Feed_Query::where( ' AND 1=1', new WP_Query( array() ) );
check( ' AND 1=1' === $where, 'other queries untouched' );
$guide = HS_Site_Feed_Query::where( ' AND 1=1', new WP_Query( array( 'hs_site_feed_type' => 'guide' ) ) );
check( str_contains( $guide, 'NOT EXISTS ( SELECT 1 FROM wp_tr hs_tr WHERE hs_tr.object_id = wp_posts.ID AND hs_tr.term_taxonomy_id IN ( 5 ) )' ), 'guide excludes brawl' );
check( str_contains( $guide, "LIKE '%мета-отчет%'" ) && str_contains( $guide, "LIKE '%мета-отчёт%'" ), 'guide excludes meta titles' );
check( str_contains( $guide, 'IN ( 8,9,10 )' ), 'guide excludes news' );
$news = HS_Site_Feed_Query::where( '', new WP_Query( array( 'hs_site_feed_type' => 'news' ) ) );
check( str_ends_with( trim( $news ), 'IN ( 8,9,10 ) ) )' ), 'news requires a news category' );
check( '' === HS_Site_Feed_Query::where( '', new WP_Query( array( 'hs_site_feed_type' => 'drop' ) ) ), 'unknown type ignored' );

// URLs keep only meaningful arguments.
$base = 'https://example.test/lenta-sajta-hearthstone/';
check( $base === HS_Site_Feed_Render::url( $base, array( 'tip' => '', 'klass' => '', 'rubrika' => '', 'page' => 1 ), 1 ), 'base url' );
check( $base . '?tip=gaidy&klass=mage&str=2' === HS_Site_Feed_Render::url( $base, array( 'tip' => 'gaidy', 'klass' => 'mage', 'rubrika' => '', 'page' => 1 ), 2 ), 'guide class url' );
check( $base . '?rubrika=duels&str=2' === HS_Site_Feed_Render::url( $base, array( 'tip' => '', 'klass' => '', 'rubrika' => 'duels', 'page' => 1 ), 2 ), 'category url keeps the category' );
check( $base . '?tip=arena' === HS_Site_Feed_Render::url( $base, array( 'tip' => 'arena', 'klass' => 'mage', 'rubrika' => '', 'page' => 1 ), 1 ), 'class only with guides' );

// Rows: one heading per Moscow day, escaped titles, VIP rows without reading time.
$day1  = strtotime( '2026-11-29 18:17:00 UTC' );
$day0  = strtotime( '2026-11-25 17:00:00 UTC' );
$posts = array(
	new WP_Post( 11, 'Дизайн <script>alert(1)</script>', array( 'bluepost', 'polya-srazhenij' ), $day1, str_repeat( 'слово ', 1600 ) ),
	new WP_Post( 12, 'Потасовка недели', array( 'pot' ), $day0 + 3600, 'Описание [su_note]внутри[/su_note]' ),
	new WP_Post( 13, 'Гайд по Граб Шаману', array( 'vip', 'gajdy-hearthstone', 'shaman-hearthstone' ), $day0, 'Тизер' ),
);
$GLOBALS['meta'] = array(
	11 => array( 'post_views_count' => '2953', '_indexpilot_description' => 'Разработчики <b>рассказывают</b>' ),
	13 => array( 'post_views_count' => '0', '_aioseo_description' => '#post_excerpt' ),
);
$html = HS_Site_Feed_Render::rows( $posts );
check( 2 === substr_count( $html, 'class="hs-sf-day"' ), 'two day headings' );
check( str_contains( $html, '29 ноября</b> <span>воскресенье</span>' ), 'Moscow date and weekday' );
check( ! str_contains( $html, '<script>' ) && str_contains( $html, '&lt;script&gt;' ), 'title escaped' );
check( str_contains( $html, '8 мин' ) && str_contains( $html, '3 тыс.' ), 'minutes and views' );
check( str_contains( $html, 'Разработчики рассказывают' ), 'SEO description without tags' );
check( str_contains( strip_tags( $html ), 'Для подписчиков VIP' ) && str_contains( $html, 'hs-sf-crest--shaman' ), 'vip row and crest' );
check( ! str_contains( $html, '#post_excerpt' ) && ! str_contains( $html, 'Тизер' ), 'smart-tag description skipped, gated VIP text never used' );
check( str_contains( $html, 'data-id="11"' ), 'rows carry ids for de-duplication' );
check( 3 === substr_count( $html, 'tabindex="-1" aria-hidden="true"' ), 'duplicate image links hidden from tab order' );
check( 0 === substr_count( $html, 'loading="eager"' ), 'feed images lazy' );
$decks = HS_Site_Feed_Render::rows( array( new WP_Post( 14, 'Топ-10 колод', array( 'top-decks-article' ), $day0, 'AAEC код' ) ) );
check( ! str_contains( $decks, ' мин' ) && str_contains( $decks, 'Подборка колод' ), 'deck lists without reading time' );

add_action( 'hs_site_feed_visible_posts', static function ( $visible ) { $GLOBALS['observed'] = $visible; } );
$latest = HS_Site_Feed_Render::latest( $posts );
check( ( $GLOBALS['observed'] ?? null ) === $posts, 'visible cards supply sitemap dates' );
check( 1 === substr_count( $latest, 'loading="eager"' ) && 2 === substr_count( $latest, 'hs-sf-card--big' ), 'latest: first eager, two big' );
check( str_contains( $latest, 'data-id="11"' ), 'cards carry ids so a stale block can be refreshed' );
$GLOBALS['slot_html'] = array( 'lenta_tile' => '<i data-slot="tile"></i>', 'lenta_row' => '<i data-slot="row"></i>' );
require dirname( $root ) . '/hs-manacost-seo-audit/class-feed-sitemap.php';
$_SERVER['REQUEST_URI'] = '/lenta-sajta-hearthstone/';
$GLOBALS['home'] = 'https://hs-manacost.ru';
$GLOBALS['modified'][13] = $day1 + 60;
HS_Manacost_SEO_Feed_Sitemap::start();
HS_Site_Feed_Render::latest( array( $posts[1] ) );
check( $GLOBALS['observed'] === array( $posts[1] ) && get_transient( 'hs_seo_news_lastmod' ) === $posts[1]->ts, 'A single article is still a list for all feed observers' );
$tiled = HS_Site_Feed_Render::latest( $posts );
check( $GLOBALS['observed'] === array_slice( $posts, 0, -1 ), 'displaced card must not advance sitemap dates' );
check( get_transient( 'hs_seo_news_lastmod' ) === $day1, 'The sitemap uses the latest visible date after the partner tile displaced a card' );
check( substr_count( $tiled, '<article class="hs-sf-card' ) === substr_count( $latest, '<article class="hs-sf-card' ) - 1 && str_contains( $tiled, '<i data-slot="tile"></i></div></section>' ), 'partner tile takes the last card place' );
$restricted = new WP_Post( 17, 'Заметка', array(), $day0, 'Открытый текст [su_members]Закрытый фрагмент[/su_members]' );
$public_row = HS_Site_Feed_Render::rows( array( $restricted ) );
check( str_contains( $public_row, 'Открытый текст' ) && ! str_contains( $public_row, 'Закрытый фрагмент' ), 'Feed excludes closed content' );
$restricted->post_password = 'protected';
$meta[17]['_indexpilot_description'] = 'Частный анонс';
check( ! str_contains( HS_Site_Feed_Render::rows( array( $restricted ) ), 'Частный анонс' ), 'No password-protected excerpt from SEO fields' );
// The fifth article is VIP. An active partner tile displaces it from the lead grid only.
$leaders = array_merge( array_slice( $posts, 0, 2 ), array(
	new WP_Post( 14, 'Маг', array(), $day0 ),
	new WP_Post( 15, 'Охотник', array(), $day0 ),
	$posts[2],
) );
$vip_pool = array( $posts[2] );
$tile_calls = 0;
$pinned = array_map( static fn( $p ) => $p->ID, $leaders );
$grid = HS_Site_Feed_Render::latest( $leaders, $pinned );
check( 1 === $tile_calls && 1 === substr_count( $grid, 'data-slot="tile"' ), 'Resolve and render the partner tile once' );
check( ! str_contains( $grid, 'data-id="13"' ) && array(11, 12, 14, 15) === $pinned && HS_Site_Feed_Query::vip( 3, $pinned ) === $vip_pool, 'The fifth VIP article displaced by the ad remains available in the feed and sidebar' );
unset( $GLOBALS['slot_html']['lenta_tile'] );
$grid = HS_Site_Feed_Render::latest( $leaders, $pinned );
check( str_contains( $grid, 'data-id="13"' ) && count( $pinned ) === 5 && ! HS_Site_Feed_Query::vip( 3, $pinned ), 'No duplicate of the visible fifth VIP article when the ad is absent' );
$rowed = HS_Site_Feed_Render::rows( $posts );
check( 1 === substr_count( $rowed, 'data-slot="row"' ), 'one partner row in the feed' );
$GLOBALS['slot_html'] = array();
$vip_pool = $posts;
check( HS_Site_Feed_Query::vip( 2, array( $posts[0]->ID ) ) === array_slice( $posts, 1, 2 ), 'backfill VIP from outside the lead grid' );
$vip = HS_Site_Feed_Render::vip( array( $posts[2] ) );
check( str_contains( $vip, 'https://boosty.to/kolodahearthstone' ) && str_contains( $vip, 'rel="noopener"' ) && str_contains( $vip, 'от 99 ₽ в месяц' ), 'vip box' );

$feed = HS_Site_Feed_Render::feed( array( 'tip' => '', 'klass' => '', 'rubrika' => '', 'page' => 1 ), array( 'posts' => $posts, 'pages' => 9 ), array(), $base );
check( get_transient( 'hs_seo_news_lastmod' ) === $day1 + 60, 'Visible regular rows also supply the sitemap date' );
unset( $GLOBALS['observed'], $GLOBALS['home'] );
check( ! str_contains( $feed, 'data-feed-more' ) && ! str_contains( $feed, 'Загрузить ещё' ), 'one pager only, no load-more button' );
check( str_contains( $feed, '<span class="hs-sf-pager__current" aria-current="page">1</span>' ) && str_contains( $feed, '?str=9' ), 'pager current and last' );
check( str_contains( $feed, 'rel="next" href="' . $base . '?str=2"' ) && ! str_contains( $feed, 'rel="prev"' ), 'next arrow only on the first page' );
check( 1 === substr_count( $feed, 'class="hs-sf-pager"' ), 'single pager' );
check( str_contains( $feed, '</nav><div class="hs-sf-list" data-feed-list>' ), 'tabs stay outside the swapped list' );
check( ! str_contains( $feed, 'data-feed-picker' ), 'no category list without categories' );
check( str_contains( $feed, 'href="' . $base . '" aria-current="page">Все' ), 'all filter current' );
check( 9 === substr_count( $feed, 'rel="nofollow"' ), 'filter variants are nofollow' );
$guides = HS_Site_Feed_Render::feed( array( 'tip' => 'gaidy', 'klass' => 'mage', 'rubrika' => '', 'page' => 9 ), array( 'posts' => array(), 'pages' => 9 ), array( 'mage', 'rogue' ), $base );
check( str_contains( $guides, 'Здесь пока нет материалов.' ) && str_contains( $guides, 'rel="prev" href="' . $base . '?tip=gaidy&amp;klass=mage&amp;str=8"' ) && ! str_contains( $guides, 'rel="next"' ), 'last page: back arrow, no next' );
check( str_contains( $guides, '<div class="hs-sf-list" data-feed-list><nav class="hs-sf-classes"' ), 'crest row is part of the swapped list' );
check( str_contains( $guides, 'href="' . $base . '?tip=gaidy" title="Маг" aria-label="Маг" aria-current="true"' ), 'current crest toggles off' );
check( 2 === substr_count( $guides, 'hs-sf-crest--' ), 'only classes with guides' );

// «Все рубрики»: every category, children under the parent, the chosen one named on the button.
$rubrics = array(
	'gajdy-hearthstone' => array( 'name' => 'Гайды и статьи', 'parent' => '', 'count' => 3910 ),
	'duels'             => array( 'name' => 'Дуэли', 'parent' => 'gajdy-hearthstone', 'count' => 74 ),
	'novosti'           => array( 'name' => 'Новости <b>', 'parent' => '', 'count' => 1514 ),
	'orphan'            => array( 'name' => 'Сирота', 'parent' => 'missing-parent', 'count' => 2 ),
	'empty-parent'      => array( 'name' => 'Пустой родитель', 'parent' => '', 'count' => 0 ),
);
$picked = HS_Site_Feed_Render::feed( array( 'tip' => '', 'klass' => '', 'rubrika' => 'duels', 'page' => 1 ), array( 'posts' => $posts, 'pages' => 3 ), array(), $base, $rubrics );
check( str_contains( $picked, '<div class="hs-sf-bt__tools"><details class="hs-sf-cats" data-feed-picker><summary class="hs-sf-cats__on"><span>Дуэли</span>' ), 'button names the chosen category, in the heading outside the swapped list' );
check( strpos( $picked, 'data-feed-picker' ) < strpos( $picked, 'data-feed-list' ), 'category list is not inside the swapped list' );
check( ! str_contains( $picked, 'aria-current="page">Все</a>' ), 'no tab is current while a category is chosen' );
check( str_contains( $picked, '<a class="hs-sf-cats__all" data-feed-nav href="' . $base . '">Все рубрики</a>' ), 'reset link' );
check( str_contains( $picked, 'Гайды и статьи <small>3 910</small></a><ul><li><a data-feed-nav rel="nofollow" href="' . $base . '?rubrika=duels" aria-current="page">Дуэли <small>74</small></a></li></ul>' ), 'child nested under its parent and marked current' );
check( str_contains( $picked, 'Новости &lt;b&gt;' ) && ! str_contains( $picked, 'Новости <b>' ), 'category names escaped' );
check( str_contains( $picked, '?rubrika=orphan' ), 'category with a hidden parent stays on the top level' );
check( str_contains( $picked, '>Пустой родитель</a>' ), 'no zero count for a parent without own posts' );
check( str_contains( $picked, '?rubrika=duels&amp;str=2' ), 'pager keeps the category' );
check( 1 === substr_count( $picked, '<ul class="hs-sf-cats__list">' ), 'one top-level list' );
$plain = HS_Site_Feed_Render::feed( array( 'tip' => 'arena', 'klass' => '', 'rubrika' => '', 'page' => 1 ), array( 'posts' => $posts, 'pages' => 1 ), array(), $base, $rubrics );
check( str_contains( $plain, '<summary><span>Все рубрики</span>' ) && str_contains( $plain, 'aria-current="page">Арена</a>' ), 'tab stays current without a category' );
check( 1 === substr_count( $plain, 'aria-current="page"' ), 'only the tab is marked current, not the reset link too' );
HS_Site_Feed_Render::feed( array( 'tip' => '', 'klass' => '', 'rubrika' => '', 'page' => 2 ), array( 'posts' => $posts, 'pages' => 3 ), array(), $base );
check( ! isset( $GLOBALS['observed'] ), 'Filter and pagination variants do not publish their rows' );

require $root . '/feed.php';
HS_Site_Feed::register();
check( isset( $GLOBALS['filters']['hs_vip_price_from'] ) && HS_Site_Feed_Render::VIP_PRICE_FROM === $GLOBALS['filters']['hs_vip_price_from']( 0 ), 'The VIP hub inherits the price on the feed' );
HS_Site_Feed::metadata();
check( empty( $GLOBALS['filters']['indexpilot_title'] ), 'other pages unchanged' );
$GLOBALS['feed_page'] = true;
$_GET = array( 'str' => '2' );
HS_Site_Feed::metadata();
check( empty( $GLOBALS['filters']['indexpilot_title'] ), 'pagination unchanged' );
$_GET = array();
HS_Site_Feed::metadata();
check( str_contains( $GLOBALS['filters']['indexpilot_title'](), 'обновления Hearthstone' ), 'feed title' );
check( ! str_contains( $plain, '<h1' ) && str_contains( $plain, '<h2' ) && ! str_contains( $plain, 'hs-sf-patches' ), 'Filtering keeps the list heading below the page title' );
$header = HS_Site_Feed_Render::heading();
check( substr_count( $header, '<h1' ) === 1 && str_contains( $header, 'Лента сайта</h1>' ) && str_contains( $header, 'hs-cat-head__art' ), 'Feed has a single section heading' );
check( str_contains( $header, 'href="https://example.test/"' ) && str_contains( $header, 'aria-current="page"' ), 'Breadcrumbs link home' );
check( ! method_exists( HS_Site_Feed_Render::class, 'updates' ) && ! method_exists( HS_Site_Feed_Query::class, 'updates' ), 'SEO patch summary block removed' );

echo "PASS\n";
