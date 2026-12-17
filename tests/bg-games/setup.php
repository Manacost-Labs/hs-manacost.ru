<?php
/**
 * Integration fixture: twelve games built from a real recorded match and its parsed replay.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress; no provider request is made.
 *
 * @package HSManacost
 */

$fixtures = '/var/www/html/.integration/bg-games';
$match    = json_decode( (string) file_get_contents( $fixtures . '/match.json' ), true )['data'];
$replay   = json_decode( (string) file_get_contents( $fixtures . '/replay.json' ), true );
$names    = json_decode( (string) file_get_contents( $fixtures . '/catalog.json' ), true );
$replay['tiers'] = array_combine( array_map( 'intval', array_keys( $replay['tiers'] ) ), array_values( $replay['tiers'] ) );

$games = array();
for ( $index = 0; $index < 12; $index++ ) {
	$copy                 = $match;
	$copy['review_id']    = sprintf( '%08x-0000-4000-8000-%012x', $index + 1, $index + 1 );
	$copy['played_at_ms'] = $match['played_at_ms'] - $index * 600000;
	$copy['rating']       = $match['rating'] + $index;
	if ( 1 === $index % 3 ) {
		// A second hero and minion type, rated higher, so the filters have something to tell apart.
		$copy['hero_card_id']   = 'BG36_HERO_002';
		$copy['dominant_tribe'] = 'PIRATE';
		$copy['rating']         = 8400 + $index;
		$copy['post_match']['playerIdToCardIdMapping']['4'] = 'BG36_HERO_002';
	}
	$games[] = HS_BG_Games_Summary::build( $copy, $replay );
}
// The first game pressed its hero power, so the game page shows that chart.
$games[0]['series']['powers'] = array( 0, 1, 1, 0, 2, 1, 1, 1, 1, 1, 1, 1, 1, 2 );
$games[0]['power']            = 'BG26_HERO_102p';
$games[0]['series']['damage'][0][0] = 'BG21_025_G';
update_option(
	HS_BG_Games_Sync::OPTION,
	array(
		'games'   => $games,
		'failed'  => array(),
		'updated' => time(),
	),
	false
);
update_option(
	HS_BG_Games_Catalog::OPTION,
	array(
		'cards'       => $names,
		'source'      => 0,
		'page'        => 1,
		'complete_at' => time(),
	),
	false
);
delete_option( HS_BG_Games_Page::DISABLE_OPTION );
delete_option( HS_BG_Games_Embed::OPTION );
$article = wp_insert_post(
	array(
		'post_title'   => 'Партия недели на Полях сражений',
		'post_content' => '<p>Разбор партии.</p>[hs_bg_game id="' . substr( $games[1]['id'], 0, 8 ) . '"]<p>Конец разбора.</p>',
		'post_status'  => 'publish',
		'post_type'    => 'post',
	)
);

$author_password = wp_generate_password( 24, false );
$existing_author = get_user_by( 'login', 'bg-games-author' );
$author_id       = wp_insert_user(
	array(
		'ID'         => $existing_author ? $existing_author->ID : 0,
		'user_login' => 'bg-games-author',
		'user_pass'  => $author_password,
		'role'       => 'author',
	)
);
if ( is_wp_error( $author_id ) ) {
	throw new RuntimeException( $author_id->get_error_message() );
}
wp_set_password( $author_password, (int) $author_id );
// An author workspace without post editing still may copy a public game shortcode.
( new WP_User( $author_id ) )->add_cap( 'edit_posts', false );

echo wp_json_encode(
	array(
		'games' => count( array_filter( $games ) ),
		'first' => $games[0]['id'],
		'pirates' => count( array_filter( $games, static fn( array $game ): bool => 'PIRATE' === $game['tribe'] ) ),
		'url'   => HS_BG_Games_Page::url(),
		'article' => get_permalink( $article ),
		'author_password' => $author_password,
	)
);
