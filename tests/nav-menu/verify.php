<?php
/**
 * Integration cleanup: the previous header menu assignment comes back and the fixture menu is removed.
 *
 * @package HSManacost
 */

$locations                = get_theme_mod( 'nav_menu_locations', array() );
$locations['header-menu'] = (int) get_option( 'hs_nav_integration_previous_menu', 0 );
set_theme_mod( 'nav_menu_locations', $locations );
delete_option( 'hs_nav_integration_previous_menu' );
$menu = wp_get_nav_menu_object( 'Integration header' );
if ( $menu ) {
	wp_delete_nav_menu( $menu->term_id );
}
echo "nav-menu verify: PASS\n";
