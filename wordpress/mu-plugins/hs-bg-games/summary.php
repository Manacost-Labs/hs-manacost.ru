<?php
/**
 * Battlegrounds games: one compact, validated record per recorded match.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the stored game record from the provider match JSON and the parsed replay.
 *
 * Nothing from the provider is trusted: ids are checked against strict patterns,
 * numbers are clamped and unknown fields are dropped.
 *
 * @phpstan-type Minion array{id: string, a: int, h: int, f: string}
 * @phpstan-type Tier array{tier: int, from: int, to: int, turn: int, board: list<Minion>|null, minions: list<array{0: string, 1: int}>, spells: list<array{0: string, 1: int}>}
 * @phpstan-type Series array{stats: list<int>, bought: list<int>, sold: list<int>, rerolls: list<int>, hp: list<int>, rivals: list<list<int>>, mmr: list<int>, streak: int, damage: list<array{0: string, 1: int}>, powers: list<int>, freezes: list<int>, triples: list<array{0: int, 1: int}>, offered: list<string>, kills: int, v: int}
 * @phpstan-type Game array{id: string, played_at: int, patch: string, rating: int, turns: int, hero: string, tribe: string, final: list<Minion>, timewarp: list<array{tier: int, id: string}>, tiers: list<Tier>, series: Series, power: string}
 */
final class HS_BG_Games_Summary {

	public const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

	private const MAX_TURNS = 60;
	private const MAX_BOARD = 7;
	private const MAX_STAT  = 9999999;

	/** Smallest final board (attack plus health) worth showing; real finished boards are in the thousands. */
	public const MIN_POWER = 500;

	/** Version of the stored series; older games get the newer fields from their match on backfill. */
	public const SERIES_VERSION = 2;

	/** Board entity tags shown on a minion, in display order. */
	private const FLAGS = array(
		'PREMIUM'        => 'g',
		'TAUNT'          => 't',
		'DIVINE_SHIELD'  => 's',
		'ELITE'          => 'l',
		'DEATHRATTLE'    => 'd',
		'VENOMOUS'       => 'v',
		'POISONOUS'      => 'v',
		'REBORN'         => 'r',
		'WINDFURY'       => 'w',
		'TRIGGER_VISUAL' => 'x',
	);

	/**
	 * Game record or null when the match lacks the data the page needs.
	 *
	 * @param array<mixed> $record Provider match object (the "data" member).
	 * @param array<mixed> $replay Result of HS_BG_Games_Replay::parse().
	 * @phpstan-return Game|null
	 * @return array<string, mixed>|null
	 */
	public static function build( array $record, array $replay ): ?array {
		$meta = self::meta( $record );
		$post = is_array( $record['post_match'] ?? null ) ? $record['post_match'] : array();
		if ( null === $meta ) {
			return null;
		}
		$history = self::history( $post['boardHistory'] ?? null );
		$final   = self::final_board( $record['final_board'] ?? null, $history );
		if ( array() === $final ) {
			return null;
		}
		$last = max( self::int( $record['turns'] ?? 0, 0, self::MAX_TURNS ), (int) array_key_last( $history ) );
		$buys = is_array( $replay['tiers'] ?? null ) ? $replay['tiers'] : array();
		$seen = max( (int) array_key_last( $history ), self::int( $record['final_board']['turn'] ?? 0, 0, self::MAX_TURNS ) );
		return $meta + array(
			'final_turn' => $seen,
			'series'     => self::series_of( $record ),
			'turns'      => $last,
			'final'      => $final,
			'timewarp'   => self::timewarp( $replay['timewarp'] ?? null ),
			'power'      => is_string( $replay['power'] ?? null ) && HS_BG_Games_Replay::valid_id( $replay['power'] ) ? $replay['power'] : '',
			'tiers'      => self::tiers( self::spans( $post['tavernTimings'] ?? null, max( 1, $last ) ), $history, $buys ),
		);
	}

	/**
	 * Whether a game shows a real final board: recorded on the last turns and strong enough.
	 *
	 * Archives sometimes stop recording boards early (a disconnect, a broken export); such a
	 * game would show an early, nearly empty board as «final».
	 *
	 * @param array<string, mixed> $game Stored or freshly built game record.
	 */
	public static function showable( array $game ): bool {
		$power = 0;
		foreach ( is_array( $game['final'] ?? null ) ? $game['final'] : array() as $minion ) {
			$power += is_array( $minion ) ? (int) ( $minion['a'] ?? 0 ) + (int) ( $minion['h'] ?? 0 ) : 0;
		}
		$seen = (int) ( $game['final_turn'] ?? 0 );
		if ( ! isset( $game['final_turn'] ) ) {
			foreach ( is_array( $game['tiers'] ?? null ) ? $game['tiers'] : array() as $tier ) {
				$seen = max( $seen, is_array( $tier ) ? (int) ( $tier['turn'] ?? 0 ) : 0 );
			}
		}
		return $power >= self::MIN_POWER && $seen >= (int) ( $game['turns'] ?? 0 ) - 1;
	}

	/**
	 * Per-turn series of the recording player for the game page charts.
	 *
	 * Index 0 is turn 1. Unknown or malformed values become 0; nothing from the provider is kept raw.
	 *
	 * @param array<mixed> $record Provider match object.
	 * @phpstan-return Series
	 * @return array<string, mixed>
	 */
	public static function series_of( array $record ): array {
		$post                = is_array( $record['post_match'] ?? null ) ? $record['post_match'] : array();
		$turns               = self::int( $record['turns'] ?? 0, 0, self::MAX_TURNS );
		$hero                = is_string( $record['hero_card_id'] ?? null ) ? $record['hero_card_id'] : '';
		$mmr                 = array( self::int( $post['oldMmr'] ?? 0, 0, 99999 ), self::int( $post['newMmr'] ?? 0, 0, 99999 ) );
		list( $hp, $rivals ) = self::health( $post, $hero, $turns );
		return array(
			'stats'   => self::per_turn( $post['totalStatsOverTurn'] ?? null, $turns ),
			'bought'  => self::per_turn( $post['minionsBoughtOverTurn'] ?? null, $turns ),
			'sold'    => self::per_turn( $post['minionsSoldOverTurn'] ?? null, $turns ),
			'rerolls' => self::per_turn( $post['rerollsOverTurn'] ?? null, $turns ),
			'hp'      => $hp,
			'rivals'  => $rivals,
			'mmr'     => $mmr[0] > 0 && $mmr[1] > 0 ? $mmr : array(),
			'streak'  => self::int( $post['highestWinStreak'] ?? 0, 0, 99 ),
			'damage'  => self::damage( $post['totalMinionsDamageDealt'] ?? null ),
		) + self::play_series( $post, $turns );
	}

	/**
	 * Hero power uses, freezes, triples, offered heroes and kills (series version 2).
	 *
	 * @param array<string, mixed> $post  Firestone post-match data.
	 * @param int                  $turns Turns of the game.
	 * @return array{powers: list<int>, freezes: list<int>, triples: list<array{0: int, 1: int}>, offered: list<string>, kills: int, v: int}
	 */
	private static function play_series( array $post, int $turns ): array {
		return array(
			'powers'  => self::per_turn( $post['mainPlayerHeroPowersOverTurn'] ?? null, $turns ),
			'freezes' => self::per_turn( $post['freezesOverTurn'] ?? null, $turns ),
			'triples' => self::triples( $post['tripleTimings'] ?? null, $turns ),
			'offered' => self::offered( $post['heroesOffered'] ?? null ),
			'kills'   => self::int( $post['totalEnemyMinionsKilled'] ?? 0, 0, self::MAX_STAT ),
			'v'       => self::SERIES_VERSION,
		);
	}

	/**
	 * Triples as [turn, tier of the tripled minion], in turn order.
	 *
	 * @param mixed $rows  Firestone tripleTimings.
	 * @param int   $turns Turns of the game.
	 * @return list<array{0: int, 1: int}>
	 */
	private static function triples( $rows, int $turns ): array {
		$triples = array();
		foreach ( is_array( $rows ) ? array_slice( $rows, 0, 30 ) : array() as $row ) {
			$turn = is_array( $row ) ? self::int( $row['turn'] ?? 0, 0, self::MAX_TURNS ) : 0;
			if ( $turn >= 1 && $turn <= max( 1, $turns ) ) {
				$triples[] = array( $turn, self::int( $row['tierOfTripledMinion'] ?? 0, 0, 7 ) );
			}
		}
		usort( $triples, static fn( array $left, array $right ): int => $left[0] <=> $right[0] );
		return $triples;
	}

	/**
	 * Heroes offered at the start of the game.
	 *
	 * @param mixed $heroes Firestone heroesOffered.
	 * @return list<string>
	 */
	private static function offered( $heroes ): array {
		$valid = array_filter( is_array( $heroes ) ? $heroes : array(), static fn( $hero ): bool => is_string( $hero ) && HS_BG_Games_Replay::valid_id( $hero ) );
		return array_slice( array_values( array_unique( $valid ) ), 0, 4 );
	}

	/**
	 * Health with armor of the recording player and of up to seven rivals, per turn.
	 *
	 * @param array<mixed> $post  Provider post-match data.
	 * @param string       $hero  Hero card id of the recording player.
	 * @param int          $turns Last turn.
	 * @return array{0: list<int>, 1: list<list<int>>}
	 */
	private static function health( array $post, string $hero, int $turns ): array {
		$rows = is_array( $post['hpOverTurn'] ?? null ) ? $post['hpOverTurn'] : array();
		$ids  = is_array( $post['playerIdToCardIdMapping'] ?? null ) ? $post['playerIdToCardIdMapping'] : array();
		$me   = array_search( $hero, $ids, true );
		if ( false === $me || '' === $hero ) {
			return array( array(), array() );
		}
		$rivals = array();
		foreach ( $rows as $player => $values ) {
			if ( (string) $player !== (string) $me && count( $rivals ) < 7 ) {
				$rivals[] = self::per_turn( $values, $turns );
			}
		}
		return array( self::per_turn( $rows[ $me ] ?? null, $turns ), $rivals );
	}

	/**
	 * Values for turns 1…$turns from a provider [{turn, value}] list.
	 *
	 * @param mixed $rows  Provider rows.
	 * @param int   $turns Last turn.
	 * @return list<int>
	 */
	private static function per_turn( $rows, int $turns ): array {
		$values = array_fill( 0, $turns, 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$turn = is_array( $row ) ? self::int( $row['turn'] ?? 0, 0, self::MAX_TURNS ) : 0;
			if ( $turn >= 1 && $turn <= $turns ) {
				$values[ $turn - 1 ] = self::int( $row['value'] ?? 0, 0, self::MAX_STAT );
			}
		}
		return array_values( $values );
	}

	/**
	 * Minions that dealt the most damage over the game; golden copies count with their normal card.
	 *
	 * @param mixed $dealt Provider card id => damage.
	 * @return list<array{0: string, 1: int}>
	 */
	private static function damage( $dealt ): array {
		$sum = array();
		foreach ( is_array( $dealt ) ? $dealt : array() as $card => $value ) {
			$card = (string) $card;
			if ( HS_BG_Games_Replay::valid_id( $card ) && false === strpos( $card, '_HERO_' ) ) {
				$base         = str_ends_with( $card, '_G' ) ? substr( $card, 0, -2 ) : $card;
				$sum[ $base ] = ( $sum[ $base ] ?? 0 ) + self::int( $value, 0, self::MAX_STAT );
			}
		}
		arsort( $sum );
		$top = array();
		foreach ( array_slice( array_filter( $sum ), 0, 8, true ) as $card => $value ) {
			$top[] = array( (string) $card, $value );
		}
		return $top;
	}

	/**
	 * Validated identity and metadata, or null without a review id, hero or play time.
	 *
	 * @param array<mixed> $record Provider match object.
	 * @return array{id: string, played_at: int, patch: string, rating: int, hero: string, tribe: string}|null
	 */
	private static function meta( array $record ): ?array {
		$id     = is_string( $record['review_id'] ?? null ) ? $record['review_id'] : '';
		$hero   = is_string( $record['hero_card_id'] ?? null ) ? $record['hero_card_id'] : '';
		$played = intdiv( self::int( $record['played_at_ms'] ?? 0, 0, PHP_INT_MAX ), 1000 );
		// A broken play time (for example microseconds) would pin the game to the top of the feed.
		if ( 1 !== preg_match( self::UUID_PATTERN, $id ) || ! HS_BG_Games_Replay::valid_id( $hero ) || $played < 1 || $played > time() + DAY_IN_SECONDS ) {
			return null;
		}
		$patch = is_string( $record['patch'] ?? null ) && 1 === preg_match( '/^[0-9]{1,3}(?:\.[0-9]{1,3}){0,3}$/D', $record['patch'] ) ? $record['patch'] : '';
		$tribe = is_string( $record['dominant_tribe'] ?? null ) && 1 === preg_match( '/^[A-Z_]{1,24}$/D', $record['dominant_tribe'] ) ? $record['dominant_tribe'] : '';
		return array(
			'id'        => $id,
			'played_at' => $played,
			'patch'     => $patch,
			'rating'    => self::int( $record['rating'] ?? 0, 0, 99999 ),
			'hero'      => $hero,
			'tribe'     => $tribe,
		);
	}

	/**
	 * One record per tier: turns, the last board snapshot inside them and the purchases.
	 *
	 * @param array<int, array{0: int, 1: int}>      $spans   Tier => [first turn, last turn].
	 * @param array<int, list<array<string, mixed>>> $history Snapshots by turn.
	 * @param array<mixed>                           $buys    Parsed purchases by tier.
	 * @phpstan-param array<int, list<Minion>> $history
	 * @phpstan-return list<Tier>
	 * @return list<array<string, mixed>>
	 */
	private static function tiers( array $spans, array $history, array $buys ): array {
		foreach ( array_keys( $buys ) as $tier ) {
			if ( is_int( $tier ) && $tier >= 1 && $tier <= 7 && ! isset( $spans[ $tier ] ) ) {
				$spans[ $tier ] = array( 0, -1 );
			}
		}
		ksort( $spans );
		$tiers = array();
		foreach ( $spans as $tier => list( $from, $to ) ) {
			$turn = 0;
			foreach ( array_keys( $history ) as $snapshot ) {
				if ( $snapshot >= $from && $snapshot <= $to ) {
					$turn = $snapshot;
				}
			}
			$tiers[] = array(
				'tier'    => $tier,
				'from'    => $from,
				'to'      => $to,
				'turn'    => $turn,
				'board'   => $history[ $turn ] ?? null,
				'minions' => self::counts( $buys[ $tier ]['minions'] ?? null ),
				'spells'  => self::counts( $buys[ $tier ]['spells'] ?? null ),
			);
		}
		return $tiers;
	}

	/**
	 * Board snapshots keyed by turn, ascending.
	 *
	 * @param mixed $rows Provider boardHistory.
	 * @phpstan-return array<int, list<Minion>>
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	private static function history( $rows ): array {
		$history = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$turn = is_array( $row ) ? self::int( $row['turn'] ?? 0, 0, self::MAX_TURNS ) : 0;
			if ( $turn < 1 || ! is_array( $row['board'] ?? null ) ) {
				continue;
			}
			$board = array();
			foreach ( $row['board'] as $entity ) {
				$minion = is_array( $entity ) ? self::minion( $entity ) : null;
				if ( null !== $minion ) {
					$board[] = $minion;
				}
			}
			usort( $board, static fn( array $left, array $right ): int => $left['p'] <=> $right['p'] );
			$clean = array();
			foreach ( array_slice( $board, 0, self::MAX_BOARD ) as $minion ) {
				$clean[] = array(
					'id' => $minion['id'],
					'a'  => $minion['a'],
					'h'  => $minion['h'],
					'f'  => $minion['f'],
				);
			}
			$history[ $turn ] = $clean;
		}
		ksort( $history );
		return $history;
	}

	/**
	 * One board minion from an exported entity: card, current stats and visible keywords.
	 *
	 * @param array<mixed> $entity Exported entity with cardID and tags.
	 * @return array{id: string, a: int, h: int, f: string, p: int}|null
	 */
	private static function minion( array $entity ): ?array {
		$card = is_string( $entity['cardID'] ?? null ) ? $entity['cardID'] : '';
		$tags = is_array( $entity['tags'] ?? null ) ? $entity['tags'] : array();
		if ( ! HS_BG_Games_Replay::valid_id( $card ) || ( isset( $tags['CARDTYPE'] ) && 4 !== (int) $tags['CARDTYPE'] ) ) {
			return null;
		}
		$flags = '';
		foreach ( self::FLAGS as $tag => $letter ) {
			if ( ! empty( $tags[ $tag ] ) && false === strpos( $flags, $letter ) ) {
				$flags .= $letter;
			}
		}
		$damage = self::int( $tags['DAMAGE'] ?? 0, 0, self::MAX_STAT );
		if ( $damage > 0 ) {
			$flags .= 'm';
		}
		return array(
			'id' => $card,
			'a'  => self::int( $tags['ATK'] ?? 0, 0, self::MAX_STAT ),
			'h'  => max( 0, self::int( $tags['HEALTH'] ?? 0, 0, self::MAX_STAT ) - $damage ),
			'f'  => $flags,
			'p'  => self::int( $tags['ZONE_POSITION'] ?? 0, 0, 100 ),
		);
	}

	/**
	 * Final board: the last snapshot, or the provider's plain final board when it is newer.
	 *
	 * @param mixed                                  $board   Provider final_board.
	 * @param array<int, list<array<string, mixed>>> $history Snapshots by turn.
	 * @phpstan-param array<int, list<Minion>> $history
	 * @phpstan-return list<Minion>
	 * @return list<array<string, mixed>>
	 */
	private static function final_board( $board, array $history ): array {
		$turn  = is_array( $board ) ? self::int( $board['turn'] ?? 0, 0, self::MAX_TURNS ) : 0;
		$known = array() === $history ? 0 : (int) array_key_last( $history );
		if ( $known > 0 && $known >= $turn ) {
			return $history[ $known ];
		}
		$final = array();
		foreach ( is_array( $board['minions'] ?? null ) ? $board['minions'] : array() as $row ) {
			$card = is_array( $row ) && is_string( $row['card_id'] ?? null ) ? $row['card_id'] : '';
			if ( HS_BG_Games_Replay::valid_id( $card ) && count( $final ) < self::MAX_BOARD ) {
				$final[] = array(
					'id' => $card,
					'a'  => self::int( $row['attack'] ?? 0, 0, self::MAX_STAT ),
					'h'  => self::int( $row['health'] ?? 0, 0, self::MAX_STAT ),
					'f'  => str_ends_with( $card, '_G' ) || str_starts_with( $card, 'TB_BaconUps_' ) ? 'g' : '',
				);
			}
		}
		return $final;
	}

	/**
	 * Turns spent on each tavern tier: tier => [first turn, last turn]; last < first when skipped.
	 *
	 * @param mixed $timings Provider tavernTimings (turn of each upgrade).
	 * @param int   $last    Final turn of the game.
	 * @return array<int, array{0: int, 1: int}>
	 */
	private static function spans( $timings, int $last ): array {
		$starts = array( 1 => 1 );
		foreach ( is_array( $timings ) ? $timings : array() as $row ) {
			$tier = is_array( $row ) ? self::int( $row['tavernTier'] ?? 0, 0, 7 ) : 0;
			$turn = is_array( $row ) ? self::int( $row['turn'] ?? 0, 0, self::MAX_TURNS ) : 0;
			if ( $tier >= 2 && $turn >= 1 && ! isset( $starts[ $tier ] ) ) {
				$starts[ $tier ] = $turn;
			}
		}
		ksort( $starts );
		$spans = array();
		$tiers = array_keys( $starts );
		foreach ( $tiers as $index => $tier ) {
			$next           = $tiers[ $index + 1 ] ?? null;
			$end            = null === $next ? $last : $starts[ $next ] - 1;
			$spans[ $tier ] = array( $starts[ $tier ], max( $starts[ $tier ] - 1, $end ) );
		}
		return $spans;
	}

	/**
	 * Validated chronomal picks.
	 *
	 * @param mixed $rows Parsed picks.
	 * @return list<array{tier: int, id: string}>
	 */
	private static function timewarp( $rows ): array {
		$picks = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$card = is_array( $row ) && is_string( $row['id'] ?? null ) ? $row['id'] : '';
			if ( HS_BG_Games_Replay::valid_id( $card ) && count( $picks ) < 12 ) {
				$picks[] = array(
					'tier' => self::int( $row['tier'] ?? 1, 1, 7 ),
					'id'   => $card,
				);
			}
		}
		return $picks;
	}

	/**
	 * Purchase counts as an ordered list of [card id, copies].
	 *
	 * @param mixed $counts Card id => copies.
	 * @return list<array{0: string, 1: int}>
	 */
	private static function counts( $counts ): array {
		$list = array();
		foreach ( is_array( $counts ) ? $counts : array() as $card => $copies ) {
			if ( is_string( $card ) && HS_BG_Games_Replay::valid_id( $card ) && count( $list ) < 60 ) {
				$list[] = array( $card, self::int( $copies, 1, 999 ) );
			}
		}
		return $list;
	}

	/**
	 * Integer in a closed range; anything else becomes the minimum.
	 *
	 * @param mixed $value   Candidate.
	 * @param int   $minimum Lower bound.
	 * @param int   $maximum Upper bound.
	 */
	private static function int( $value, int $minimum, int $maximum ): int {
		if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) || ( is_string( $value ) && is_numeric( $value ) ) ) {
			return max( $minimum, min( $maximum, (int) $value ) );
		}
		return $minimum;
	}
}
