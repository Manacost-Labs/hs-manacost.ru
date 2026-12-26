<?php
/**
 * Archetypes: constants, identity (slugs, classes) and value validation shared by the parsers and the pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Base of HS_Archetypes_Data: constants, slugs, classes and validation of single provider values. Pure functions.
 */
abstract class HS_Archetypes_Values {

	public const OPTION        = 'hs_archetypes_index';
	public const STATE_OPTION  = 'hs_archetypes_state';
	public const CARDS_OPTION  = 'hs_archetypes_cards';
	public const DETAIL_PREFIX = 'hs_archetypes_d_';
	public const SLICE_PREFIX  = 'hs_archetypes_s_';
	public const EXTRA_PREFIX  = 'hs_archetypes_k_';

	/** General feed examples have no sample period. Show only builds published within a week. */
	public const EXAMPLE_TTL = 7 * DAY_IN_SECONDS;

	/** Archetype fields kept out of the index: only the archetype page reads them. */
	public const HEAVY = array( 'decks', 'term' );

	/** Public format value => array( API value, Russian label, adjective for titles ). */
	public const FORMATS = array(
		'standard' => array( 'standard', 'Стандарт', 'Стандартного формата' ),
		'wild'     => array( 'wild', 'Вольный', 'Вольного формата' ),
	);

	/** Public rank value => array( API value, label ). The first is the default. */
	public const RANKS = array(
		'all'     => array( 'all', 'Все ранги' ),
		'diamond' => array( 'diamond_to_legend', 'Алмаз 4 – Легенда' ),
		'legend'  => array( 'legend', 'Легенда' ),
		'top'     => array( 'top_legend', 'Топ легенды' ),
	);

	/** Public period value => array( API value, label ). «patch» resolves to the current patch period. */
	public const PERIODS = array(
		'patch' => array( '', 'Текущий патч' ),
		'week'  => array( 'past_week', 'Неделя' ),
		'three' => array( 'past_3_days', '3 дня' ),
		'day'   => array( 'past_day', 'Сутки' ),
	);

	public const DEFAULT_FORMAT = 'standard';
	public const DEFAULT_RANK   = 'all';
	public const DEFAULT_PERIOD = 'patch';

	/** Class key => array( Russian name, genitive for «колоды …» ). Order of the class strip. */
	public const CLASSES = array(
		'deathknight' => 'Рыцарь смерти',
		'demonhunter' => 'Охотник на демонов',
		'druid'       => 'Друид',
		'hunter'      => 'Охотник',
		'mage'        => 'Маг',
		'paladin'     => 'Паладин',
		'priest'      => 'Жрец',
		'rogue'       => 'Разбойник',
		'shaman'      => 'Шаман',
		'warlock'     => 'Чернокнижник',
		'warrior'     => 'Воин',
	);

	/** Archetypes below this many games in the current patch are not listed and get no page. */
	public const MIN_GAMES = 100;

	/** Detail pages from this many games are indexable and enter the sitemap. */
	public const INDEX_GAMES = 1000;

	/** Decks kept per archetype. */
	public const DECKS = 40;

	/** Upper bounds of a valid payload. */
	protected const MAX_ITEMS   = 600;
	protected const MAX_HISTORY = 120;
	protected const MAX_CARDS   = 120;

	/** Path segment a slug may never take: it names the Wild list. */
	public const RESERVED = array( 'wild', 'standard', 'page', 'feed' );

	// --- Identity -----------------------------------------------------------------

	/**
	 * URL slug of an English archetype name: ASCII letters and digits joined by hyphens, as on the
	 * pages these replace, so their addresses map one to one.
	 *
	 * @param string $name English archetype name.
	 */
	public static function slug( string $name ): string {
		if ( function_exists( 'remove_accents' ) ) {
			$name = remove_accents( $name );
		}
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $name ) ), '-' );
		$slug = rtrim( substr( $slug, 0, 72 ), '-' );
		if ( '' === $slug ) {
			$slug = 'archetype-' . substr( sha1( $name ), 0, 10 );
		}
		return in_array( $slug, self::RESERVED, true ) ? $slug . '-deck' : $slug;
	}

	/**
	 * Whether a path segment can name an archetype.
	 *
	 * @param string $slug Candidate slug.
	 */
	public static function valid_slug( string $slug ): bool {
		return 1 === preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,88}[a-z0-9])?$/D', $slug ) && ! in_array( $slug, self::RESERVED, true );
	}

	/**
	 * Class of an archetype: the class reported for its decks, else the class word in its name.
	 *
	 * @param string $name       English archetype name.
	 * @param mixed  $deck_class Class of the first deck.
	 */
	public static function class_of( string $name, $deck_class = null ): string {
		$known = self::normalize_class( $deck_class );
		if ( '' !== $known ) {
			return $known;
		}
		$value = ' ' . trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', strtolower( $name ) ) ) . ' ';
		$rules = array(
			'/\b(?:death knight|deathknight|dk)\b/' => 'deathknight',
			'/\b(?:demon hunter|demonhunter|dh)\b/' => 'demonhunter',
			'/\bwarlock\b|\b[a-z0-9]*lock\b/'       => 'warlock',
			'/\bpaladin\b|\b[a-z0-9]*turnadin\b/'   => 'paladin',
			'/\bwarrior\b/'                         => 'warrior',
			'/\bshaman\b/'                          => 'shaman',
			'/\bhunter\b/'                          => 'hunter',
			'/\bdruid\b/'                           => 'druid',
			'/\bpriest\b/'                          => 'priest',
			'/\brogue\b/'                           => 'rogue',
			'/\bmage\b/'                            => 'mage',
		);
		foreach ( $rules as $pattern => $class ) {
			if ( 1 === preg_match( $pattern, $value ) ) {
				return $class;
			}
		}
		return '';
	}

	/**
	 * Class key of a provider class name («Demon Hunter», «DEMONHUNTER», «demonhunter»).
	 *
	 * @param mixed $value Provider value.
	 */
	public static function normalize_class( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$key = (string) preg_replace( '/[^a-z]/', '', strtolower( $value ) );
		return isset( self::CLASSES[ $key ] ) ? $key : '';
	}

	// --- Validation -----------------------------------------------------------------

	/**
	 * Reject a conflicting hero in the actual code, including stored catalogue builds.
	 * The catalogue can run without the decks plugin. Optional feed examples require
	 * the complete decoder, a known class, and a 30-card Standard deck.
	 *
	 * @param string $code    Candidate deck code.
	 * @param string $hero    Expected class key.
	 * @param bool   $example Optional example from the general deck feed.
	 * @return string|null Validated class (empty if unknown), null for a conflicting or invalid code.
	 */
	protected static function deck_class( string $code, string $hero, bool $example = false ): ?string {
		$deck = apply_filters( 'hs_archetypes_decode_deck', null, $code );
		if ( null === $deck ) {
			return $example ? null : $hero;
		}
		if ( ! is_array( $deck ) || empty( $deck['complete'] ) || ! is_array( $deck['heroes'] ?? null ) || 1 !== count( $deck['heroes'] ) ) {
			return null;
		}
		$actual = self::normalize_class( $deck['hero_class'] ?? null );
		if ( '' !== $hero && $actual !== $hero ) {
			return null;
		}
		if ( $example && ( '' === $hero || 2 !== ( $deck['format'] ?? 0 ) || ! is_array( $deck['cards'] ?? null ) || 30 !== array_sum( $deck['cards'] ) ) ) {
			return null;
		}
		return $actual;
	}

	/**
	 * Number in a closed range, else null.
	 *
	 * @param mixed $value Raw value.
	 * @param float $min   Lower bound.
	 * @param float $max   Upper bound.
	 */
	public static function number( $value, float $min, float $max ): ?float {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
			return null;
		}
		$value = (float) $value;
		return is_finite( $value ) && $value >= $min && $value <= $max ? round( $value, 2 ) : null;
	}

	/**
	 * Non-negative count, else null.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function count( $value ): ?int {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && ctype_digit( $value ) && strlen( $value ) < 10 ) {
			return (int) $value;
		}
		if ( is_float( $value ) && is_finite( $value ) && $value >= 0 && $value < 1e9 && floor( $value ) === $value ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * Unix time of an ISO date, or 0.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function time( $value ): int {
		if ( ! is_string( $value ) || '' === $value ) {
			return 0;
		}
		$time = strtotime( $value );
		return false === $time || $time < 1262304000 ? 0 : $time;
	}

	/**
	 * Plain single-line English name.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function name( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$name = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
		return mb_strlen( $name ) > 80 ? '' : $name;
	}

	/**
	 * Validated deck: code, games, winrate and the cards it holds.
	 *
	 * @param mixed  $deck   Provider deck.
	 * @param string $format Expected game format, if known.
	 * @param string $hero   Expected class key.
	 * @return array{code: string, class?: string, games: int, wr: float|null, cards: list<array{0: int, 1: int}>}|null
	 */
	public static function deck( $deck, string $format = '', string $hero = '' ): ?array {
		if ( ! is_array( $deck ) || ! is_string( $deck['deck_code'] ?? null ) ) {
			return null;
		}
		$own = self::normalize_class( $deck['class'] ?? null );
		if ( '' !== $hero && '' !== $own && $hero !== $own ) {
			return null;
		}
		$code  = trim( $deck['deck_code'] );
		$cards = self::decode( $code );
		$games = self::count_at( $deck, 'games' );
		if ( null === $cards || null === $games || $games < 1 || ( '' !== $format && ( 'standard' === $format ? 2 : 1 ) !== $cards['format'] ) ) {
			return null;
		}
		$class = self::deck_class( $code, '' !== $hero ? $hero : $own );
		if ( null === $class ) {
			return null;
		}
		$valid = array(
			'code'  => $code,
			'games' => $games,
			'wr'    => self::num_at( $deck, 'win_rate', 0, 100 ),
			'cards' => $cards['cards'],
		);
		if ( '' === $hero && '' !== $class ) {
			$valid['class'] = $class;
		}
		return $valid;
	}

	/**
	 * Decode a Hearthstone deck code: hero and cards with their counts.
	 *
	 * @param string $code Base64 deck code.
	 * @return array{format: int, hero: int, cards: list<array{0: int, 1: int}>}|null
	 */
	public static function decode( string $code ): ?array {
		if ( strlen( $code ) < 8 || strlen( $code ) > 400 || 1 !== preg_match( '#^[A-Za-z0-9+/]+={0,2}$#D', $code ) ) {
			return null;
		}
		$bytes = base64_decode( $code, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Hearthstone deck codes are base64 varints.
		if ( false === $bytes || "\0" !== ( $bytes[0] ?? '' ) ) {
			return null;
		}
		$offset  = 1;
		$length  = strlen( $bytes );
		$read    = static function () use ( $bytes, $length, &$offset ): ?int {
			$value = 0;
			$shift = 0;
			while ( $offset < $length && $shift < 35 ) {
				$byte   = ord( $bytes[ $offset++ ] );
				$value |= ( $byte & 0x7f ) << $shift;
				$shift += 7;
				if ( 0 === ( $byte & 0x80 ) ) {
					return $value;
				}
			}
			return null;
		};
		$version = $read();
		$format  = $read();
		$heroes  = $read();
		if ( 1 !== $version || null === $format || 1 !== $heroes ) {
			return null;
		}
		$hero  = (int) $read();
		$cards = array();
		foreach ( array( 1, 2, 0 ) as $fixed ) {
			$count = $read();
			if ( null === $count || $count > 60 ) {
				return null;
			}
			for ( $i = 0; $i < $count; $i++ ) {
				$dbf    = $read();
				$copies = 0 === $fixed ? $read() : $fixed;
				if ( null === $dbf || $dbf < 1 || null === $copies || $copies < 1 || $copies > 40 ) {
					return null;
				}
				$cards[] = array( $dbf, $copies );
			}
		}
		$total = array_sum( array_column( $cards, 1 ) );
		return $total < 1 || $total > 80 ? null : array(
			'format' => $format,
			'hero'   => $hero,
			'cards'  => $cards,
		);
	}

	/**
	 * A string field, or ''.
	 *
	 * @param mixed $value Raw value.
	 */
	protected static function text( $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Number field of a provider row within bounds, or null.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @param string               $key Field.
	 * @param float                $min Lowest valid value.
	 * @param float                $max Highest valid value.
	 */
	protected static function num_at( array $row, string $key, float $min, float $max ): ?float {
		return self::number( $row[ $key ] ?? null, $min, $max );
	}

	/**
	 * Count field of a provider row, or null.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @param string               $key Field.
	 */
	protected static function count_at( array $row, string $key ): ?int {
		return self::count( $row[ $key ] ?? null );
	}

	/**
	 * String field of a provider row, or ''.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @param string               $key Field.
	 */
	protected static function text_at( array $row, string $key ): string {
		return self::text( $row[ $key ] ?? null );
	}

	/**
	 * Name field of a provider row as plain text, or ''.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @param string               $key Field.
	 */
	protected static function name_at( array $row, string $key ): string {
		return self::name( $row[ $key ] ?? null );
	}

	/**
	 * Time field of a provider row as a timestamp, or 0.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @param string               $key Field.
	 */
	protected static function time_at( array $row, string $key ): int {
		return self::time( $row[ $key ] ?? null );
	}

	// --- Option names and slices -----------------------------------------------------

	/**
	 * Option name of an archetype's decks and site term.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	public static function extra_option( string $format, string $slug ): string {
		return self::EXTRA_PREFIX . ( 'wild' === $format ? 'w_' : 's_' ) . $slug;
	}

	/**
	 * Slice key.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 */
	public static function key( string $format, string $rank, string $period ): string {
		return $format . ':' . $rank . ':' . $period;
	}

	/**
	 * Option name of a slice.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 */
	public static function slice_option( string $format, string $rank, string $period ): string {
		return self::SLICE_PREFIX . $format . '_' . $rank . '_' . $period;
	}

	/**
	 * Every slice the import requests.
	 *
	 * @return list<array{format: string, rank: string, period: string}>
	 */
	public static function slices(): array {
		$out = array();
		foreach ( array_keys( self::FORMATS ) as $format ) {
			foreach ( array_keys( self::PERIODS ) as $period ) {
				foreach ( array_keys( self::RANKS ) as $rank ) {
					$out[] = array(
						'format' => $format,
						'rank'   => $rank,
						'period' => $period,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Detail option name of an archetype.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	public static function detail_option( string $format, string $slug ): string {
		return self::DETAIL_PREFIX . ( 'wild' === $format ? 'w_' : 's_' ) . $slug;
	}
}
