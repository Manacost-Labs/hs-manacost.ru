<?php
/**
 * Arena class tier list: classes, tiers and the checked reading of the Data API answers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions: the Data API answers are untrusted until they pass normalize().
 * A class row is stored as a list of four numbers, see FIGURES.
 */
final class HS_Arena_Class_Tiers_Data {

	/** Data API route (already allow-listed in the site's Data API client) and its HSReplay source. */
	public const PATH   = '/v1/arena/classes';
	public const SOURCE = 'hsreplay_arena';

	/**
	 * Playable classes: HSReplay deck_class id and Russian name, keyed by the HSReplay slug (also the icon file name).
	 */
	public const CLASSES = array(
		'deathknight' => array( 1, 'Рыцарь смерти' ),
		'demonhunter' => array( 14, 'Охотник на демонов' ),
		'druid'       => array( 2, 'Друид' ),
		'hunter'      => array( 3, 'Охотник' ),
		'mage'        => array( 4, 'Маг' ),
		'paladin'     => array( 5, 'Паладин' ),
		'priest'      => array( 6, 'Жрец' ),
		'rogue'       => array( 7, 'Разбойник' ),
		'shaman'      => array( 8, 'Шаман' ),
		'warlock'     => array( 9, 'Чернокнижник' ),
		'warrior'     => array( 10, 'Воин' ),
	);

	/** Figures of a stored row: key => index. */
	public const FIGURES = array(
		'winrate' => 0,
		'pick'    => 1,
		'seven'   => 2,
		'drafts'  => 3,
	);

	/** Tiers by win rate: letter => lowest win rate (percent) of the tier, best first. */
	public const TIERS = array(
		'S' => 52.0,
		'A' => 50.0,
		'B' => 48.0,
		'C' => 45.0,
		'D' => 0.0,
	);

	/** A reading with fewer classes is incomplete, not an Arena without classes. */
	public const MIN_CLASSES = 9;

	/** Fewer runs than this in a day make the class figures unreliable; the page says so. */
	public const FEW_DRAFTS = 150;

	/** Days of history kept: a patch lasts four to eight weeks. */
	public const HISTORY_DAYS = 120;

	/**
	 * Check the /v1/arena/classes answer.
	 *
	 * @param mixed $body Decoded JSON body.
	 * @return array{classes: array<string, list<float>>, fetched_at: int}|null Rows by class, best win rate first; null when the answer is not a class list.
	 */
	public static function normalize( $body ): ?array {
		if ( ! is_array( $body ) || ! is_array( $body['data'] ?? null ) || ! is_array( $body['meta'] ?? null ) ) {
			return null;
		}
		if ( self::SOURCE !== ( $body['meta']['source_id'] ?? null ) ) {
			return null;
		}
		// An ISO 8601 time only: strtotime() would read an epoch as a year and accept «now» or «+1 week».
		$time    = $body['meta']['fetched_at'] ?? null;
		$fetched = is_string( $time ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $time ) ? strtotime( $time ) : false;
		if ( false === $fetched || $fetched <= 0 ) {
			return null;
		}
		$classes = array();
		foreach ( $body['data'] as $row ) {
			$key = is_array( $row ) ? self::class_key( $row ) : null;
			$row = null === $key ? null : self::row( $row );
			if ( null !== $key && null !== $row && ! isset( $classes[ $key ] ) ) {
				$classes[ $key ] = $row;
			}
		}
		uasort( $classes, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		return array(
			'classes'    => $classes,
			'fetched_at' => $fetched,
		);
	}

	/**
	 * A stored row read back from the option; anything else is dropped.
	 *
	 * @param mixed $row Stored row.
	 * @return list<float>|null
	 */
	public static function stored_row( $row ): ?array {
		if ( ! is_array( $row ) || 4 !== count( $row ) || array_keys( $row ) !== array( 0, 1, 2, 3 ) ) {
			return null;
		}
		foreach ( $row as $index => $value ) {
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) ) {
				return null;
			}
			if ( ( 3 === $index && $value < 0 ) || ( 3 !== $index && ( $value < 0 || $value > 100 ) ) ) {
				return null;
			}
		}
		return array_values( array_map( 'floatval', $row ) );
	}

	/**
	 * Patch version of a site article titled «Обновление 37.2 уже в игре…» or «Обновление 37.0.2: …».
	 * The minor number is one digit, as in every Hearthstone version, so «Обновление 25.12: подарки» is no patch.
	 * The Data API patch catalog lags behind the site, so the articles are the source of patches.
	 *
	 * @param string $title Article title.
	 */
	public static function patch_version( string $title ): ?string {
		if ( 1 !== preg_match( '/^Обновление\s+(\d{2})\.(\d)(?:\.(\d{1,2}))?(?=[\s:;,!?…»)—–-]|\.(?!\d)|$)/u', $title, $parts ) ) {
			return null;
		}
		// 37.0.0 is patch 37.0: a zero third part is not shown.
		return $parts[1] . '.' . $parts[2] . ( isset( $parts[3] ) && '0' !== $parts[3] ? '.' . $parts[3] : '' );
	}

	/**
	 * Tier letter of a win rate.
	 *
	 * @param float $winrate Win rate, percent.
	 */
	public static function tier( float $winrate ): string {
		foreach ( self::TIERS as $tier => $floor ) {
			if ( $winrate >= $floor ) {
				return $tier;
			}
		}
		return 'D';
	}

	/**
	 * Russian name of a class.
	 *
	 * @param string $key Class slug.
	 */
	public static function name( string $key ): string {
		return self::CLASSES[ $key ][1] ?? $key;
	}

	/**
	 * Class in the addresses of the card and legendary group pages.
	 *
	 * @param string $key Class slug.
	 */
	public static function slug( string $key ): string {
		return array(
			'deathknight' => 'death-knight',
			'demonhunter' => 'demon-hunter',
		)[ $key ] ?? $key;
	}

	/**
	 * Class slug of an API row: by deck_class id, else by the English class name.
	 *
	 * @param array<mixed> $row API row.
	 */
	private static function class_key( array $row ): ?string {
		$id = $row['deck_class'] ?? null;
		if ( is_int( $id ) ) {
			foreach ( self::CLASSES as $key => $class ) {
				if ( $class[0] === $id ) {
					return $key;
				}
			}
			return null;
		}
		$name = is_string( $row['class'] ?? null ) ? strtolower( str_replace( array( ' ', '_' ), '', $row['class'] ) ) : '';
		return isset( self::CLASSES[ $name ] ) ? $name : null;
	}

	/**
	 * Win rate, pick rate, share of 7+ runs and runs of an API row.
	 *
	 * @param array<mixed> $row API row.
	 * @return list<float>|null
	 */
	private static function row( array $row ): ?array {
		$figures = array(
			self::percent( $row['win_rate'] ?? null ),
			self::percent( $row['pick_rate'] ?? null ),
			self::percent( $row['pct_7_plus'] ?? null ),
		);
		$drafts  = $row['num_drafts'] ?? null;
		if ( in_array( null, $figures, true ) || ! is_int( $drafts ) || $drafts < 1 ) {
			return null;
		}
		$figures[] = (float) $drafts;
		return $figures;
	}

	/**
	 * A finite percentage, rounded to hundredths.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function percent( $value ): ?float {
		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$value = (float) $value;
		return is_finite( $value ) && $value >= 0 && $value <= 100 ? round( $value, 2 ) : null;
	}
}
