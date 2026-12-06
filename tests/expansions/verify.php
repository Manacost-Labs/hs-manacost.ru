<?php
/**
 * Integration checks inside WordPress: the disable switch returns the path to normal routing,
 * and the fixture is removed.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

update_option( HS_Expansions_Page::DISABLE_OPTION, 1 );
$_SERVER['REQUEST_URI'] = '/expansions/';
if ( array( 'name' => 'expansions' ) !== HS_Expansions_Page::request( array( 'name' => 'expansions' ) ) ) {
	$fail( 'Disabled page is not routed' );
}
delete_option( HS_Expansions_Page::DISABLE_OPTION );
if ( array( 'hs_expansions' => 1 ) !== HS_Expansions_Page::request( array( 'name' => 'expansions' ) ) ) {
	$fail( 'Enabled page is routed again' );
}
foreach ( get_posts( array( 'title' => 'Integration expansions tag post', 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $post ) {
	wp_delete_post( $post, true );
}
foreach ( array( 'kataklizm', 'temnaya-imperiya' ) as $slug ) {
	$term = get_term_by( 'slug', $slug, 'post_tag' );
	if ( $term instanceof WP_Term ) {
		wp_delete_term( $term->term_id, 'post_tag' );
	}
}
echo "expansions verify: PASS\n";
