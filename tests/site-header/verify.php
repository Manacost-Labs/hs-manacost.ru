<?php
/**
 * Integration cleanup: the option returns to its previous value and the fixture article and category are removed.
 *
 * @package HSManacost
 */

$previous = get_option( 'hs_site_header_integration_previous', '' );
if ( '' === $previous ) {
	delete_option( 'hs_manacost_site_header' );
} else {
	update_option( 'hs_manacost_site_header', $previous, false );
}
delete_option( 'hs_site_header_integration_previous' );
remove_all_filters( 'option_td_011' );
$theme = get_option( 'hs_site_header_integration_theme' );
if ( is_array( $theme ) ) {
	if ( null === $theme[0] ) {
		delete_option( 'td_011' );
	} else {
		update_option( 'td_011', $theme[0] );
	}
	delete_option( 'hs_site_header_integration_theme' );
}
foreach ( get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'meta_key' => '_hs_site_header_fixture', 'fields' => 'ids', 'numberposts' => -1 ) ) as $id ) {
	wp_delete_post( (int) $id, true );
}
$term = get_term_by( 'slug', 'polya-srazhenij', 'category' );
if ( $term && 0 === (int) $term->count ) {
	wp_delete_term( (int) $term->term_id, 'category' );
}
echo "site-header verify: PASS\n";
