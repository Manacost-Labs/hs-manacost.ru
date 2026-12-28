<?php
// Right column of articles and archives, on the stubs of verify.php: which widget gives way to which part.
function did_action( $hook ) { return 'wp' === $hook && ! ( $GLOBALS['early'] ?? false ) ? 1 : 0; }
function is_admin() { return $GLOBALS['admin'] ?? false; }
function is_singular( $type = '' ) { $object = $GLOBALS['object']; return $object instanceof WP_Post && ( '' === $type || $type === ( $object->post_type ?? 'post' ) ); }
function get_queried_object() { return $GLOBALS['object']; }
function get_queried_object_id() { return $GLOBALS['object']->ID; }
function get_ancestors( $id, $taxonomy, $kind ) { return 7 === $id ? array( 5 ) : array(); }
function get_term( $id, $taxonomy ) { return new WP_Term( $id, 'polya-srazhenij' ); }
final class WP_Term { public $taxonomy = 'category'; public function __construct( public $term_id, public $slug ) {} }
class WP_Widget { public function __construct( public $id ) {} }

// verify.php ends with an empty site.
$GLOBALS['front'] = false;
$GLOBALS['decks'] = $known;
$GLOBALS['age']   = HOUR_IN_SECONDS;
$GLOBALS['today'] = '2026-12-27';
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-sidebar.php';
check( array( array( 'HS_Sidebar', 'widget' ) ) === $GLOBALS['hooks']['widget_display_callback'] && array( array( 'HS_Sidebar', 'drop_repeated' ) ) === $GLOBALS['hooks']['sidebars_widgets'], 'The column listens to its widgets' );

/** The column of one page: what each widget printed and whether it still shows itself. */
$column = static function ( $object, array $ids = array( 'td_block_8_widget-9', 'block-37', 'td_block_8_widget-8', 'nav_menu-2', 'td_block_popular_categories_widget-5', 'block-25' ) ): array {
	$GLOBALS['object'] = $object;
	( new ReflectionProperty( HS_Sidebar::class, 'shown' ) )->setValue( null, array() );
	$html = array();
	$kept = array();
	foreach ( HS_Sidebar::drop_repeated( array( 'td-default' => $ids ) )['td-default'] as $id ) {
		ob_start();
		$instance    = HS_Sidebar::widget( array( 'title' => 'x' ), new WP_Widget( $id ) );
		$html[ $id ] = (string) ob_get_clean();
		if ( false !== $instance ) {
			$kept[] = $id;
		}
	}
	return array( $html, $kept );
};
$links  = static function ( string $html ): array { preg_match_all( '~href="https://hs-manacost\.ru/p(\d+)/"~', $html, $found ); return array_map( 'intval', $found[1] ); };
$parts  = static function ( string $html ): array { preg_match_all( '~<section class="hs-side hs-side--([a-z]+)"~', $html, $found ); return $found[1]; };
$latest = 'td_block_8_widget-9';
$vip    = 'td_block_8_widget-8';

// A Standard article: the newest articles without this one, the deck of the day, three VIP articles not shown above.
list( $html, $kept ) = $column( $GLOBALS['posts'][199] );
check( array( 'block-37', 'block-25' ) === $kept, 'Only the known widgets give way: ' . implode( ',', $kept ) );
check( array( 'latest', 'deck' ) === $parts( $html[ $latest ] ) && array( 'vip' ) === $parts( $html[ $vip ] ), 'Parts of the column' );
check( array( 200, 198, 197, 196, 195 ) === array_slice( $links( $html[ $latest ] ), 0, 5 ), 'The five newest articles without the open one: ' . implode( ',', $links( $html[ $latest ] ) ) );
check( str_contains( $html[ $latest ], '>Патч 37.2<' ) && str_contains( $html[ $latest ], 'Статья 200 &amp; &quot;разбор&quot;' ), 'Titles are plain escaped text' );
$chosen = array_keys( array_filter( $GLOBALS['posts'], static fn( $post ) => in_array( 'vip', $post->terms, true ) && ! in_array( $post->ID, array( 199, 200, 198, 197, 196, 195 ), true ) ) );
check( array_slice( $chosen, 0, 3 ) === $links( $html[ $vip ] ), 'VIP articles do not repeat the list above: ' . implode( ',', $links( $html[ $vip ] ) ) );
check( str_contains( $html[ $vip ], 'href="https://boosty.to/kolodahearthstone" target="_blank" rel="noopener">Подписаться на Boosty</a>' ), 'Without a price the button only names Boosty' );
check( str_contains( $html[ $vip ], 'href="https://hs-manacost.ru/viprazdel/"' ), 'All VIP articles' );
$day = HS_New_Home_Today::deck();
check( str_contains( $html[ $latest ], esc_html( $day['title'] ) ) && str_contains( $html[ $latest ], 'art/class-' . $day['class'] . '.webp' ), 'The deck of the day over the art of its class' );

// Titles of the rows and of the VIP block are plain text too.
$titles = array();
foreach ( array( 198, $chosen[0] ) as $id ) {
	$titles[ $id ]                       = $GLOBALS['posts'][ $id ]->post_title;
	$GLOBALS['posts'][ $id ]->post_title = 'Ряд & "разбор"';
}
$escaped = implode( '', $column( $GLOBALS['posts'][199] )[0] );
check( 2 === substr_count( $escaped, 'Ряд &amp; &quot;разбор&quot;' ) && ! str_contains( $escaped, 'Ряд & ' ), 'Escaped titles below the cover' );
foreach ( $titles as $id => $title ) {
	$GLOBALS['posts'][ $id ]->post_title = $title;
}

// Other pages choose their own numbers.
$numbers = static fn( $object ): array => array_slice( $parts( $column( $object )[0][ $latest ] ), 1 );
check( array( 'heroes' ) === $numbers( $GLOBALS['posts'][198 - 6 * 3] ), 'Battlegrounds heroes beside a Battlegrounds article' );
check( array() === $numbers( $GLOBALS['posts'][178] ), 'Nothing from Standard beside a Wild article' );
check( array( 'heroes' ) === $numbers( new WP_Term( 7, 'gajdy-po-strategijam-polej-srazhenij' ) ), 'A category inside Battlegrounds' );
check( array( 'deck' ) === $numbers( null ), 'Search and other lists' );
foreach ( array( 'novosti,polya-srazhenij' => array( 'heroes' ), 'bluepost,volnyj-rezhim' => array(), 'arena-hearthstone' => array(), 'novosti' => array( 'deck' ) ) as $slugs => $expected ) {
	$terms = $GLOBALS['posts'][198]->terms;
	$GLOBALS['posts'][198]->terms = explode( ',', $slugs );
	check( $expected === $numbers( $GLOBALS['posts'][198] ), "Numbers beside an article in $slugs" );
	$GLOBALS['posts'][198]->terms = $terms;
}
$GLOBALS['no_heroes'] = true;
check( array() === $numbers( $GLOBALS['posts'][180] ), 'No heroes: no block' );
$GLOBALS['no_heroes'] = false;
$GLOBALS['age']       = 5 * DAY_IN_SECONDS;
check( str_contains( $column( $GLOBALS['posts'][180] )[0][ $latest ], 'Среднее место за 7 дней, данные на ' ), 'Old numbers are dated' );
$GLOBALS['age'] = HOUR_IN_SECONDS;

// A deck: no other deck and no subscription button.
$deck_page = new WP_Post( array( 'ID' => 901, 'post_type' => 'hs_deck' ) );
list( $html ) = $column( $deck_page );
check( array( 'latest' ) === $parts( $html[ $latest ] ) && 3 === count( $links( $html[ $vip ] ) ) && ! str_contains( $html[ $vip ], 'boosty.to' ), 'A deck page carries no subscription advertising' );

// The site feed skips what its own top shows, and the price of the subscription comes from one place.
$GLOBALS['object'] = null;
( new ReflectionProperty( HS_Sidebar::class, 'shown' ) )->setValue( null, array() );
$pinned = array_slice( array_keys( array_filter( $GLOBALS['posts'], static fn( $post ) => in_array( 'vip', $post->terms, true ) ) ), 0, 5 );
$feed   = HS_Sidebar::vip( $pinned );
check( 3 === count( $links( $feed ) ) && ! array_intersect( $pinned, $links( $feed ) ), 'Three VIP articles even when five stand above' );

// An article kept off the home page is not offered here either.
$GLOBALS['decks'][200] = array( '_hs_show_on_homepage' => '0' );
check( 199 === HS_New_Home_Posts::newest( 1 )[0]['id'], 'An article kept off the home page stays off the column' );
check( ! isset( $GLOBALS['last_query']['meta_query'] ) && array() === $GLOBALS['last_query']['post__not_in'], 'One cheap query, the same on every page' );
unset( $GLOBALS['decks'][200] );

// The old widgets stay when there is nothing to put in their place, on the present home page, in the admin area and before the page is known.
foreach ( array( 'front', 'admin', 'early' ) as $place ) {
	$GLOBALS[ $place ] = true;
	list( $html, $kept ) = $column( null );
	check( 6 === count( $kept ) && '' === implode( '', $html ), "Untouched: $place" );
	$GLOBALS[ $place ] = false;
}
check( false === HS_Sidebar::widget( false, new WP_Widget( $latest ) ), 'A widget another filter has skipped stays skipped' );
$all              = $GLOBALS['posts'];
$GLOBALS['posts'] = array();
check( in_array( $latest, $column( null )[1], true ), 'No articles: the old widget' );
$GLOBALS['posts'] = $all;
