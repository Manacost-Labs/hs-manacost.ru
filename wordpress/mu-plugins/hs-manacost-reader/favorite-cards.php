<?php
/**
 * Favourite cards of a reader profile: names and pictures from the card library, and its search for the picker.
 *
 * The reader service stores only card IDs. This read-only route answers with public library data and skips
 * everything the library does not have, so a stored ID can never become a foreign picture or text.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Cards the picker offers before a search. */
const HS_READER_STARTER_CARDS = array( 'EX1_298', 'EX1_572', 'LOE_011', 'GVG_110', 'EX1_062', 'EX1_116', 'OG_280', 'EX1_016', 'EX1_561', 'EX1_383', 'OG_134', 'EX1_100' );

/** Most cards in one answer of the search. */
const HS_READER_CARDS_FOUND = 24;

/**
 * Public view of a library card, or null when there is no picture of it.
 *
 * @param array<string, mixed>|null $card Library row.
 * @return array{id: string, name: string, image: string, full: string}|null
 */
function hs_reader_favorite_card( ?array $card ): ?array {
	if ( null === $card ) {
		return null;
	}
	$id    = (string) $card['id'];
	$image = HS_Card_Renders::url( $id );
	return '' === $image ? null : array(
		'id'    => $id,
		'name'  => (string) $card['name'],
		'image' => $image,
		'full'  => HS_Card_Renders::url( $id, 512 ),
	);
}

/**
 * Cards whose Russian or English name has the text: names that start with it first, then Standard cards.
 *
 * @param string $query Clean search text.
 * @return list<array{id: string, name: string, image: string, full: string}>
 */
function hs_reader_favorite_cards_found( string $query ): array {
	$fold   = static fn( string $text ): string => mb_strtolower( str_replace( array( 'ё', 'Ё' ), 'е', $text ) );
	$needle = $fold( $query );
	$found  = array();
	foreach ( HS_Card_Library_Snapshot::cards() as $card ) {
		$name = $fold( (string) $card['name'] );
		$at   = mb_strpos( $name . ' ' . $fold( (string) ( $card['en'] ?? '' ) ), $needle );
		if ( false === $at ) {
			continue;
		}
		$order = array( 0 === $at ? 0 : 1, empty( $card['std'] ) ? 1 : 0, $name, (int) $card['dbf'] );
		// One card has a row for each set it was printed in.
		if ( ! isset( $found[ $name ] ) || $order < $found[ $name ][0] ) {
			$found[ $name ] = array( $order, $card );
		}
	}
	usort( $found, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
	$cards = array();
	foreach ( $found as $row ) {
		$card = hs_reader_favorite_card( $row[1] );
		if ( null !== $card ) {
			$cards[] = $card;
		}
		if ( count( $cards ) === HS_READER_CARDS_FOUND ) {
			break;
		}
	}
	return $cards;
}

/**
 * Answer ids=A,B,C with these cards, q=text with a search and an empty request with the starter cards.
 *
 * @param WP_REST_Request $request Public request.
 */
function hs_reader_favorite_cards( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$ids   = $request->get_param( 'ids' );
	$query = $request->get_param( 'q' );
	if ( ( null !== $ids && ( ! is_string( $ids ) || ! preg_match( '/\A[A-Za-z0-9_]{2,40}(?:,[A-Za-z0-9_]{2,40}){0,2}\z/', $ids ) ) )
		|| ( null !== $query && ( ! is_string( $query ) || strlen( $query ) > 240 ) ) ) {
		return new WP_Error( 'invalid_input', 'ids or q', array( 'status' => 400 ) );
	}
	$items = array();
	if ( class_exists( 'HS_Card_Library_Snapshot' ) && class_exists( 'HS_Card_Renders' ) && ! HS_Card_Library_Page::disabled() ) {
		$text = null === $query ? '' : HS_Card_Library_Filters::search( $query );
		if ( null === $ids && mb_strlen( $text ) > 1 ) {
			$items = hs_reader_favorite_cards_found( $text );
		} elseif ( null !== $ids || '' === $text ) {
			$wanted = null === $ids ? HS_READER_STARTER_CARDS : array_unique( explode( ',', $ids ) );
			$items  = array_values( array_filter( array_map( static fn( string $id ): ?array => hs_reader_favorite_card( HS_Card_Library_Snapshot::card_by_id( $id ) ), $wanted ) ) );
		}
	}
	$response = new WP_REST_Response( array( 'items' => $items ) );
	// An empty answer may be a library in the middle of an import: do not keep it.
	$response->header( 'Cache-Control', array() === $items ? 'no-store' : 'public, max-age=600' );
	return $response;
}

/** Register the public read; it exposes nothing that the card library does not. */
function hs_reader_favorite_cards_route(): void {
	register_rest_route(
		'manacost-reader/v1',
		'/favorite-cards',
		array(
			'methods'             => 'GET',
			'callback'            => 'hs_reader_favorite_cards',
			'permission_callback' => '__return_true',
		)
	);
}
