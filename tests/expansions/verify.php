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
if ( array( 'hs_expansions' => 'sets' ) !== HS_Expansions_Page::request( array( 'name' => 'expansions' ) ) ) {
	$fail( 'Enabled page is routed again' );
}
$_SERVER['REQUEST_URI'] = '/battleground/seasons/';
if ( array( 'hs_expansions' => 'seasons' ) !== HS_Expansions_Page::request( array( 'pagename' => 'battleground/seasons' ) ) ) {
	$fail( 'The seasons page is routed' );
}
// The tag of a season gets its band through the category archive filter.
$season = get_term_by( 'slug', '15-sezon-polej-srazhenij', 'post_tag' );
$art    = $season instanceof WP_Term ? apply_filters( 'hs_category_archive_term_art', null, $season ) : null;
if ( ! is_array( $art ) || ! str_contains( (string) $art['src'], '/hs-expansions/band/season-15-700.webp' ) ) {
	$fail( 'A season tag gets its own header art' );
}
if ( ! shortcode_exists( 'hs_patch' ) || '' !== do_shortcode( '[hs_patch version="../" card="BG32_235"]' ) ) {
	$fail( 'Only registered snapshots can be embedded' );
}
foreach ( array( 'Integration expansions tag post', 'Integration patch shortcodes' ) as $title ) {
	foreach ( get_posts( array( 'title' => $title, 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $post ) {
		wp_delete_post( $post, true );
	}
}
foreach ( array( 'kataklizm', 'temnaya-imperiya', 'exo-beskonechnosti', '15-sezon-polej-srazhenij' ) as $slug ) {
	$term = get_term_by( 'slug', $slug, 'post_tag' );
	if ( $term instanceof WP_Term ) {
		wp_delete_term( $term->term_id, 'post_tag' );
	}
}
echo "expansions verify: PASS\n";
