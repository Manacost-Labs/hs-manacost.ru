<?php
/**
 * Card library: validation of Battlegrounds provider rows.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure projections of Battlegrounds provider rows into compact display rows; malformed rows become null.
 */
final class HS_Card_Library_Parse_Bg {

	/**
	 * Battlegrounds text without the provider's appended mechanics and English lines.
	 *
	 * @param mixed $value Untrusted text.
	 */
	public static function bg_text( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = (string) preg_replace( '/\n(?:Механики|EN):.*$/su', '', $value );
		return HS_Card_Library_Parse::plain( $value, 800 );
	}

	/**
	 * One Battlegrounds minion or spell from /api/v1/cards.
	 *
	 * @param mixed  $row  Provider row.
	 * @param string $kind minion or spell.
	 * @return array<string, mixed>|null
	 */
	public static function bg_card( $row, string $kind ): ?array {
		if ( ! is_array( $row ) || 'base' !== ( $row['variant']['kind'] ?? 'base' ) ) {
			return null;
		}
		$identity = HS_Card_Library_Parse::identity( $row );
		$tier     = HS_Card_Library_Parse::int( $row['tavern_tier'] ?? null, 1, 7 );
		$name     = HS_Card_Library_Parse::plain( $row['name']['ru'] ?? null, 120 );
		if ( null === $identity || null === $tier || '' === $name ) {
			return null;
		}
		list( $id, $dbf ) = $identity;
		$tribe            = strtolower( (string) ( $row['creature_type']['slug'] ?? '' ) );
		if ( 'minion' !== $kind ) {
			$tribe = '';
		} elseif ( ! isset( HS_Card_Library_Data::TRIBES[ $tribe ] ) ) {
			$tribe = 'none';
		}
		return array(
			'id'    => $id,
			'dbf'   => $dbf,
			'kind'  => $kind,
			'slug'  => HS_Card_Library_Parse::slug( HS_Card_Library_Parse::plain( $row['name']['en'] ?? null, 120 ), $dbf ),
			'name'  => $name,
			'text'  => self::bg_text( $row['text_ru'] ?? null ),
			'tier'  => $tier,
			'tribe' => $tribe,
			'atk'   => HS_Card_Library_Parse::int( $row['attack'] ?? null, 0, 999 ),
			'hp'    => HS_Card_Library_Parse::int( $row['health'] ?? null, 0, 999 ),
			'cost'  => null,
			'group' => '',
			'pool'  => true === ( $row['in_pool'] ?? null ),
			'duos'  => true === ( $row['duos_only'] ?? null ),
			'img'   => 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/' . $id . '.png',
		);
	}

	/**
	 * One card of a Battlegrounds library (trinkets, anomalies, quests, rewards, Darkmoon prizes).
	 *
	 * @param mixed  $row  Provider row of /api/v1/libraries/{kind}.
	 * @param string $kind Kind key.
	 * @return array<string, mixed>|null
	 */
	public static function bg_library( $row, string $kind ): ?array {
		if ( ! is_array( $row ) || ( $row['library']['slug'] ?? null ) !== $kind ) {
			return null;
		}
		$identity = HS_Card_Library_Parse::identity( $row );
		$name     = HS_Card_Library_Parse::plain( $row['name']['ru'] ?? null, 120 );
		if ( null === $identity || '' === $name ) {
			return null;
		}
		list( $id, $dbf ) = $identity;
		$status           = (string) ( $row['pool_status'] ?? '' );
		$group            = strtolower( HS_Card_Library_Parse::known( $row['group']['slug'] ?? null, array( 'LESSER', 'GREATER' ) ) );
		$image            = HS_Card_Library_Parse::image( $row['images']['card'] ?? null );
		$image            = '' === $image ? 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/' . $id . '.png' : $image;
		return array(
			'id'    => $id,
			'dbf'   => $dbf,
			'kind'  => $kind,
			'slug'  => HS_Card_Library_Parse::slug( HS_Card_Library_Parse::plain( $row['name']['en'] ?? null, 120 ), $dbf ),
			'name'  => $name,
			'text'  => HS_Card_Library_Parse::plain( $row['text']['ru'] ?? null, 800 ),
			'tier'  => HS_Card_Library_Parse::int( $row['tier']['value'] ?? null, 1, 7 ),
			'tribe' => '',
			'atk'   => null,
			'hp'    => null,
			'cost'  => 'trinket' === $kind ? HS_Card_Library_Parse::int( $row['mana_cost'] ?? null, 0, 99 ) : null,
			'group' => $group,
			'pool'  => 'removed' !== $status && false !== ( $row['in_pool'] ?? null ),
			'duos'  => false,
			'img'   => str_replace( '/ruRU/512x/', '/ruRU/256x/', $image ),
		);
	}

	/**
	 * Minion statistics keyed by dbf.
	 *
	 * @param mixed $payload Provider document of /v1/bg/minions.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	public static function minion_stats( $payload ): ?array {
		$data = is_array( $payload ) ? ( $payload['data'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$rows    = array();
		$fetched = 0;
		foreach ( $data as $row ) {
			$parsed = self::minion_row( $row );
			if ( null !== $parsed ) {
				$rows[ $parsed[0] ] = $parsed[1];
				$fetched            = max( $fetched, $parsed[2] );
			}
		}
		if ( count( $rows ) < 20 || 0 === $fetched ) {
			return null;
		}
		return array(
			'fetched' => $fetched,
			'label'   => '',
			'rows'    => $rows,
		);
	}

	/**
	 * One minion statistics row: dbf, values and the row's fetch time.
	 *
	 * @param mixed $row Provider row.
	 * @return array{0: int, 1: array<string, mixed>, 2: int}|null
	 */
	private static function minion_row( $row ): ?array {
		$dbf   = is_array( $row ) ? ( $row['dbf_id'] ?? null ) : null;
		$games = is_array( $row ) ? HS_Card_Library_Parse::int( $row['games_with_minion'] ?? null, 0, 2000000000 ) : null;
		$with  = is_array( $row ) ? HS_Card_Library_Parse::decimal( $row['avg_placement_with'] ?? null, 8 ) : null;
		if ( ! is_int( $dbf ) || $dbf < 1 || null === $games || null === $with ) {
			return null;
		}
		$time   = strtotime( (string) ( $row['fetched_at'] ?? '' ) );
		$impact = $row['impact'] ?? null;
		$impact = ( is_int( $impact ) || is_float( $impact ) ) && abs( $impact ) <= 8 ? round( (float) $impact, 2 ) : null;
		return array(
			$dbf,
			array(
				'place'   => $with,
				'without' => HS_Card_Library_Parse::decimal( $row['avg_placement_without'] ?? null, 8 ),
				'impact'  => $impact,
				'pop'     => HS_Card_Library_Parse::rate( $row['popularity'] ?? null ),
				'combat'  => HS_Card_Library_Parse::rate( $row['combat_winrate'] ?? null ),
				'games'   => $games,
			),
			false === $time ? 0 : $time,
		);
	}

	/**
	 * Trinket statistics keyed by dbf.
	 *
	 * @param mixed $payload Provider document of /api/bg/trinkets.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	public static function trinket_stats( $payload ): ?array {
		if ( ! is_array( $payload ) || 'bg_trinkets' !== ( $payload['type'] ?? null ) || ! is_array( $payload['trinkets'] ?? null ) ) {
			return null;
		}
		$rows = array();
		foreach ( $payload['trinkets'] as $row ) {
			$dbf = is_array( $row ) ? ( $row['dbfId'] ?? null ) : null;
			if ( ! is_int( $dbf ) || $dbf < 1 ) {
				continue;
			}
			$tier         = strtoupper( (string) ( $row['tier'] ?? '' ) );
			$rows[ $dbf ] = array(
				'place' => HS_Card_Library_Parse::decimal( $row['avg_placement'] ?? null, 8 ),
				'pick'  => HS_Card_Library_Parse::rate( $row['pick_rate'] ?? null ),
				'tier'  => 1 === preg_match( '/^[SABCDF]$/D', $tier ) ? $tier : '',
				'games' => HS_Card_Library_Parse::int( $row['games'] ?? null, 0, 2000000000 ),
			);
		}
		$fetched = strtotime( (string) ( $payload['fetched_at'] ?? '' ) );
		if ( count( $rows ) < 5 || false === $fetched ) {
			return null;
		}
		return array(
			'fetched' => (int) $fetched,
			'label'   => self::trinket_label( $payload ),
			'rows'    => $rows,
		);
	}

	/**
	 * Sample label of trinket statistics, e.g. «топ-1% рейтинга, 7 дней».
	 *
	 * @param array<string, mixed> $payload Provider document.
	 */
	private static function trinket_label( array $payload ): string {
		$labels = array(
			'TOP_1_PERCENT'  => 'топ-1% рейтинга',
			'TOP_5_PERCENT'  => 'топ-5% рейтинга',
			'TOP_10_PERCENT' => 'топ-10% рейтинга',
			'TOP_20_PERCENT' => 'топ-20% рейтинга',
			'TOP_50_PERCENT' => 'топ-50% рейтинга',
			'ALL'            => 'все игроки',
		);
		$days   = array(
			'LAST_3_DAYS'  => '3 дня',
			'LAST_7_DAYS'  => '7 дней',
			'LAST_14_DAYS' => '14 дней',
		);
		return trim( ( $labels[ (string) ( $payload['mmr'] ?? '' ) ] ?? '' ) . ', ' . ( $days[ (string) ( $payload['timeRange'] ?? '' ) ] ?? '' ), ', ' );
	}
}
