<?php
// New home page without WordPress: only its boundaries are stubbed. Browser tests run on a disposable WordPress.
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
$posts = array();
$GLOBALS['options'] = array();
$GLOBALS['today']   = '2026-12-27';
function check( $ok, $what ) { if ( ! $ok ) { throw new RuntimeException( $what ); } }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { add_filter( $hook, $callback, $priority, $args ); }
function apply_filters( $hook, $value, $deck = null ) { return 'hs_decks_archetype_page' === $hook && in_array( 'Самая копируемая', $deck['names'], true ) ? array( 'art' => 'https://hs-manacost.ru/own.webp' ) : $value; }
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
function wp_date( $format, $at ) { return gmdate( $format, $at ); }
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
function get_posts( $query ) { $GLOBALS['deck_query'] = $query; return $query['post__in'] ? array_values( array_intersect( $query['post__in'], array_keys( $GLOBALS['decks'] ) ) ) : array_keys( $GLOBALS['decks'] ); }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['posts'][ $id ]->meta[ $key ] ?? $GLOBALS['decks'][ $id ][ $key ] ?? ''; }
function get_the_terms( $id, $taxonomy ) { return 'deck_class' !== $taxonomy ? false : array( (object) array( 'name' => $GLOBALS['decks'][ $id ]['class'] ?? 'Маг' ) ); }
#[AllowDynamicProperties]
final class WP_Post {
	public function __construct( array $data ) { foreach ( $data as $key => $value ) { $this->$key = $value; } }
}
/** Newest first, with the category and exclusion rules the module relies on. */
final class WP_Query {
	public array $posts = array();
	public function __construct( array $args ) {
		$GLOBALS['last_query'] = $args;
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
		if ( isset( $args['meta_query']['views'] ) ) {
			$key = $args['meta_query']['views']['key'];
			$views = static fn( $post ) => (int) get_post_meta( $post->ID, $key, true );
			$found = array_filter( $found, $views );
			usort( $found, static fn( $a, $b ) => $views( $b ) <=> $views( $a ) );
		}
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
final class HS_Patch_Archive {
	public static function catalog() { return $GLOBALS['patches'] ?? array(); }
}
final class HS_Archetypes_Data {
	public static function slice( $mode, $rank, $period ) { return array( 'fetched' => time() - $GLOBALS['age'] ); }
	public static function rows( $mode, $rank, $period ) {
		$rows = array();
		foreach ( array( 'up' => array( 5.0, 9.4, 900 ), 'down' => array( 8.0, 6.0, 900 ), 'same' => array( 3.0, 3.0, 900 ), 'rare' => array( 0.1, 9.9, 12 ), 'slight' => array( 4.0, 4.2, 900 ) ) as $slug => list( $patch, $day, $games ) ) {
			$rows[] = array( 'slug' => $slug, 'name' => 'Архетип ' . $slug, 'class' => 'mage', 'pop' => 'day' === $period ? $day : $patch, 'games' => $games );
		}
		return $rows;
	}
}
final class HS_Archetypes_Assets { public static function art( $mode, $slug ) { return 'down' === $slug ? null : array( 'webp' => array( 128 => "https://hs-manacost.ru/$slug.webp" ) ); } }
final class HS_Archetypes_Values { public const CLASSES = array( 'mage' => 'Маг', 'priest' => 'Жрец', 'hunter' => 'Охотник' ); }
class HS_Archetypes_Render_Parts { public static function category_base() { return 'https://hs-manacost.ru/wp-content/mu-plugins/hs-manacost-category-archive/'; }
	public static function plural( $n, $one, $few, $many ) { return $many; }
}
final class Unified_HS_Deck_Visibility { public static function feed_ids( $ids ) { return array_values( array_diff( $ids, array( 904 ) ) ); } }
final class HS_BG_Heroes_Page { public static function disabled() { return $GLOBALS['no_heroes'] ?? false; } }
final class HS_BG_Heroes_Data {
	public const DEFAULT_MMR = 'top50';
	public const DEFAULT_PERIOD = 'week';
	public static function slice( $mmr, $period ) { return array( 'fetched' => time() - $GLOBALS['age'], 'stale' => $GLOBALS['stale'] ?? false, 'heroes' => array_map( static fn( $n ) => array( 'id' => "H$n", 'name' => "Герой $n", 'avg' => 3 + $n / 10 ), range( 1, 5 ) ) ); }
	public static function sort( $heroes ) { return $heroes; }
}
final class HS_BG_Heroes_Render {
	public static function art( $id, $size ) { return "https://hs-manacost.ru/$id.webp"; }
	public static function place( $avg ) { return number_format( $avg, 2, ',', '' ); }
}
final class Unified_HS_Deck_Copy_Events { public static function counts_by_post( $from, $to ) { $GLOBALS['counted_from'] = $from; return $GLOBALS['copied']; } }
$GLOBALS['age']    = HOUR_IN_SECONDS;
$GLOBALS['copied'] = array( 901 => 40, 902 => 30, 903 => 90, 904 => 999, 906 => 999, 910 => 60 );

$code = 'AAECAf0EAA' . str_repeat( 'x', 20 );
$deck = static fn( $title, $winrate, $games ) => array( 'title' => $title, '_deck_code' => $GLOBALS['code'], '_dust_cost' => 12340, '_hs_deck_sort_winrate' => $winrate, '_hs_deck_sort_games' => $games );
$GLOBALS['decks'] = array(
	901 => $deck( 'Лучшая <b>колода</b>', 61.5, 120 ),
	902 => $deck( 'Мало игр', 90.0, 8 ),
	903 => $deck( 'Самая копируемая', 55.0, 300 ),
	904 => $deck( 'Скрытая из ленты', 99.0, 900 ),
	905 => $deck( 'Без копирований', 52.0, 300 ),
	907 => array( 'class' => 'Жрец' ) + $deck( 'Другой класс', 64.0, 45 ),
	908 => array( 'class' => 'Охотник' ) + $deck( 'Слабая', 48.0, 900 ),
	910 => $deck( 'Самая копируемая', 50.0, 10 ),
	906 => array( '_deck_code' => '"><script>' ) + $deck( 'Сломанный код', 99.0, 900 ),
);
$kinds = array( array( 'polya-srazhenij' ), array( 'gajdy-hearthstone', 'mage-hearthstone' ), array( 'novosti' ), array( 'volnyj-rezhim' ), array( 'vip', 'gajdy-hearthstone' ), array( 'new-player-hearthstone' ) );
for ( $id = 200; $id > 80; $id-- ) {
	$GLOBALS['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'meta' => array( 'post_views_count_7_day_total' => $id ), 'post_name' => "p$id", 'post_date' => date( 'Y-m-d', strtotime( '2026-12-26' ) - ( 200 - $id ) * 86400 ), 'post_title' => "Статья $id <i>&amp; \"разбор\"</i>", 'terms' => $kinds[ $id % 6 ] ) );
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
$popular = HS_New_Home_Today::popular( $day );
check( array( 903, 902 ) === array_column( $popular, 'id' ), 'Popular decks: by copies of seven days, each name once, without the deck of the day, hidden, broken and never copied ones' );
check( '2026-12-21' === $GLOBALS['counted_from'] && '30 days ago' === $GLOBALS['deck_query']['date_query'][0]['after'], 'Copies of seven days, decks of a month' );
check( 'https://hs-manacost.ru/own.webp' === HS_New_Home_Today::deck_art( $popular[0] ) && str_ends_with( HS_New_Home_Today::deck_art( $popular[1] ), '/art/class-mage.webp' ), 'A popular deck shows the art of its archetype, else the hero of its class' );
check( false === $GLOBALS['deck_query']['has_password'] && 'publish' === $GLOBALS['deck_query']['post_status'], 'Only public decks' );
$meta = HS_New_Home_Today::meta();
check( array( 'Архетип up', 'Архетип down', 'Архетип slight' ) === array_column( $meta['rows'], 'name' ), 'Meta: largest changes first, unchanged and rare ones left out' );
check( 'https://hs-manacost.ru/up.webp' === $meta['rows'][0]['image'] && str_ends_with( $meta['rows'][1]['image'], '/art/class-mage.webp' ), 'An archetype without art shows the hero of its class, never a crest' );
check( array( 'Герой 1', 'Герой 2', 'Герой 3' ) === array_column( HS_New_Home_Today::heroes()['rows'], 'name' ), 'Three best heroes' );
$note = static function ( int $age, bool $stale = false ): array {
	$GLOBALS['age']   = $age;
	$GLOBALS['stale'] = $stale;
	preg_match_all( '~hsh-stats__body.+?<p class="hsh-note">([^<]+)</p>~', HS_New_Home_Render::page(), $found );
	return $found[1];
};
$on   = static fn( int $age ): string => ' · данные на ' . gmdate( 'j F', time() - $age );
$old  = 50 * HOUR_IN_SECONDS;
check( array( 'Доля игр за сутки и за патч', 'Среднее место за 7 дней · топ-50%' ) === $note( DAY_IN_SECONDS ), 'Fresh numbers need no date' );
check( array( 'Доля игр за сутки и за патч' . $on( $old ), 'Среднее место за 7 дней · топ-50%' ) === $note( $old ), 'A day of games is dated after a day and a half' );
check( str_ends_with( $note( $old, true )[1], $on( $old ) ) && str_ends_with( $note( 4 * DAY_IN_SECONDS )[1], $on( 4 * DAY_IN_SECONDS ) ), 'A week of games is dated when its source is stale or after three days' );
check( array() === $note( 8 * DAY_IN_SECONDS ), 'Numbers of last week leave the page' );
$GLOBALS['age']       = HOUR_IN_SECONDS;
$GLOBALS['no_heroes'] = true;
check( array() === HS_New_Home_Today::heroes()['rows'], 'No heroes module: no heroes' );
$GLOBALS['no_heroes'] = false;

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
check( ! str_contains( $html, '/crests/' ), 'No class crests in place of art' );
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

// A Tavern Brawl is over in a week: only the news keep it.
$all              = $GLOBALS['posts'];
$GLOBALS['posts'] = array();
for ( $id = 360; $id > 300; $id-- ) {
	$GLOBALS['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'meta' => array( 'post_views_count_7_day_total' => $id ), 'post_name' => "p$id", 'post_date' => date( 'Y-m-d', strtotime( '2026-12-26' ) - intdiv( 360 - $id, 3 ) * 86400 ), 'post_title' => "Статья $id", 'terms' => array( $id % 2 ? 'pot' : 'arena-hearthstone' ) ) );
}
$sections = HS_New_Home_Posts::sections();
$modes    = static fn( string $key ): array => array_values( array_unique( array_column( $sections[ $key ], 'mode' ) ) );
check( array( 'brawl' ) === $modes( 'news' ) && array( 'arena' ) === $modes( 'picks' ) && array( 'arena' ) === $modes( 'missed' ), 'A finished Tavern Brawl is not recommended' );
$GLOBALS['posts'] = $all;

// The first six, mode shelves and eight weekly picks precede the recommendations.
$GLOBALS['posts'] = array();
foreach ( array(
	'arena-hearthstone' => 14,
	'novosti'           => 7,
	'bluepost'          => 1,
	'polya-srazhenij'   => 6,
	'vip'               => 5,
	'mage-hearthstone'  => 2,
) as $slug => $count ) {
	for ( $n = 0; $n < $count; $n++ ) {
		$id = 500 - count( $GLOBALS['posts'] );
		$GLOBALS['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_name' => "p$id", 'post_date' => '2026-12-20', 'post_title' => "Статья $id", 'terms' => array( $slug ) ) );
		if ( 'arena-hearthstone' === $slug ) {
			$GLOBALS['posts'][ $id ]->meta['post_views_count_7_day_total'] = $id;
		}
	}
}
$GLOBALS['posts'][473]->meta['post_views_count_7_day_total'] = 250;
$GLOBALS['posts'][475]->meta['post_views_count_7_day_total'] = 5;
$sections = HS_New_Home_Posts::sections();
$visible  = array_slice( $sections['missed'], 0, 4 );
check( ! in_array( 'news', array_column( $sections['missed'], 'mode' ), true ), 'Old announcements never replace unread guides' );
check( 473 === $visible[0]['id'], 'Weekly reader demand brings the more popular BG guide first' );
check( 'std' === $visible[1]['mode'], 'A different mode before another BG guide' );
check( ! in_array( true, array_column( $visible, 'vip' ), true ), 'Four open guides available even without view counters' );
check( 8 === count( $sections['picks'] ), 'Weekly picks still have a second page' );
$GLOBALS['patches'] = array(
	'38.2' => array( 'date' => '2026-12-21', 'modes' => array( 'bg' ) ),
	'38.1' => array( 'date' => '2026-12-15', 'modes' => array( 'hs' ) ),
	'38.3' => array( 'date' => '2026-12-30', 'modes' => array( 'hs' ) ),
);
$GLOBALS['posts'][475]->post_date = '2026-12-21';
$ranked = HS_New_Home_Posts::sections()['missed'];
check( 475 === $ranked[0]['id'], 'A current BG guide beats a popular guide from before the balance change' );
check( 'std' === $ranked[1]['mode'] && empty( $ranked[1]['previous_patch'] ), 'A BG patch and future releases do not age Standard guides' );
check( ! empty( array_column( $ranked, 'previous_patch', 'id' )[473] ), 'A previous patch is a fallback even after personalization' );
$GLOBALS['patches'] = array();
unset( $GLOBALS['posts'][487]->meta, $GLOBALS['posts'][488]->meta, $GLOBALS['posts'][489]->meta );
$sections = HS_New_Home_Posts::sections();
check( in_array( 490, array_column( $sections['missed'], 'id' ), true ), 'A popular article in an incomplete weekly batch remains available' );
$GLOBALS['posts'] = $all;

// A deck whose class the site does not know still becomes the deck of the day, without art.
$known            = $GLOBALS['decks'];
$GLOBALS['decks'] = array( 909 => array( 'class' => 'Неизвестный' ) + $deck( 'Без класса', 60.0, 200 ) );
$plain            = HS_New_Home_Render::page();
check( '' === HS_New_Home_Today::deck()['class'] && str_contains( $plain, '<article class="hsh-daily"><h3>' ), 'A deck without a class stands without art' );
$GLOBALS['decks'] = $known;

// An empty site still gives a page.
$all              = $GLOBALS['posts'];
$GLOBALS['posts'] = array();
$GLOBALS['decks'] = array();
$GLOBALS['age']   = 9 * DAY_IN_SECONDS;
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

require __DIR__ . '/sidebar.php';
echo "PASS\n";
