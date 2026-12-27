<?php
/**
 * Provider answers for the card library tests: real rows trimmed from the provider (tests/fixtures/card-library)
 * padded with generated sample cards, so the catalog passes the same size checks as production.
 *
 * Used by the PHP fixture (fake client) and the integration provider (WordPress HTTP filter).
 *
 * @package HSManacost
 */

/** The existing statistics fixture; the catalog endpoint has a different row shape. */
function card_library_timewarp(): array {
	$dir = is_dir( __DIR__ . '/../fixtures/bg-timewarp' ) ? __DIR__ . '/../fixtures/bg-timewarp' : __DIR__ . '/card-library';
	return json_decode( (string) file_get_contents( $dir . '/timewarped.json' ), true, 64, JSON_THROW_ON_ERROR );
}

/** Catalog rows include spells, Blizzard identifiers, and minions missing from the weekly statistics. */
function card_library_timewarped_cards(): array {
	$rows = array();
	foreach ( card_library_timewarp()['data'] as $item ) {
		$rows[] = array(
			'card_id'     => in_array( $item['dbf_id'], array( 136270, 136405 ), true ) ? 'blizzard:' . $item['dbf_id'] : $item['card_id'],
			'dbf'         => $item['dbf_id'],
			'card_type'   => array( 'slug' => $item['card_type'] ),
			'name'        => array( 'ru' => $item['name_ru'], 'en' => $item['name'] ),
			'text'        => array( 'ru' => $item['text_ru'] ?? '' ),
			'tavern_tier' => $item['tavern_tier'],
			'minion_type' => $item['minion_types'][0] ?? null,
			'cost'        => $item['chronum_cost'],
			'attack'      => 4,
			'health'      => 6,
			'images'      => array( 'card' => 136270 === $item['dbf_id'] ? 'https://cdn.example/opaque.png' : 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/512x/' . $item['card_id'] . '.png' ),
		);
	}
	$rows[] = array(
		'card_id'     => 'BG_TEST_123',
		'dbf'         => 900123,
		'card_type'   => array( 'slug' => 'minion' ),
		'name'        => array( 'ru' => 'Хрономальный помощник', 'en' => 'Timewarped Helper' ),
		'tavern_tier' => null,
		'minion_type' => 'Mech',
	);
	return $rows;
}

/**
 * Fixture document.
 *
 * @param string $name File name.
 * @return mixed
 */
function card_library_fixture( string $name ) {
	static $cache = array();
	if ( ! isset( $cache[ $name ] ) ) {
		$dir            = is_dir( __DIR__ . '/../fixtures/card-library' ) ? __DIR__ . '/../fixtures/card-library' : __DIR__ . '/card-library';
		$cache[ $name ] = json_decode( (string) file_get_contents( $dir . '/' . $name ), true, 64, JSON_THROW_ON_ERROR );
	}
	return $cache[ $name ];
}

/** Number of generated constructed cards; a third of them are in Standard. */
const CARD_LIBRARY_SAMPLE_CARDS = 1150;

/**
 * Every constructed row: real ones first, then generated ones.
 *
 * @return list<array<string, mixed>>
 */
function card_library_constructed(): array {
	static $rows = null;
	if ( null !== $rows ) {
		return $rows;
	}
	$rows     = card_library_fixture( 'constructed.json' );
	$template = $rows[0];
	$classes  = array( 'MAGE', 'WARRIOR', 'PRIEST', 'ROGUE', 'NEUTRAL', 'DRUID', 'HUNTER' );
	for ( $n = 1; $n <= CARD_LIBRARY_SAMPLE_CARDS; $n++ ) {
		$standard = $n <= 360;
		$rows[]   = array_merge(
			$template,
			array(
				'card_id'      => 'SAMPLE_' . $n,
				'dbf'          => 900000 + $n,
				'slug'         => ( 900000 + $n ) . '-sample-card-' . $n,
				'formats'      => $standard ? array( array( 'slug' => 'standard' ), array( 'slug' => 'wild' ) ) : array( array( 'slug' => 'wild' ) ),
				'name'         => array( 'ru' => 'Учебная карта ' . $n, 'en' => 'Sample Card ' . $n ),
				'text'         => array( 'ru' => '<b>Боевой клич:</b> наносит ' . ( $n % 5 + 1 ) . ' ед. урона.', 'en' => '' ),
				'flavor'       => array( 'ru' => '', 'en' => '' ),
				'card_set'     => $standard ? 'CORE' : 'LEGACY',
				'card_type'    => array( 'slug' => 0 === $n % 3 ? 'SPELL' : 'MINION' ),
				'rarity'       => array( 'COMMON', 'RARE', 'EPIC', 'LEGENDARY' )[ $n % 4 ],
				'class'        => $classes[ $n % count( $classes ) ],
				'multi_class'  => array(),
				'minion_type'  => null,
				'spell_school' => null,
				'mana_cost'    => $n % 11,
				'attack'       => 0 === $n % 3 ? null : $n % 7,
				'health'       => 0 === $n % 3 ? null : $n % 7 + 1,
				'images'       => array( 'card' => null ),
			)
		);
	}
	return $rows;
}

/**
 * Statistics dataset of a format and rank: the real rows plus rows for generated Standard cards.
 *
 * @param string $dataset Dataset name.
 * @return array<string, mixed>|null
 */
function card_library_dataset( string $dataset ): ?array {
	$map = array(
		'hsreplay_cards_legend_7d'       => 'stats-standard-legend.json',
		'hsreplay_cards_diamond_7d'      => 'stats-standard-diamond.json',
		'hsreplay_cards_wild_legend_7d'  => 'stats-wild-legend.json',
		'hsreplay_cards_wild_diamond_7d' => 'stats-wild-diamond.json',
	);
	$window = substr( $dataset, strrpos( $dataset, '_' ) + 1 );
	$dataset = preg_replace( '/_(1d|3d|patch)$/', '_7d', $dataset );
	if ( ! isset( $map[ $dataset ] ) ) {
		return null;
	}
	$doc  = card_library_fixture( $map[ $dataset ] );
	$doc['data']['structured']['time_range'] = array( '1d' => 'LAST_1_DAY', '3d' => 'LAST_3_DAYS', '7d' => 'LAST_7_DAYS', 'patch' => 'CURRENT_PATCH' )[ $window ];
	$wild = str_contains( $dataset, 'wild' );
	for ( $n = 1; $n <= 200; $n++ ) {
		$doc['data']['structured']['cards'][] = array(
			'id'                  => 'SAMPLE_' . $n,
			'dbfId'               => 900000 + $n,
			'deck_popularity'     => sprintf( '%.2f%%', 0.05 + $n % 40 / 10 ),
			'deck_winrate'        => sprintf( '%.2f%%', 45 + $n % 11 ),
			'avg_copies'          => 1 + $n % 2,
			'times_played'        => 0 === $n % 9 ? 40 : 200 + $n * ( $wild ? 3 : 7 ),
			'winrate_when_played' => sprintf( '%.2f%%', 46 + $n % 9 ),
			'winrate_when_drawn'  => sprintf( '%.2f%%', 47 + $n % 7 ),
			'keep_percentage'     => sprintf( '%.2f%%', 20 + $n % 50 ),
			'avg_turn_played_on'  => 3 + $n % 6,
		);
	}
	return $doc;
}

/**
 * Provider answer for a path and query, or null for a 404.
 *
 * @param string               $path  API path.
 * @param array<string, mixed> $query Query.
 * @return array<string, mixed>|null
 */
function card_library_sample( string $path, array $query ) {
	$page     = max( 1, (int) ( $query['page'] ?? 1 ) );
	$per_page = max( 1, (int) ( $query['per_page'] ?? 50 ) );
	$paged    = static function ( array $rows ) use ( $page, $per_page ): array {
		$total = count( $rows );
		return array(
			'data'       => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'pagination' => array(
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => $total,
				'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
			),
		);
	};
	if ( '/api/v1/constructed-cards/CATA_553' === $path ) {
		$token = array(
			'card_id' => 'EX1_116t',
			'name'    => array( 'ru' => 'Дракончик' ),
			'text'    => array( 'ru' => '<b>Рывок</b>' ),
			'images'  => array( 'card' => 'https://api.kolodahearthstone.com/uploads/constructed-related/EX1_116t.png', 'art' => 'https://api.kolodahearthstone.com/uploads/art/dragon.jpg', 'crop' => 'https://api.kolodahearthstone.com/uploads/constructed-crops/dragon.jpg' ),
		);
		return array( 'data' => array( 'card_id' => 'CATA_553', 'related_cards_localized' => array( array( 'cards' => array( $token ) ) ) ) );
	}
	if ( '/api/v1/constructed-cards' === $path ) {
		$cards = card_library_constructed();
		if ( 'wiki' === ( $query['include'] ?? '' ) ) {
			foreach ( $cards as $key => $card ) {
				if ( 122871 === $card['dbf'] ) {
					$cards[ $key ]['wiki']['patch_changes']      = array(
						array(
							'entries' => array(
								array(
									'date'  => '2025-12-01',
									'patch' => 'Patch 34.0.1.12345',
								),
							),
						),
					);
					$cards[ $key ]['wiki']['sounds']             = array(
						array(
							'clips' => array(
								array( 'group' => 'Play', 'file_url' => 'https://hearthstone.wiki.gg/images/VO_Play.wav?123abc' ),
								array( 'group' => 'Play', 'file_url' => 'https://invalid.example/bad.wav' ),
							),
						),
					);
					$cards[ $key ]['wiki']['gallery']            = array( array( 'caption' => 'Signature art', 'file_url' => 'https://hearthstone.wiki.gg/images/Signature.jpg?123abc' ) );
					$cards[ $key ]['wiki']['generated_card_ids'] = array( 'EX1_001' );
					$cards[ $key ]['wiki']['related_card_ids']   = array( 'EX1_116t', 'JAIL_EVENT_100t', 'EX1_116t', '../../invalid' );
					$cards[ $key ]['images']['art']              = 'https://api.kolodahearthstone.com/uploads/art/test.jpg';
					$cards[ $key ]['images']['golden']           = 'https://api.kolodahearthstone.com/uploads/golden/test.png';
					$cards[ $key ]['images']['diamond']          = 'https://invalid.example/malicious.png';
				}
			}
		}
		return $paged( $cards );
	}
	if ( str_starts_with( $path, '/datasets/' ) ) {
		return card_library_dataset( substr( $path, 10 ) );
	}
	if ( '/api/v1/timewarped-cards' === $path ) {
		return $paged( card_library_timewarped_cards() );
	}
	if ( '/v1/battlegrounds/timewarped' === $path ) {
		return card_library_timewarp();
	}
	if ( '/api/v1/cards' === $path ) {
		$kind = (string) ( $query['card_type'] ?? '' );
		$rows = array_values(
			array_filter(
				card_library_fixture( 'bg-cards.json' )[ $kind ] ?? array(),
				static fn( array $row ): bool => (bool) $row['in_pool'] === ( '1' === (string) ( $query['in_pool'] ?? '1' ) )
			)
		);
		if ( 'wiki' === ( $query['include'] ?? '' ) ) {
			foreach ( array_keys( $rows ) as $key ) {
				$rows[ $key ]['golden_variant']           = array( 'attack' => 6, 'health' => 8, 'text_ru' => "Призывает двух драконов.\nEN: Summon two dragons." );
				$rows[ $key ]['wiki']['related_card_ids'] = array( 'BG_ICC_026t' );
				$rows[ $key ]['images']['golden']         = 'https://api.kolodahearthstone.com/uploads/golden/test.png';
			}
		}
		return $paged( $rows );
	}
	if ( str_starts_with( $path, '/api/v1/libraries/' ) ) {
		return $paged( card_library_fixture( 'bg-libraries.json' )[ substr( $path, 18 ) ] ?? array() );
	}
	if ( '/v1/battlegrounds/minions/stats' === $path ) {
		$rows = card_library_fixture( 'bg-minion-stats.json' )['data'];
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'dbf_id' => $row['dbf_id'],
				'normal' => $row,
				'golden' => array( 'games_with_minion' => 0 ),
			);
		}
		return array(
			'meta' => array(
				'count'      => count( $data ),
				'offset'     => 0,
				'fetched_at' => $rows[0]['fetched_at'],
				'stale'      => false,
			),
			'data' => $data,
		);
	}
	if ( '/api/bg/trinkets' === $path ) {
		return card_library_fixture( 'bg-trinket-stats.json' );
	}
	return null;
}
