<?php
// Site header markup without WordPress: only its boundaries are stubbed. `php tests/fixtures/site_header.php` checks
// the markup and prints PASS; `--render <path>` prints the header for that request path (used for previews).
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
function is_admin() { return false; }
// The data pages the menu links only while they are on.
class HS_Meta_Page { public static function disabled() { return false; } }
class HS_Archetypes_Page { public static function disabled() { return false; } }
class HS_Matchups_Page { public static function disabled() { return false; } }
class HS_Card_Library_Page { public static $off = false; public static function disabled() { return self::$off; } }
class HS_Expansions_Page { public static $off = false; public static function disabled() { return self::$off; } }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ] = $callback; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['actions'][ $hook ] = $callback; }
function wp_enqueue_style( $handle, $src, $deps, $ver ) { $GLOBALS['styles'][ $handle ] = array( $src, $deps, $ver ); }
function get_option( $name, $default = false ) {
	if ( 'td_011' === $name ) {
		return array( 'tds_logo_upload' => 'https://hs-manacost.ru/wp-content/uploads/logo-main.png', 'tds_logo_menu_upload' => 'https://hs-manacost.ru/wp-content/uploads/logo-menu.png' );
	}
	return 'hs_manacost_site_header' === $name ? $GLOBALS['enabled'] : $default;
}
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
// Like core: percent-encoded octets are stripped.
function sanitize_text_field( $v ) { return trim( (string) preg_replace( '/%[a-f0-9]{2}/i', '', (string) $v ) ); }
function esc_url_raw( $v ) { return (string) $v; }
function wp_unslash( $v ) { return $v; }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function home_url( $path = '' ) { return 'https://hs-manacost.ru' . $path; }
function get_bloginfo( $what ) { return 'Manacost'; }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_html_excerpt( $v, $len, $more = '' ) { return $v; }
function plugin_dir_url( $file ) { return 'https://fixture.invalid/wp-content/mu-plugins/'; }
function is_singular( $type = '' ) { return false; }
function hs_manacost_reader_page() { return 9; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function __return_false() { return false; }
function apply_filters( $hook, $value ) {
	if ( isset( $GLOBALS['filters'][ $hook ] ) ) {
		return $GLOBALS['filters'][ $hook ]( $value );
	}
	return 'hs_manacost_site_header_panel_end' === $hook ? $value . '<div class="hs-test-panel-end"></div>' : $value;
}
#[AllowDynamicProperties]
final class WP_Post {
	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->$key = $value;
		}
	}
}
// Newest article per category query: «slug,slug» => post id; an AND query is keyed «a+b».
$GLOBALS['latest'] = array( 'polya-srazhenij' => array( 501, 503 ), 'meta-game+polya-srazhenij' => 502 );
function get_posts( $query ) {
	$tax                  = $query['tax_query'];
	$key                  = 'AND' === ( $tax['relation'] ?? '' ) ? $tax[0]['terms'][0] . '+' . $tax[1]['terms'][0] : implode( ',', $tax[0]['terms'] );
	$GLOBALS['queries'][] = $query;
	$ids                  = array_slice( (array) ( $GLOBALS['latest'][ $key ] ?? array() ), 0, (int) $query['posts_per_page'] );
	return array_map( static fn( $id ) => new WP_Post( array( 'ID' => $id, 'post_title' => 'Статья ' . $id . ' <b>&</b>' ) ), $ids );
}
function get_permalink( $post ) { return 'https://hs-manacost.ru/p' . ( is_object( $post ) ? $post->ID : $post ) . '/'; }
function get_the_title( $post ) { return $post->post_title; }
function get_post_thumbnail_id( $post ) { return 77; }
function wp_get_attachment_image_src( $id, $size ) {
	return 'medium' === $size ? array( 'https://hs-manacost.ru/a-300x150.png', 300, 150, true ) : array( 'https://hs-manacost.ru/a-533x261.png', 533, 261, true );
}
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

$GLOBALS['enabled'] = true;
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-nav-menu.php';
$GLOBALS['filters'] = array();
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-site-header.php';

$desktop = (object) array( 'theme_location' => 'header-menu', 'menu_class' => 'sf-menu' );
$render  = static function ( string $path ) use ( $desktop ): string {
	$_SERVER['REQUEST_URI'] = $path;
	return (string) HS_Manacost_Site_Header::replace_menu( null, $desktop );
};

if ( 'render' === ltrim( $argv[1] ?? '', '-' ) ) {
	echo str_replace( 'https://hs-manacost.ru/', 'https://fixture.invalid/', $render( $argv[2] ?? '/' ) );
	exit( 0 );
}

HS_Manacost_Nav_Menu::assets();
HS_Manacost_Site_Header::assets();
$menu = $GLOBALS['styles']['hs-manacost-nav-menu'];
check( in_array( 'hs-manacost-nav-menu', $GLOBALS['styles']['hs-manacost-site-header'][1], true ), 'Header keeps the shared menu dependency' );
$sheet = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-nav-menu/' . basename( $menu[0] );
$css = file_get_contents( $sheet );
check( str_contains( $css, 'class-crests.webp' ) && str_contains( $css, '.hs-hdr-away' ) && str_contains( $css, 'prefers-reduced-motion' ), 'Class icons, sticky bar and reduced motion stay available' );
check( !str_contains( $css, '.sf-menu' ) && !str_contains( $css, '.td-mobile-main-menu' ), 'Replaced navigation should not download styles for either old menu' );
foreach ( $GLOBALS['styles'] as $style ) {
	check( !str_ends_with( $style[0], '/hs-manacost-nav-menu/nav-menu.css' ) && !str_ends_with( $style[0], '/hs-manacost-nav-menu/legacy.css' ), 'Legacy CSS must not also be queued under another handle' );
}
check( str_ends_with( $menu[2], hash_file( 'crc32b', $sheet ) ), 'Shared stylesheet URL follows its own content' );

check( isset( $GLOBALS['filters']['pre_wp_nav_menu'] ), 'The header replaces the menu while the option is on' );
$html = $render( '/battleground/heroes/' );
$dom  = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
$xp = new DOMXPath( $dom );

// Every address of production's old «Шапка» menu (2026-12-12) is still reachable, except «Реклама» (the owner moved it
// to the footer only, 2026-12-14). Eight rarely opened ones live in the footer since 2026-12-28, «Новости» since
// 2026-12-30.
$old = array( '/', '/hearthstone-top-decks/', '/viprazdel/', '/category/novosti/', '/lenta-sajta-hearthstone/', '/category/polya-srazhenij/', '/category/polya-srazhenij/gajdy-geroi-polej-srazhenij/', '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/', '/category/polya-srazhenij/gajdy-polja-srazhenij/', '/battleground/video/', '/battleground/heroes/', '/battleground/timewarp/', '/battleground/games/', '/battleground/seasons/', '/arena-decks/', '/arena/legendary-groups/', '/arena/class-tier-list/', '/category/gajdy-hearthstone/arena-hearthstone/', '/volnyj/', '/category/gajdy-hearthstone/', '/category/meta-game/', '/vs-radar/', '/expansions/', '/category/top-decks-article/', '/category/pot/', '/category/gajdy-hearthstone/new-player-hearthstone/', '/category/gajdy-hearthstone/deathknight-hearthstone/', '/category/gajdy-hearthstone/oxotnik-na-demonov/', '/category/gajdy-hearthstone/warrior-hearthstone/', '/category/gajdy-hearthstone/druid-hearthstone/', '/category/gajdy-hearthstone/zhrec/', '/category/gajdy-hearthstone/mage-hearthstone/', '/category/gajdy-hearthstone/hunter-hearthstone/', '/category/gajdy-hearthstone/paladin-hearthstone/', '/category/gajdy-hearthstone/rogue-hearthstone/', '/category/gajdy-hearthstone/shaman-hearthstone/', '/category/gajdy-hearthstone/lock-hearthstone/', '/category/gajdy-hearthstone/klassicheskij-rezhim/', '/category/gajdy-hearthstone/fun-kolodi/', '/category/gajdy-hearthstone/anti-guides/', '/category/naemniki/', '/category/blog/' );
$hrefs = array();
foreach ( $xp->query( '//a[@href]' ) as $a ) {
	$hrefs[ (string) wp_parse_url( $a->getAttribute( 'href' ), PHP_URL_PATH ) ] = true;
}
foreach ( array( '/fun-decks/', '/cosmetics/', '/leaderboards/', '/streamers/' ) as $path ) {
	check( isset( $hrefs[ $path ] ), 'Catalogue accessible from menu: ' . $path );
}
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-footer.php';
$footer = HS_Manacost_Footer::html();
$rare   = array( '/category/novosti/', '/category/gajdy-hearthstone/fun-kolodi/', '/vs-radar/', '/category/gajdy-hearthstone/klassicheskij-rezhim/', '/category/naemniki/', '/category/gajdy-hearthstone/anti-guides/', '/battleground/video/', '/category/polya-srazhenij/gajdy-polja-srazhenij/', '/category/blog/' );
foreach ( $rare as $path ) {
	check( ! isset( $hrefs[ $path ] ) && str_contains( $footer, 'href="https://hs-manacost.ru' . $path . '"' ), 'A rare link lives in the footer, not in the menu: ' . $path );
}
$missing = array_values( array_diff( array_filter( $old, static fn( $path ) => ! isset( $hrefs[ $path ] ) ), $rare ) );
check( ! $missing, 'Old menu addresses missing: ' . implode( ' ', $missing ) );
check( 42 === count( $old ), 'The list is the 44 addresses minus the duplicate «Колоды для Арены» and «Реклама»' );
foreach ( array( 'death-knight', 'oxotnik-na-demonov', 'druid', 'oxotnik', 'mag', 'paladin', 'zhrec', 'razbojnik', 'shaman', 'chernoknizhnik', 'voin' ) as $slug ) {
	check( isset( $hrefs[ '/hearthstone-top-decks/' . $slug . '/' ] ), 'Class deck list linked: ' . $slug );
}

// Desktop: «Лента колод» with its gold trophy comes first, then the sections; a section with a dropdown is a link plus a
// separate button that controls it. The phone panel starts with the same button.
$lead = $xp->query( '//ul[@class="hs-hdr__sections"]/li[1][@class="hs-hdr__lead"]/a[@href="https://hs-manacost.ru/hearthstone-top-decks/"]' );
check( 1 === $lead->length && 'Лента колод' === trim( $lead->item( 0 )->textContent ) && 1 === $xp->query( './*[contains(@class,"hs-hdr__i--trophy")]', $lead->item( 0 ) )->length, '«Лента колод» with a trophy is the first button of the bar' );
$pictures = array();
foreach ( $xp->query( '//ul[@class="hs-hdr__sections"]/li/a/*[contains(@class,"hs-hdr__i-color")]' ) as $picture ) {
	preg_match( '/hs-hdr__i--([a-z]+)/', $picture->getAttribute( 'class' ), $m );
	$pictures[] = $m[1];
}
check( array( 'trophy', 'cards', 'trend', 'bob', 'sword', 'cap' ) === $pictures, 'Every name of the bar has its own picture: ' . implode( ', ', $pictures ) );
$nav    = HS_Manacost_Site_Header::tree();
// Pictures the renderer sets itself: VIP, the cabinet, Telegram, «Главная» and a section's footer link.
$owners = array_fill_keys( array( 'crown', 'reader', 'plane', 'house', 'grid' ), array( '' => true ) );
foreach ( array_merge( $nav['sections'], $nav['panel'], ...array_map( static fn( $section ) => array_merge( ...array_column( $section['groups'], 'items' ) ), $nav['sections'] ) ) as $entry ) {
	if ( is_array( $entry ) && isset( $entry['icon'] ) && ! str_starts_with( $entry['icon'], 'cls-' ) ) {
		$owners[ $entry['icon'] ][ $entry['label'] ] = true;
	}
}
$shared = array_keys( array_filter( $owners, static fn( $labels ) => count( $labels ) > 1 ) );
check( count( $owners ) > 20 && ! $shared, 'No picture stands for two entries of the menu: ' . implode( ', ', $shared ) );
$feed = $xp->query( '//*[@id="hs-hdr-panel"]/*[@data-hs-level="root"]/ul/li[1]/a' );
check( 1 === $feed->length && 'Лента колод' === trim( $feed->item( 0 )->textContent ) && 'https://hs-manacost.ru/hearthstone-top-decks/' === $feed->item( 0 )->getAttribute( 'href' ), 'The phone panel starts with «Лента колод»' );
check( 1 === $xp->query( '//*[@id="hs-hdr-panel"]//a[@href="https://hs-manacost.ru/hearthstone-top-decks/"]' )->length, 'The phone panel names the feed once' );
$second = array();
foreach ( $xp->query( '//ul[@class="hs-hdr__secondary"]/li/a' ) as $a ) {
	$second[] = trim( $a->textContent ) . ' ' . wp_parse_url( $a->getAttribute( 'href' ), PHP_URL_PATH );
}
check( array( 'Все публикации /lenta-sajta-hearthstone/', 'Потасовки /category/pot/', 'Как начать играть /category/gajdy-hearthstone/new-player-hearthstone/', 'Библиотека карт /library/' ) === $second, 'The second row: ' . implode( ', ', $second ) );
foreach ( array( 'hs-hdr-dd-meta', 'hs-hdr-lv-meta' ) as $menu ) {
	foreach ( array( '/meta/', '/archetypes/', '/matchups/', '/category/meta-game/', '/leaderboards/', '/standard/assemble/', '/library/', '/expansions/', '/patches/', '/cosmetics/' ) as $path ) {
		check( 1 === $xp->query( '//*[@id="' . $menu . '"]//a[@href="https://hs-manacost.ru' . $path . '"]' )->length, $path . ' once in ' . $menu );
	}
}
HS_Card_Library_Page::$off = true;
HS_Expansions_Page::$off   = true;
$off_tree = require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-site-header/tree.php';
HS_Card_Library_Page::$off = false;
HS_Expansions_Page::$off   = false;
check( ! str_contains( (string) json_encode( $off_tree['secondary'], JSON_UNESCAPED_SLASHES ), '/library/' ), 'A disabled library leaves the second row' );
check( ! str_contains( (string) json_encode( $off_tree, JSON_UNESCAPED_SLASHES ), '/patches/' ), 'Switched-off patches leave the whole menu' );
$sections = $xp->query( '//ul[@class="hs-hdr__sections"]/li[contains(@class,"hs-hdr__section")]' );
check( 5 === $sections->length, 'Five sections' );
$labels = array();
foreach ( $sections as $li ) {
	$label  = $xp->query( './a[contains(@class,"hs-hdr__label")]', $li )->item( 0 );
	$caret  = $xp->query( './button[@class="hs-hdr__caret"]', $li )->item( 0 );
	$dd     = $caret ? $dom->getElementById( $caret->getAttribute( 'aria-controls' ) ) : null;
	$labels[] = $label ? trim( $label->textContent ) : '';
	check( $label && '' !== $label->getAttribute( 'href' ), 'Section name is a link' );
	check( $caret && 'false' === $caret->getAttribute( 'aria-expanded' ) && 'button' === $caret->getAttribute( 'type' ), 'Arrow is a collapsed button' );
	check( $dd && $dd->hasAttribute( 'hidden' ) && 1 === $xp->query( './/*[@id="' . $dd->getAttribute( 'id' ) . '"]', $li )->length, 'Arrow controls the hidden dropdown of its section' );
	check( str_contains( $caret->textContent, trim( $label->textContent ) ), 'Arrow has an accessible name with the section' );
}
check( array( 'Колоды', 'Мета', 'Поля сражений', 'Арена', 'Гайды' ) === $labels, 'Sections in order: ' . implode( ', ', $labels ) );
$ids = array();
foreach ( $xp->query( '//*[@id]' ) as $el ) {
	check( ! isset( $ids[ $el->getAttribute( 'id' ) ] ), 'Duplicate id ' . $el->getAttribute( 'id' ) );
	$ids[ $el->getAttribute( 'id' ) ] = true;
}
foreach ( $xp->query( '//*[@aria-labelledby]' ) as $el ) {
	check( isset( $ids[ $el->getAttribute( 'aria-labelledby' ) ] ), 'aria-labelledby points at an element' );
}

// Current section and page.
foreach ( $xp->query( '//div[@class="hs-hdr__dd" or @data-hs-level]' ) as $menu ) {
	$seen = array();
	foreach ( $xp->query( './/a[not(contains(@class,"hs-hdr__card"))]', $menu ) as $a ) {
		$href = $a->getAttribute( 'href' );
		check( ! isset( $seen[ $href ] ), 'One menu lists a page once: ' . $href . ' in ' . $menu->getAttribute( 'id' ) );
		$seen[ $href ] = true;
	}
}
check( 1 === $xp->query( '//*[@id="hs-hdr-dd-bg"]/a[contains(@class,"hs-hdr__more")]' )->length, 'A footer link to a page not listed above stays' );
check( 1 === $xp->query( '//a[@class="hs-hdr__logo"]/img[@src="https://hs-manacost.ru/wp-content/uploads/logo-menu.png"]' )->length, 'Phone logo comes from the Newspaper menu logo setting' );
check( 1 === $xp->query( '//div[@data-hs-level="root"]/div[@class="hs-test-panel-end"]' )->length, 'The phone panel ends with what hs_manacost_site_header_panel_end adds (the partner menu card)' );
foreach ( array( 'rocket_delay_js_exclusions', 'rocket_excluded_inline_js_content', 'rocket_exclude_defer_js', 'perfmatters_delay_js_exclusions', 'perfmatters_defer_js_exclusions', 'perfmatters_minify_js_exclusions' ) as $hook ) {
	check( isset( $GLOBALS['filters'][ $hook ] ) && in_array( 'hs-hdr-new-seen', ( $GLOBALS['filters'][ $hook ] )( array( 'x' ) ), true ), 'The inline header script stays out of ' . $hook );
}
$_SERVER['REQUEST_URI'] = '/category/%D0%BD%D0%BE%D0%B2%D0%BE%D1%81%D1%82%D0%B8/?x=1';
check( in_array( '/category/новости/', HS_Manacost_Site_Header::current_paths(), true ), 'A percent-encoded Cyrillic path still matches its section' );
$current = $xp->query( '//li[contains(@class,"hs-hdr__section") and contains(@class,"is-current")]' );
check( 1 === $current->length && 'bg' === $current->item( 0 )->getAttribute( 'data-hs-section' ), 'The BG section is current on /battleground/heroes/' );
check( $xp->query( '//a[@aria-current="page"][contains(@href,"/battleground/heroes/")]' )->length >= 2, 'The page link is marked current' );
foreach ( array( 'hs-hdr-dd-bg', 'hs-hdr-lv-bg' ) as $menu ) {
	check( 1 === $xp->query( '//*[@id="' . $menu . '"]//a[@href="https://hs-manacost.ru/battleground/strategies/"][contains(., "Тир-лист стратегий")]' )->length, 'One strategies link in ' . $menu );
}
check( str_contains( $render( '/battleground/strategies/?source=fs' ), 'hs-hdr__section is-current" data-hs-section="bg"' ), 'The filtered strategies page belongs to Battlegrounds' );
check( ! str_contains( $render( '/' ), 'is-current' ), 'Nothing is current on the home page' );
// Pages the menu no longer lists still belong to their section, on desktop and in the phone panel.
foreach ( array( '/category/gajdy-hearthstone/fun-kolodi/' => 'decks', '/vs-radar/' => 'meta', '/library/' => 'meta', '/library/battlegrounds/' => 'bg', '/battleground/video/' => 'bg', '/category/naemniki/' => 'guides', '/category/pot/' => 'guides' ) as $path => $id ) {
	$page = $render( $path );
	check( str_contains( $page, 'is-current" data-hs-section="' . $id . '"' ) && str_contains( $page, 'hs-hdr__next is-current" data-hs-open="' . $id . '"' ), $path . ' belongs to ' . $id );
}
foreach ( array( '/category/novosti/', '/category/blog/', '/lenta-sajta-hearthstone/' ) as $path ) {
	$page = $render( $path );
	check( ! str_contains( $page, 'hs-hdr__section is-current' ) && ! str_contains( $page, 'Новости' ) && ! str_contains( $page, '/category/novosti/' ), $path . ': no section is current, the menu has no «Новости»' );
}
check( str_contains( $render( '/category/gajdy-hearthstone/mage-hearthstone/' ), 'hs-hdr__section is-current" data-hs-section="guides"' ), 'A class guide belongs to «Гайды»' );

// The section names of the desktop bar open the hubs; phones, whose names open a level, get them inside it.
check( 1 === $xp->query( '//li[@data-hs-section="arena"]/a[@href="https://hs-manacost.ru/arena/"]' )->length && 0 === $xp->query( '//*[@id="hs-hdr-dd-arena"]//a[@href="https://hs-manacost.ru/arena/"]' )->length, 'Desktop: the Arena hub is the section name, not repeated in the dropdown' );
check( 1 === $xp->query( '//*[@id="hs-hdr-lv-arena"]//a[@href="https://hs-manacost.ru/arena/"][contains(., "Обзор Арены")]' )->length, 'Phones: the Arena hub in its level' );
foreach ( $xp->query( '//button[contains(@class,"hs-hdr__next")]' ) as $next ) {
	$id  = $next->getAttribute( 'data-hs-open' );
	$hub = $xp->query( '//li[@data-hs-section="' . $id . '"]/a' )->item( 0 )->getAttribute( 'href' );
	// The deck feed is a line of the first level, the other hubs open their section's level.
	$where = 'decks' === $id ? '//*[@id="hs-hdr-panel"]/*[@data-hs-level="root"]' : '//*[@id="hs-hdr-lv-' . $id . '"]';
	check( 1 === $xp->query( $where . '//a[@href="' . $hub . '"]' )->length, 'Phones reach the hub of ' . $id );
}
check( 1 === $xp->query( '//*[@id="hs-hdr-dd-guides"]//a[contains(., "Потасовки")]' )->length && 0 === $xp->query( '//*[@id="hs-hdr-lv-guides"]//a[contains(., "Потасовки")]' )->length && 1 === $xp->query( '//div[@data-hs-level="root"]//a[contains(., "Потасовки")]' )->length, '«Потасовки»: in «Гайды» on desktop, one line of the first level on phones' );

// Class crests: one row across the dropdown, two columns in the phone level.
foreach ( array( 'decks' => '/hearthstone-top-decks/mag/', 'guides' => '/category/gajdy-hearthstone/mage-hearthstone/' ) as $id => $mage ) {
	$crests = $xp->query( '//*[@id="hs-hdr-dd-' . $id . '"]/div[contains(@class,"hs-hdr__group--crests")]/ul[@class="hs-hdr__crests"]/li/a[@class="hs-hdr__crest"][./*[contains(@class,"hs-nav-ico--cls-")]][normalize-space(.) != ""]' );
	check( 11 === $crests->length && 'https://hs-manacost.ru' . $mage === $crests->item( 4 )->getAttribute( 'href' ), 'Eleven crests with names in a row: ' . $id );
	check( 11 === $xp->query( '//*[@id="hs-hdr-lv-' . $id . '"]//ul[@class="hs-hdr__classes"]/li/a' )->length, 'Eleven classes in the phone level: ' . $id );
	check( 0 === $xp->query( '//*[@id="hs-hdr-dd-' . $id . '"]/div[@class="hs-hdr__cols"]' )->length, 'No empty columns under the crests: ' . $id );
}
check( str_contains( $render( '/arena/' ), 'hs-hdr__section is-current" data-hs-section="arena"' ), 'Arena hub belongs to Arena' );

// Arena: twelve class pictures (eleven classes and neutral cards) to the card tier list of each, above the line of
// links of the dropdown and first in the phone level; lazy, sized, empty alt, the class name as the link text.
$hero_slugs = array( 'death-knight', 'demon-hunter', 'druid', 'hunter', 'mage', 'paladin', 'priest', 'rogue', 'shaman', 'warlock', 'warrior', 'neutral' );
foreach ( array( 'hs-hdr-dd-arena', 'hs-hdr-lv-arena' ) as $menu ) {
	$heroes = $xp->query( '//*[@id="' . $menu . '"]//ul[@class="hs-hdr__heroes"]/li/a[@class="hs-hdr__hero"]' );
	check( 12 === $heroes->length, 'Twelve class pictures in ' . $menu );
	foreach ( $heroes as $index => $hero ) {
		check( 'https://hs-manacost.ru/arena/card-tier-list/' . $hero_slugs[ $index ] . '/' === $hero->getAttribute( 'href' ), 'Class picture ' . $index . ' leads to its tier list in ' . $menu );
		$img = $xp->query( './/img', $hero )->item( 0 );
		check( $img && 'lazy' === $img->getAttribute( 'loading' ) && '288' === $img->getAttribute( 'width' ) && '144' === $img->getAttribute( 'height' ) && '' === $img->getAttribute( 'alt' ), 'Class picture ' . $index . ' is lazy and sized in ' . $menu );
		check( 1 === preg_match( '#/(deathknight|demonhunter|druid|hunter|mage|paladin|priest|rogue|shaman|warlock|warrior|neutral)\.webp\?ver=[0-9a-f]{8}$#', $img->getAttribute( 'src' ) ), 'Class picture ' . $index . ' is a versioned local WebP' );
		check( '' !== trim( $hero->textContent ), 'Class picture ' . $index . ' has its class name' );
	}
}
$arena_dd = $dom->getElementById( 'hs-hdr-dd-arena' );
check( 'hs-hdr__group hs-hdr__group--heroes' === $arena_dd->firstChild->getAttribute( 'class' ) && 'hs-hdr__group hs-hdr__group--line' === $arena_dd->lastChild->getAttribute( 'class' ) && 2 === $arena_dd->childNodes->length, 'Arena is the class pictures and one line of links' );
check( 2 === substr_count( $render( '/arena/card-tier-list/mage/' ), 'class="hs-hdr__hero" href="https://hs-manacost.ru/arena/card-tier-list/mage/" aria-current="page"' ), 'The current class page is marked in the dropdown and the phone level' );
foreach ( array( 'Тир-лист классов', 'Тир-лист карт', 'Легендарные группы', 'Колоды для Арены', 'Гайды по Арене' ) as $kept ) {
	check( 1 === $xp->query( '//*[@id="hs-hdr-dd-arena"]//ul[@class="hs-hdr__line"]//a[contains(., "' . $kept . '")]' )->length, 'Arena keeps «' . $kept . '»' );
}

// Cards: BG has its newest article, «Арена» none (no fresh article and no tool), escaped title, lazy picture.
$bg = $dom->getElementById( 'hs-hdr-dd-bg' );
check( str_contains( $dom->saveHTML( $bg ), 'Свежий разбор' ) && str_contains( $dom->saveHTML( $bg ), 'https://hs-manacost.ru/p501/' ), 'BG dropdown shows its newest article' );
check( str_contains( $html, 'Статья 501 &amp;<' ) && ! str_contains( $html, '<b>&amp;</b>' ), 'Card title is plain escaped text' );
check( ! str_contains( $dom->saveHTML( $dom->getElementById( 'hs-hdr-dd-arena' ) ), 'hs-hdr__card' ), 'No card without a fresh article' );
$cards = $xp->query( '//*[@id="hs-hdr-dd-bg"]//div[contains(@class,"hs-hdr__group--card")]/*[not(self::p)]' );
check( 2 === $cards->length && 'a' === $cards->item( 0 )->nodeName && ! $cards->item( 0 )->hasAttribute( 'hidden' ) && str_contains( $cards->item( 1 )->getAttribute( 'href' ), '/p503/' ) && $cards->item( 1 )->hasAttribute( 'hidden' ), 'The next fresh article waits hidden as the stand-in; no tool while articles are fresh' );
check( str_contains( $html, 'href="https://hs-manacost.ru/p502/"' ), '«Мета БГ · VIP» leads to the newest BG meta report' );
foreach ( $GLOBALS['queries'] as $q ) {
	if ( isset( $q['date_query'] ) ) {
		check( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $q['date_query'][0]['after'] ), 'The freshness date is a whole day' );
	}
}
$GLOBALS['latest'] = array( 'polya-srazhenij' => 501 );
check( 1 === substr_count( $render( '/' ), 'class="hs-hdr__card"' ), 'One fresh article: one card, no stand-in' );
$GLOBALS['latest'] = array( 'meta-game' => 601 );
$meta_card         = $render( '/' );
check( str_contains( $meta_card, 'Свежий мета-отчёт' ) && 1 === substr_count( $meta_card, 'class="hs-hdr__card" href="https://hs-manacost.ru/p601/"' ), '«Мета» shows the newest report' );
$GLOBALS['latest'] = array();
$fallback          = $render( '/' );
check( 1 === substr_count( $fallback, '<ul class="hs-hdr__figures hs-hdr__figures--one"' ) && 1 === preg_match( '~hs-hdr__figures--one"[^>]*><li><a class="hs-hdr__figure" href="https://hs-manacost\.ru/battleground/heroes/"~', $fallback ) && str_contains( $fallback, 'href="https://hs-manacost.ru/category/meta-game/"' ), 'Without fresh articles BG shows its tool and the meta link falls back' );
foreach ( $xp->query( '//img' ) as $img ) {
	if ( ! str_contains( $img->getAttribute( 'class' ) . $img->parentNode->getAttribute( 'class' ), 'logo' ) ) {
		check( 'lazy' === $img->getAttribute( 'loading' ) && $img->getAttribute( 'width' ) && $img->getAttribute( 'height' ), 'Dropdown pictures are lazy and sized' );
	}
}

// Phone: «Меню» controls the hidden panel; every section has its own level with «Назад».
$menu  = $xp->query( '//button[@class="hs-hdr__menu"]' )->item( 0 );
$panel = $dom->getElementById( 'hs-hdr-panel' );
check( $menu && 'hs-hdr-panel' === $menu->getAttribute( 'aria-controls' ) && $panel->hasAttribute( 'hidden' ), '«Меню» controls the hidden panel' );
foreach ( $xp->query( '//button[contains(@class,"hs-hdr__next")]' ) as $next ) {
	$level = $dom->getElementById( $next->getAttribute( 'aria-controls' ) );
	check( $level && $level->hasAttribute( 'hidden' ) && 1 === $xp->query( './/button[@class="hs-hdr__back"]', $level )->length, 'Each section level is hidden and has «Назад»' );
}
check( 5 === $xp->query( '//button[contains(@class,"hs-hdr__next")]' )->length, 'Five section levels' );
$rows = array();
foreach ( $xp->query( '//div[@data-hs-level="root"]/ul/li/*' ) as $row ) {
	$rows[] = trim( $row->textContent );
}
check( array( 'Лента колод', 'Колоды', 'Мета и карты', 'Поля сражений', 'Арена', 'Гайды', 'Потасовки', 'Все публикации' ) === $rows, 'First level of the phone panel: ' . implode( ', ', $rows ) );
$quick = array();
foreach ( $xp->query( '//ul[@class="hs-hdr__quick"]/li/a' ) as $a ) {
	$quick[] = trim( $a->textContent );
}
check( array( 'Колоды', 'Мета', 'Сборки БГ', 'Стратегии БГ' ) === $quick, 'Phone second row: ' . implode( ', ', $quick ) );
check( 2 === $xp->query( '//a[contains(@href,"/account/") or contains(@href,"/p9/")]' )->length, 'Cabinet on the desktop bar and in the phone panel' );
check( 1 === $xp->query( '//a[@href="https://t.me/manacost_ru"]' )->length && 1 === $xp->query( '//div[@data-hs-level="root"]//a[@href="https://t.me/manacost_ru"][@rel="noopener"]' )->length, 'Telegram only in the phone panel: desktop has the strip under the header' );
check( 0 === $xp->query( '//ul[@class="hs-hdr__secondary"]//*[contains(@class,"hs-hdr__i")]' )->length, 'The second row is plain words' );
check( ! str_contains( $html, 'Трекер' ), 'No tracker button before its release' );

// Icons: one class per name, each with a rule in the stylesheet; no inline SVG in the page. Controls are outlines,
// pages and sections are colour pictures.
$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-site-header/site-header.css' );
check( 0 === $xp->query( '//*[local-name()="svg"]' )->length, 'No inline SVG in the header' );
foreach ( $xp->query( '//*[contains(concat(" ", @class, " "), " hs-hdr__i ")]' ) as $icon ) {
	check( 1 === preg_match( '/\bhs-hdr__i--([a-z]+)\b/', $icon->getAttribute( 'class' ), $m ) && in_array( $m[1], str_contains( $icon->getAttribute( 'class' ), 'hs-hdr__i-color' ) ? HS_Manacost_Site_Header_Render::ICONS : HS_Manacost_Site_Header_Render::LINE_ICONS, true ) && 'true' === $icon->getAttribute( 'aria-hidden' ), 'Known, hidden icon: ' . $icon->getAttribute( 'class' ) );
}
foreach ( array_merge( HS_Manacost_Site_Header_Render::LINE_ICONS, HS_Manacost_Site_Header_Render::ICONS ) as $name ) {
	check( str_contains( $css, '.hs-hdr .hs-hdr__i--' . $name . ' { --hh-i: url("data:image/svg+xml,' ), 'Stylesheet draws icon ' . $name );
}

// Figures: every picture tile is a scene and, over it, its hero; both decorative, lazy and versioned by their content. Two
// a row in «Мета» and «Поля сражений», one row under the crests of «Колоды» and «Гайды», two a row on phones.
$menu_figures = array(
	'meta'   => array( 'Мета Hearthstone' => 'meta', 'Архетипы' => 'archetypes', 'Библиотека карт' => 'library', 'Дополнения' => 'expansions' ),
	'bg'     => array( 'Тир-лист стратегий' => 'strategies', 'Сборки БГ' => 'games', 'Тир-лист героев' => 'heroes', 'Хрономалии' => 'timewarp' ),
	'decks'  => array( 'Вольный формат' => 'wild', 'Подборки колод' => 'collections', 'Фан-колоды' => 'fun', 'Колоды стримеров' => 'streamers' ),
	'guides' => array( 'Раздел новичков' => 'newbies', 'Потасовки' => 'brawls', 'Авторы' => 'authors', 'Все гайды' => 'guides' ),
);
foreach ( $menu_figures as $id => $names ) {
	foreach ( array( 'dd', 'lv' ) as $where ) {
		if ( 'lv' === $where ) {
			unset( $names['Потасовки'] ); // Phones have it on the first level.
		}
		$figures = array();
		$list    = 'dd' === $where && in_array( $id, array( 'decks', 'guides' ), true ) ? 'banners' : 'figures';
		foreach ( $xp->query( '//*[@id="hs-hdr-' . $where . '-' . $id . '"]//ul[@class="hs-hdr__' . $list . '"]/li/a[@class="hs-hdr__figure"]' ) as $link ) {
			$layers = array();
			foreach ( $xp->query( './span[@aria-hidden="true"]/img[@loading="lazy"][@alt=""]', $link ) as $img ) {
				$src  = (string) $img->getAttribute( 'src' );
				$file = basename( (string) wp_parse_url( $src, PHP_URL_PATH ) );
				$path = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-site-header/figures/' . $file;
				check( str_ends_with( $src, '/' . $file . '?ver=' . hash_file( 'crc32b', $path ) ), 'The address carries the hash of the file: ' . $src );
				check( array( (int) $img->getAttribute( 'width' ), (int) $img->getAttribute( 'height' ) ) === array_slice( getimagesize( $path ), 0, 2 ), 'Recorded size of ' . $file );
				$layers[] = $img->parentNode->getAttribute( 'class' ) . ' ' . $file;
			}
			$figures[ trim( $link->textContent ) ] = $layers;
		}
		$expected = array();
		foreach ( $names as $label => $name ) {
			$expected[ $label ] = array( 'hs-hdr__figure-scene ' . $name . '-scene.webp', 'hs-hdr__figure-art ' . $name . '.webp' );
		}
		check( $expected === $figures, 'Figures of «' . $id . '» in ' . $where . ': ' . wp_json_encode( $figures, JSON_UNESCAPED_UNICODE ) );
	}
}
check( 1 === $xp->query( '//*[@id="hs-hdr-dd-guides"]//a[@href="https://hs-manacost.ru/avtory/"]' )->length, 'The authors page is in «Гайды»' );
check( 2 === $xp->query( '//*[@id="hs-hdr-dd-bg"]//a[@class="hs-hdr__figure"]//span[@class="hs-hdr__word"][.="Тир-лист"]' )->length, 'A word with a hyphen in the name of a figure stays on one line' );

// Compare the actual masks across all columns of each dropdown and its phone level.
// Figures and class crests use their own artwork. Ignore trailing navigation arrows.
preg_match_all( '/\.hs-hdr__i--([a-z]+) \{ --hh-i: url\("([^"]+)"\)/', $css, $rules );
$masks = array_combine( $rules[1], $rules[2] );
foreach ( $xp->query( '//div[@class="hs-hdr__dd" or @data-hs-level]' ) as $menu ) {
	$seen = array();
	foreach ( $xp->query( './/ul[@class="hs-hdr__list" or @class="hs-hdr__line" or @class="hs-hdr__plist"]/li/*', $menu ) as $link ) {
		$label = trim( $link->textContent );
		$icon  = $link->firstElementChild;
		check( $icon && preg_match( '/\bhs-hdr__i--([a-z]+)\b/', $icon->getAttribute( 'class' ), $match ), 'Missing icon for ' . $label );
		check( isset( $masks[ $match[1] ] ), 'Missing mask for ' . $label );
		$mask = $masks[ $match[1] ];
		check( ! isset( $seen[ $mask ] ), 'Duplicate icon for ' . ( $seen[ $mask ] ?? '' ) . ' and ' . $label );
		$seen[ $mask ] = $label;
	}
}

// «НОВОЕ»: due from the release day (Moscow) for seven days; the key carries the version.
$item  = array( 'new' => array( 'id' => 'tool', 'version' => 2, 'since' => '2026-12-13' ) );
$start = strtotime( '2026-12-13T00:00:00+03:00' );
check( null === HS_Manacost_Site_Header_Render::new_mark( $item, $start - 1 ), 'Not before the release day' );
check( array( 'key' => 'tool:2', 'until' => $start + 7 * DAY_IN_SECONDS ) === HS_Manacost_Site_Header_Render::new_mark( $item, $start ), 'Due from the release day' );
check( null !== HS_Manacost_Site_Header_Render::new_mark( $item, $start + 7 * DAY_IN_SECONDS - 1 ), 'Due on the seventh day' );
check( null === HS_Manacost_Site_Header_Render::new_mark( $item, $start + 7 * DAY_IN_SECONDS ), 'Gone after seven days' );
check( null === HS_Manacost_Site_Header_Render::new_mark( array( 'new' => array( 'id' => 'x', 'since' => '13.12.2026' ) ), $start ), 'A malformed date shows nothing' );
check( 'tool:1' === HS_Manacost_Site_Header_Render::new_mark( array( 'new' => array( 'id' => 'tool', 'since' => '2026-12-13' ) ), $start )['key'], 'Version 1 by default' );

// A fixture tree: the real one with a fixed «НОВОЕ» entry, so these checks hold whatever tree.php marks today.
$tree = HS_Manacost_Site_Header::tree();
$due  = null;
foreach ( $tree['sections'] as $s_i => $section ) {
	foreach ( $section['groups'] ?? array() as $g_i => $group ) {
		foreach ( $group['items'] as $i_i => $entry ) {
			unset( $tree['sections'][ $s_i ]['groups'][ $g_i ]['items'][ $i_i ]['new'] );
			if ( ! $due && 'list' === ( $group['layout'] ?? '' ) && ! isset( $group['only'] ) ) {
				$entry['new'] = array( 'id' => 'fixture', 'version' => 3, 'since' => '2026-11-02' );
				$entry['url'] = '/feature/?a="b"&c=<d>';
				$tree['sections'][ $s_i ]['groups'][ $g_i ]['items'][ $i_i ] = $entry;
				$due = array( $section['id'], $entry, strtotime( '2026-11-02T12:00:00+03:00' ) );
			}
		}
	}
}
check( null !== $due, 'The fixture tree has a feature to mark' );
[ $section_id, $entry, $noon ] = $due;
$key = HS_Manacost_Site_Header_Render::new_mark( $entry, $noon )['key'];
$marked = new DOMDocument();
$marked->loadHTML( '<?xml encoding="utf-8"?>' . HS_Manacost_Site_Header_Render::header( $tree, array( '/' ), $noon ) );
$mx     = new DOMXPath( $marked );
check( 2 === $mx->query( '//span[@class="hs-hdr__new"][@data-hs-new="' . $key . '"][.="Новое"]' )->length, 'Plate on the feature in the dropdown and in the phone level' );
check( 0 === $mx->query( '//*[contains(@class,"hs-hdr__dot")]' )->length, 'No dot by the section: only the plate marks the feature' );
$after = HS_Manacost_Site_Header_Render::header( $tree, array( '/' ), $noon + 8 * DAY_IN_SECONDS );
check( ! str_contains( $after, 'data-hs-new' ), 'No marks once the week is over' );
check( array( array( 'k' => $key, 'p' => $entry['url'], 'u' => HS_Manacost_Site_Header_Render::new_mark( $entry, $noon )['until'] * 1000 ) ) === HS_Manacost_Site_Header_Render::news( $tree, $noon ), 'The script gets the key, the feature path and the end' );
$script = HS_Manacost_Site_Header::script_tag( $noon, $tree );
check( 1 === preg_match( '#^<script id="hs-site-header" data-hs-new="[^"<>]*">\(function#', $script ) && str_contains( $script, '&quot;fixture:3&quot;' ), 'Inline script carries the due marks, escaped' );
check( 1 === preg_match( '#^<script id="hs-site-header">\(function#', HS_Manacost_Site_Header::script_tag( $noon + 8 * DAY_IN_SECONDS, $tree ) ), 'No data attribute once no mark is due' );
ob_start();
HS_Manacost_Site_Header::head_script();
check( str_starts_with( (string) ob_get_clean(), '<script id="hs-site-header"' ), 'wp_head prints the script' );

// Other menus are left alone; the phone sheet menu is dropped; off means untouched.
check( null === HS_Manacost_Site_Header::replace_menu( null, (object) array( 'theme_location' => 'footer-menu', 'menu_class' => 'sf-menu' ) ), 'Footer menu untouched' );
check( '' === HS_Manacost_Site_Header::replace_menu( null, (object) array( 'theme_location' => 'header-menu', 'menu_class' => 'td-mobile-main-menu' ) ), 'Old phone sheet menu dropped' );
check( 'x' === HS_Manacost_Site_Header::replace_menu( 'x', $desktop ), 'Markup from an earlier filter wins' );

// The choice between two home pages belongs to hs-new-home: nothing without it, one pair per menu with it.
check( ! str_contains( $html, 'data-hs-home' ), 'No switch without the new home page' );
// Inside a condition: PHP would declare a plain class before the first line runs.
if ( ! class_exists( 'HS_New_Home_Switch' ) ) {
	final class HS_New_Home_Switch { public static function links( callable $icon ): string { return '<div class="hs-hdr__switch">' . $icon( 'home' ) . '</div>'; } }
}
$both = new DOMDocument();
$both->loadHTML( '<?xml encoding="utf-8"?>' . $render( '/' ) );
$bx   = new DOMXPath( $both );
foreach ( array( '//div[contains(@class,"hs-hdr__row2")]/div[@class="hs-hdr__switch"][not(following-sibling::*)]', '//div[@data-hs-level="root"]/div[@class="hs-hdr__switch"][following-sibling::div[@class="hs-hdr__pfoot"]]' ) as $place ) {
	check( 1 === $bx->query( $place . '//*[contains(@class,"hs-hdr__i--house")]' )->length, 'The home page switch stands in ' . $place );
}

echo "PASS\n";
