<?php
/**
 * Integration fixture: two set tags in the disposable WordPress. «kataklizm» has a published post,
 * «temnaya-imperiya» has none; the other sets have no tag. Runs through `wp eval-file`.
 *
 * @package HSManacost
 */

delete_option( HS_Expansions_Page::DISABLE_OPTION );
$ids = array();
foreach ( array( 'kataklizm' => 'Катаклизм', 'temnaya-imperiya' => 'Темная Империя' ) as $slug => $name ) {
	$term = get_term_by( 'slug', $slug, 'post_tag' );
	if ( ! $term instanceof WP_Term ) {
		$made = wp_insert_term( $name, 'post_tag', array( 'slug' => $slug ) );
		$term = is_wp_error( $made ) ? null : get_term( $made['term_id'], 'post_tag' );
	}
	$ids[ $slug ] = $term instanceof WP_Term ? $term->term_id : 0;
}
$post = wp_insert_post(
	array(
		'post_title'   => 'Integration expansions tag post',
		'post_content' => 'Катаклизм.',
		'post_status'  => 'publish',
		'post_type'    => 'post',
	)
);
wp_set_post_tags( $post, array( 'kataklizm' ) );
// The «all cards» post of the Echoes of the Infinite mini-set: its mini-card becomes a link.
$all_cards = get_page_by_path( 'vse-karty-mini-nabora-otgoloski-beskonechnosti', OBJECT, 'post' );
if ( ! $all_cards instanceof WP_Post ) {
	$all_cards = get_post(
		wp_insert_post(
			array(
				'post_title'   => 'Integration expansions all cards post',
				'post_name'    => 'vse-karty-mini-nabora-otgoloski-beskonechnosti',
				'post_content' => 'Все карты мини-набора.',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		)
	);
}
foreach ( get_posts( array( 'tag' => 'temnaya-imperiya', 'numberposts' => -1, 'post_status' => 'any', 'fields' => 'ids' ) ) as $other ) {
	wp_remove_object_terms( $other, 'temnaya-imperiya', 'post_tag' );
}
echo wp_json_encode(
	array(
		'url'   => HS_Expansions_Page::url(),
		'tags'  => $ids,
		'post'  => $post,
		'links' => HS_Expansions_Page::tag_links(),
		'posts' => HS_Expansions_Page::post_links(),
	),
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
