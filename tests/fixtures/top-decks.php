<?php
// «Топ колоды» pages: rating redirects, page paths, models and escaped hub markup with WordPress stubbed.
define( 'ABSPATH', '/' );
define( 'MINUTE_IN_SECONDS', 60 );

function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return preg_match( '#^(https?:)?/#', (string) $v ) ? htmlspecialchars( (string) $v, ENT_QUOTES ) : ''; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d, ',', "\u{a0}" ); }
function wp_date( $format, $ts = null ) { $months = array( 1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря' ); $d = new DateTime( '@' . $ts ); $d->setTimezone( new DateTimeZone( 'Europe/Moscow' ) ); return str_replace( 'F', $months[ (int) $d->format( 'n' ) ], $d->format( str_replace( 'F', '\\F', $format ) ) ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function plugin_dir_url( $file ) { return 'https://example.test/heads/'; }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function get_term_by( $field, $value, $tax ) { return 'mage-hearthstone' === $value ? new WP_Term( 13, 'Маг', 'mage-hearthstone' ) : false; }
function get_term_link( $t ) { return 'https://example.test/category/gajdy-hearthstone/' . $t->slug . '/'; }
class WP_Term { public $term_id; public $name; public $slug; public function __construct( $id, $name, $slug ) { $this->term_id = $id; $this->name = $name; $this->slug = $slug; } }
class WP_Post {}

require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/data.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/view.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/archive.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/hub-decks.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-category-archive/top-decks.php';
$T = 'HS_Category_Archive_Top_Decks';

// Every removed rating page lands directly on the matching clean class deck feed URL; the section and «vse» land on the deck feed.
$rating = array(
	'/rejting-top-kolod/'                 => '/hearthstone-top-decks/',
	'/rejting-top-kolod/vse/'             => '/hearthstone-top-decks/',
	'/rejting-top-kolod/maga/'            => '/hearthstone-top-decks/mag/',
	'/rejting-top-kolod/druida/'          => '/hearthstone-top-decks/druid/',
	'/rejting-top-kolod/zhreca/'          => '/hearthstone-top-decks/zhrec/',
	'/rejting-top-kolod/chernoknizhnika/' => '/hearthstone-top-decks/chernoknizhnik/',
	'/rejting-top-kolod/voina/'           => '/hearthstone-top-decks/voin/',
	'/rejting-top-kolod/razbojnika/'      => '/hearthstone-top-decks/razbojnik/',
	'/rejting-top-kolod/shamana/'         => '/hearthstone-top-decks/shaman/',
	'/rejting-top-kolod/oxotnika/'        => '/hearthstone-top-decks/oxotnik/',
	'/rejting-top-kolod/paladina'         => '/hearthstone-top-decks/paladin/',
	'/REJTING-TOP-KOLOD/MAGA/'            => '/hearthstone-top-decks/mag/',
	'/rejting-top-kolod/page/2/'          => '',
	'/rejting-top-kolod/unknown/'         => '',
	'/rejting-top-kolod-hearthstone/'     => '',
	'/top-kolody/top-kolody-maga/'        => '',
	'/'                                   => '',
);
foreach ( $rating as $path => $want ) {
	check( $want === $T::rating_target( $path ), "rating target of $path: " . $T::rating_target( $path ) );
}

// Page paths: the hub, every class page (Death Knight lives at the root), nothing else.
check( 'hub' === $T::key_for_path( 'top-kolody' ), 'hub path' );
check( 'mage' === $T::key_for_path( '/top-kolody/top-kolody-maga/' ), 'mage path' );
check( 'deathknight' === $T::key_for_path( 'top-kolody-rycarya-smerti' ), 'death knight path' );
check( 'druid' === $T::key_for_path( 'top-kolody/top-koloda-druida' ), 'druid path' );
check( '' === $T::key_for_path( 'top-kolody/top-kolody-maga/maga-za-fevral-2015' ), 'monthly archive keeps its layout' );
check( '' === $T::key_for_path( 'rejting-top-kolod/maga' ), 'rating page is not a top-decks page' );
check( 11 === count( $T::CLASSES ), 'eleven classes' );
foreach ( $T::CLASSES as $key => $class ) {
	check( $key === ( HS_Category_Archive_Hub_Decks::CLASSES[ $class[1] ] ?? '' ), "deck class slug of $key" );
	check( $key === ( HS_Category_Archive_Data::CLASSES[ $class[2] ] ?? '' ), "guide rubric of $key" );
}

$now   = strtotime( '2026-12-02 12:00:00 UTC' );
$stats = array(
	'mage'  => array( 'total' => 248, 'recent' => 12, 'latest' => strtotime( '2026-11-30 20:05:26 UTC' ), 'decks' => array(
		array( 'title' => 'СПД <Маг>', 'url' => 'https://example.test/decks/spd/', 'time' => strtotime( '2026-11-30 20:05:26 UTC' ) ),
		array( 'title' => 'Рено Маг', 'url' => 'javascript:alert(1)', 'time' => strtotime( '2026-11-28 10:00:00 UTC' ) ),
	) ),
	'all'   => array( 'total' => 3374, 'recent' => 340, 'latest' => strtotime( '2026-12-01 19:13:05 UTC' ), 'decks' => array() ),
	'druid' => array( 'total' => 1, 'recent' => 0, 'latest' => strtotime( '2025-06-01 10:00:00 UTC' ), 'decks' => array() ),
);
$base = 'https://example.test/wp-content/mu-plugins/hs-manacost-category-archive/';

// Class page: class art and crest, trail through the hub, deck counters, the class feed and shortcuts.
$m = $T::model( 'mage', $stats, $base, $now );
check( 'Топ колоды: Маг' === $m['title'], 'class title' );
check( 'own' === $m['art']['kind'] && str_contains( $m['art']['src'], '/decks-mage-960.webp' ), 'class picture' );
check( $base . 'crests/mage.webp' === $m['crest'], 'class crest' );
check( array( 'Главная', 'Топ колоды', 'Маг' ) === array_column( $m['crumbs'], 'label' ) && 'https://example.test/top-kolody/' === $m['crumbs'][1]['url'], 'class crumbs' );
check( 248 === $m['stats']['total'] && 12 === $m['stats']['recent'] && array( 'колода', 'колоды', 'колод' ) === $m['stats']['unit'], 'class counters' );
check( '[hs_decks class="mag" deck="9"]' === $m['shortcode'], 'class feed shortcode' );
check( array( '/category/gajdy-hearthstone/mage-hearthstone/', '/hearthstone-top-decks/?hs_class=mag' ) === array_column( $m['links'], 2 ), 'class shortcuts' );
check( array() === $m['cards'], 'no hub cards on a class page' );
$current = array_values( array_filter( $m['tabs'], static fn( $t ) => $t['current'] ) );
check( 1 === count( $current ) && 'mage' === $current[0]['crest'], 'mage tab is current' );
check( 12 === count( $m['tabs'] ) && 'https://example.test/top-kolody-rycarya-smerti/' === $m['tabs'][1]['url'], 'tabs: all classes plus eleven crests' );

// Hub: totals over all classes, hero art, a card per class and the feed of every class.
$h = $T::model( 'hub', $stats, $base, $now );
check( 3374 === $h['stats']['total'] && 340 === $h['stats']['recent'] && $stats['all']['latest'] === $h['stats']['latest'], 'hub counts what its every-class feed finds' );
check( 'own' === $h['art']['kind'] && str_contains( $h['art']['src'], '/top-decks-960.webp' ) && '' === $h['crest'] && 'Топ колоды Hearthstone' === $h['title'], 'hub header' );
check( '[hs_decks deck="9"]' === $h['shortcode'], 'hub feed shortcode' );
check( 11 === count( $h['cards'] ) && true === $h['tabs'][0]['current'], 'hub cards and tab' );

$head = HS_Category_Archive_View::head( $m + array( 'cta' => array() ) );
check( str_contains( $head, '<b>248</b> колод</li>' ) && ! str_contains( $head, 'материал' ), 'header counts decks' );
check( str_contains( $head, '<h1 class="hs-cat-head__title">Топ колоды: Маг</h1>' ), 'one h1 with the class' );

$grid = $T::grid( $h['cards'], $now );
check( ! str_contains( $grid, 'hs-cat-tdk__card--all' ) && 12 === substr_count( $grid, '<li class="hs-cat-tdk__card' ) && str_contains( $grid, 'href="https://example.test/hearthstone-top-decks/"' ), 'eleven class cards and the feed card' );
check( str_contains( $grid, 'СПД &lt;Маг&gt;' ) && ! str_contains( $grid, '<Маг>' ), 'deck titles escaped' );
check( ! str_contains( $grid, 'javascript:' ), 'unsafe deck URL dropped' );
check( str_contains( $grid, '>30 ноября</time>' ) && str_contains( $grid, '+12 за 30 дней' ), 'deck date and recent counter' );
check( str_contains( $grid, '<b>1</b> колода</span>' ) && ! str_contains( $grid, 'hs-cat-tdk__card--druid"><a class="hs-cat-tdk__top" href="https://example.test/top-kolody/top-koloda-druida/"><img class="hs-cat-tdk__art" src="' . $base . 'art/card-druid.webp" width="480" height="240" alt="" loading="lazy" decoding="async"><span class="hs-cat-tdk__name"><img src="' . $base . 'crests/druid.webp" width="40" height="40" alt="" loading="lazy" decoding="async">Друид</span></a><p class="hs-cat-tdk__meta"><span><b>1</b> колода</span><span class="hs-cat-tdk__new">' ), 'singular and no empty recent badge' );
check( ! str_contains( $grid, 'aria-label="Свежие колоды Друида"' ), 'class without decks has no empty list' );
check( str_contains( $grid, 'aria-label="Все колоды Рыцаря смерти">Все колоды<' ), 'card link names the class' );

echo "PASS\n";
