<?php
/**
 * Integration fixture: the new header switched on, a Battlegrounds category with a fresh article for the dropdown
 * card. Runs through `wp eval-file` in the disposable WordPress; verify.php removes everything again.
 *
 * @package HSManacost
 */

add_option( 'hs_site_header_integration_previous', (string) get_option( 'hs_manacost_site_header', '' ), '', false );
update_option( 'hs_manacost_site_header', '1', false );
$term = term_exists( 'polya-srazhenij', 'category' );
$term = $term ? $term : wp_insert_term( 'Поля сражений', 'category', array( 'slug' => 'polya-srazhenij' ) );
$post = wp_insert_post(
	array(
		'post_title'    => 'Свежий разбор для шапки',
		'post_status'   => 'publish',
		'post_type'     => 'post',
		'post_category' => array( (int) $term['term_id'] ),
		'meta_input'    => array( '_hs_site_header_fixture' => '1' ),
	)
);
echo wp_json_encode(
	array(
		'post' => $post,
		'term' => (int) $term['term_id'],
		'url'  => get_permalink( $post ),
	)
);
