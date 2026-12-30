<?php
/** Decks of the last three days: a known channel, a new one, a brawl and a broken row. */
function streamers_fresh_response(): array {
	$row = static fn( string $login, string $name, array $more = array() ): array => $more + array(
		'format'             => 'standard',
		'deck_code'          => 'AAECAf0EAA8BAgMEBQYHCAkKCwwNDg8A',
		'archetype'          => 'Spell Mage',
		'player_class'       => 'MAGE',
		'streamer'           => $name,
		'streamer_login'     => $login,
		'streamer_language'  => 'ru',
		'wins'               => 3,
		'losses'             => 1,
		'peak_legend_rank'   => 7,
		'latest_legend_rank' => 9,
		'worst_legend_rank'  => 12,
		'first_played_at'    => gmdate( 'c', time() - 3600 ),
		'last_played_at'     => gmdate( 'c', time() - 60 ),
		'vod_url'            => 'https://www.twitch.tv/videos/77?t=1h2m3s',
	);
	return array(
		'fetched_at'  => gmdate( 'c' ),
		'publication' => array( 'stale' => false ),
		'data'        => array(
			'structured' => array(
				'rows' => array(
					$row( 'pocketbacon_live', 'PocketBacon' ),
					$row( 'fresh_face', 'Fresh Face' ),
					$row( 'fresh_face', 'Fresh Face', array( 'format' => 'brawl' ) ),
					$row( 'bad login', 'Broken' ),
					'broken',
				),
			),
		),
	);
}

/** Synthetic responses for the offline test and disposable WordPress. */
function streamers_response( string $path ): array {
	if ( '/datasets/hsreplay_streamer_decks' === $path ) {
		return streamers_fresh_response();
	}
	$now       = time();
	$day       = 86400;
	$dk_code   = 'AAECAfHhBAqWggfDgweCmAfSrgeosQeb1AeE6Ael+ge3gAiLhggKh/YE/fwGgf0GupUHmLAH0MUHi/oH2/oH+/sHvYwIAAA=';
	$mage_code = 'AAECAf0EAA8BAgMEBQYHCAkKCwwNDg8A';
	$dk_code_2 = 'AAECAfHhBAKWggfDgwcBAgMEBQYHCAkKCwwNDg8A';
	$deck_now  = array(
		'deck_id'        => 413,
		'deck_code'      => $dk_code,
		'player_class'   => 'DEATHKNIGHT',
		'archetype'      => 'Blood DK',
		'format'         => 'standard',
		'wins'           => 9,
		'losses'         => 3,
		'peak_rank'      => 23,
		'latest_rank'    => 31,
		'worst_rank'     => 64,
		'last_played_at' => gmdate( 'c', $now - 300 ),
		'first_seen_at'  => gmdate( 'c', $now - 2 * $day ),
		'vod'            => array(
			'url'        => 'https://www.twitch.tv/videos/123?t=20s',
			'title'      => 'Топ-25 Легенды на ДК',
			'started_at' => gmdate( 'c', $now - 3600 ),
		),
	);
	$deck_mid  = array(
		'deck_id'        => 414,
		'deck_code'      => $dk_code_2,
		'player_class'   => 'DEATHKNIGHT',
		'archetype'      => 'Frost DK',
		'format'         => 'standard',
		'wins'           => 6,
		'losses'         => 6,
		'peak_rank'      => 58,
		'latest_rank'    => 72,
		'last_played_at' => gmdate( 'c', $now - 2 * $day ),
		'vod'            => null,
	);
	$deck_old  = array(
		'deck_id'        => 415,
		'deck_code'      => $mage_code,
		'player_class'   => 'MAGE',
		'archetype'      => 'Spell Mage',
		'format'         => 'standard',
		'wins'           => 4,
		'losses'         => 8,
		'peak_rank'      => 120,
		'latest_rank'    => 140,
		'last_played_at' => gmdate( 'c', $now - 9 * $day ),
		'vod'            => null,
	);
	$snow      = array(
		'slug'           => 'snow_ice',
		'login'          => 'snow_ice',
		'display_name'   => 'Snow Ice',
		'language'       => 'ru',
		'followers'      => 83,
		'decks_total'    => 3,
		'last_played_at' => gmdate( 'c', $now - 300 ),
		'window'         => array(
			'decks'          => 3,
			'best_rank'      => 23,
			'last_played_at' => gmdate( 'c', $now - 300 ),
		),
		'twitch_url'     => 'https://www.twitch.tv/snow_ice',
		'youtube_url'    => 'https://www.youtube.com/@snow_ice',
		'x_url'          => 'https://x.com/snow_ice_hs',
		'links'          => array(
			array( 'kind' => 'x', 'url' => 'https://twitter.com/snow_ice_dup' ),
			array( 'kind' => 'telegram', 'url' => 'https://t.me/snow_ice_hs' ),
			array( 'kind' => 'discord', 'url' => 'https://discord.gg/snowice' ),
			array( 'kind' => 'discord', 'url' => 'https://discord.com/invite/dup' ),
			array( 'kind' => 'vk', 'url' => 'https://vk.com/snow_ice' ),
			array( 'kind' => 'boosty', 'url' => 'https://boosty.to/snow_ice' ),
			array( 'kind' => 'other', 'url' => 'https://kick.com/snow_ice' ),
			array( 'kind' => 'other', 'url' => 'https://gaming.amazon.com/home' ),
			array( 'kind' => 'other', 'url' => 'javascript:alert(1)' ),
			array( 'kind' => 'other', 'url' => 'http://x.com/insecure' ),
			array( 'kind' => 'other', 'url' => 'https://user:pass@x.com/creds' ),
			array( 'kind' => 'other', 'url' => 'https://evil.example/phish' ),
		),
		'recent_decks'   => array( $deck_now ),
		'description'    => 'Snow <script>alert(1)</script> Hearthstone',
		'avatar_url'     => 'https://invalid.example/bad.png',
	);
	$sparse_dk = array(
		'deck_id'        => 501,
		'deck_code'      => $mage_code,
		'player_class'   => 'MAGE',
		'archetype'      => '',
		'format'         => 'standard',
		'wins'           => null,
		'losses'         => null,
		'peak_rank'      => null,
		'latest_rank'    => null,
		'last_played_at' => gmdate( 'c', $now - 600 ),
		'vod'            => null,
	);
	$sparse    = array(
		'slug'           => 'sparse_player',
		'login'          => '',
		'display_name'   => 'Sparse Player',
		'language'       => null,
		'followers'      => null,
		'decks_total'    => 1,
		'last_played_at' => gmdate( 'c', $now - 600 ),
		'twitch_url'     => 'https://www.twitch.tv/sparse_player',
		'youtube_url'    => null,
		'x_url'          => null,
		'links'          => array(),
		'recent_decks'   => array( $sparse_dk ),
		'description'    => '',
		'avatar_url'     => 'https://static-cdn.jtvnw.net/jtv_user_pictures/sparse-profile_image-300x300.png',
	);
	$one_deck  = array(
		'deck_id'        => 601,
		'deck_code'      => $dk_code,
		'player_class'   => 'DEATHKNIGHT',
		'archetype'      => 'Blood DK',
		'format'         => 'wild',
		'wins'           => 5,
		'losses'         => 2,
		'peak_rank'      => 15,
		'latest_rank'    => 15,
		'last_played_at' => gmdate( 'c', $now - 900 ),
		'vod'            => null,
	);
	$one_day   = array(
		'slug'           => 'single_day_pro',
		'login'          => 'single_day_pro',
		'display_name'   => 'Single Day Pro',
		'language'       => null,
		'followers'      => 420,
		'decks_total'    => 1,
		'last_played_at' => gmdate( 'c', $now - 900 ),
		'window'         => array(
			'decks'          => 1,
			'best_rank'      => 15,
			'last_played_at' => gmdate( 'c', $now - 900 ),
		),
		'twitch_url'     => 'https://www.twitch.tv/single_day_pro',
		'youtube_url'    => null,
		'x_url'          => null,
		'links'          => array(),
		'recent_decks'   => array( $one_deck ),
		'description'    => '',
		'avatar_url'     => null,
	);
	$bacon_d1  = array(
		'deck_id'        => 701,
		'deck_code'      => $dk_code,
		'player_class'   => 'DEATHKNIGHT',
		'archetype'      => 'Blood DK',
		'format'         => 'standard',
		'wins'           => 12,
		'losses'         => 5,
		'peak_rank'      => 42,
		'latest_rank'    => 50,
		'last_played_at' => gmdate( 'c', $now - 26 * $day ),
		'vod'            => null,
	);
	$bacon_d2  = array(
		'deck_id'        => 702,
		'deck_code'      => $mage_code,
		'player_class'   => 'MAGE',
		'archetype'      => 'Spell Mage',
		'format'         => 'standard',
		'wins'           => 7,
		'losses'         => 4,
		'peak_rank'      => 88,
		'latest_rank'    => 95,
		'last_played_at' => gmdate( 'c', $now - 28 * $day ),
		'vod'            => null,
	);
	$bacon     = array(
		'slug'           => 'pocketbacon_tv',
		'login'          => 'pocketbacon_live',
		'display_name'   => 'PocketBacon TV',
		'language'       => null,
		'followers'      => 1520,
		'decks_total'    => 163,
		'last_played_at' => gmdate( 'c', $now - 26 * $day ),
		'window'         => array(
			'decks'          => 2,
			'best_rank'      => 18,
			'last_played_at' => gmdate( 'c', $now - 26 * $day ),
		),
		'twitch_url'     => 'https://www.twitch.tv/pocketbacon_live',
		'youtube_url'    => null,
		'x_url'          => null,
		'links'          => array(),
		'recent_decks'   => array( $bacon_d1, $bacon_d2 ),
		'description'    => '',
		'avatar_url'     => null,
	);
	$streamer  = match ( $path ) {
		'/v1/hsguru/streamers/sparse_player/decks' => $sparse,
		'/v1/hsguru/streamers/single_day_pro/decks' => $one_day,
		'/v1/hsguru/streamers/pocketbacon_tv/decks' => $bacon,
		default => $snow,
	};
	$rows      = match ( $path ) {
		'/v1/hsguru/streamers' => array( $snow, $sparse, $one_day, $bacon ),
		'/v1/hsguru/streamers/snow_ice/decks' => array( $deck_now, $deck_mid, $deck_old ),
		'/v1/hsguru/streamers/sparse_player/decks' => array( $sparse_dk ),
		'/v1/hsguru/streamers/single_day_pro/decks' => array( $one_deck ),
		'/v1/hsguru/streamers/pocketbacon_tv/decks' => array( $bacon_d2, $bacon_d1 ),
		'/v1/hsguru/streaming-now' => array(
			array(
				'login'        => 'snow_ice',
				'display_name' => 'Snow Ice',
				'viewers'      => 12,
				'title'        => 'Ladder',
				'mode'         => null,
				'streamer'     => $snow,
			),
			array(
				'login'        => 'external_live',
				'display_name' => 'External Live',
				'viewers'      => 340,
				'title'        => 'Arena run',
				'mode'         => null,
				'streamer'     => null,
			),
		),
		default => array(),
	};
	return array(
		'data'     => $rows,
		'streamer' => $streamer,
		'meta'     => array(
			'count'       => count( $rows ),
			'fetched_at'  => gmdate( 'c' ),
			'observed_at' => gmdate( 'c' ),
		),
	);
}
