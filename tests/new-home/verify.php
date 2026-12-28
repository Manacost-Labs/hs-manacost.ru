<?php
// New home page without WordPress: only its boundaries are stubbed. Browser tests run on a disposable WordPress.
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
$posts = array();
$GLOBALS['options'] = array();
$GLOBALS['today']   = '2026-12-27';
function check( $ok, $what ) { if ( ! $ok ) { throw new RuntimeException( $what ); } }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { add_filter( $hook, $callback, $priority, $args ); }
function apply_filters( $hook, $value ) { return $value; }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function home_url( $path = '' ) { return 'https://hs-manacost.ru' . $path; }
function plugin_dir_url( $file ) { return 'https://hs-manacost.ru/wp-content/mu-plugins/' . basename( dirname( $file ) ) . '/'; }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function current_datetime() { return new DateTimeImmutable( $GLOBALS['today'] ); }
function date_i18n( $format ) { return date( $format, strtotime( $GLOBALS['today'] ) ); }
function number_format_i18n( $v ) { return number_format( $v, 0, ',', ' ' ); }
function wp_list_pluck( $rows, $key ) { return array_map( static fn( $row ) => $row->$key, $rows ); }
function wp_clear_scheduled_hook( $hook ) { $GLOBALS['cleared'][] = $hook; }
function rocket_clean_domain() { $GLOBALS['cleaned'] = ( $GLOBALS['cleaned'] ?? 0 ) + 1; }
function wp_create_nonce( $action ) { return 'nonce-' . $action; }
function is_preview() { return false; }
function is_customize_preview() { return false; }
function is_front_page() { return $GLOBALS['front'] ?? false; }
function is_paged() { return false; }
function get_query_var( $name, $default = '' ) { return $GLOBALS['query_vars'][ $name ] ?? $default; }
function get_permalink( $post ) { return 'https://hs-manacost.ru/p' . ( is_object( $post ) ? $post->ID : $post ) . '/'; }
function get_the_title( $post ) { return is_object( $post ) ? $post->post_title : $GLOBALS['decks'][ $post ]['title']; }
function get_the_date( $format, $post ) { return date( $format, strtotime( $post->post_date ) ); }
function get_post_thumbnail_id( $post ) { return 0; }
function get_the_category( $id ) { return array_map( static fn( $slug ) => (object) array( 'slug' => $slug ), $GLOBALS['posts'][ $id ]->terms ); }
function update_post_thumbnail_cache( $query ) {}
function update_object_term_cache( $ids, $type ) {}
function get_posts( $query ) { $GLOBALS['deck_query'] = $query; return array_keys( $GLOBALS['decks'] ); }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['decks'][ $id ][ $key ] ?? ''; }
function get_the_terms( $id, $taxonomy ) { return array( (object) array( 'name' => $GLOBALS['decks'][ $id ]['class'] ?? 'Маг' ) ); }
#[AllowDynamicProperties]
final class WP_Post {
	public function __construct( array $data ) { foreach ( $data as $key => $value ) { $this->$key = $value; } }
}
/** Newest first, with the category and exclusion rules the module relies on. */
final class WP_Query {
	public array $posts = array();
	public function __construct( array $args ) {
		$found = array_filter(
			$GLOBALS['posts'],
			static function ( WP_Post $post ) use ( $args ): bool {
				if ( in_array( $post->ID, $args['post__not_in'], true ) || ( isset( $args['post_name__in'] ) && ! in_array( $post->post_name, $args['post_name__in'], true ) ) ) {
					return false;
				}
				if ( isset( $args['date_query'] ) && strtotime( $post->post_date ) < strtotime( $GLOBALS['today'] . ' -' . str_replace( ' ago', '', $args['date_query'][0]['after'] ) ) ) {
					return false;
				}
				foreach ( $args['tax_query'] as $rule ) {
					if ( ( 'IN' === $rule['operator'] ) !== (bool) array_intersect( $rule['terms'], $post->terms ) ) {
						return false;
					}
				}
				return true;
			}
		);
		if ( isset( $args['post_name__in'] ) ) {
			usort( $found, static fn( $a, $b ) => array_search( $a->post_name, $args['post_name__in'], true ) <=> array_search( $b->post_name, $args['post_name__in'], true ) );
		}
		$this->posts = array_slice( array_values( $found ), 0, $args['posts_per_page'] );
	}
}
final class Manacost_Cache_Purge { public static function purge_after_ad_slots_change() { $GLOBALS['edges'] = ( $GLOBALS['edges'] ?? 0 ) + 1; } }
// The neighbours whose numbers the page shows.
final class HS_Archetypes_Page {
	public static function disabled() { return false; }
	public static function detail_path( $mode, $slug ) { return "/archetypes/$slug/"; }
	public static function purge( $paths ) { $GLOBALS['purged'] = $paths; }
}
final class HS_Archetypes_Data {
	public static function rows( $mode, $rank, $period ) {
		$rows = array();
		foreach ( array( 'up' => array( 5.0, 9.4, 900 ), 'down' => array( 8.0, 6.0, 900 ), 'same' => array( 3.0, 3.0, 900 ), 'rare' => array( 0.1, 9.9, 12 ), 'slight' => array( 4.0, 4.2, 900 ) ) as $slug => list( $patch, $day, $games ) ) {
			$rows[] = array( 'slug' => $slug, 'name' => 'Архетип ' . $slug, 'class' => 'mage', 'pop' => 'day' === $period ? $day : $patch, 'games' => $games );
		}
		return $rows;
	}
}
final class HS_Archetypes_Assets { public static function art( $mode, $slug ) { return array( 'webp' => array( 128 => "https://hs-manacost.ru/$slug.webp" ) ); } }
final class HS_Archetypes_Values { public const CLASSES = array( 'mage' => 'Маг', 'priest' => 'Жрец', 'hunter' => 'Охотник' ); }
class HS_Archetypes_Render_Parts { public static function category_base() { return 'https://hs-manacost.ru/wp-content/mu-plugins/hs-manacost-category-archive/'; }
	public static function crest_url( $class ) { return "https://hs-manacost.ru/crest-$class.webp"; }
	public static function plural( $n, $one, $few, $many ) { return $many; }
}
final class Unified_HS_Deck_Visibility { public static function feed_ids( $ids ) { return array_values( array_diff( $ids, array( 904 ) ) ); } }

$code = 'AAECAf0EAA' . str_repeat( 'x', 20 );
$deck = static fn( $title, $winrate, $games, $copies ) => array( 'title' => $title, '_deck_code' => $GLOBALS['code'], '_dust_cost' => 12340, '_hs_deck_sort_winrate' => $winrate, '_hs_deck_sort_games' => $games, '_deck_copies' => $copies );
$GLOBALS['decks'] = array(
	901 => $deck( 'Лучшая <b>колода</b>', 61.5, 120, 40 ),
	902 => $deck( 'Мало игр', 90.0, 8, 30 ),
	903 => $deck( 'Самая копируемая', 55.0, 300, 90 ),
	904 => $deck( 'Скрытая из ленты', 99.0, 900, 999 ),
	905 => $deck( 'Без копирований', 52.0, 300, 0 ),
	907 => array( 'class' => 'Жрец' ) + $deck( 'Другой класс', 64.0, 45, 0 ),
	908 => array( 'class' => 'Охотник' ) + $deck( 'Слабая', 48.0, 900, 0 ),
	906 => array( '_deck_code' => '"><script>' ) + $deck( 'Сломанный код', 99.0, 900, 999 ),
);
$kinds = array( array( 'polya-srazhenij' ), array( 'gajdy-hearthstone', 'mage-hearthstone' ), array( 'novosti' ), array( 'volnyj-rezhim' ), array( 'vip', 'gajdy-hearthstone' ), array( 'new-player-hearthstone' ) );
for ( $id = 200; $id > 80; $id-- ) {
	$GLOBALS['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_name' => "p$id", 'post_date' => date( 'Y-m-d', strtotime( '2026-12-26' ) - ( 200 - $id ) * 86400 ), 'post_title' => "Статья $id <i>&amp; \"разбор\"</i>", 'terms' => $kinds[ $id % 6 ] ) );
}
$GLOBALS['posts'][178]->terms[]   = 'volnyj-rezhim';
$GLOBALS['posts'][90]->post_name  = 'gajd-kak-nachat-igrat-hearthstone';
$GLOBALS['posts'][198]->post_title = '(Обновлено) Патч 37.2';

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-new-home.php';

// Captions.
check( 'bg' === HS_New_Home_Labels::mode( array( 'vip', 'polya-srazhenij' ) ) && 'news' === HS_New_Home_Labels::mode( array( 'polya-srazhenij', 'novosti' ) ), 'Mode comes from the most telling category' );
check( 'Маг' === HS_New_Home_Labels::topic( array( 'gajdy-hearthstone', 'mage-hearthstone' ), 'Гайд' ), 'A class guide is captioned by its class' );
check( 'Баланс' === HS_New_Home_Labels::topic( array( 'novosti' ), 'Обновление 37.2.2: нерфы' ) && 'Патч' === HS_New_Home_Labels::topic( array( 'novosti' ), 'Обновление 37.2' ), 'News topics' );
check( '' === HS_New_Home_Labels::kind( array( 'novosti' ), 'Патч' ) && 'Аналитика' === HS_New_Home_Labels::kind( array( 'meta-game' ), 'Мета' ), 'Kinds' );

// Events leave by date.
$titles = static fn( string $day ): array => array_column( HS_New_Home_Promo::events( $day ), 'title' );
check( in_array( 'Зимний покров', $titles( '2026-12-29' ), true ) && ! in_array( 'Зимний покров', $titles( '2026-12-30' ), true ), 'An event shows through its last day' );
check( array() === $titles( '2030-01-01' ), 'No event outlives its dates' );
foreach ( array( '2026-12-20', '2026-12-30' ) as $day ) {
	foreach ( HS_New_Home_Promo::events( $day ) as $event ) {
		check( 1 === preg_match( '~^/[a-z0-9-]+/#[a-z-]+(:\~:text=[A-Za-z0-9%._\~-]+)?$~', $event['path'] ), 'An event opens its own part of the article: ' . $event['path'] );
	}
}

// Numbers.
$day = HS_New_Home_Today::deck();
check( 901 === $day['id'] && 'mage' === $day['class'] && 'Лучшая колода' === $day['title'], 'Deck of the day: most reliable of its class, visible in the feed, valid code' );
$turns = array();
foreach ( array( '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01' ) as $date ) {
	$GLOBALS['today'] = $date;
	$turns[]          = HS_New_Home_Today::deck()['id'];
}
$GLOBALS['today'] = '2026-12-27';
check( array( 907, 901, 907, 901, 907 ) === $turns, 'Decks of other classes take turns by day, over the New Year too, without weak ones: ' . implode( ',', $turns ) );
check( array( 903, 902 ) === array_column( HS_New_Home_Today::popular( 901 ), 'id' ), 'Popular decks: by copies, without the deck of the day, hidden, broken and never copied ones' );
check( false === $GLOBALS['deck_query']['has_password'] && 'publish' === $GLOBALS['deck_query']['post_status'], 'Only public decks' );
check( array( 'Архетип up', 'Архетип down', 'Архетип slight' ) === array_column( HS_New_Home_Today::meta(), 'name' ), 'Meta: largest changes first, unchanged and rare ones left out' );
check( array() === HS_New_Home_Today::heroes(), 'No heroes module: no heroes' );

// Whole page.
$html = HS_New_Home_Render::page();
$dom  = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
$xp  = new DOMXPath( $dom );
$ids = array();
foreach ( $xp->query( '//article[@data-id]' ) as $card ) {
	$ids[] = $card->getAttribute( 'data-id' );
	check( 1 === $xp->query( './/button[@data-hsh-save][@aria-pressed="false"][@aria-label]', $card )->length, 'Every article has a named bookmark button' );
	check( 1 === $xp->query( './a', $card )->length && 0 === $xp->query( './a//button', $card )->length, 'The button is not inside the link' );
}
check( count( $ids ) > 40 && count( $ids ) === count( array_unique( $ids ) ), 'Every article shows once' );
check( array_slice( $ids, 0, 6 ) === array( '200', '199', '198', '197', '196', '195' ), 'The newest articles come first' );
$shelf = static fn( string $key ): array => array_map( static fn( $card ) => (int) $card->getAttribute( 'data-id' ), iterator_to_array( $xp->query( '//section[contains(@class,"hsh-shelf--' . $key . '")]//article' ), false ) );
check( in_array( 178, $shelf( 'wild' ), true ), 'A new Wild guide for subscribers stands in the Wild section' );
foreach ( array( 'wild' => 75, 'bg' => 45, 'std' => 45, 'news' => 45, 'picks' => 30, 'missed' => 45 ) as $key => $days ) {
	check( $shelf( $key ) && 201 - min( $shelf( $key ) ) <= $days, "Section $key has no article older than $days days" );
}
check( ! str_contains( $html, '<i>' ) && str_contains( $html, 'Статья 200 &amp; &quot;разбор&quot;' ) && ! str_contains( $html, '<script' ), 'Titles are plain escaped text' );
check( str_contains( $html, '>Патч 37.2<' ), 'The «(Обновлено)» mark is dropped' );
check( 1 === $xp->query( '//h1' )->length && 'main' === $dom->getElementById( 'hs-home' )->nodeName, 'One main heading inside the main region' );
$seen = array();
foreach ( $xp->query( '//*[@id]' ) as $node ) {
	check( ! isset( $seen[ $node->getAttribute( 'id' ) ] ), 'Duplicate id ' . $node->getAttribute( 'id' ) );
	$seen[ $node->getAttribute( 'id' ) ] = true;
}
foreach ( array( 'aria-labelledby', 'aria-controls' ) as $name ) {
	foreach ( $xp->query( "//*[@$name]" ) as $node ) {
		check( isset( $seen[ $node->getAttribute( $name ) ] ), $name . ' points at an element: ' . $node->getAttribute( $name ) );
	}
}
foreach ( $xp->query( '//*[local-name()="use"]' ) as $use ) {
	check( isset( $seen[ substr( $use->getAttribute( 'href' ), 1 ) ] ), 'Icon exists: ' . $use->getAttribute( 'href' ) );
}
check( ! str_contains( $html, '"hsh-new"' ), 'No «Новое» plate on the first cover' );
check( 3 === $xp->query( '//button[@data-hsh-copy="' . $code . '"]' )->length, 'Deck of the day and two popular decks can be copied' );
check( '901' === $xp->query( '//*[contains(@class,"hsh-daily")]//button[@data-hsh-copy]' )->item( 0 )->getAttribute( 'data-deck' ) && 'nonce-hs_decks_nonce' === $xp->query( '//main' )->item( 0 )->getAttribute( 'data-copies' ), 'A copy is counted for its deck by the feed counter' );
check( str_contains( $xp->query( '//*[contains(@class,"hsh-daily")]' )->item( 0 )->getAttribute( 'style' ), '/hs-manacost-category-archive/art/class-mage.webp' ), 'The deck of the day stands over the hero of its class' );
preg_match( '~const CLASSES = array\((.+?)\);~s', file_get_contents( dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-archetypes/values.php' ), $classes );
preg_match_all( "~'([a-z]+)'~", $classes[1], $classes );
check( 11 === count( $classes[1] ), 'All classes are read' );
foreach ( $classes[1] as $class ) {
	check( is_readable( dirname( __DIR__, 2 ) . "/wordpress/mu-plugins/hs-manacost-category-archive/art/class-$class.webp" ), 'Class art exists: ' . $class );
}
check( '90' === $xp->query( '//section[contains(@class,"hsh-shelf--starter")]//article' )->item( 0 )->getAttribute( 'data-id' ), 'First steps start with the chosen article' );
check( 2 === $xp->query( '//dialog' )->length, 'Events and bookmarks open in dialogs' );
$events = $xp->query( '//dialog[@data-hsh-dialog="events"]' )->item( 0 );
check( 4 === $xp->query( './a[@class="hsh-event"]', $events )->length && 0 === $xp->query( './/img', $events )->length, 'The events window is a plain list' );
$paths = json_decode( $xp->query( '//button[@data-hsh-random]' )->item( 0 )->getAttribute( 'data-hsh-random' ), true );
check( $paths && array_filter( $paths, static fn( $path ) => str_starts_with( $path, '/p' ) ) === $paths, 'Random articles are paths of this site' );

// A quiet time: old articles leave their sections instead of standing there as new.
foreach ( array( 28 => array( 'picks', 'missed' ), 60 => array( 'picks', 'bg', 'vip', 'std', 'news', 'missed' ), 80 => array( 'picks', 'bg', 'vip', 'std', 'news', 'missed', 'wild' ) ) as $days => $empty ) {
	$GLOBALS['today'] = gmdate( 'Y-m-d', strtotime( '2026-12-26' ) + $days * DAY_IN_SECONDS );
	$sections         = HS_New_Home_Posts::sections();
	$gone             = array_keys( array_filter( array_diff_key( $sections, array( 'pool' => 1 ) ), static fn( $items ) => ! $items ) );
	sort( $empty );
	sort( $gone );
	check( $empty === $gone, "Empty sections $days days after the last article: " . implode( ',', $gone ) );
}
$GLOBALS['today'] = '2026-12-27';

// A deck whose class the site does not know still becomes the deck of the day, without art.
$known            = $GLOBALS['decks'];
$GLOBALS['decks'] = array( 909 => array( 'class' => 'Неизвестный' ) + $deck( 'Без класса', 60.0, 200, 0 ) );
$plain            = HS_New_Home_Render::page();
check( '' === HS_New_Home_Today::deck()['class'] && str_contains( $plain, '<article class="hsh-daily"><h3>' ) && ! str_contains( $plain, 'art/class-' ), 'A deck without a class stands without art' );
$GLOBALS['decks'] = $known;

// An empty site still gives a page.
$all              = $GLOBALS['posts'];
$GLOBALS['posts'] = array();
$GLOBALS['decks'] = array();
$GLOBALS['today'] = '2030-01-01';
$bare             = HS_New_Home_Render::page();
check( str_contains( $bare, '<h1>' ) && ! str_contains( $bare, 'data-hsh-dialog="events"' ) && ! str_contains( $bare, 'data-hsh-random' ) && ! str_contains( $bare, 'hsh-front' ), 'Sections without data are left out' );
$GLOBALS['posts'] = $all;

// Switch: both links, one script that knows where it is.
$icon  = static fn( string $name ): string => "<i>$name</i>";
$links = HS_New_Home_Switch::links( $icon );
check( str_contains( $links, 'data-hs-home="new" href="https://hs-manacost.ru/glavnaya/" title="Новая главная" aria-label="Новая главная">Новая<' ) && str_contains( $links, 'data-hs-home="old" href="https://hs-manacost.ru/" title="Старая главная" aria-label="Старая главная">Старая<' ), 'Links to both home pages' );
check( str_contains( $links, '<i>home</i>' ) && str_contains( $links, 'role="group"' ), 'The switch is one named group' );
$script = static function (): string { ob_start(); HS_New_Home_Switch::script(); return (string) ob_get_clean(); };
check( str_contains( $script(), "here = 'other'" ) && ! str_contains( $script(), '__' ), 'The script is complete on an inner page' );
$GLOBALS['front'] = true;
check( str_contains( $script(), "here = 'old'" ), 'The present home page' );
$_GET['td_action'] = 'tdc_edit';
check( '' === $script(), 'tagDiv Composer opens the present home page itself' );
unset( $_GET['td_action'] );
$GLOBALS['options'][ HS_New_Home_Page::DISABLE_OPTION ] = '1';
check( '' === $script() && '' === HS_New_Home_Switch::links( $icon ), 'Switched off: no links and no script' );
HS_New_Home_Page::switched();
check( array( HS_New_Home_Page::CRON ) === $GLOBALS['cleared'] && 1 === $GLOBALS['cleaned'] && 1 === $GLOBALS['edges'], 'Switching off stops the refresh and drops cached pages here and on the edges' );
HS_New_Home_Page::purge();
check( array( '/glavnaya/' ) === $GLOBALS['purged'], 'The refresh drops only this page' );
check( array( 'x', 'hs-home-choice' ) === HS_New_Home_Switch::keep( array( 'x' ) ) && array( 'x', '/hs-new-home/' ) === HS_New_Home_Page::exclude( array( 'x' ) ), 'The optimizers leave the scripts alone' );
echo "PASS\n";
