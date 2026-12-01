<?php
// Header menu decoration: icons, descriptions, headings and the mobile search field; only WordPress boundaries are stubbed.
define( 'ABSPATH', '/' );
function is_admin() { return false; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ] = $callback; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['actions'][ $hook ] = $callback; }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function home_url( $path = '' ) { return 'https://hs-manacost.ru' . $path; }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_html_excerpt( $v, $len, $more = '' ) { return mb_strlen( $v ) > $len ? mb_substr( $v, 0, $len ) . $more : $v; }
function plugin_dir_url( $file ) { return 'https://hs-manacost.ru/wp-content/mu-plugins/'; }
function wp_enqueue_style( $handle, $src, $deps, $ver ) { $GLOBALS['styles'][ $handle ] = array( $src, $ver ); }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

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

// Assets: one versioned stylesheet, excluded from minification and Perfmatters.
HS_Manacost_Nav_Menu::assets();
check( isset( $GLOBALS['styles']['hs-manacost-nav-menu'] ) && str_ends_with( $GLOBALS['styles']['hs-manacost-nav-menu'][0], 'hs-manacost-nav-menu/nav-menu.css' ), 'Stylesheet is enqueued' );
$css_hash = hash_file( 'crc32b', dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-nav-menu/nav-menu.css' );
check( HS_Manacost_Nav_Menu::VERSION . '-' . $css_hash === $GLOBALS['styles']['hs-manacost-nav-menu'][1], 'Stylesheet version follows its content (immutable cache): ' . $GLOBALS['styles']['hs-manacost-nav-menu'][1] );
check( '<link data-no-minify="1" rel="stylesheet">' === HS_Manacost_Nav_Menu::skip_minify( '<link rel="stylesheet">', 'hs-manacost-nav-menu' ), 'Own stylesheet skips minification' );
check( '<link rel="x">' === HS_Manacost_Nav_Menu::skip_minify( '<link rel="x">', 'other' ), 'Other stylesheets untouched' );
check( array( 'a.css', 'hs-manacost-nav-menu/nav-menu.css' ) === HS_Manacost_Nav_Menu::perfmatters_exclusions( array( 'a.css' ) ), 'Perfmatters exclusion added once' );

echo "PASS\n";
