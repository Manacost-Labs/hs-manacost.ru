<?php
// Footer columns and copyright year; only WordPress boundaries are substituted.
define( 'ABSPATH', '/' );
$GLOBALS['hooks'] = array();
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][] = $hook; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][] = $hook; }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-footer.php';

check( in_array( 'pre_wp_nav_menu', $GLOBALS['hooks'], true ) && in_array( 'option_td_011', $GLOBALS['hooks'], true ), 'Hooks registered' );
$other = (object) array( 'theme_location' => 'header-menu', 'echo' => false );
check( null === HS_Manacost_Footer::menu( null, $other ), 'Other menus are untouched' );
check( 'x' === HS_Manacost_Footer::menu( 'x', (object) array( 'theme_location' => 'footer-menu', 'echo' => false ) ), 'Earlier short-circuit wins' );
$html = HS_Manacost_Footer::menu( null, (object) array( 'theme_location' => 'footer-menu', 'echo' => false ) );
check( 6 === substr_count( $html, '<h2 class="hs-footer-h">' ), 'Six columns' );
check( str_contains( $html, 'href="https://example.test/feedback/?type=bug">Сообщить об ошибке</a>' ) && str_contains( $html, '/feedback/?type=idea' ), 'Feedback links' );
check( 1 === substr_count( $html, 'href="https://example.test/avtory/">Авторы</a>' ), 'One authors link' );
check( 1 === substr_count( $html, 'href="https://example.test/assets/">Ассеты</a>' ), 'One assets link' );
check( 1 === substr_count( $html, 'href="https://api.hs-manacost.ru/docs">API для разработчиков</a>' ), 'Developer docs' );
preg_match_all( '/href="([^"]+)"/', $html, $m );
foreach ( $m[1] as $url ) {
	check( 'https://api.hs-manacost.ru/docs' === $url || str_starts_with( $url, 'https://example.test/' ), 'Only site links: ' . $url );
}
check( count( $m[1] ) === count( array_unique( $m[1] ) ), 'No duplicate links' );
check( str_contains( $html, 'href="' . home_url( '/vs-radar/' ) . '"' ) || str_contains( $html, '/vs-radar/">VS Радар</a>' ), 'VS radar in the guides column' );
check( str_contains( $html, 'aria-label="Разделы сайта"' ), 'Navigation landmark' );
ob_start();
$ret = HS_Manacost_Footer::menu( null, (object) array( 'theme_location' => 'footer-menu', 'echo' => true ) );
check( '' === $ret && $html === ob_get_clean(), 'Echo mode prints once' );

$year = gmdate( 'Y' );
$opts = HS_Manacost_Footer::copyright( array( 'tds_footer_copyright' => 'Manacost 2013-2025 Все права защищены.' ) );
check( "Manacost 2013–$year Все права защищены." === $opts['tds_footer_copyright'], 'Copyright year: ' . $opts['tds_footer_copyright'] );
check( 'no' === HS_Manacost_Footer::copyright( 'no' ), 'Non-array options pass through' );
check( array( 'a' => 1 ) === HS_Manacost_Footer::copyright( array( 'a' => 1 ) ), 'Missing copyright passes through' );
echo "PASS\n";
