<?php
/**
 * Plugin Name: Reader buttons of an article on the integration stand
 *
 * The reader module works only on the real domains. The stand script copies its article-favorite.php here with other
 * function names, so the articles get the real buttons, styles and script.
 *
 * @package Manacost
 */

/** Every article of the fixture is open to readers. */
function hs_test_favorite_article( int $post_id ): array {
	return array( 'allowed' => true, 'path' => (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH ) );
}
/** So are its comments. */
function hs_test_comment_article( int $post_id ): array {
	return hs_test_favorite_article( $post_id );
}
require_once __DIR__ . '/hs-manacost-reader/assets.php';
require ABSPATH . '.integration/cover-hero/article-favorite.php';
add_filter( 'the_content', 'hs_test_article_favorite_content', 20 );
add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( is_singular( 'post' ) ) {
			hs_manacost_reader_enqueue_style( 'ui' );
			hs_manacost_reader_enqueue_style( 'favorite' );
			hs_manacost_reader_enqueue_script( 'favorite' );
			hs_manacost_reader_tailwind_assets();
		}
	},
	20
);
