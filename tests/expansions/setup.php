<?php
/**
 * Integration fixture: set tags in the disposable WordPress. «kataklizm» (an expansion) and
 * «exo-beskonechnosti» (a mini-set) have a published post, «temnaya-imperiya» has none; the other
 * sets have no tag. Runs through `wp eval-file`.
 *
 * @package HSManacost
 */

delete_option( HS_Expansions_Page::DISABLE_OPTION );
$ids = array();
foreach ( array( 'kataklizm' => 'Катаклизм', 'temnaya-imperiya' => 'Темная Империя', 'exo-beskonechnosti' => 'Эхо Бесконечности', '15-sezon-polej-srazhenij' => '15-й сезон Полей сражений' ) as $slug => $name ) {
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
wp_set_post_tags( $post, array( 'kataklizm', 'exo-beskonechnosti', '15-sezon-polej-srazhenij' ) );
foreach ( get_posts( array( 'tag' => 'temnaya-imperiya', 'numberposts' => -1, 'post_status' => 'any', 'fields' => 'ids' ) ) as $other ) {
	wp_remove_object_terms( $other, 'temnaya-imperiya', 'post_tag' );
}
$markup  = implode( ' ', array_map( static fn( $id ) => '[hs_patch version="37.2.2" card="' . $id . '"]', array( 'BG37_035', 'BG32_172', 'BG32_235', 'BG37_314' ) ) );
$markup .= "\n\n" . '[hs_patch version="37.0.2" card="BG36_853"]' . "\n\n" . '[hs_patch version="37.0.2" card="BG36_362"]';
$article = wp_insert_post(
	array(
		'post_title'   => 'Integration patch shortcodes',
		'post_content' => $markup,
		'post_status'  => 'draft',
	)
);
wp_update_post( array( 'ID' => $article, 'post_status' => 'publish' ) );
if ( $markup !== get_post_field( 'post_content', $article, 'raw' ) ) {
	throw new RuntimeException( 'Unexpected change to shortcode markup' );
}
echo wp_json_encode(
	array(
		'article' => get_permalink( $article ),
		'url'   => HS_Expansions_Page::url(),
		'tags'  => $ids,
		'post'  => $post,
		'links' => HS_Expansions_Page::tag_links(),
	),
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
