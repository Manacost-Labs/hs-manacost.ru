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

	/** Request and validate the same weekly slice as the timewarp tier list. */
	public const TIMEWARP_QUERY = array(
		'mmr'    => 'TOP_50_PERCENT',
		'period' => 'LAST_7_DAYS',
	);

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
	 * One Battlegrounds minion, timewarped minion or spell.
	 *
	 * @param mixed  $row  Provider row.
	 * @param string $kind Kind key.
	 * @return array<string, mixed>|null
	 */
	public static function bg_card( $row, string $kind ): ?array {
		if ( ! is_array( $row ) || 'base' !== ( $row['variant']['kind'] ?? 'base' ) ) {
			return null;
		}
		$identity = HS_Card_Library_Parse::identity( $row );
		$tier     = HS_Card_Library_Parse::int( $row['tavern_tier'] ?? null, 1, 7 );
		$name     = HS_Card_Library_Parse::plain( $row['name']['ru'] ?? null, 120 );
		if ( null === $identity || ( null === $tier && 'timewarped' !== $kind ) || '' === $name ) {
			return null;
		}
		list( $id, $dbf ) = $identity;
		$tribe            = strtolower( (string) ( $row['creature_type']['slug'] ?? '' ) );
		if ( 'spell' === $kind ) {
			$tribe = '';
		} elseif ( ! isset( HS_Card_Library_Data::TRIBES[ $tribe ] ) ) {
			$tribe = 'none';
		}
		return array(
			'id'    => $id,
			'dbf'   => $dbf,
			'kind'  => $kind,
			'media' => HS_Card_Library_Parse::media( $row, $id ),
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
	 * Normalize a minion from /api/v1/timewarped-cards. Some entries have only a Blizzard
	 * identifier. Use the Russian render path or the weekly dictionary for opaque CDN paths.
	 *
	 * @param mixed                            $row   Provider row.
	 * @param array<int, array<string, mixed>> $stats Validated minions keyed by DBF.
	 * @return array<string, mixed>|null
	 */
	public static function timewarped( $row, array $stats = array() ): ?array {
		if ( ! is_array( $row ) || 'minion' !== ( $row['card_type']['slug'] ?? null ) ) {
			return null;
		}
		$row['card_id']       = self::timewarped_id( $row, $stats );
		$tribe                = is_string( $row['minion_type'] ?? null ) ? strtolower( $row['minion_type'] ) : '';
		$row['creature_type'] = array( 'slug' => 'mechanical' === $tribe ? 'mech' : $tribe );
		$row['text_ru']       = $row['text']['ru'] ?? '';
		$row['in_pool']       = false !== ( $row['in_pool'] ?? null );
		$card                 = self::bg_card( $row, 'timewarped' );
		if ( null !== $card ) {
			$card['cost']         = HS_Card_Library_Parse::int( $row['cost'] ?? null, 0, 20 );
			$card['chronum_cost'] = $card['cost'];
			// A plural token may be wrapped in bold tags. Resolve it after bg_card strips them.
			if ( class_exists( 'HS_BG_Timewarp_Card' ) ) {
				$card['text'] = HS_BG_Timewarp_Card::text( $card['text'] );
			}
		}
		return $card;
	}

	/**
	 * Resolve a Blizzard alias using trusted render paths or the minion dictionary keyed by DBF.
	 *
	 * @param array<string, mixed>             $row   Catalog row.
	 * @param array<int, array<string, mixed>> $stats Library sample with saved timewarp cards as fallback.
	 * @return mixed Candidate ID validated by bg_card().
	 */
	private static function timewarped_id( array $row, array $stats ) {
		$dbf = $row['dbf'] ?? null;
		if ( ! is_int( $dbf ) || ( $row['card_id'] ?? null ) !== 'blizzard:' . $dbf ) {
			return $row['card_id'] ?? null;
		}
		$image = $row['images']['card'] ?? null;
		if ( is_string( $image ) && preg_match( '#^https://art\.hearthstonejson\.com/v1/bgs/latest/ruRU/(?:256|512)x/([A-Za-z0-9_]+)\.png$#D', $image, $match ) ) {
			return $match[1];
		}
		return $stats[ $dbf ]['id'] ?? null;
	}

	/**
	 * Use the same validated weekly sample as the timewarp tier list, keyed by DBF.
	 *
	 * @param mixed $payload Provider document of /v1/battlegrounds/timewarped.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	public static function timewarped_stats( $payload ): ?array {
		$slice = HS_BG_Timewarp_Data::parse( $payload, self::TIMEWARP_QUERY );
		if ( null === $slice || $slice['stale'] ) {
			return null;
		}
		$rows = array();
		foreach ( $slice['rows'] as $row ) {
			$dbf = $row['dbf'];
			if ( 'minion' !== $slice['cards'][ $dbf ]['type'] ) {
				continue;
			}
			$rows[ $dbf ] = array(
				'id'    => $slice['cards'][ $dbf ]['id'],
				'place' => $row['avg'],
				'pick'  => $row['pick'],
				'tier'  => $row['tier'],
				'games' => $row['games'],
			);
		}
		return array() === $rows ? null : array(
			'fetched' => $slice['fetched'],
			'label'   => 'топ-50% рейтинга, 7 дней',
			'rows'    => $rows,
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
			'media' => HS_Card_Library_Parse::media( $row, $id ),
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
	 * @param mixed $payload Provider document of /v1/battlegrounds/minions/stats.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	public static function minion_stats( $payload ): ?array {
		$fetched = self::minion_timestamp( $payload );
		if ( null === $fetched ) {
			return null;
		}
		$data   = $payload['data'];
		$rows   = array();
		$golden = array();
		$seen   = array();
		foreach ( $data as $row ) {
			$dbf = $row['dbf_id'] ?? null;
			if ( ! is_int( $dbf ) || $dbf < 1 || isset( $seen[ $dbf ] ) || ! is_array( $row['normal'] ?? array() ) || ! is_array( $row['golden'] ?? array() ) ) {
				return null;
			}
			$seen[ $dbf ] = true;
			$base         = self::minion_row( $row['normal'] ?? array() );
			$premium      = self::minion_row( $row['golden'] ?? array() );
			if ( null !== $base ) {
				$rows[ $dbf ] = $base;
			}
			if ( null !== $premium ) {
				$golden[ $dbf ] = $premium;
			}
		}
		if ( count( $rows ) < 20 ) {
			return null;
		}
		return array(
			'fetched' => $fetched,
			'label'   => 'топ-50% рейтинга, 7 дней',
			'rows'    => $rows,
			'golden'  => $golden,
		);
	}

	/**
	 * Reject stale or incomplete pages before replacing a stored snapshot.
	 *
	 * @param mixed $payload Provider response.
	 */
	private static function minion_timestamp( $payload ): ?int {
		$data = $payload['data'] ?? null;
		$meta = $payload['meta'] ?? null;
		if ( ! is_array( $data ) || ! is_array( $meta ) || false !== ( $meta['stale'] ?? true ) || ( $meta['count'] ?? null ) !== count( $data ) || 0 !== ( $meta['offset'] ?? null ) || count( $data ) > 500 ) {
			return null;
		}
		$fetched = strtotime( (string) ( $meta['fetched_at'] ?? '' ) );
		if ( ! $fetched ) {
			return null;
		}
		return $fetched;
	}

	/**
	 * Keep each finish independent, including golden-only samples.
	 *
	 * @param array<string,mixed> $row One finish.
	 * @return array<string,mixed>|null
	 */
	private static function minion_row( array $row ): ?array {
		$games = HS_Card_Library_Parse::int( $row['games_with_minion'] ?? null, 1, 2000000000 );
		$with  = HS_Card_Library_Parse::decimal( $row['avg_placement_with'] ?? null, 8 );
		if ( null === $games || null === $with ) {
			return null;
		}
		$impact = $row['impact'] ?? null;
		return array(
			'place'   => $with,
			'without' => HS_Card_Library_Parse::decimal( $row['avg_placement_without'] ?? null, 8 ),
			'impact'  => ( is_int( $impact ) || is_float( $impact ) ) && abs( $impact ) <= 8 ? round( (float) $impact, 2 ) : null,
			'pop'     => HS_Card_Library_Parse::rate( $row['popularity'] ?? null ),
			'combat'  => HS_Card_Library_Parse::rate( $row['combat_winrate'] ?? null ),
			'games'   => $games,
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
