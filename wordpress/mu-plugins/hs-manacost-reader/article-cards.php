<?php
/**
 * Public cover and section data for article cards in the reader account.
 *
 * The reader BFF stores only titles and paths; this read-only route adds the
 * already public cover image and section of the same published articles.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Build one public card or null for anything that is not a safe public article.
 *
 * @param int $post_id Article identifier.
 * @return array<string, int|string>|null
 */
function hs_reader_article_card( int $post_id ): ?array {
	$article = hs_reader_public_article( $post_id, true );
	if ( empty( $article['allowed'] ) ) {
		return null;
	}
	$card     = array( 'postId' => $post_id );
	$image_id = (int) get_post_thumbnail_id( $post_id );
	$image    = $image_id ? wp_get_attachment_image_url( $image_id, 'medium' ) : false;
	if ( is_string( $image ) && str_starts_with( $image, home_url( '/' ) ) ) {
		$card['image']  = $image;
		$srcset         = wp_get_attachment_image_srcset( $image_id, 'medium' );
		$card['srcset'] = is_string( $srcset ) ? $srcset : '';
	}
	foreach ( get_the_category( $post_id ) as $category ) {
		if ( 'uncategorized' !== $category->slug && '' !== $category->name ) {
			$card['section'] = wp_specialchars_decode( wp_strip_all_tags( $category->name ), ENT_QUOTES );
			break;
		}
	}
	return $card;
}

/**
 * Return cards for at most 20 distinct article ids.
 *
 * @param WP_REST_Request $request Public request with ids=1,2,3.
 */
function hs_reader_article_cards( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$raw = $request->get_param( 'ids' );
	if ( ! is_string( $raw ) || ! preg_match( '/^[1-9][0-9]{0,15}(?:,[1-9][0-9]{0,15}){0,19}$/', $raw ) ) {
		return new WP_Error( 'invalid_input', 'ids', array( 'status' => 400 ) );
	}
	$items = array();
	foreach ( array_unique( array_map( 'intval', explode( ',', $raw ) ) ) as $post_id ) {
		$card = hs_reader_article_card( $post_id );
		if ( $card ) {
			$items[] = $card;
		}
	}
	$response = new WP_REST_Response( array( 'items' => $items ) );
	$response->header( 'Cache-Control', 'public, max-age=600' );
	return $response;
}

/** Register the public read; it exposes nothing that the article page does not. */
function hs_reader_article_cards_route(): void {
	register_rest_route(
		'manacost-reader/v1',
		'/cards',
		array(
			'methods'             => 'GET',
			'callback'            => 'hs_reader_article_cards',
			'permission_callback' => '__return_true',
		)
	);
}
