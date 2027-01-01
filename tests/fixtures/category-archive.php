<?php
// Category pages: art choice, tabs, rows, excerpts and escaped markup with WordPress boundaries stubbed.
define( 'ABSPATH', '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'YEAR_IN_SECONDS', 31536000 );

function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return preg_match( '#^(https?:)?/#', (string) $v ) ? htmlspecialchars( (string) $v, ENT_QUOTES ) : ''; }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_trim_words( $text, $num, $more ) { $w = preg_split( '/\s+/u', trim( $text ) ); return count( $w ) > $num ? implode( ' ', array_slice( $w, 0, $num ) ) . $more : implode( ' ', $w ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d, ',', "\u{a0}" ); }
function wp_date( $format, $ts = null ) { $months = array( 1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря' ); $d = new DateTime( '@' . $ts ); $d->setTimezone( new DateTimeZone( 'Europe/Moscow' ) ); return str_replace( 'F', $months[ (int) $d->format( 'n' ) ], $d->format( str_replace( 'F', '\\F', $format ) ) ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function apply_filters( $hook, $value, ...$args ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value, ...$args ) : $value; }
function wp_unslash( $v ) { return $v; }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function is_category($slug = '') { if ($slug) return $slug === ($GLOBALS['category_slug'] ?? ''); return $GLOBALS['is_category'] ?? true; }
function is_tag() { return $GLOBALS['is_tag'] ?? false; }
function is_admin() { return false; }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function get_term_by( $field, $value, $tax ) { if ( 'slug' === $field && 'vip' === $value ) { return $GLOBALS['T'][2006]; } $t = $GLOBALS['TT'][ $tax ][ (int) $value ] ?? null; return 'term_taxonomy_id' === $field && $t ? $GLOBALS['T'][ $t ] ?? $GLOBALS['tags'][ $t ] ?? false : false; }
// Records the arguments of counter queries and the vars a sort sets on the main query.
class WP_Query {
	public static $calls = array();
	public $posts = array(); public $found_posts = 7; public $max_num_pages = 1; public $vars = array(); public $flags = array();
	public function __construct( $args = null, $flags = array() ) { if ( is_array( $args ) ) { self::$calls[] = $args;
		if ( isset( $args['paged'] ) && $args['paged'] <= 3 ) {
			$this->max_num_pages = 3;
			$this->posts = array( $GLOBALS['p2'] );
		} } $this->flags = $flags; }
	public function set_404() { $this->flags['404'] = true; }
	public function is_main_query() { return $this->flags['main'] ?? false; }
	public function is_category() { return $this->flags['category'] ?? false; }
	public function is_tag() { return $this->flags['tag'] ?? false; }
	public function is_feed() { return $this->flags['feed'] ?? false; }
	public function set( $k, $v ) { $this->vars[ $k ] = $v; }
}
function term_description( $id ) { return $GLOBALS['term_desc'][ $id ] ?? ''; }
function plugin_dir_url( $file ) { return 'heads' === basename( dirname( $file ) ) ? 'https://example.test/p/heads/' : 'https://example.test/p/'; }
function is_page( $slugs = '' ) { return in_array( $GLOBALS['hub']->post_name ?? '', (array) $slugs, true ); }
function get_queried_object() { return $GLOBALS['hub'] ?? null; }
function get_query_var( $key ) { return 'paged' === $key ? ( $GLOBALS['hub_number'] ?? 1 ) : ''; }
function is_preview() { return false; }
function wp_robots_noindex( $robots ) { return ! empty( $GLOBALS['private_site'] ) ? array( 'noindex' => true, 'nofollow' => true ) : $robots; }
function sanitize_text_field( $text ) { return trim( $text ); }
function status_header( $code ) { $GLOBALS['status'] = $code; }
function nocache_headers() { $GLOBALS['nocache'] = true; }
function add_query_arg( $key, $value, $url ) { return "$url?$key=$value"; }
function get_pagenum_link( $n ) { return '/viprazdel/' . ( $n > 1 ? "page/$n/" : '' ); }
function paginate_links( $args ) {
	$links = array();
	for ( $n = 1; $n <= $args['total']; ++$n ) {
		if ( $n !== $args['current'] ) { $links[] = '<a href="' . get_pagenum_link( $n ) . '">' . $n . '</a>'; }
	}
	return $links;
}
function is_feed() { return false; }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }

class WP_Term {
	public $term_id; public $name; public $slug; public $parent; public $count; public $taxonomy = 'category'; public $description = '';
	public function __construct( $id, $name, $slug, $parent = 0, $count = 0 ) { $this->term_id = $id; $this->name = $name; $this->slug = $slug; $this->parent = $parent; $this->count = $count; }
}
class WP_Post {
	public $post_parent = 0; public $post_name = ''; public $post_password = ''; public $ID; public $post_title; public $post_excerpt = ''; public $post_content = ''; public $post_type = 'post'; public $post_status = 'publish';
	public function __construct( $id, $title ) { $this->ID = $id; $this->post_title = $title; }
}
$T = array(
	26   => new WP_Term( 26, 'Новости', 'novosti', 0, 1514 ),
	2238 => new WP_Term( 2238, 'Поля сражений', 'polya-srazhenij', 0, 600 ),
	2267 => new WP_Term( 2267, 'Гайды по героям', 'gajdy-geroi-polej-srazhenij', 2238, 74 ),
	2268 => new WP_Term( 2268, 'Гайды по стратегиям', 'gajdy-po-strategijam-polej-srazhenij', 2238, 77 ),
	2269 => new WP_Term( 2269, 'Прочие статьи и гайды', 'gajdy-polja-srazhenij', 2238, 165 ),
	7    => new WP_Term( 7, 'Гайды и статьи по Hearthstone', 'gajdy-hearthstone', 0, 3911 ),
	13   => new WP_Term( 13, 'Маг', 'mage-hearthstone', 7, 198 ),
	8    => new WP_Term( 8, 'Воин', 'warrior-hearthstone', 7, 184 ),
	2337 => new WP_Term( 2337, 'Рыцарь смерти', 'deathknight-hearthstone', 7, 25 ),
	18   => new WP_Term( 18, 'Интересные и Фан-колоды', 'fun-kolodi', 7, 304 ),
	1591 => new WP_Term( 1591, 'Блюпост', 'bluepost', 0, 376 ),
	14   => new WP_Term( 14, 'Арена', 'arena-hearthstone', 7, 106 ),
	2006 => new WP_Term( 2006, 'Vip Раздел', 'vip', 0, 638 ),
	2105 => new WP_Term( 2105, 'Подборка колод', 'top-decks-article', 0, 520 ),
	2103 => new WP_Term( 2103, 'Анти-гайды', 'anti-guides', 7, 26 ),
);
$GLOBALS['T'] = $T;
function get_term( $id, $tax = '' ) { return $GLOBALS['T'][ (int) $id ] ?? null; }
function get_ancestors( $id, $type, $res ) { $out = array(); $t = $GLOBALS['T'][ $id ] ?? null; while ( $t && $t->parent ) { $out[] = $t->parent; $t = $GLOBALS['T'][ $t->parent ] ?? null; } return $out; }
function get_term_link( $t ) { return 'https://example.test/' . ( 'post_tag' === $t->taxonomy ? 'tag' : 'category' ) . '/' . $t->slug . '/'; }
function get_terms( $args ) {
	$out = array();
	foreach ( $GLOBALS['T'] as $t ) {
		if ( isset( $args['parent'] ) && $t->parent !== $args['parent'] ) { continue; }
		if ( isset( $args['slug'] ) && ! in_array( $t->slug, $args['slug'], true ) ) { continue; }
		$out[] = $t;
	}
	usort( $out, fn( $a, $b ) => $b->count <=> $a->count );
	return $out;
}
const ARRAY_A = 'ARRAY_A';
class FakeDb {
	public $posts = 'wp_posts'; public $term_relationships = 'wp_tr'; public $term_taxonomy = 'wp_tt'; public $queries = 0; public $tag_queries = 0; public $topic_queries = 0;
	public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
	// (post, rubric) pairs of a tag's published posts, for its topic words.
	public function get_results( $q, $output ) {
		check( ARRAY_A === $output && str_contains( $q[0], 'SELECT DISTINCT p.ID AS post_id' ) && str_contains( $q[0], "tc.taxonomy = 'category'" ) && str_contains( $q[0], "p.post_status = 'publish'" ), 'topic query' );
		$this->topic_queries++;
		$pairs = array(
			// 3 posts: «гайды» twice; one class guide and one news post are below TOPIC_MIN.
			4310 => array( array( 1, 7 ), array( 1, 13 ), array( 2, 7 ), array( 2, 2006 ), array( 3, 26 ) ),
			// Equal counts keep the word order; a post in two news rubrics counts once; unknown rubrics count for nothing.
			4322 => array( array( 1, 7 ), array( 2, 7 ), array( 3, 7 ), array( 4, 26 ), array( 4, 2104 ), array( 5, 26 ), array( 6, 1591 ), array( 7, 8 ), array( 8, 2105 ), array( 9, 18 ), array( 9, 3000 ), array( 9, 2238 ) ),
		);
		if ( in_array( $q[1][0], array( 4320, 4321 ), true ) ) {
			// 15 deck posts, 12 guides, 2 news posts (a tenth of 20, not of 21), the rest only in VIP.
			$pairs[ $q[1][0] ] = array();
			for ( $i = 1; $i <= ( 4320 === $q[1][0] ? 20 : 21 ); $i++ ) {
				$pairs[ $q[1][0] ][] = array( $i, 2006 );
				if ( $i <= 15 ) { $pairs[ $q[1][0] ][] = array( $i, 2105 ); }
				if ( $i >= 6 && $i <= 17 ) { $pairs[ $q[1][0] ][] = array( $i, 7 ); }
				if ( 18 === $i || 19 === $i ) { $pairs[ $q[1][0] ][] = array( $i, 26 ); }
			}
		}
		return array_map( fn( $p ) => array( 'post_id' => (string) $p[0], 'term_id' => (string) $p[1] ), $pairs[ $q[1][0] ] ?? array() );
	}
	public function get_col( $q ) {
		if ( str_contains( $q[0], "'post_tag'" ) ) {
			$this->tag_queries++;
			// Rubrics of the tag's posts, most shared first; tag 4311 has no posts.
			return 4311 === $q[1][0] ? array() : array( '3000', '7', '8', '2006', '13', '2337', '18', '14', '1591' );
		}
		$this->queries++;
		return array( '2238', '2104', '1591', '14' );
	}
}
$GLOBALS['wpdb'] = new FakeDb();
$GLOBALS['T'][2104] = new WP_Term( 2104, 'Новости дополнений', 'new-dopolnenie', 0, 767 );
// A rubric whose posts were all unpublished: never a tab or the header art of a tag.
$GLOBALS['T'][3000] = new WP_Term( 3000, 'Пустая рубрика', 'funny', 0, 0 );

$now = 1796068800; // 2026-11-30 23:00 MSK
$P   = array(
	1 => array( 'time' => $now - DAY_IN_SECONDS, 'cats' => array( 26, 2238 ), 'views' => 10886, 'thumb' => 5, 'meta' => 'Знакомьтесь с изменениями всех карт.' ),
	2 => array( 'time' => $now - 40 * DAY_IN_SECONDS, 'cats' => array( 26, 2006, 1591 ), 'views' => 950, 'thumb' => 0, 'meta' => '' ),
);
function get_post_time( $f, $gmt, $post ) { return $GLOBALS['P'][ $post->ID ]['time']; }
function get_the_category( $id ) { return array_map( fn( $c ) => $GLOBALS['T'][ $c ], $GLOBALS['P'][ $id ]['cats'] ); }
function get_permalink( $post ) { return 'https://example.test/post-' . $post->ID . '/'; }
function get_the_title( $post ) { return $post->post_title; }
function get_post_meta( $id, $key, $single ) { return 'post_views_count' === $key ? $GLOBALS['P'][ $id ]['views'] : $GLOBALS['P'][ $id ]['meta']; }
function get_post_thumbnail_id( $post ) { return $GLOBALS['P'][ $post->ID ]['thumb']; }
function wp_get_attachment_image( $id, $size, $icon, $attr ) { return '<img src="https://example.test/i.jpg" class="' . $attr['class'] . '" loading="' . $attr['loading'] . '">'; }
$GLOBALS['P'] = $P;

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-category-archive';
require $root . '/data.php';
require $root . '/view.php';
require $root . '/hub-decks.php';
require $root . '/hubs.php';
require $root . '/archive.php';
require $root . '/seo.php';
function is_paged() { return $GLOBALS['paged_test'] ?? false; }

// Battlegrounds hub data sources: empty unless a check sets $GLOBALS['bg_stub'].
final class HS_BG_Heroes_Data {
	const DEFAULT_MMR = 'top50'; const DEFAULT_PERIOD = '7d';
	public static function slice( $mmr, $period ) { return empty( $GLOBALS['bg_stub'] ) ? null : array( 'stale' => false, 'fetched' => 1765700000, 'heroes' => array( array( 'name' => 'К\'Тун', 'avg' => 3.92, 'id' => 'BG_HERO_3' ), array( 'name' => "Дест'агат", 'avg' => 3.57, 'id' => 'BG_HERO_1' ) ) ); }
	public static function sort( $heroes ) { usort( $heroes, fn( $a, $b ) => $a['avg'] <=> $b['avg'] ); return $heroes; }
}
final class HS_BG_Heroes_Render { public static function art( $card, $size ) { return 'https://art.example/' . $size . 'x/' . $card . '.webp'; } }
final class HS_BG_Games_Sync { public static function feed() { if ( 'untyped' === ( $GLOBALS['bg_stub'] ?? '' ) ) { return array( 'games' => array( array( 'id' => 5, 'hero' => 'BG_HERO_9', 'tribe' => 'X', 'rating' => 0 ), array( 'id' => 6, 'hero' => 'BG_HERO_2', 'tribe' => 'Y', 'rating' => 0 ) ) ); } return array( 'games' => empty( $GLOBALS['bg_stub'] ) ? array() : array( array( 'id' => 3, 'hero' => 'BG_HERO_1', 'tribe' => 'BEAST', 'rating' => 7000 ), array( 'id' => 1, 'hero' => 'BG_HERO_9', 'tribe' => 'X', 'rating' => 6053 ), array( 'id' => 2, 'hero' => 'BG_HERO_2', 'tribe' => 'BEAST', 'rating' => 4471 ) ) ); } }
final class HS_BG_Games_Meta { public static function patch( $games ) { return '37.2.2'; } }
final class HS_BG_Games_Render {
	const TRIBES = array( 'BEAST' => array( 'Звери' ) );
	public static function art( $card ) { return 'https://art.example/hero/' . $card . '.webp'; }
}
final class HS_BG_Games_Catalog { public static function name( $card ) { return array( 'BG_HERO_1' => "Дест'агат", 'BG_HERO_2' => 'Король-лич', 'BG_HERO_9' => 'Механо-усилитель' )[ $card ] ?? ''; } }
$GLOBALS['filters']['hs_bg_strategy_cover'] = static fn() => empty( $GLOBALS['bg_stub'] ) ? '' : 'https://example.test/p/assets/abc123.webp';
define( 'WPMU_PLUGIN_DIR', '/srv/mu-plugins' );
final class HS_BG_Games_Filters { public static function hero_of( $game ) { return $game['hero']; } }
final class HS_Expansions_Seasons { public static function sets() { return empty( $GLOBALS['bg_stub'] ) ? array() : array( array( 'name' => '15-й сезон' ) ); } }
function get_category_by_slug( $slug ) { if ( empty( $GLOBALS['bg_stub'] ) ) { return false; } return new WP_Term( 9001, "Гайды по стратегиям", $slug, 2238, 74 ); }
function get_the_post_thumbnail_url( $id, $size ) { return 'https://example.test/thumb-' . $id . '.jpg'; }
function add_filter($name, $cb, ...$args) { $GLOBALS['meta_filters'][$name] = $cb; }
$GLOBALS['category_slug'] = 'polya-srazhenij';
$GLOBALS['paged_test'] = true;
HS_Category_Archive_Seo::category_meta();
check(empty($GLOBALS['meta_filters']), 'No page-one metadata on page 2');
$GLOBALS['paged_test'] = false;
HS_Category_Archive_Seo::category_meta();
check($GLOBALS['meta_filters']['indexpilot_title']() === 'Поля сражений Hearthstone — тир-лист героев и стратегии | Манакост' && str_contains($GLOBALS['meta_filters']['indexpilot_description'](), 'рейтинг'), 'BG metadata');
unset($GLOBALS['category_slug'], $GLOBALS['meta_filters']);
check(HS_Category_Archive::heading($T[2238], 600, 'https://example.test/p/crests/')['title'] === 'Поля сражений Hearthstone', 'BG H1 is explicit');
$bg_hub = HS_Category_Archive_Seo::battlegrounds_hub($T[2238], 1, 'new', array(array('title' => 'Обзор патча 37.2.2', 'url' => 'https://example.test/obzor-patcha-37-2-2/')));
check(str_contains($bg_hub, '/battleground/heroes/') && str_contains($bg_hub, '/battleground/games/') && str_contains($bg_hub, '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/') && str_contains($bg_hub, 'https://example.test/obzor-patcha-37-2-2/'), 'BG hub renders direct section links even without loaded stats');
check(4 === substr_count($bg_hub, '<li class="hs-cat-bg-hub__tile">') && ! str_contains($bg_hub, '__pill') && ! str_contains($bg_hub, '→'), 'BG hub is four flat page tiles, no pills or arrow glyphs');
check(str_contains($bg_hub, 'Среднее место каждого героя') && str_contains($bg_hub, 'Сборки из реальных партий') && 4 === substr_count($bg_hub, 'https://example.test/p/art/battlegrounds-820.webp'), 'BG hub tiles fall back to static hints and section art without stats');
$GLOBALS['bg_stub'] = true;
$bg_live = HS_Category_Archive_Seo::battlegrounds_hub($T[2238], 1, 'new', array(array('id' => 7, 'title' => 'Обзор патча 37.2.2', 'url' => 'https://example.test/obzor-patcha-37-2-2/')));
unset($GLOBALS['bg_stub']);
check(str_contains($bg_live, 'Лидер: Дест&#039;агат, ср. место <b>3,57</b>') && str_contains($bg_live, 'https://art.example/256x/BG_HERO_1.webp'), 'BG tier tile shows the leader by average place with hero art');
check(str_contains($bg_live, 'Свежий стол: Король-лич') && str_contains($bg_live, 'Звери · 4' . "\u{00A0}" . '471 MMR') && str_contains($bg_live, 'https://art.example/hero/BG_HERO_2.webp'), 'BG boards tile prefers a known minion type and another hero than the tier leader');
check(str_contains($bg_live, 'hs-cat-bg-hub__art--zoom"><img src="https://example.test/p/assets/abc123.webp"') && 1 === substr_count($bg_live, '__art--zoom'), 'BG guides tile uses the provider cover and crops it');
$GLOBALS['bg_stub'] = 'untyped';
$bg_untyped = HS_Category_Archive_Seo::battlegrounds_hub($T[2238], 1, 'new', array());
unset($GLOBALS['bg_stub']);
check(str_contains($bg_untyped, 'Свежий стол: Механо-усилитель') && str_contains($bg_untyped, 'Сезоны и патчи'), 'BG boards tile falls back to the newest game when no minion type is known; no patch row links seasons');
check(str_contains($bg_live, '<b>74</b> гайда по сборкам') && str_contains($bg_live, 'https://example.test/thumb-7.jpg') && str_contains($bg_live, '15-й сезон · патч 37.2.2'), 'BG guides count, patch thumbnail and season context');
check('' === HS_Category_Archive_Seo::battlegrounds_hub($T[2238], 2, 'new') && '' === HS_Category_Archive_Seo::battlegrounds_hub($T[2238], 1, 'popular') && '' === HS_Category_Archive_Seo::battlegrounds_hub($T[26], 1, 'new'), 'No BG hub on page 2+, popular sort or other rubrics');
check(!method_exists(HS_Category_Archive_Seo::class, 'battlegrounds_links'), 'BG SEO help text block is removed');
$template_src = (string) file_get_contents(__DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/template.php');
check(!str_contains($template_src, 'battlegrounds_links') && !str_contains($template_src, 'hs-cat-beginner'), 'Category template has no bottom SEO help or beginner link blocks');

// Art: class hero, the picture of a mode inherited by sub-rubrics; a bad filter value is ignored.
check( 'class-mage' === HS_Category_Archive_Data::art_key( $T[13] ), 'class art' );
check( 'bg-section' === HS_Category_Archive_Data::art_key( $T[2238] ) && 'bg-guides-heroes' === HS_Category_Archive_Data::art_key( $T[2267] ), 'Battlegrounds and its hero guides have their own pictures' );
check( 'news' === HS_Category_Archive_Data::art_key( $T[26] ), 'news has its own picture' );
check( 'deck-articles' === HS_Category_Archive_Data::art_key( $T[2105] ) && 'arena-articles' === HS_Category_Archive_Data::art_key( $T[14] ) && 'vip' === HS_Category_Archive_Data::art_key( $T[2006] ), 'each main rubric has its own art' );
$GLOBALS['T'][2999] = new WP_Term( 2999, 'Прочее', 'prochee', 7, 3 );
check( 'guides' === HS_Category_Archive_Data::art_key( $T[7] ) && 'guides' === HS_Category_Archive_Data::art_key( $GLOBALS['T'][2999] ), 'unlisted sub-rubrics inherit the parent art' );
unset( $GLOBALS['T'][2999] );
$keys = array_values( HS_Category_Archive_Data::ART_BY_SLUG );
check( count( array_unique( $keys ) ) === count( $keys ), 'no two rubrics share an art' );
foreach ( $keys as $key ) {
	check( 'own' === HS_Category_Archive::art( $key, 'https://example.test/p/' )['kind'], 'the rubric has its own picture: ' . $key );
}
$wide = HS_Category_Archive::art( 'ragnaros', 'https://example.test/p/' );
check( 'wide' === $wide['kind'] && 60 === $wide['focus'] && str_contains( $wide['srcset'], 'ragnaros-700.webp 700w' ) && str_contains( $wide['srcset'], 'ragnaros-1400.webp 1400w' ), 'card art srcset' );
check( str_contains( HS_Category_Archive::art( 'deathwing', 'https://example.test/p/' )['srcset'], 'deathwing-1400.webp 862w' ), 'srcset uses the real width of small originals' );
$GLOBALS['filters']['hs_category_archive_art'] = fn( $key ) => '../evil';
check( 'news' === HS_Category_Archive_Data::art_key( $T[26] ), 'unsafe filter value ignored' );
unset( $GLOBALS['filters'] );
$art = HS_Category_Archive::art( 'class-nope', 'https://example.test/p/' );
check( 'heroes' === $art['kind'] && str_contains( $art['srcset'], 'heroes-1676.webp 1676w' ), 'unknown class art falls back' );
$mage = HS_Category_Archive::art( 'class-mage', 'https://example.test/p/' );
check( 'own' === $mage['kind'] && str_starts_with( $mage['src'], 'https://example.test/p/heads/class-mage-960.webp?ver=' ) && str_contains( $mage['srcset'], 'class-mage-1680.webp?ver=' ) && array( 960, 260 ) === array( $mage['width'], $mage['height'] ), 'a class has its own picture' );
// A plugin may give one term its own wide art; anything incomplete or unsafe falls back.
$own = array( 'src' => 'https://example.test/x/band-700.webp', 'srcset' => 'https://example.test/x/band-700.webp 700w, https://example.test/x/band-1400.webp 1400w', 'sizes' => '(max-width: 640px) 100vw, 820px', 'width' => 1400, 'height' => 467, 'focus' => 50 );
$GLOBALS['filters']['hs_category_archive_term_art'] = fn( $art, $term ) => 26 === $term->term_id ? $own : $art;
$given = HS_Category_Archive::term_art( $T[26], 'https://example.test/p/' );
check( 'wide' === $given['kind'] && $own['src'] === $given['src'] && 1400 === $given['width'] && $own['srcset'] === $given['srcset'], 'a term gets its own art from the filter' );
check( str_contains( HS_Category_Archive::term_art( $T[2105], 'https://example.test/p/' )['src'], '/heads/deck-articles-960.webp' ), 'other terms keep their bundled picture' );
$GLOBALS['filters']['hs_category_archive_term_art'] = fn( $art, $term ) => array_merge( $own, array( 'src' => 'http://127.0.0.1:8888/x/band-700.webp' ) );
check( 'http://127.0.0.1:8888/x/band-700.webp' === HS_Category_Archive::term_art( $T[26], 'https://example.test/p/' )['src'], 'a plugin address on a plain-http site is accepted' );
$GLOBALS['filters']['hs_category_archive_term_art'] = fn( $art, $term ) => array_merge( $own, array( 'src' => '/wp-content/x/band-700.webp' ) );
check( '/wp-content/x/band-700.webp' === HS_Category_Archive::term_art( $T[26], 'https://example.test/p/' )['src'], 'a root-relative address is accepted' );
foreach ( array( array( 'src' => '//evil.test/x.webp' ), array( 'src' => 'javascript:alert(1)' ), array( 'src' => 'https://e.test/a b.webp' ), array( 'width' => 0 ), array( 'focus' => 101 ), array( 'height' => '467' ), array( 'srcset' => null ) ) as $bad ) {
	$GLOBALS['filters']['hs_category_archive_term_art'] = fn( $art, $term ) => array_merge( $own, $bad );
	check( 'own' === HS_Category_Archive::term_art( $T[26], 'https://example.test/p/' )['kind'], 'an incomplete or unsafe own art falls back: ' . json_encode( $bad ) );
}
$GLOBALS['filters']['hs_category_archive_term_art'] = fn( $art, $term ) => 'https://example.test/x.webp';
check( 'own' === HS_Category_Archive::term_art( $T[26], 'https://example.test/p/' )['kind'], 'a non-array filter value falls back' );
unset( $GLOBALS['filters'] );
check( 'own' === HS_Category_Archive::term_art( $T[26], 'https://example.test/p/' )['kind'], 'without a filter the bundled art is used' );

// Breadcrumbs.
$crumbs = HS_Category_Archive_Data::crumbs( $T[13] );
check( array( 'Главная', 'Гайды и статьи по Hearthstone', 'Маг' ) === array_column( $crumbs, 'label' ) && '' === $crumbs[2]['url'], 'crumbs' );

// Tabs: sub-rubrics with «Прочие» last; a child rubric shows its family; classes are crests in game order.
$tabs = HS_Category_Archive_Data::tabs( $T[2238], 600 );
check( array( 'Все', 'Гайды по стратегиям', 'Гайды по героям', 'Прочие статьи и гайды' ) === array_column( $tabs, 'label' ), 'BG tabs: ' . implode( ',', array_column( $tabs, 'label' ) ) );
check( $tabs[0]['current'] && null === $tabs[0]['count'], 'current rubric is «Все», total only in the masthead' );
$tabs = HS_Category_Archive_Data::tabs( $T[2267], 74 );
check( ! $tabs[0]['current'] && null === $tabs[0]['count'] && 'https://example.test/category/polya-srazhenij/' === $tabs[0]['url'], 'child rubric links back to the parent without an unrelated count' );
check( 1 === count( array_filter( $tabs, fn( $t ) => $t['current'] ) ) && 'Гайды по героям' === array_values( array_filter( $tabs, fn( $t ) => $t['current'] ) )[0]['label'], 'child rubric is current' );
$tabs = HS_Category_Archive_Data::tabs( $T[13], 198 );
check( 'Все классы' === $tabs[0]['label'] && array( 'deathknight', 'mage', 'warrior' ) === array_values( array_filter( array_column( $tabs, 'crest' ) ) ), 'class crests in game order' );
$tabs = HS_Category_Archive_Data::tabs( $T[7], 3911 );
check( array( 'Все', 'Интересные и Фан-колоды', 'Арена' ) === array_slice( array_column( $tabs, 'label' ), 0, 3 ) && 'Анти-гайды' === $tabs[3]['label'] && 'deathknight' === $tabs[4]['crest'], 'guides: text rubrics first, then crests' );

// A stand-alone rubric shows related rubrics; the aggregate query runs once and is cached.
$tabs = HS_Category_Archive_Data::tabs( $T[26], 1514 );
check( array( 'Все', 'Поля сражений', 'Новости дополнений', 'Блюпост', 'Арена' ) === array_column( $tabs, 'label' ), 'related: ' . implode( ',', array_column( $tabs, 'label' ) ) );
HS_Category_Archive_Data::tabs( $T[26], 1514 );
check( 1 === $GLOBALS['wpdb']->queries, 'related rubrics are cached' );

$reports = new WP_Term(9999, 'Мета', 'meta-game');
check('' === HS_Category_Archive_Seo::meta_links($reports, 1, 'new'), 'No links without the optional table provider');
$GLOBALS['filters']['hs_meta_table_paths'] = static fn() => ['standard' => '/meta/', 'wild' => '/meta/wild/'];
$table = HS_Category_Archive_Seo::meta_links($reports, 1, 'new');
check(str_contains($table, 'href="https://example.test/meta/"') && str_contains($table, 'href="https://example.test/meta/wild/"') && !str_contains($table, 'target="_blank"'), 'Link reports to both ranked tables on the local site');
check('' === HS_Category_Archive_Seo::meta_links($reports, 2, 'new') && '' === HS_Category_Archive_Seo::meta_links($reports, 1, 'popular') && '' === HS_Category_Archive_Seo::meta_links($T[26], 1, 'new'), 'Only on the first meta report page');
$GLOBALS['filters']['hs_meta_table_paths'] = static fn() => [];
check('' === HS_Category_Archive_Seo::meta_links($reports, 1, 'new'), 'No links to disabled meta tables');
foreach ([null, new stdClass(), ['standard' => '/meta/'], ['standard' => ['x'], 'wild' => '/meta/'], ['standard' => '/meta/', 'wild' => '//other.invalid/']] as $invalid) {
    $GLOBALS['filters']['hs_meta_table_paths'] = static fn() => $invalid;
    check('' === HS_Category_Archive_Seo::meta_links($reports, 1, 'new'), 'Only complete, local paths produce links');
}
unset($GLOBALS['filters']['hs_meta_table_paths']);
foreach (['novosti' => 'Новости и патчи Hearthstone', 'meta-game' => 'Мета Hearthstone'] as $slug => $heading) {
	$GLOBALS['category_slug'] = $slug;
	$term = new WP_Term(9999, 'Original', $slug);
	check(HS_Category_Archive::heading($term, 20, '')['title'] === $heading, 'Explicit category H1 '.$slug);
	$_GET['sort'] = 'popular';
	HS_Category_Archive_Seo::category_meta();
	check(empty($GLOBALS['meta_filters']), 'leave popular variants alone');
	unset($_GET['sort']);
	HS_Category_Archive_Seo::category_meta();
	check(str_contains($GLOBALS['meta_filters']['indexpilot_title'](), $heading), 'descriptive title '.$slug);
	check(!isset($GLOBALS['meta_filters']['indexpilot_description']), 'keep editorial descriptions');
	unset($GLOBALS['category_slug'], $GLOBALS['meta_filters']);
}

// Rows: other rubrics only, VIP instead of «Новое», excerpt keeps text wrapped in shortcodes.
$p1 = new WP_Post( 1, 'Все изменения <script>alert(1)</script> &amp; 15-го сезона' );
$p2 = new WP_Post( 2, 'VIP гайд' );
$p2->post_content = '[su_note note_color="#f0e5d3"]Граб Шаман ставит на стол <b>существо</b> за 8 маны.[/su_note] Дальше.';
$rows = HS_Category_Archive_Data::rows( array( $p1, $p2 ), $T[26], $now );
check( array( 'Поля сражений' ) === array_column( $rows[0]['rubrics'], 'label' ) && $rows[0]['new'] && ! $rows[0]['vip'], 'row 1' );
check( $rows[1]['vip'] && ! $rows[1]['new'] && array( 'Блюпост' ) === array_column( $rows[1]['rubrics'], 'label' ), 'row 2: VIP, no VIP rubric link' );
check( 'Граб Шаман ставит на стол существо за 8 маны. Дальше.' === $rows[1]['excerpt'], 'excerpt: ' . $rows[1]['excerpt'] );
check( 'Знакомьтесь с изменениями всех карт.' === $rows[0]['excerpt'], 'SEO description first' );

$limited = clone $p2;
foreach ( array( '[su_members]', '[test.private]', '[su_private]', '[su_conditional role="editor"]', '[members_access]', '[access]', '[is_user_logged_in]', '[panelVIP]', '[vip_locker]', '<!-- wp:svl/locker -->' ) as $gate ) {
	$limited->post_content = '[su_note]Публично[/su_note] ' . $gate . 'Служебное';
	check( 'Публично' === HS_Category_Archive_Data::excerpt( $limited ), 'Stop before ' . $gate );
}
$limited->post_excerpt = 'Вступление [su_private]Скрыто[/su_private]';
check( 'Вступление' === HS_Category_Archive_Data::excerpt( $limited ), 'Restrict manual excerpts too' );
$limited->post_password = 'protected';
check( '' === HS_Category_Archive_Data::excerpt( $limited ), 'No description for password-protected posts' );

// Markup: escaping, month groups, labels, «Показать ещё» and page numbers.
$page = array(
	'now' => $now, 'title' => 'Новости <b>', 'description' => 'Лента', 'crumbs' => HS_Category_Archive_Data::crumbs( $T[26] ),
	'art' => HS_Category_Archive::art( 'heroes', 'https://example.test/p/' ), 'crest' => '', 'crest_base' => 'https://example.test/p/crests/',
	'stats' => array( 'total' => 1514, 'recent' => 5, 'latest' => $now - DAY_IN_SECONDS ),
	'tabs' => HS_Category_Archive_Data::tabs( $T[26], 1514 ), 'rows' => $rows, 'sort' => 'new',
	'sort_urls' => array( 'new' => 'https://example.test/category/novosti/', 'popular' => 'https://example.test/category/novosti/?sort=popular' ),
	'paged' => 1, 'max_pages' => 101, 'page_links' => array( '<span class="page-numbers current">1</span>' ),
	'next_url' => 'https://example.test/category/novosti/page/2/', 'sidebar' => true,
);
$head = HS_Category_Archive_View::head( $page );
check( 1 === substr_count( $head, '<h1' ) && str_contains( $head, 'Новости &lt;b&gt;' ), 'one escaped H1' );
check( str_contains( $head, "1\u{a0}514</b> материалов" ) && str_contains( $head, '<b>5</b> за 30 дней' ) && str_contains( $head, 'обновлено <b>29 ноября</b>' ), 'stats' );
check( str_contains( $head, 'fetchpriority="high"' ) && str_contains( $head, 'aria-current="page">Все' ), 'art is high priority, current tab marked' );
check( str_contains( $head, 'aria-current="page">Все</a>' ) && str_contains( $head, '>Поля сражений</a>' ), 'navigation never compares the listing total with entire related rubrics' );
$vip_heading = HS_Category_Archive::heading( $T[2006], 751, '' );
check( 'VIP-раздел' === $vip_heading['title'] && 'VIP-раздел' === $vip_heading['crumbs'][1]['label'], 'VIP heading and breadcrumb agree' );
check( ! str_contains( $head, 'object-position' ), 'hero line-up keeps its CSS position' );
$class_page = array_merge( $page, array( 'art' => HS_Category_Archive::art( 'class-mage', 'https://example.test/p/' ), 'crest' => 'https://example.test/p/crests/mage.webp', 'title' => 'Маг' ) );
check( (bool) preg_match( '#<div class="hs-cat-head__titlerow"><img class="hs-cat-head__crest"[^>]*><h1 class="hs-cat-head__title">Маг</h1></div>#', HS_Category_Archive_View::head( $class_page ) ), 'class crest sits in the title line' );
$card_page = array_merge( $page, array( 'art' => $wide ) );
check( str_contains( HS_Category_Archive_View::head( $card_page ), 'style="object-position:60% 50%"' ), 'card art focus for phones' );
$list = HS_Category_Archive_View::listing( $page );
check( ! str_contains( $list, '<script>' ) && str_contains( $list, '&lt;script&gt;' ), 'titles are escaped' );
check( str_contains( $list, 'data-month="2026-11"' ) && str_contains( $list, 'data-month="2026-10"' ) && str_contains( $list, '>Ноябрь 2026</div>' ), 'month groups' );
check( str_contains( $list, 'hs-cat-lb--new">Новое' ) && str_contains( $list, 'hs-cat-lb--vip' ) && str_contains( $list, 'hs-cat-row__noimg' ), 'labels and missing image' );
check( 1 === substr_count( $list, 'Поля сражений' ) && str_contains( $list, '>Поля сражений</a>' ), 'only the linked rubric remains beside the date' );
check( str_contains( $list, 'data-next="https://example.test/category/novosti/page/2/" hidden' ) && str_contains( $list, 'Страница 1 из 101' ), 'more button and pages' );
check( str_contains( $list, 'rel="nofollow" >' ) === false && str_contains( $list, '?sort=popular" rel="nofollow">Популярные' ), 'popular link is nofollow' );
// Partner places from «Рекламные места»: nothing without a creative, one row in third place on page 1.
check( ! str_contains( $head . $list, 'data-slot=' ), 'no partner markup without the ad slots plugin' );
$GLOBALS['filters']['hs_ad_slot_html'] = static fn( $html, $slot ) => $html . '<i data-slot="' . $slot . '"></i>';
$head = HS_Category_Archive_View::head( $page );
check( str_contains( $head, '</ul><i data-slot="category_head"></i></div>' ) && str_contains( $head, '<i data-slot="category_tab"></i></div></div></nav>' ), 'sponsor line in the head, partner tab after the tabs' );
$list = HS_Category_Archive_View::listing( $page );
check( 1 === substr_count( $list, 'data-slot="category_row"' ) && 2 === substr_count( strstr( $list, 'data-slot="category_row"', true ), '<article class="hs-cat-row' ), 'partner row in third place' );
check( ! str_contains( HS_Category_Archive_View::listing( array_merge( $page, array( 'paged' => 2 ) ) ), 'data-slot=' ), 'no partner row on later pages' );
unset( $GLOBALS['filters']['hs_ad_slot_html'] );
$page['sort'] = 'popular';
check( ! str_contains( HS_Category_Archive_View::listing( $page ), 'hs-cat-month' ), 'no month groups in popular order' );
$page['rows'] = array(); $page['max_pages'] = 1; $page['next_url'] = '';
$empty = HS_Category_Archive_View::listing( $page );
check( str_contains( $empty, 'пока нет материалов' ) && ! str_contains( $empty, 'hs-cat-pages' ) && ! str_contains( $empty, 'hs-cat-more' ), 'empty rubric' );

// Small formatters.
check( '950' === HS_Category_Archive_View::views( 950 ) && '10,9 тыс.' === HS_Category_Archive_View::views( 10886 ) && '1,2 млн' === HS_Category_Archive_View::views( 1234567 ), 'views' );
check( 'материал' === HS_Category_Archive_View::plural( 21, 'материал', 'материала', 'материалов' ) && 'материалов' === HS_Category_Archive_View::plural( 1514, 'материал', 'материала', 'материалов' ) && 'материала' === HS_Category_Archive_View::plural( 1523, 'материал', 'материала', 'материалов' ) && 'материалов' === HS_Category_Archive_View::plural( 12, 'материал', 'материала', 'материалов' ), 'plural' );
check( '24 ноября 2025' === HS_Category_Archive_View::date( $now - 371 * DAY_IN_SECONDS, $now ), 'year shown for older dates' );

// «Популярные» is a noindex variant; anything else is the normal order.
$_GET['sort'] = 'popular';
check( 'popular' === HS_Category_Archive::sort(), 'sort popular' );
$robots = HS_Category_Archive::robots( array( 'index' => true, 'follow' => true, 'max-image-preview' => 'large' ) );
check( ! empty( $robots['noindex'] ) && ! isset( $robots['index'] ) && ! empty( $robots['follow'] ), 'popular is noindex,follow' );
check( array( 'follow' => 'follow', 'noindex' => 'noindex' ) === HS_Category_Archive::aioseo_robots( array( 'index' => 'index', 'follow' => 'follow' ) ), 'AIOSEO popular is noindex' );
$_GET['sort'] = 'evil<script>';
check( 'new' === HS_Category_Archive::sort() && array( 'index' => true ) === HS_Category_Archive::robots( array( 'index' => true ) ), 'unknown sort ignored' );

// Counters are dropped for the post's rubrics and their parents.
$GLOBALS['transients'] = array( 'hs_cat_stats_2267' => 1, 'hs_cat_stats_2238' => 1, 'hs_cat_stats_26' => 1 );
function wp_get_post_categories( $id, $args ) { return array( 2267 ); }
HS_Category_Archive_Data::forget_post( 5 );
check( array( 'hs_cat_stats_26' ) === array_keys( $GLOBALS['transients'] ), 'forget_post drops child and parent counters' );

// Sidebar follows Newspaper settings: VIP is «no sidebar», other rubrics inherit the global value.
function get_option( $name ) { return 'td_011' === $name ? array( 'tds_category_sidebar_pos' => '', 'tds_tag_sidebar_pos' => $GLOBALS['tag_sidebar'] ?? '', 'category_options' => array( 2006 => array( 'tdc_sidebar_pos' => 'no_sidebar' ) ) ) : false; }
function wp_get_post_tags( $id, $args ) { return array( 4310 ); }
$has_sidebar = new ReflectionMethod( HS_Category_Archive::class, 'has_sidebar' );
check( false === $has_sidebar->invoke( null, $T[2006] ) && true === $has_sidebar->invoke( null, $T[26] ), 'sidebar settings' );

// Hub pages: allowlisted filters, counters with parent rubrics, tabs and URLs.
check( 'meta' === HS_Category_Archive_Hubs::filter( 'viprazdel', 'meta' ) && 'paladin' === HS_Category_Archive_Hubs::filter( 'volnyj', 'paladin' ), 'known filters' );
check( '' === HS_Category_Archive_Hubs::filter( 'viprazdel', 'kolody' ) && '' === HS_Category_Archive_Hubs::filter( 'volnyj', '../x' ) && '' === HS_Category_Archive_Hubs::filter( 'nope', 'meta' ), 'unknown filters fall back to «Все»' );
check( array( 'novosti', 'bluepost', 'new-dopolnenie' ) === HS_Category_Archive_Hubs::filter_rubrics( 'volnyj', 'novosti' ) && array( 'zhrec' ) === HS_Category_Archive_Hubs::filter_rubrics( 'volnyj', 'priest' ) && array() === HS_Category_Archive_Hubs::filter_rubrics( 'volnyj', '' ), 'filter rubrics' );
$tally = HS_Category_Archive_Hubs::tally(
	array(
		1 => array( 'vip', 'meta-game' ),
		2 => array( 'vip', 'mage-hearthstone', 'gajdy-hearthstone' ),
		3 => array( 'vip', 'mage-hearthstone', 'gajdy-hearthstone', 'meta-game' ),
		4 => array( 'vip', 'warrior-hearthstone', 'gajdy-hearthstone' ),
	),
	'viprazdel'
);
check( 4 === $tally[''] && 2 === $tally['meta'] && 3 === $tally['gaidy'] && 0 === $tally['polya'] && 2 === $tally['mage'] && 1 === $tally['warrior'], 'tally: ' . json_encode( $tally ) );
$tabs = HS_Category_Archive_Hubs::tabs( 'viprazdel', $tally, '', 'https://example.test/viprazdel/' );
check( array( 'Все', 'Мета-отчёты', 'Гайды', 'Маг' ) === array_column( $tabs, 'label' ), 'empty filters and single-post classes are hidden: ' . implode( ',', array_column( $tabs, 'label' ) ) );
check( $tabs[0]['current'] && 'https://example.test/viprazdel/?f=meta' === $tabs[1]['url'] && 'mage' === $tabs[3]['crest'] && null === $tabs[3]['count'], 'hub tab URLs and crests' );
$tabs = HS_Category_Archive_Hubs::tabs( 'viprazdel', $tally, 'warrior', 'https://example.test/viprazdel/' );
check( ! $tabs[0]['current'] && 'warrior' === end( $tabs )['crest'] && end( $tabs )['current'], 'the current class stays visible' );
check( 'https://example.test/x/?a=1&f=meta' === HS_Category_Archive_Hubs::url( 'https://example.test/x/?a=1', 'meta' ) && 'https://example.test/x/' === HS_Category_Archive_Hubs::url( 'https://example.test/x/', '' ), 'hub URLs' );
foreach ( HS_Category_Archive_Hubs::HUBS as $hub ) {
	foreach ( $hub['links'] as $link ) {
		check( str_starts_with( $link[2], '/' ) || str_starts_with( $link[2], 'https://' ), 'hub link URL: ' . $link[2] );
	}
}

// Hub markup: lead card, shortcut cards, subscription button, filter strip name.
$hub_page = array_merge(
	$page,
	array(
		'rows' => $rows, 'sort' => 'new', 'paged' => 1, 'max_pages' => 2, 'next_url' => 'https://example.test/volnyj/page/2/',
		'lead' => true, 'tabs_label' => 'Фильтр материалов', 'empty' => 'По этому фильтру пока нет материалов.',
		'cta' => array( 'url' => 'https://boosty.to/kolodahearthstone', 'label' => 'Подписаться <b>', 'note' => 'через Boosty' ),
	)
);
$list = HS_Category_Archive_View::listing( $hub_page );
check( 1 === substr_count( $list, 'hs-cat-lead' ) && (bool) preg_match( '#<article class="hs-cat-row hs-cat-lead">.*?<h2 class="hs-cat-row__title">#s', $list ) && 1 === substr_count( $list, '<h3 class="hs-cat-row__title">' ), 'first row is the lead card with an h2' );
check( strpos( $list, 'hs-cat-lead' ) < strpos( $list, 'hs-cat-month' ), 'lead comes before the month groups' );
$hub_page['paged'] = 2;
check( ! str_contains( HS_Category_Archive_View::listing( $hub_page ), 'hs-cat-lead' ), 'no lead card on page 2' );
$hub_page['paged'] = 1; $hub_page['sort'] = 'popular';
check( ! str_contains( HS_Category_Archive_View::listing( $hub_page ), 'hs-cat-lead' ), 'no lead card in popular order' );
$hub_page['rows'] = array();
check( str_contains( HS_Category_Archive_View::listing( $hub_page ), 'По этому фильтру пока нет материалов.' ), 'hub empty text' );
$head = HS_Category_Archive_View::head( $hub_page );
check( str_contains( $head, 'class="hs-cat-head__btn" href="https://boosty.to/kolodahearthstone" target="_blank" rel="noopener">Подписаться &lt;b&gt;</a>' ) && str_contains( $head, 'aria-label="Фильтр материалов"' ), 'CTA and filter strip' );
check( ! str_contains( HS_Category_Archive_View::head( $page ), 'hs-cat-head__btn' ) && str_contains( HS_Category_Archive_View::head( $page ), 'aria-label="Рубрики"' ), 'category pages keep their header' );
$links = HS_Category_Archive_View::links( HS_Category_Archive_Hubs::HUBS['volnyj']['links'] );
check( str_contains( $links, 'href="https://example.test/hearthstone-top-decks/?hs_mode=volnyj">' ) && str_contains( $links, 'href="https://example.test/archetypes/wild/">' ) && ! str_contains( $links, 'hearthpulse' ) && 0 === substr_count( $links, 'target="_blank"' ) && 2 === substr_count( $links, '<li>' ), 'shortcut cards: both local, the Wild archetypes on the site, nothing in a new tab' );
$external = HS_Category_Archive_View::links( array( array( 'Внешняя', 'Текст', 'https://boosty.to/kolodahearthstone' ) ) );
check( 1 === substr_count( $external, 'target="_blank" rel="noopener"' ), 'an external shortcut card opens in a new tab' );
check( '' === HS_Category_Archive_View::links( array() ), 'no shortcut cards' );

// Hub page 1 with enough rows: lead card plus two smaller cards, then month groups.
$many = array();
foreach ( range( 1, 6 ) as $i ) {
	$many[] = array_merge( $rows[0], array( 'id' => 10 + $i, 'title' => 'Статья ' . $i, 'url' => 'https://example.test/s-' . $i . '/' ) );
}
$hub_page['rows'] = $many; $hub_page['sort'] = 'new'; $hub_page['paged'] = 1;
$list = HS_Category_Archive_View::listing( $hub_page );
check( 1 === substr_count( $list, 'hs-cat-lead' ) && 2 === substr_count( $list, '<article class="hs-cat-card">' ) && 3 === substr_count( $list, '<article class="hs-cat-row">' ), 'lead, two cards, three rows' );
$hub_page['rows'] = array_slice( $many, 0, 5 );
check( 0 === substr_count( HS_Category_Archive_View::listing( $hub_page ), 'hs-cat-card' ), 'five rows: no cards, the list stays plain' );
$hub_page['rows'] = $many;
check( strpos( $list, 'Статья 3' ) < strpos( $list, 'hs-cat-month' ) && strpos( $list, 'hs-cat-month' ) < strpos( $list, 'Статья 4' ), 'cards come before the month groups' );

// Filter strip caption before the class crests.
$hub_page['tabs'] = HS_Category_Archive_Hubs::tabs( 'viprazdel', $tally, '', 'https://example.test/viprazdel/' );
$hub_page['crest_label'] = 'Класс';
$head = HS_Category_Archive_View::head( $hub_page );
check( 1 === substr_count( $head, 'hs-cat-tabs__group' ) && strpos( $head, 'hs-cat-tabs__group' ) < strpos( $head, 'hs-cat-tab--crest' ) && strpos( $head, '?f=gaidy' ) < strpos( $head, 'hs-cat-tabs__group' ), 'class caption sits between type filters and crests' );

// Sidebar: VIP offer with real counts, newest decks with win rate, games and dust.
$offer = HS_Category_Archive_Hubs::vip_offer( 'viprazdel', array( '' => 637, 'meta' => 229, 'gaidy' => 425, 'polya' => 0 ) );
check( array( 'мета-отчётов', 'гайдов', 'Статистика hearthpulse.net' ) === array_column( $offer['items'], 'label' ) && 229 === $offer['items'][0]['n'], 'offer items: ' . implode( ',', array_column( $offer['items'], 'label' ) ) );
$aside = HS_Category_Archive_View::aside( $offer, 'https://example.test/p/crests/', $now );
check( str_contains( $aside, '<b class="hs-cat-offer__n">229</b>' ) && str_contains( $aside, 'class="hs-cat-offer__btn" href="https://boosty.to/kolodahearthstone"' ) && str_contains( $aside, 'aria-labelledby="hs-cat-offer-title"' ), 'VIP offer markup' );
$decks = array(
	'kind'  => 'decks',
	'total' => 1120,
	'links' => HS_Category_Archive_Hubs::HUBS['volnyj']['links'],
	'decks' => array(
		array( 'title' => 'Жрец <Тьмы>', 'url' => 'https://example.test/deck/1/', 'class' => 'priest', 'dust' => 6840, 'wins' => 14, 'losses' => 5, 'time' => $now - DAY_IN_SECONDS ),
		array( 'title' => 'Без статистики', 'url' => 'https://example.test/deck/2/', 'class' => '', 'dust' => 0, 'wins' => 0, 'losses' => 0, 'time' => 0 ),
	),
);
$aside = HS_Category_Archive_View::aside( $decks, 'https://example.test/p/crests/', $now );
check( str_contains( $aside, 'Жрец &lt;Тьмы&gt;' ) && str_contains( $aside, '<b>73,7%</b> побед · 19 игр' ) && str_contains( $aside, "6\u{a0}840 пыли" ) && str_contains( $aside, 'crests/priest.webp' ), 'deck row' );
check( str_contains( $aside, '<span class="hs-cat-deck__meta"></span>' ) && 1 === substr_count( $aside, '<time' ), 'deck without games or date' );
check( str_contains( $aside, "Колоды Вольного · 1\u{a0}120" ) && str_contains( $aside, 'href="https://example.test/hearthstone-top-decks/?hs_mode=volnyj"' ) && str_contains( $aside, 'href="https://example.test/archetypes/wild/"' ) && 0 === substr_count( $aside, 'target="_blank"' ), 'deck block links stay on the site' );
$decks['decks'] = array();
check( '' === HS_Category_Archive_View::aside( $decks, 'https://example.test/p/crests/', $now ) && '' === HS_Category_Archive_View::aside( array(), '', $now ), 'empty deck block is hidden' );
foreach ( HS_Category_Archive_Hub_Decks::CLASSES as $class ) {
	check( in_array( $class, HS_Category_Archive_Data::CLASSES, true ), 'deck class maps to a crest: ' . $class );
}

// Tag pages: the category design; the tabs are the rubrics the tag's posts are filed under (cached),
// the art follows the top rubric, a tag never takes a class crest from a matching slug.
$tag = new WP_Term( 4310, 'truebench <b>', 'truebench', 0, 3 );
$tag->taxonomy = 'post_tag';
check( 'guides' === HS_Category_Archive_Data::art_key( $tag ), 'tag art follows its top rubric: ' . HS_Category_Archive_Data::art_key( $tag ) );
$lonely = new WP_Term( 4311, 'пусто', 'pusto', 0, 0 );
$lonely->taxonomy = 'post_tag';
check( 'rubric' === HS_Category_Archive_Data::art_key( $lonely ) && array() === HS_Category_Archive_Data::tabs( $lonely, 0 ), 'tag without rubrics: the common picture, no tabs' );
$queries = $GLOBALS['wpdb']->tag_queries;
$tabs    = HS_Category_Archive_Data::tabs( $tag, 3 );
check( array( 'Все', 'Гайды и статьи по Hearthstone', 'VIP-раздел', 'Интересные и Фан-колоды', 'Рыцарь смерти', 'Маг', 'Воин' ) === array_column( $tabs, 'label' ), 'tag tabs: ' . implode( ',', array_column( $tabs, 'label' ) ) );
check( $tabs[0]['current'] && 3 === $tabs[0]['count'] && 'https://example.test/tag/truebench/' === $tabs[0]['url'], 'tag is «Все»' );
check( 1 === count( array_filter( $tabs, fn( $t ) => $t['current'] ) ) && array( 'deathknight', 'mage', 'warrior' ) === array_values( array_filter( array_column( $tabs, 'crest' ) ) ), 'class rubrics as crests, nothing else current' );
check( 'https://example.test/category/gajdy-hearthstone/' === $tabs[1]['url'] && null === $tabs[1]['count'] && 3 === $tabs[0]['count'], 'rubric tabs link to the rubric without its total, which would read as a count of the tag' );
check( $queries === $GLOBALS['wpdb']->tag_queries, 'tag rubrics are cached' );
check( array( 'Главная', 'Тег «truebench <b>»' ) === array_column( HS_Category_Archive_Data::crumbs( $tag ), 'label' ) && '' === HS_Category_Archive_Data::crumbs( $tag )[1]['url'], 'tag crumbs' );
$mage_tag = new WP_Term( 4312, 'маг', 'mage-hearthstone', 0, 5 );
$mage_tag->taxonomy = 'post_tag';
check( '' === HS_Category_Archive_Data::class_key( $mage_tag ), 'a tag with a class rubric slug is not a class rubric' );
// Legacy shared term IDs: a tag with the ID of a child rubric must not pick up that rubric's parents.
$shared_tag = new WP_Term( 2267, 'герои', 'geroi', 0, 5 );
$shared_tag->taxonomy = 'post_tag';
check( array() === HS_Category_Archive_Data::ancestors( $shared_tag ) && 2 === count( HS_Category_Archive_Data::crumbs( $shared_tag ) ), 'a tag has no parent rubrics' );
$shared_tag = new WP_Term( 7, 'гайды', 'gajdy', 0, 5 );
$shared_tag->taxonomy = 'post_tag';
check( array( 'Все' ) === array_column( array_filter( HS_Category_Archive_Data::tabs( $shared_tag, 5 ), fn( $t ) => $t['current'] ), 'label' ), 'a rubric tab with the tag ID is not current' );

// Tag header: capitalised title, a description even without one in WordPress, tag counters apart from rubric counters.
$GLOBALS['term_desc'] = array( 26 => '<p>Новостная  лента</p>' );
$heading = HS_Category_Archive::heading( $tag, 3, 'https://example.test/p/crests/' );
check( 'Truebench <b>' === $heading['title'] && 'Гайды по теме «truebench <b>» — все материалы Манакоста с этим тегом.' === $heading['description'] && '' === $heading['crest'], 'tag heading: ' . json_encode( $heading, JSON_UNESCAPED_UNICODE ) );
check( 'С этим тегом пока нет материалов.' === $heading['empty'] && true === $heading['sidebar'] && 'Все' === $heading['tabs'][0]['label'], 'tag empty text, sidebar and tabs' );
$heading = HS_Category_Archive::heading( $T[26], 1514, 'https://example.test/p/crests/' );
check( 'Новости и патчи Hearthstone' === $heading['title'] && 'Новостная лента' === $heading['description'] && ! isset( $heading['empty'] ), 'news heading keeps editorial description' );
check( 'https://example.test/p/crests/mage.webp' === HS_Category_Archive::heading( $T[13], 198, 'https://example.test/p/crests/' )['crest'], 'class rubric keeps its crest' );
$GLOBALS['tag_sidebar'] = 'no_sidebar';
check( false === HS_Category_Archive::heading( $tag, 3, '' )['sidebar'] && true === HS_Category_Archive::heading( $T[26], 1, '' )['sidebar'], 'tag sidebar follows the Newspaper tag setting' );
unset( $GLOBALS['tag_sidebar'] );
$GLOBALS['transients']['hs_tag_stats_4310'] = array( 'total' => 3, 'recent' => 0, 'latest' => $now );
$GLOBALS['transients']['hs_cat_stats_4310'] = array( 'total' => 999, 'recent' => 9, 'latest' => 1 );
check( 3 === HS_Category_Archive_Data::stats( $tag )['total'], 'tag counters have their own cache key' );
$GLOBALS['transients'] = array( 'hs_tag_stats_4310' => 1, 'hs_tag_rubrics_4310' => array(), 'hs_tag_topics_4310' => array(), 'hs_tag_stats_99' => 1 );
HS_Category_Archive_Data::forget_post( 5 );
check( array( 'hs_tag_stats_99' ) === array_keys( $GLOBALS['transients'] ), 'forget_post drops the counters, rubrics and topics of the post tags' );

// Tag page markup and «Популярные» on a tag.
$tag_page = array_merge( $page, HS_Category_Archive::heading( $tag, 3, 'https://example.test/p/crests/' ), array( 'rows' => array(), 'max_pages' => 1, 'next_url' => '', 'sort' => 'new' ) );
$head     = HS_Category_Archive_View::head( $tag_page );
check( str_contains( $head, '<h1 class="hs-cat-head__title">Truebench &lt;b&gt;</h1>' ) && str_contains( $head, '<span aria-current="page">Тег «truebench &lt;b&gt;»</span>' ) && ! str_contains( $head, 'hs-cat-head__crest' ), 'tag head markup' );
check( str_contains( HS_Category_Archive_View::listing( $tag_page ), 'С этим тегом пока нет материалов.' ), 'tag empty list' );
$_GET['sort'] = 'popular';
$GLOBALS['is_category'] = false;
$GLOBALS['is_tag'] = true;
check( ! empty( HS_Category_Archive::robots( array( 'index' => true ) )['noindex'] ), 'popular tag order is noindex' );
$GLOBALS['is_tag'] = false;
check( array( 'index' => true ) === HS_Category_Archive::robots( array( 'index' => true ) ), 'other pages keep their robots' );
unset( $_GET['sort'], $GLOBALS['is_category'], $GLOBALS['is_tag'] );

// Counter queries filter by tag_id on tags and by cat (with child rubrics) on rubrics.
WP_Query::$calls = array();
$GLOBALS['transients'] = array();
HS_Category_Archive_Data::stats( $tag );
HS_Category_Archive_Data::stats( $T[26] );
check( 4 === count( WP_Query::$calls ) && 4310 === ( WP_Query::$calls[0]['tag_id'] ?? 0 ) && ! isset( WP_Query::$calls[0]['cat'] ) && 4310 === ( WP_Query::$calls[1]['tag_id'] ?? 0 ), 'tag counters query the tag' );
check( 26 === ( WP_Query::$calls[2]['cat'] ?? 0 ) && ! isset( WP_Query::$calls[2]['tag_id'] ), 'rubric counters query the rubric' );
check( 7 === HS_Category_Archive_Data::stats( $tag )['total'] && isset( $GLOBALS['transients']['hs_tag_stats_4310'], $GLOBALS['transients']['hs_cat_stats_26'] ), 'counters are cached per taxonomy' );

// «Популярные» sorts the main tag and rubric queries, never feeds or secondary queries.
$_GET['sort'] = 'popular';
foreach ( array( array( 'main' => true, 'tag' => true ), array( 'main' => true, 'category' => true ) ) as $flags ) {
	$q = new WP_Query( null, $flags );
	HS_Category_Archive::order( $q );
	check( 'post_views_count' === ( $q->vars['meta_key'] ?? '' ) && array( 'meta_value_num' => 'DESC', 'date' => 'DESC' ) === ( $q->vars['orderby'] ?? null ), 'popular order: ' . json_encode( $flags ) );
}
foreach ( array( array( 'main' => true, 'tag' => true, 'feed' => true ), array( 'tag' => true ), array( 'main' => true ) ) as $flags ) {
	$q = new WP_Query( null, $flags );
	HS_Category_Archive::order( $q );
	check( array() === $q->vars, 'no popular order: ' . json_encode( $flags ) );
}
$_GET['sort'] = 'new';
$q = new WP_Query( null, array( 'main' => true, 'tag' => true ) );
HS_Category_Archive::order( $q );
check( array() === $q->vars, 'new order keeps the default query' );
unset( $_GET['sort'] );

// A published post that gains or loses a tag or rubric drops the cached counters of exactly those terms.
$GLOBALS['tags'] = array( 4310 => $tag, 4313 => new WP_Term( 4313, 'новый', 'novyj', 0, 1 ) );
$GLOBALS['tags'][4313]->taxonomy = 'post_tag';
$GLOBALS['TT'] = array( 'post_tag' => array( 9310 => 4310, 9313 => 4313 ), 'category' => array( 8267 => 2267, 8026 => 26 ) );
$GLOBALS['posts'] = array( 5 => new WP_Post( 5, 'Запись' ) );
$fresh = static fn() => array( 'hs_tag_stats_4310' => 1, 'hs_tag_rubrics_4310' => 1, 'hs_tag_topics_4310' => 1, 'hs_tag_stats_4313' => 1, 'hs_tag_rubrics_4313' => 1, 'hs_cat_stats_2267' => 1, 'hs_cat_stats_2238' => 1, 'hs_cat_stats_26' => 1 );
$GLOBALS['transients'] = $fresh();
HS_Category_Archive::forget_terms( 5, array(), array( '9313' ), 'post_tag', false, array( '9310' ) );
check( array( 'hs_cat_stats_2267', 'hs_cat_stats_2238', 'hs_cat_stats_26' ) === array_keys( $GLOBALS['transients'] ), 'removed and added tags are dropped: ' . implode( ',', array_keys( $GLOBALS['transients'] ) ) );
$GLOBALS['transients'] = $fresh();
HS_Category_Archive::forget_terms( 5, array(), array( '8267', '8026' ), 'category', false, array( '8026' ) );
check( array( 'hs_tag_stats_4310', 'hs_tag_stats_4313', 'hs_tag_rubrics_4313', 'hs_cat_stats_26' ) === array_keys( $GLOBALS['transients'] ), 'an added rubric and its parent are dropped, an unchanged one is kept; the post tags drop their rubrics and topics, not their counters: ' . implode( ',', array_keys( $GLOBALS['transients'] ) ) );
$GLOBALS['transients'] = $fresh();
HS_Category_Archive::forget_terms( 5, array(), array( '9310' ), 'post_tag', false, array( '9310' ) );
HS_Category_Archive::forget_terms( 5, array(), array( '9313' ), 'post_format', false, array() );
$GLOBALS['posts'][5]->post_status = 'draft';
HS_Category_Archive::forget_terms( 5, array(), array( '9313' ), 'post_tag', false, array() );
HS_Category_Archive::forget_terms( 99, array(), array( '9313' ), 'post_tag', false, array() );
check( $fresh() === $GLOBALS['transients'], 'unchanged terms, other taxonomies, drafts and missing posts keep the caches' );
$GLOBALS['posts'][5]->post_status = 'publish';
$GLOBALS['TT']['post_format'] = array( 9310 => 4310 );
$GLOBALS['transients'] = array( 'hs_cat_stats_4310' => 1, 'hs_tag_stats_4310' => 1 );
HS_Category_Archive::forget_terms( 5, array(), array( '9310' ), 'post_format', false, array() );
check( 2 === count( $GLOBALS['transients'] ), 'a post format with a cached ID is not taken for a rubric or tag' );
$GLOBALS['transients'] = $fresh();
HS_Category_Archive::forget_removed_terms( 5, array( 9310 ), 'post_tag' );
check( ! isset( $GLOBALS['transients']['hs_tag_stats_4310'], $GLOBALS['transients']['hs_tag_rubrics_4310'] ) && isset( $GLOBALS['transients']['hs_tag_stats_4313'] ), 'a tag removed on its own (wp post term remove) is dropped' );

// Search meta of tag pages (IndexPilot): topic words by rubric, a factual description, service tags noindex.
$GLOBALS['transients'] = array();
$seo_tag = static function ( int $id, string $name, string $slug, string $description = '' ): WP_Term {
	$t              = new WP_Term( $id, $name, $slug, 0, 20 );
	$t->taxonomy    = 'post_tag';
	$t->description = $description;
	$GLOBALS['T'][ $id ] = $t;
	return $t;
};
$t20 = $seo_tag( 4320, 'спасители Ульдума', 'spasiteli-ulduma' );
$t21 = $seo_tag( 4321, 'Натиск драконов', 'natisk-drakonov' );
$t22 = $seo_tag( 4322, 'Ровно', 'rovno' );
$home = $seo_tag( 4330, 'home', 'home' );
$described = $seo_tag( 4331, 'Описанный', 'opisannyj', '<p>Свой текст</p>' );
$queries = $GLOBALS['wpdb']->topic_queries;
check( array( 'колоды', 'гайды', 'новости' ) === HS_Category_Archive_Data::tag_topics( $t20 ), 'topics by post count, a tenth of the tag is enough: ' . implode( ',', HS_Category_Archive_Data::tag_topics( $t20 ) ) );
check( $queries + 1 === $GLOBALS['wpdb']->topic_queries, 'topics are cached' );
check( array( 'колоды', 'гайды' ) === HS_Category_Archive_Data::tag_topics( $t21 ), 'less than a tenth of the tag is not a topic' );
check( array( 'гайды', 'колоды', 'новости' ) === HS_Category_Archive_Data::tag_topics( $t22 ), 'ties keep the word order, a post counts once per word: ' . implode( ',', HS_Category_Archive_Data::tag_topics( $t22 ) ) );
check( array( 'гайды' ) === HS_Category_Archive_Data::tag_topics( $tag ), 'one class guide or news post is below the minimum' );
check( '' === HS_Category_Archive_Seo::topics_text( array() ) && 'гайды' === HS_Category_Archive_Seo::topics_text( array( 'гайды' ) ) && 'гайды и новости' === HS_Category_Archive_Seo::topics_text( array( 'гайды', 'новости' ) ) && 'колоды, гайды и новости' === HS_Category_Archive_Seo::topics_text( array( 'колоды', 'гайды', 'новости' ) ), 'topic words read as a list' );

// IndexPilot variables: registered by name, answer only for tag contexts.
$registry = new class() {
	public $vars = array();
	public function register( $name, $callback ) { $this->vars[ $name ] = $callback; }
};
HS_Category_Archive_Seo::variables( $registry );
HS_Category_Archive_Seo::variables( null );
check( array( 'hs_tag_topics', 'hs_tag_summary' ) === array_keys( $registry->vars ), 'variables registered' );
$ctx = static fn( $id, $type = 'term', $subtype = 'post_tag' ) => (object) array( 'type' => $type, 'object_id' => $id, 'subtype' => $subtype, 'page' => 1 );
check( $t20 === HS_Category_Archive_Seo::tag( $ctx( 4320 ) ), 'a tag context resolves to its tag' );
check( null === HS_Category_Archive_Seo::tag( $ctx( 26 ) ), 'a tag context with a rubric ID is not a tag (shared term IDs)' );
check( null === HS_Category_Archive_Seo::tag( $ctx( 4320, 'term', 'category' ) ), 'a rubric context is not a tag page' );
check( null === HS_Category_Archive_Seo::tag( $ctx( 4320, 'post', 'post_tag' ) ) && null === HS_Category_Archive_Seo::tag( 'term' ), 'only term contexts are tag pages' );
check( 'колоды, гайды и новости' === ( $registry->vars['hs_tag_topics'] )( $ctx( 4320 ) ), 'topics variable' );
check( '' === ( $registry->vars['hs_tag_topics'] )( $ctx( 26, 'term', 'category' ) ) && '' === ( $registry->vars['hs_tag_topics'] )( $ctx( 26 ) ) && '' === ( $registry->vars['hs_tag_topics'] )( $ctx( 4320, 'post', 'post' ) ) && '' === ( $registry->vars['hs_tag_summary'] )( null ), 'variables are empty outside tag pages (a rubric with a tag context ID too)' );
$GLOBALS['transients']['hs_tag_stats_4320'] = array( 'total' => 20, 'recent' => 4, 'latest' => $now );
$GLOBALS['transients']['hs_tag_stats_4321'] = array( 'total' => 21, 'recent' => 0, 'latest' => 0 );
$GLOBALS['transients']['hs_tag_stats_4330'] = array( 'total' => 0, 'recent' => 0, 'latest' => 0 );
$GLOBALS['transients']['hs_tag_stats_4310'] = array( 'total' => 3, 'recent' => 0, 'latest' => $now );
check( 'Спасители Ульдума: 20 материалов на Манакосте — колоды, гайды и новости. Последнее обновление — 30 ноября 2026.' === ( $registry->vars['hs_tag_summary'] )( $ctx( 4320 ) ), 'summary: ' . ( $registry->vars['hs_tag_summary'] )( $ctx( 4320 ) ) );
check( 'Натиск драконов: 21 материал на Манакосте — колоды и гайды.' === HS_Category_Archive_Seo::summary( $t21 ), 'summary without a date: ' . HS_Category_Archive_Seo::summary( $t21 ) );
check( 'Truebench <b>: 3 материала на Манакосте — гайды. Последнее обновление — 30 ноября 2026.' === HS_Category_Archive_Seo::summary( $tag ), 'summary of a small tag: ' . HS_Category_Archive_Seo::summary( $tag ) );
check( '' === HS_Category_Archive_Seo::summary( $home ) && '' === HS_Category_Archive_Seo::summary( $described ), 'no summary for an empty tag or one with its own description' );
check( 'Колоды, гайды и новости по теме «спасители Ульдума» — все материалы Манакоста с этим тегом.' === HS_Category_Archive_Seo::intro( $t20 ) && 'Все материалы Манакоста по теме «home».' === HS_Category_Archive_Seo::intro( $home ), 'visible intro' );

// Service tags stay out of the index and the sitemap; everything else keeps IndexPilot's directives.
$index = array( 'index', 'follow', 'max-image-preview:large' );
check( array( 'noindex', 'follow' ) === HS_Category_Archive_Seo::robots( $index, $ctx( 4330 ) ), 'service tag is noindex, follow' );
check( array( 'noindex', 'nofollow' ) === HS_Category_Archive_Seo::robots( array( 'index', 'nofollow' ), $ctx( 4330 ) ), 'a nofollow set in IndexPilot is kept' );
check( $index === HS_Category_Archive_Seo::robots( $index, $ctx( 4320 ) ) && $index === HS_Category_Archive_Seo::robots( $index, null ) && $index === HS_Category_Archive_Seo::robots( $index, $ctx( 4330, 'post', 'post' ) ), 'topic tags and other pages keep their robots' );
$GLOBALS['T'][4332] = new WP_Term( 4332, 'home', 'home', 0, 5 );
check( $index === HS_Category_Archive_Seo::robots( $index, $ctx( 4332, 'term', 'category' ) ), 'a rubric with a service tag slug is not a service tag' );

// Every tag with posts is open, also below IndexPilot's thin-archive threshold (owner decision 2026-12-06);
// a tag closed on purpose, an empty tag and anything without IndexPilot's settings keep IndexPilot's answer.
function get_term_meta( $id, $key, $single ) { return $GLOBALS['term_meta'][ $id ][ $key ] ?? ''; }
$thin        = $seo_tag( 4340, 'дикий зверь', 'dikij-zver' );
$thin->count = 2;
$void        = $seo_tag( 4341, '9 сезон Арены', '9-sezon-areny' );
$void->count = 0;
$ctxp   = static fn( $id, $page ) => (object) array( 'type' => 'term', 'object_id' => $id, 'subtype' => 'post_tag', 'page' => $page );
$closed = array( 'noindex', 'follow' );
$open   = array( 'index', 'follow', 'max-image-preview:large', 'max-snippet:-1', 'max-video-preview:-1' );
check( $closed === HS_Category_Archive_Seo::robots( $closed, $ctx( 4340 ) ), 'without IndexPilot settings a closed tag stays closed' );
require __DIR__ . '/indexpilot-stub.php';
check( $open === HS_Category_Archive_Seo::robots( $closed, $ctx( 4340 ) ), 'a tag with two posts is open' );
check( array( 'index', 'nofollow', 'max-image-preview:large', 'max-snippet:-1', 'max-video-preview:-1' ) === HS_Category_Archive_Seo::robots( array( 'noindex', 'nofollow' ), $ctx( 4340 ) ), 'an opened tag keeps nofollow' );
check( $closed === HS_Category_Archive_Seo::robots( $closed, $ctx( 4341 ) ), 'an empty tag stays closed' );
check( array( 'noindex', 'follow' ) === HS_Category_Archive_Seo::robots( $index, $ctx( 4330 ) ) && array( 'noindex', 'follow' ) === HS_Category_Archive_Seo::robots( $closed, $ctx( 4330 ) ), 'the service tag stays closed' );
check( $closed === HS_Category_Archive_Seo::robots( $closed, $ctx( 26, 'term', 'category' ) ) && $closed === HS_Category_Archive_Seo::robots( $closed, $ctx( 4340, 'post', 'post' ) ), 'rubrics and other pages keep IndexPilot\'s answer' );
$GLOBALS['ip_tag_noindex'] = true;
check( $closed === HS_Category_Archive_Seo::robots( $closed, $ctx( 4340 ) ), 'tags closed in the IndexPilot settings stay closed' );
unset( $GLOBALS['ip_tag_noindex'] );
$GLOBALS['filters']['indexpilot_term_config'] = static fn( $config, $context ) => array( 'noindex' => 4340 === $context->object_id ) + $config;
check( $closed === HS_Category_Archive_Seo::robots( $closed, $ctx( 4340 ) ), 'tags closed through indexpilot_term_config stay closed' );
unset( $GLOBALS['filters']['indexpilot_term_config'] );
$GLOBALS['term_meta'][4340]['_indexpilot_noindex'] = '1';
check( $closed === HS_Category_Archive_Seo::robots( $closed, $ctx( 4340 ) ), 'a tag with its noindex box ticked stays closed' );
unset( $GLOBALS['term_meta'] );
check( $open === HS_Category_Archive_Seo::robots( $closed, $ctxp( 4340, 2 ) ), 'deeper pages of an open tag are open' );
$GLOBALS['ip_index_paged'] = false;
check( $closed === HS_Category_Archive_Seo::robots( $closed, $ctxp( 4340, 2 ) ) && $open === HS_Category_Archive_Seo::robots( $closed, $ctxp( 4340, 1 ) ), 'deeper pages stay closed while IndexPilot closes paged archives' );
unset( $GLOBALS['ip_index_paged'] );
check( $index === HS_Category_Archive_Seo::robots( $index, $ctx( 4340 ) ), 'an open tag is left as it is' );

// Hub header demotes Newspaper's <h1 class="td-logo"> so /volnyj/ and /viprazdel/ keep a single page <h1>.
$td_header_html = '<div class="td-header-sp-logo"><h1 class="td-logo"><a class="td-main-logo" href="https://hs-manacost.ru/"><span class="td-visual-hidden">Манакост Hearthstone</span></a></h1></div><h1 class="hs-cat-head__title">Вольный формат</h1>';
$demoted_header = HS_Category_Archive_Hubs::demote_header_logo( $td_header_html );
check( str_contains( $demoted_header, '<div class="td-logo"><a class="td-main-logo" href="https://hs-manacost.ru/"><span class="td-visual-hidden">Манакост Hearthstone</span></a></div>' ), 'td-logo h1 demoted to div preserving link and accessible text' );
check( 1 === preg_match_all( '/<h1\b/i', $demoted_header ) && str_contains( $demoted_header, '<h1 class="hs-cat-head__title">Вольный формат</h1>' ), 'hub page keeps exactly one <h1>' );

// Run the actual hub query boundary and metadata hooks for each request.
$hub = new WP_Post( 987, 'VIP-раздел' );
$hub->post_type = 'page';
$hub->post_name = 'viprazdel';
$is_category = false;
$transients['hs_cat_hub_viprazdel'] = array( '' => 3 );
$run_vip = static function ( $number, $args = array(), $host = 'hs-manacost.ru' ) {
	global $wp_query, $hub_number, $meta_filters;
	$wp_query = new WP_Query();
	$hub_number = $number;
	$meta_filters = array();
	$_SERVER['HTTP_HOST'] = $host;
	$_SERVER['REQUEST_URI'] = get_pagenum_link( $number ) . ( $args ? '?' . http_build_query( $args ) : '' );
	$_GET = $args;
	HS_Category_Archive_Hubs::prepare();
	return HS_Category_Archive_Hubs::page();
};
$run_vip( 4 );
check( ! empty( $wp_query->flags['404'] ) && 404 === $status && $nocache && ! $meta_filters, 'past last VIP page is an uncached 404 without pagination metadata' );
$vip = $run_vip( 2 );
check( ! HS_Category_Archive_Hubs::is_variant(), 'a real VIP page is not a filter' );
check( 2 === $vip['paged'] && '/viprazdel/page/3/' === $vip['next_url'] && str_contains( HS_Category_Archive_View::listing( $vip ), 'href="/viprazdel/"' ), 'VIP 2 links to root and page 3' );
check( 'https://hs-manacost.ru/viprazdel/page/2/' === $meta_filters['indexpilot_canonical']( '' ), 'VIP page canonical' );
check( 'https://hs-manacost.ru/viprazdel/page/2/' === $meta_filters['get_canonical_url']( '', $hub ) && 'other' === $meta_filters['get_canonical_url']( 'other', $p2 ), 'core canonical scoped to VIP page' );
check( str_contains( $meta_filters['indexpilot_title']( '' ), 'страница 2' ), 'numbered VIP title' );
check( str_contains( $meta_filters['indexpilot_description']( '' ), 'Страница 2' ), 'numbered VIP description' );
check( array( 'index', 'follow' ) === array_slice( $meta_filters['indexpilot_robots']( $closed ), 0, 2 ), 'public VIP pagination index follow' );
$last = $run_vip( 3 );
check( '' === $last['next_url'] && ! str_contains( HS_Category_Archive_View::listing( $last ), '/page/4/' ), 'no link beyond last VIP page' );
foreach ( array( array( 'f' => 'meta' ), array( 'sort' => 'popular' ) ) as $args ) {
	$run_vip( 2, $args );
	check( ! empty( HS_Category_Archive::robots( array() )['noindex'] ) && ! isset( $meta_filters['indexpilot_canonical'] ), 'filtered VIP stays noindex without a paginated canonical' );
	check( in_array( 'noindex', $meta_filters['indexpilot_robots']( $index ), true ), 'IndexPilot also closes VIP filters' );
}
foreach ( array( 'hs-manacost.com', 'test.hs-manacost.ru' ) as $host ) {
	$run_vip( 2, array(), $host );
	check( ! isset( $meta_filters['indexpilot_robots'] ) || $closed === $meta_filters['indexpilot_robots']( $closed ), 'never lift host noindex' );
	check( 'https://hs-manacost.ru/viprazdel/page/2/' === $meta_filters['indexpilot_canonical']( '' ), 'only .ru canonical' );
}
$private_site = true;
$run_vip( 2 );
check( ! isset( $meta_filters['indexpilot_robots'] ), 'respect site-wide noindex even on the production hostname' );
$private_site = false;
$offer = $run_vip( 1 );
check( 'Подписаться на Boosty' === $offer['cta']['label'], 'Without the feed there is no quoted price' );
$GLOBALS['filters']['hs_vip_price_from'] = static fn() => 123;
$offer = $run_vip( 1 );
check( 'Подписаться — от 123 ₽ в месяц' === $offer['cta']['label'], 'The hub uses the price provided by the feed' );
unset( $GLOBALS['filters']['hs_vip_price_from'] );
check( ! $meta_filters && ! HS_Category_Archive_Hubs::is_variant(), 'VIP landing keeps editorial metadata' );
$hub->post_name = 'volnyj';
$hub_number = 2;
check( HS_Category_Archive_Hubs::is_variant(), 'Volnyj deeper pages stay noindex' );

// WP Rocket's remembered pictures: only the ones the page body still shows stay preloaded.
$head = HS_Section_Masthead::head_art( 'meta' );
$hint = static fn( $url, $rest = '' ) => '<link rel="preload" data-rocket-preload as="image" href="' . $url . '"' . $rest . ' fetchpriority="high">';
$stale = $hint( 'https://example.test/wp-content/mu-plugins/hs-manacost-category-archive/art/brann-700.webp' ) . $hint( 'https://example.test/wp-content/mu-plugins/hs-bg-strategies/banner/aberrations.jpg' );
$kept = '<meta property="og:image" content="https://example.test/wp-content/mu-plugins/hs-bg-strategies/banner/aberrations.jpg"><link data-rocket-preload as="style" href="/wp-content/mu-plugins/a.css">' . $hint( 'https://example.test/wp-content/uploads/cover.jpg' ) . $hint( 'https://example.test/wp-content/mu-plugins/x/shown.webp', ' imagesrcset="/wp-content/mu-plugins/x/shown.webp 700w"' );
$body = '</head><body><img src="' . $head['src'] . '"><img src="/x.webp" srcset="/wp-content/mu-plugins/x/shown.webp 700w">';
check( str_contains( $head['src'], '/heads/meta-960.webp' ), 'the meta page has its own picture' );
$own_page = str_replace( 'https://example.test/p/heads/', 'https://example.test/wp-content/mu-plugins/hs-manacost-category-archive/heads/', $body );
check( $kept . $own_page === HS_Section_Masthead::drop_stale_hints( $stale . $kept . $own_page ), 'a page with its own head loses only hints for pictures it does not show' );
$card_page = '</head><body><div class="hs-cat-head__scene"></div><img src="/x.webp" srcset="/wp-content/mu-plugins/x/shown.webp 700w">';
check( $kept . $card_page === HS_Section_Masthead::drop_stale_hints( $stale . $kept . $card_page ), 'so does a page with the art of its card' );
check( $stale . '</head><body>' === HS_Section_Masthead::drop_stale_hints( $stale . '</head><body>' ), 'other pages keep their hints' );
check( null === HS_Section_Masthead::drop_stale_hints( null ), 'a foreign buffer value passes through' );

echo "PASS\n";
