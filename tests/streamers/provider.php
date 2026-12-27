<?php
/** Synthetic responses for the offline test and disposable WordPress. */
function streamers_response( string $path ): array {
	$deck = array(
		'deck_code' => 'AAECAfHhBAqWggfDgweCmAfSrgeosQeb1AeE6Ael+ge3gAiLhggKh/YE/fwGgf0GupUHmLAH0MUHi/oH2/oH+/sHvYwIAAA=',
		'deck_id' => 413, 'player_class' => 'DEATHKNIGHT', 'archetype' => 'Blood DK',
		'format' => 'standard', 'wins' => 9, 'losses' => 3, 'peak_rank' => 23,
		'last_played_at' => gmdate( 'c', time() - 300 ),
		'vod' => array( 'url' => 'https://www.twitch.tv/videos/123?t=20s' ),
	);
	$player = array(
		'slug' => 'snow_ice', 'login' => 'snow_ice', 'display_name' => 'Snow Ice',
		'language' => 'ru', 'followers' => 83, 'decks_total' => 1,
		'recent_decks' => array( $deck ), 'description' => 'Snow <script>alert(1)</script>',
		'avatar_url' => 'https://invalid.example/bad.png',
	);
	$rows = match ( $path ) {
		'/v1/hsguru/streamers' => array( $player ),
		'/v1/hsguru/streamers/snow_ice/decks' => array( $deck ),
		'/v1/hsguru/streaming-now' => array( array( 'login' => 'snow_ice', 'display_name' => 'Snow Ice', 'viewers' => 12, 'title' => 'Ladder', 'streamer' => $player ) ),
		default => array(),
	};
	return array( 'data' => $rows, 'streamer' => $player, 'meta' => array( 'count' => count( $rows ), 'fetched_at' => gmdate( 'c' ), 'observed_at' => gmdate( 'c' ) ) );
}
