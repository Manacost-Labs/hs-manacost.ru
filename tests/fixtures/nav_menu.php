<?php
// Header menu decoration: icons, descriptions, headings and the mobile search field; only WordPress boundaries are stubbed.
define( 'ABSPATH', '/' );
function is_admin() { return false; }
function apply_filters( $hook, $value ) { return $value; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ] = array( $callback, $priority ); }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['actions'][ $hook ] = $callback; }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function home_url( $path = '' ) { return 'https://hs-manacost.ru' . $path; }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_html_excerpt( $v, $len, $more = '' ) { return mb_strlen( $v ) > $len ? mb_substr( $v, 0, $len ) . $more : $v; }
function plugin_dir_url( $file ) { return 'https://fixture.invalid/wp-content/mu-plugins/'; }
function wp_enqueue_style( $handle, $src, $deps, $ver ) { $GLOBALS['styles'][ $handle ] = array( $src, $ver, $deps ); }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

// Articles for the «Свежая статья» card: id => [title, timestamp, thumbnail id]; images: id => [size => src].
#[AllowDynamicProperties]
final class WP_Post {
	public function __construct( object $data ) {
		foreach ( get_object_vars( $data ) as $key => $value ) {
			$this->$key = $value;
		}
	}
}
$GLOBALS['articles'] = array(
	501 => array( 'Новый сезон <b>Полей</b> & герои', strtotime( '2026-12-01 16:14:49 UTC' ), 77 ),
	502 => array( 'Старый гайд', strtotime( '2024-03-05 10:00:00 UTC' ), 0 ),
	503 => array( 'Без крупной картинки', strtotime( '2026-11-17 02:15:32 UTC' ), 78 ),
);
$GLOBALS['images']   = array(
	77 => array( 'medium' => array( 'https://hs-manacost.ru/a-300x152.png', 300, 152, true ), 'td_533x261' => array( 'https://hs-manacost.ru/a-533x261.png', 533, 261, true ) ),
	78 => array( 'medium' => array( 'https://hs-manacost.ru/b-300x152.png', 300, 152, true ), 'td_533x261' => array( 'https://hs-manacost.ru/b.png', 1176, 597, false ) ),
	79 => array( 'medium' => array( 'https://hs-manacost.ru/c.png', 2400, 1200, false ) ),
	80 => array( 'medium' => array( 'https://hs-manacost.ru/d.png', 280, 140, false ) ),
);
$GLOBALS['latest']   = array();
function get_posts( $query ) {
	$GLOBALS['queries'][] = $query;
	$id                   = $GLOBALS['latest'][ implode( ',', $query['tax_query'][0]['terms'] ) ] ?? 0;
	return $id ? array( get_post( $id ) ) : array();
}
function get_post( $id ) {
	$a = $GLOBALS['articles'][ (int) $id ] ?? null;
	return $a ? new WP_Post( (object) array( 'ID' => (int) $id, 'post_title' => $a[0] ) ) : null;
}
function get_permalink( $post ) { return 'https://hs-manacost.ru/p' . $post->ID . '/?a=1&b=2'; }
function get_the_title( $post ) { return $post->post_title; }
function get_post_timestamp( $post ) { return $GLOBALS['articles'][ $post->ID ][1]; }
function get_post_thumbnail_id( $post ) { return $GLOBALS['articles'][ $post->ID ][2]; }
function wp_get_attachment_image_src( $id, $size ) { return $GLOBALS['images'][ $id ][ $size ] ?? false; }
function wp_date( $format, $time = null ) {
	$months = array( 1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря' );
	$time   = $time ?? strtotime( '2026-12-01 18:00:00 UTC' );
	return str_replace( 'F', $months[ (int) gmdate( 'n', $time ) ], gmdate( str_replace( 'F', '\\F', $format ), $time ) );
}

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-nav-menu.php';

$desktop = (object) array( 'theme_location' => 'header-menu', 'menu_class' => 'sf-menu' );
$mobile  = (object) array( 'theme_location' => 'header-menu', 'menu_class' => 'td-mobile-main-menu' );
$footer  = (object) array( 'theme_location' => 'footer-menu', 'menu_class' => 'td-footer-menu' );
$item    = static function ( array $classes, string $title, string $desc = '' ) {
	return (object) array( 'classes' => $classes, 'title' => $title, 'description' => $desc );
};
$link    = static function ( string $title, string $after = '' ) {
	return '<a href="https://hs-manacost.ru/x/">' . $title . $after . '</a>';
};

// Desktop dropdown item: icon first, description inside the text column, both escaped.
$out = HS_Manacost_Nav_Menu::decorate( $link( 'Потасовка' ), $item( array( '', 'menu-item', 'hs-ico-mug' ), 'Потасовка', 'Колоды на <b>потасовку</b> недели' ), 1, $desktop );
check( '<a href="https://hs-manacost.ru/x/"><span class="hs-nav-ico hs-nav-ico--mug" aria-hidden="true"></span><span class="hs-nav-text">Потасовка<span class="hs-nav-desc">Колоды на потасовку недели</span></span></a>' === $out, 'Desktop dropdown item gets icon and plain description: ' . $out );

// Top level never shows a description; mobile never shows one either.
$top = HS_Manacost_Nav_Menu::decorate( $link( 'Главная' ), $item( array( 'hs-ico-home', 'hs-nav-home' ), 'Главная', 'Не показывать' ), 0, $desktop );
check( false === strpos( $top, 'hs-nav-desc' ) && false !== strpos( $top, 'hs-nav-ico--home' ), 'Top-level item has the icon but no description' );
$mob = HS_Manacost_Nav_Menu::decorate( $link( 'Потасовка', '<i class="td-icon-menu-right td-element-after"></i>' ), $item( array( 'hs-ico-mug' ), 'Потасовка', 'Описание' ), 1, $mobile );
check( false === strpos( $mob, 'hs-nav-desc' ) && false !== strpos( $mob, 'td-element-after"></i></span></a>' ), 'Mobile keeps the theme arrow inside the link and drops descriptions' );

// A heading becomes a non-link label in both menus.
$heading = HS_Manacost_Nav_Menu::decorate( '<a href="#">Классы</a>', $item( array( 'hs-nav-heading', 'hs-ico-grid' ), 'Классы <script>' ), 1, $desktop );
check( '<span class="hs-nav-heading-label">Классы</span>' === $heading, 'Desktop heading is a plain escaped label: ' . $heading );
check( '<span class="hs-nav-heading-label">Классы</span>' === HS_Manacost_Nav_Menu::decorate( '<a href="#">Классы<i class="td-element-after"></i></a>', $item( array( 'hs-nav-heading' ), 'Классы' ), 1, $mobile ), 'Mobile heading is a label too, not a focusable # link' );

// Unknown items, other menus and malformed icon classes stay untouched.
$plain = $link( 'Блог' );
check( $plain === HS_Manacost_Nav_Menu::decorate( $plain, $item( array( 'menu-item' ), 'Блог' ), 0, $desktop ), 'Item without data is unchanged' );
check( $plain === HS_Manacost_Nav_Menu::decorate( $plain, $item( array( 'hs-ico-pen' ), 'Блог', 'x' ), 1, $footer ), 'Footer menu is unchanged' );
check( '' === HS_Manacost_Nav_Menu::icon( array( 'hs-ico-"x', 'hs-ico-', 'hs-ico-A' ) ), 'Only lowercase icon names are accepted' );
check( '' === HS_Manacost_Nav_Menu::icon( array( 'hs-ico-swords', 'hs-ico-cls-murloc' ) ), 'Unknown icon names render no icon instead of an empty square' );
check( '<abbr>x</abbr>' === HS_Manacost_Nav_Menu::decorate( '<abbr>x</abbr>', $item( array( 'hs-ico-pen' ), 'x' ), 0, $desktop ), 'Only a real <a> tag is treated as the link' );
check( 'cls-druid' === HS_Manacost_Nav_Menu::icon( array( 'x', 'hs-ico-cls-druid' ) ), 'Class crest icon name' );
check( 'span' === substr( HS_Manacost_Nav_Menu::decorate( '<span>no link</span>', $item( array( 'hs-ico-pen' ), 'x' ), 0, $desktop ), 1, 4 ), 'Markup without a link is returned as is' );

// The desktop bar is recognised by its sf-menu class among others (Newspaper's small fallback theme adds one).
$small_theme = (object) array( 'theme_location' => 'header-menu', 'menu_class' => 'sf-menu tagdiv-small-theme-menu' );
check( str_contains( HS_Manacost_Nav_Menu::decorate( $link( 'X' ), $item( array( 'hs-ico-book' ), 'X', 'Подпись' ), 1, $small_theme ), 'hs-nav-desc' ), 'sf-menu among other classes is the desktop bar' );
$lookalike = (object) array( 'theme_location' => 'header-menu', 'menu_class' => 'sf-menu-mobile' );
check( ! str_contains( HS_Manacost_Nav_Menu::decorate( $link( 'X' ), $item( array( 'hs-ico-book' ), 'X', 'Подпись' ), 1, $lookalike ), 'hs-nav-desc' ), 'A class that only starts with sf-menu is not the desktop bar' );

// Picture tiles: a desktop dropdown link marked hs-nav-pic + hs-nav-art-<known name> gets its decorative picture first.
$tile = HS_Manacost_Nav_Menu::decorate( $link( 'Тир-лист героев' ), $item( array( 'menu-item', 'hs-ico-chart', 'hs-nav-pic', 'hs-nav-art-heroes' ), 'Тир-лист героев', 'Места, сила героя, сборки' ), 1, $desktop );
$heroes_ver = hash_file( 'crc32b', dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-nav-menu/tiles/heroes.webp' );
check( '<a href="https://hs-manacost.ru/x/"><span class="hs-nav-pic-art" aria-hidden="true"><img src="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-nav-menu/tiles/heroes.webp?ver=' . $heroes_ver . '" width="480" height="210" alt="" loading="lazy" decoding="async"></span><span class="hs-nav-ico hs-nav-ico--chart" aria-hidden="true"></span><span class="hs-nav-text">Тир-лист героев<span class="hs-nav-desc">Места, сила героя, сборки</span></span></a>' === $tile, 'Tile link gets its lazy decorative picture before the icon and text: ' . $tile );
$bare = HS_Manacost_Nav_Menu::decorate( $link( 'Сезоны' ), $item( array( 'hs-nav-pic', 'hs-nav-art-seasons' ), 'Сезоны' ), 1, $desktop );
check( str_contains( $bare, 'tiles/seasons.webp' ) && str_contains( $bare, '<span class="hs-nav-text">Сезоны</span>' ), 'A tile without icon or description still gets its picture: ' . $bare );
check( ! str_contains( HS_Manacost_Nav_Menu::decorate( $link( 'Сезоны' ), $item( array( 'hs-ico-star', 'hs-nav-pic', 'hs-nav-art-seasons' ), 'Сезоны' ), 1, $mobile ), 'hs-nav-pic-art' ), 'The mobile menu gets no tile pictures' );
check( ! str_contains( HS_Manacost_Nav_Menu::decorate( $link( 'Поля' ), $item( array( 'hs-nav-pic', 'hs-nav-art-heroes' ), 'Поля' ), 0, $desktop ), 'hs-nav-pic-art' ), 'A top-level item never becomes a tile' );
check( ! str_contains( HS_Manacost_Nav_Menu::decorate( $link( 'Глубже' ), $item( array( 'hs-nav-pic', 'hs-nav-art-heroes' ), 'Глубже' ), 2, $desktop ), 'hs-nav-pic-art' ), 'A third-level link never becomes a tile (its picture would cover the sub-menu)' );
check( HS_Manacost_Nav_Menu::tile_art( array( 'hs-nav-pic', 'hs-nav-art-heroes' ) ) === HS_Manacost_Nav_Menu::tile_art( array( 'hs-nav-pic', 'hs-nav-art-heroes' ) ), 'A repeated picture renders the same address (hash cached per request)' );
check( '' === HS_Manacost_Nav_Menu::tile_art( array( 'hs-nav-art-heroes' ) ), 'A picture class without hs-nav-pic adds nothing' );
check( '' === HS_Manacost_Nav_Menu::tile_art( array( 'hs-nav-tile', 'hs-nav-art-heroes' ) ), 'The mobile quick-tile class hs-nav-tile is not a picture tile' );
check( str_contains( HS_Manacost_Nav_Menu::tile_art( array( 'hs-nav-pic', 'hs-nav-art-heroes' ) ), '.webp?ver=' . $heroes_ver . '"' ), 'The picture address carries the file hash (immutable cache)' );
check( '' === HS_Manacost_Nav_Menu::tile_art( array( 'hs-nav-pic', 'hs-nav-art-../x', 'hs-nav-art-"x', 'hs-nav-art-dragons' ) ), 'Unknown or unsafe picture names add nothing' );
check( str_contains( HS_Manacost_Nav_Menu::tile_art( array( 'hs-nav-pic', 'hs-nav-art-nope', 'hs-nav-art-games' ) ), 'tiles/games.webp' ), 'The first known picture name wins' );
foreach ( array_keys( HS_Manacost_Nav_Menu::TILE_ARTS ) as $name ) {
	$size = getimagesize( dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-nav-menu/tiles/' . $name . '.webp' );
	check( is_array( $size ) && array( $size[0], $size[1] ) === HS_Manacost_Nav_Menu::TILE_ARTS[ $name ], 'Recorded size of tile ' . $name );
}

// Long descriptions are trimmed to one line.
$long = HS_Manacost_Nav_Menu::decorate( $link( 'X' ), $item( array( 'hs-ico-book' ), 'X', str_repeat( 'а', 200 ) ), 1, $desktop );
check( false !== strpos( $long, str_repeat( 'а', 90 ) . '…' ) && false === strpos( $long, str_repeat( 'а', 91 ) ), 'Description is trimmed to 90 characters' );

// Mobile search field: a block above the mobile menu list (outside it), only in the mobile header menu.
$mobile_args  = array( 'theme_location' => 'header-menu', 'menu_class' => 'td-mobile-main-menu', 'items_wrap' => '<ul id="%1$s" class="%2$s">%3$s</ul>' );
$desktop_args = array( 'theme_location' => 'header-menu', 'menu_class' => 'sf-menu' );
$footer_args  = array( 'theme_location' => 'footer-menu', 'menu_class' => 'td-footer-menu' );
$with         = HS_Manacost_Nav_Menu::mobile_search( $mobile_args );
$rendered     = sprintf( $with['items_wrap'], 'menu', 'td-mobile-main-menu', '<li>Лента</li>' );
check( 0 === strpos( $rendered, '<div class="hs-nav-search"><form role="search" method="get" action="https://hs-manacost.ru/">' ) && str_ends_with( $rendered, '<ul id="menu" class="td-mobile-main-menu"><li>Лента</li></ul>' ), 'Search block sits before the list: ' . $rendered );
check( false !== strpos( $rendered, 'name="s"' ) && false !== strpos( $rendered, '<label class="screen-reader-text" for="hs-nav-search-field">' ), 'Search field is labelled and submits the site query' );
check( $desktop_args === HS_Manacost_Nav_Menu::mobile_search( $desktop_args ) && $footer_args === HS_Manacost_Nav_Menu::mobile_search( $footer_args ), 'Desktop and footer menus get no search field' );

// When the new header is disabled, both the common and legacy rules are required.
HS_Manacost_Nav_Menu::assets();
check( str_ends_with( $GLOBALS['styles']['hs-manacost-nav-menu'][0], '/shared.css' ) && in_array( 'hs-manacost-nav-menu', $GLOBALS['styles']['hs-manacost-nav-legacy'][2], true ), 'Legacy bar keeps its icons and sticky styles' );
check( isset( $GLOBALS['styles']['hs-manacost-nav-legacy'] ) && str_ends_with( $GLOBALS['styles']['hs-manacost-nav-legacy'][0], 'hs-manacost-nav-menu/nav-menu.css' ), 'Stylesheet is enqueued' );
$css_hash = hash_file( 'crc32b', dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-nav-menu/nav-menu.css' );
check( HS_Manacost_Nav_Menu::VERSION . '-' . $css_hash === $GLOBALS['styles']['hs-manacost-nav-legacy'][1], 'Stylesheet version follows its content (immutable cache): ' . $GLOBALS['styles']['hs-manacost-nav-legacy'][1] );
check( '<link data-no-minify="1" rel="stylesheet">' === HS_Manacost_Nav_Menu::skip_minify( '<link rel="stylesheet">', 'hs-manacost-nav-menu' ), 'Own stylesheet skips minification' );
check( '<link rel="x">' === HS_Manacost_Nav_Menu::skip_minify( '<link rel="x">', 'other' ), 'Other stylesheets untouched' );
check( array( 'a.css', 'hs-manacost-nav-menu/nav-menu.css', 'hs-manacost-nav-menu/shared.css' ) === HS_Manacost_Nav_Menu::perfmatters_exclusions( array( 'a.css' ) ), 'Perfmatters exclusion added once' );

// «Свежая статья»: items marked hs-nav-latest get one more dropdown entry, the newest article of their categories.
$menu_item = static function ( int $id, int $parent, string $type, string $object, int $object_id, array $classes = array() ) {
	return (object) array( 'ID' => $id, 'db_id' => $id, 'menu_item_parent' => (string) $parent, 'type' => $type, 'object' => $object, 'object_id' => (string) $object_id, 'classes' => $classes );
};
$items              = array(
	$menu_item( 10, 0, 'taxonomy', 'category', 2238, array( 'hs-ico-shield', 'hs-nav-latest' ) ),
	$menu_item( 11, 10, 'taxonomy', 'category', 2267 ),
	$menu_item( 12, 10, 'custom', 'custom', 12 ),
	$menu_item( 20, 0, 'custom', 'custom', 20, array( 'hs-nav-latest' ) ),
	$menu_item( 21, 20, 'custom', 'custom', 21 ),
	$menu_item( 22, 20, 'taxonomy', 'category', 14 ),
	$menu_item( 23, 22, 'taxonomy', 'category', 99, array( 'hs-nav-latest' ) ),
	$menu_item( 30, 0, 'taxonomy', 'category', 7 ),
	$menu_item( 31, 30, 'taxonomy', 'category', 8 ),
	$menu_item( 40, 0, 'custom', 'custom', 40, array( 'hs-nav-latest' ) ),
	$menu_item( 41, 40, 'custom', 'custom', 41 ),
	$menu_item( 50, 0, 'taxonomy', 'category', 5, array( 'hs-nav-latest' ) ),
	$menu_item( 51, 50, 'custom', 'custom', 51 ),
	$menu_item( 60, 0, 'taxonomy', 'category', 6, array( 'hs-nav-latest' ) ),
);
$GLOBALS['latest']  = array( '2238,2267' => 501, '14' => 503 );
$GLOBALS['queries'] = array();
$with_cards         = HS_Manacost_Nav_Menu::latest_cards( $items, $desktop );
check( array_slice( $with_cards, 0, count( $items ) ) === $items && 2 === count( $with_cards ) - count( $items ), 'Two cards are appended after the real items' );
$terms = array_map( static fn( $q ) => $q['tax_query'][0]['terms'], $GLOBALS['queries'] );
check( array( array( 2238, 2267 ), array( 14 ), array( 5 ) ) === $terms, 'Own category plus direct category links; not grandchildren, nested marks, unmarked items or items without a dropdown: ' . json_encode( $terms ) );
check( $GLOBALS['filters']['wp_nav_menu_objects'][1] > 99999, 'Cards are added after the theme rebuilds the item list (priority 99999)' );
$q = $GLOBALS['queries'][0];
check( 'post' === $q['post_type'] && 'publish' === $q['post_status'] && false === $q['has_password'] && 1 === $q['posts_per_page'] && 'date' === $q['orderby'] && 'DESC' === $q['order'] && true === $q['tax_query'][0]['include_children'], 'Newest public article with subcategories' );
[ $bg_card, $arena_card ] = array_slice( $with_cards, count( $items ) );
check( $bg_card instanceof WP_Post && '10' === $bg_card->menu_item_parent && '501' === $bg_card->object_id && array( 'hs-nav-latest-card' ) === $bg_card->classes && 0 === $bg_card->db_id && false === $bg_card->is_mega_menu, 'Card hangs under its item' );
check( '20' === $arena_card->menu_item_parent && '503' === $arena_card->object_id, 'Item with a custom link takes the article from its category links' );
$both               = $items;
$both[0]            = clone $items[0];
$both[0]->classes   = array( 'hs-nav-latest', 'hs-nav-pics' );
$GLOBALS['queries'] = array();
check( count( $both ) + 1 === count( HS_Manacost_Nav_Menu::latest_cards( $both, $desktop ) ) && 2 === count( $GLOBALS['queries'] ), 'A picture panel (hs-nav-pics) gets no newest-article card even with hs-nav-latest left on it' );
check( $items === HS_Manacost_Nav_Menu::latest_cards( $items, $mobile ) && $items === HS_Manacost_Nav_Menu::latest_cards( $items, $footer ), 'Mobile and footer menus get no cards' );
check( '' === HS_Manacost_Nav_Menu::card_id( 'menu-item-0', $bg_card ) && 'menu-item-11' === HS_Manacost_Nav_Menu::card_id( 'menu-item-11', $items[1] ), 'Cards carry no repeated id' );

$card = HS_Manacost_Nav_Menu::decorate( '<a href="x">ignored</a>', $bg_card, 1, $desktop );
check(
	'<a class="hs-nav-latest-link" href="https://hs-manacost.ru/p501/?a=1&amp;b=2"><span class="hs-nav-heading-label">Свежая статья</span>'
	. '<span class="hs-nav-latest-media"><img src="https://hs-manacost.ru/a-300x152.png" srcset="https://hs-manacost.ru/a-300x152.png 300w, https://hs-manacost.ru/a-533x261.png 533w" sizes="232px" width="300" height="152" alt="" loading="lazy" decoding="async"></span>'
	. '<span class="hs-nav-latest-title">Новый сезон Полей &amp; герои</span><time class="hs-nav-latest-date" datetime="2026-12-01T16:14:49+00:00">1 декабря</time></a>' === $card,
	'Card: label, lazy picture with a sharp variant, escaped plain title, date: ' . $card
);
$plain_card = HS_Manacost_Nav_Menu::decorate( '', $arena_card, 1, $desktop );
check( false !== strpos( $plain_card, '<img src="https://hs-manacost.ru/b-300x152.png" width="300"' ) && false === strpos( $plain_card, 'srcset' ), 'No srcset when the theme crop is missing (never the full-size original)' );
check( 3 === count( HS_Manacost_Nav_Menu::latest_cards( array( $items[9], $items[10], $menu_item( 42, 40, 'taxonomy', 'category', 3 ) ), $desktop ) ), 'A section without articles gets no card' );
$GLOBALS['latest']['3'] = 502;
$old                    = HS_Manacost_Nav_Menu::latest_cards( array( $items[9], $items[10], $menu_item( 42, 40, 'taxonomy', 'category', 3 ) ), $desktop );
$old_card               = HS_Manacost_Nav_Menu::decorate( '', end( $old ), 1, $desktop );
check( false !== strpos( $old_card, '>5 марта 2024</time>' ) && false !== strpos( $old_card, '<span class="hs-nav-latest-media"></span>' ), 'An older article shows its year; no thumbnail leaves the placeholder: ' . $old_card );
check( '' === HS_Manacost_Nav_Menu::decorate( '', $menu_item( 0, 10, 'post_type', 'post', 999, array( 'hs-nav-latest-card' ) ), 1, $desktop ), 'A vanished article renders nothing' );
$GLOBALS['articles'][504] = array( 'Без нарезки', strtotime( '2026-11-20 10:00:00 UTC' ), 79 );
$GLOBALS['articles'][505] = array( 'Маленький оригинал', strtotime( '2026-11-21 10:00:00 UTC' ), 80 );
$huge  = HS_Manacost_Nav_Menu::decorate( '', $menu_item( 0, 10, 'post_type', 'post', 504, array( 'hs-nav-latest-card' ) ), 1, $desktop );
$small = HS_Manacost_Nav_Menu::decorate( '', $menu_item( 0, 10, 'post_type', 'post', 505, array( 'hs-nav-latest-card' ) ), 1, $desktop );
check( false === strpos( $huge, '<img' ) && false !== strpos( $small, '<img src="https://hs-manacost.ru/d.png" width="280"' ), 'A missing thumbnail size never loads a big original; a small original is fine' );

echo "PASS\n";
