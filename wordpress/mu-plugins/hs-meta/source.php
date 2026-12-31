<?php
/**
 * Meta samples by region, turn order, opponent and data mode from the Koloda API.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public filter values of the meta page and the slice behind them.
 *
 * The archetype import keeps four ranks and four periods. Every other combination is read on demand through the
 * shared client, which holds an answer for five minutes. The clean page of each format is stored by the hourly
 * import, so it and the sitemap never wait for the network.
 *
 * @phpstan-type Slice array{state: string, period: string, fetched: int, rows: array<string, array<string, mixed>>, options: array<string, array<string, bool>>}
 */
final class HS_Meta_Source extends HS_Archetypes_Values {

	public const OPTION = 'hs_meta_slices';

	/** Public rank value => array( API value, label ), from the widest sample to the narrowest. */
	public const RANKS = array(
		'all'      => array( 'all', 'Все ранги' ),
		'bronze'   => array( 'bronze_plat', 'Бронза – Платина' ),
		'diamond4' => array( 'diamond_4to1', 'Алмаз 4–1' ),
		'diamond'  => array( 'diamond_to_legend', 'Алмаз 4 – Легенда' ),
		'legend'   => array( 'legend', 'Легенда' ),
		'top5000'  => array( 'top_5k', 'Топ-5000' ),
		'top'      => array( 'top_legend', 'Топ легенды' ),
		'top500'   => array( 'top_500', 'Топ-500' ),
		'top100'   => array( 'top_100', 'Топ-100' ),
	);

	/** Public period value => array( API value, label ). «patch» is the current balance change of the catalogue. */
	public const PERIODS = array(
		'patch' => array( '', 'Текущий патч' ),
		'3h'    => array( 'past_3_hours', '3 часа' ),
		'6h'    => array( 'past_6_hours', '6 часов' ),
		'day'   => array( 'past_day', 'Сутки' ),
		'three' => array( 'past_3_days', '3 дня' ),
		'week'  => array( 'past_week', 'Неделя' ),
		'14d'   => array( 'past_2_weeks', '14 дней' ),
		'30d'   => array( 'past_30_days', '30 дней' ),
	);

	/** Turn order: only the player going second has the coin. */
	public const COINS = array(
		''       => array( 'any_player', 'Любой ход' ),
		'first'  => array( 'going_first', 'Первый ход' ),
		'second' => array( 'on_coin', 'Второй ход' ),
	);

	public const REGIONS = array(
		''        => array( 'any', 'Все регионы' ),
		'europe'  => array( 'EU', 'Европа' ),
		'america' => array( 'AM', 'Америка' ),
		'asia'    => array( 'AP', 'Азия' ),
		'china'   => array( 'CN', 'Китай' ),
		'unknown' => array( 'unknown', 'Неизвестный регион' ),
	);

	public const MODES = array(
		''      => array( 'aggregated', 'Сводные данные' ),
		'fresh' => array( 'fresh', 'Свежие данные' ),
	);

	/** Class key => genitive for «Против …». */
	public const OPPONENTS = array(
		'deathknight' => 'рыцаря смерти',
		'demonhunter' => 'охотника на демонов',
		'druid'       => 'друида',
		'hunter'      => 'охотника',
		'mage'        => 'мага',
		'paladin'     => 'паладина',
		'priest'      => 'жреца',
		'rogue'       => 'разбойника',
		'shaman'      => 'шамана',
		'warlock'     => 'чернокнижника',
		'warrior'     => 'воина',
	);

	/** Archetypes outside the catalogue with their numbers of the widest sample. */
	public const RARE_OPTION = 'hs_meta_rare';

	/** The sample that holds every archetype any other selection can show. */
	public const WIDEST = array(
		'rank'   => 'all',
		'period' => '30d',
	);

	private const PATH = '/v1/hsguru/meta/slice';

	/** One visitor at a time asks for a missing clean page. */
	private const LOCK = 'hs_meta_warm_';

	/** Longer than the slowest answer of the shared client. */
	private const LOCK_TTL = 30;

	/** Filter => name of its API dimension. */
	private const DIMENSIONS = array(
		'rank'   => 'rank',
		'period' => 'period',
		'coin'   => 'coin',
		'vs'     => 'opponent_class',
		'region' => 'region',
		'data'   => 'mode',
	);

	/** Largest accepted table: a month of Wild at all ranks has about a thousand archetypes. */
	private const MAX_ROWS = 2500;

	/** The smallest sample the provider lists. */
	private const FLOOR = 10;

	/**
	 * Clean pages of this request: the checked option, then the answers of warm().
	 *
	 * @var array<string, Slice>|null
	 */
	private static ?array $clean = null;

	/**
	 * Rare archetypes of this request.
	 *
	 * @var array<string, array{fetched: int, rows: array<string, array<string, mixed>>}>|null
	 */
	private static ?array $rare = null;

	// --- Filter values ----------------------------------------------------------------

	/**
	 * Values of a filter with their labels, in the order of its list.
	 *
	 * @param string $filter Filter name.
	 * @return array<string, string>
	 */
	public static function labels( string $filter ): array {
		$lists = array(
			'rank'   => self::RANKS,
			'coin'   => self::COINS,
			'region' => self::REGIONS,
			'data'   => self::MODES,
		);
		if ( isset( $lists[ $filter ] ) ) {
			return array_map( static fn( array $entry ): string => $entry[1], $lists[ $filter ] );
		}
		if ( 'vs' === $filter ) {
			return array( '' => 'Против всех' ) + array_map( static fn( string $name ): string => 'Против ' . $name, self::OPPONENTS );
		}
		return self::periods();
	}

	/**
	 * Fixed windows, then the numbered patches and earlier balance changes that have data.
	 *
	 * @return array<string, string>
	 */
	private static function periods(): array {
		$labels = array_map( static fn( array $entry ): string => $entry[1], self::PERIODS );
		foreach ( self::stored() as $slice ) {
			foreach ( array_keys( $slice['options']['period'] ?? array() ) as $period ) {
				if ( ! isset( $labels[ $period ] ) ) {
					$label             = HS_Archetypes_Render_Parts::patch( $period );
					$labels[ $period ] = mb_strtoupper( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1 );
				}
			}
		}
		return $labels;
	}

	/**
	 * API value of a public filter value, or '' when the current balance change is not known yet.
	 *
	 * @param string $format Public format value.
	 * @param string $filter Filter name.
	 * @param string $value  Public value.
	 */
	private static function api_value( string $format, string $filter, string $value ): string {
		return match ( $filter ) {
			'rank' => self::RANKS[ $value ][0],
			'coin' => self::COINS[ $value ][0],
			'region' => self::REGIONS[ $value ][0],
			'data' => self::MODES[ $value ][0],
			'vs' => '' === $value ? 'any' : strtoupper( $value ),
			default => 'patch' === $value ? HS_Archetypes_Data::format_meta( $format )['patch'] : ( self::PERIODS[ $value ][0] ?? $value ),
		};
	}

	/**
	 * Public value of an API period: a window of the list, the current change, an earlier patch or event.
	 *
	 * @param string $format Public format value.
	 * @param string $period API value.
	 */
	private static function public_period( string $format, string $period ): string {
		if ( HS_Archetypes_Data::format_meta( $format )['patch'] === $period ) {
			return 'patch';
		}
		$window = array_search( $period, array_column( self::PERIODS, 0 ), true );
		if ( false !== $window ) {
			return (string) array_keys( self::PERIODS )[ $window ];
		}
		// Other names, such as a one-off mode, are not a period of the meta. An expansion window has no common ending.
		return 1 === preg_match( '/^(?:patch_[0-9][0-9.]{0,15}|black_empire|[a-z][a-z0-9_]{0,46}_(?:nerf|buff|ban|hotfix|balance))$/D', $period ) ? $period : '';
	}

	// --- Slices -----------------------------------------------------------------------

	/**
	 * The slice of a selection. The clean page of a format is read from the option alone.
	 *
	 * @param string                $format  Public format value.
	 * @param array<string, string> $filters Validated filters.
	 * @return Slice|null Null while the clean page has not been imported for the current balance change.
	 */
	public static function slice( string $format, array $filters ): ?array {
		if ( self::is_default( $filters ) ) {
			return self::stored()[ $format ] ?? null;
		}
		return self::fetch( $format, $filters );
	}

	/**
	 * Refresh the clean page of every format.
	 *
	 * @return bool Whether any of them changed.
	 */
	public static function refresh(): bool {
		self::forget(); // The import before this call may have moved the catalogue to another balance change.
		$stored = self::stored();
		$fresh  = $stored;
		foreach ( array_keys( self::FORMATS ) as $format ) {
			$slice = self::fetch( $format, HS_Meta_Data::DEFAULTS );
			// An outage or an older answer never replaces numbers that are already shown.
			if ( 'ok' === $slice['state'] && $slice['fetched'] >= ( $stored[ $format ]['fetched'] ?? 0 ) ) {
				$fresh[ $format ] = $slice;
			}
		}
		$changed = $fresh !== $stored && self::store( $fresh );
		self::refresh_rare();
		return $changed;
	}

	/**
	 * Archetypes of a format that have too few games for the catalogue. Each of them has a page with these numbers.
	 *
	 * @param string $format Public format value.
	 * @return array{fetched: int, rows: array<string, array<string, mixed>>}
	 */
	public static function rare( string $format ): array {
		self::$rare ??= (array) get_option( self::RARE_OPTION, array() );
		return self::$rare[ $format ] ?? array(
			'fetched' => 0,
			'rows'    => array(),
		);
	}

	/**
	 * Refresh the rare archetypes. The fresh mode adds those of the last hours to the usual numbers, and it can have
	 * none. Without either answer the previous list stays, so an outage takes no page away.
	 */
	private static function refresh_rare(): void {
		$rare  = array();
		$paths = array();
		foreach ( array_keys( self::FORMATS ) as $format ) {
			$usual           = self::fetch( $format, self::WIDEST + HS_Meta_Data::DEFAULTS );
			$latest          = self::fetch( $format, self::WIDEST + array( 'data' => 'fresh' ) + HS_Meta_Data::DEFAULTS );
			$rare[ $format ] = self::rare( $format );
			if ( 'ok' === $usual['state'] && 'error' !== $latest['state'] && $usual['fetched'] >= $rare[ $format ]['fetched'] ) {
				$rows            = array_diff_key( $usual['rows'] + $latest['rows'], HS_Archetypes_Data::items( $format ) );
				$rare[ $format ] = array(
					'fetched' => $usual['fetched'],
					'rows'    => self::with_builds( $format, $rows, $rare[ $format ]['rows'], $paths ),
				);
			}
		}
		if ( update_option( self::RARE_OPTION, $rare, false ) ) {
			self::$rare = null;
			HS_Archetypes_Page::purge( $paths );
		}
	}

	/**
	 * Join the monthly catalogue once per format. Keep codes and numbers, not the decoded card
	 * lists of hundreds of archetypes in the shared option. A failed scan retains the last builds.
	 *
	 * @param string                            $format Public format.
	 * @param array<string,array<string,mixed>> $rows   Rare archetypes of the new sample.
	 * @param array<string,array<string,mixed>> $old    Previous sample.
	 * @param string[]                          $paths  Detail pages whose builds changed.
	 * @return array<string,array<string,mixed>>
	 */
	private static function with_builds( string $format, array $rows, array $old, array &$paths ): array {
		$period  = self::PERIODS[ self::WIDEST['period'] ][0];
		$catalog = $rows ? HS_Archetypes_Sync::catalogue( $format, $period ) : null;
		foreach ( $rows as $slug => $row ) {
			$before = $old[ $slug ]['builds'] ?? array();
			$item   = $catalog['items'][ $slug ] ?? array();
			$builds = array();
			if ( null === $catalog && ( $old[ $slug ]['en'] ?? null ) === $row['en'] ) {
				$builds = $before;
			} elseif ( ( $item['en'] ?? null ) === $row['en'] && $item['decks_period'] === $period ) {
				foreach ( $item['decks'] as $deck ) {
					$builds[] = array(
						'deck_code' => $deck['code'],
						'games'     => $deck['games'],
						'win_rate'  => $deck['wr'],
					);
				}
			}
			if ( $builds ) {
				$rows[ $slug ]['builds'] = $builds;
			}
			if ( $before !== $builds ) {
				$paths[] = HS_Archetypes_Page::detail_path( $format, $slug );
			}
		}
		return $rows;
	}

	/**
	 * Ask for a clean page that nothing can answer: the first visitor came before the hourly task, or the balance
	 * change has just moved. Parallel visitors do not wait for the same answer.
	 *
	 * @param string                $format  Public format value.
	 * @param array<string, string> $filters Validated filters.
	 * @return bool Whether the page can be built again: the source answered, even with an empty slice.
	 */
	public static function warm( string $format, array $filters ): bool {
		if ( ! self::is_default( $filters ) || isset( self::stored()[ $format ] ) || get_transient( self::LOCK . $format ) ) {
			return false;
		}
		set_transient( self::LOCK . $format, 1, self::LOCK_TTL );
		$slice = self::fetch( $format, $filters );
		delete_transient( self::LOCK . $format );
		if ( 'error' === $slice['state'] ) {
			return false;
		}
		$clean = array( $format => $slice ) + self::stored();
		if ( 'ok' === $slice['state'] ) {
			self::store( $clean );
		}
		self::$clean = $clean;
		return true;
	}

	/** Read the option again. */
	public static function forget(): void {
		self::$clean = null;
		self::$rare  = null;
	}

	/**
	 * Save the clean pages.
	 *
	 * @param array<string, Slice> $slices Slices by format.
	 */
	private static function store( array $slices ): bool {
		self::forget();
		return update_option( self::OPTION, $slices, false );
	}

	/**
	 * Stored clean pages by format. A page about a previous balance change is not the current patch any more.
	 *
	 * @return array<string, Slice>
	 */
	private static function stored(): array {
		if ( null !== self::$clean ) {
			return self::$clean;
		}
		$option = get_option( self::OPTION, array() );
		$stored = array();
		foreach ( array_keys( self::FORMATS ) as $format ) {
			$slice  = is_array( $option ) ? ( $option[ $format ] ?? null ) : null;
			$period = self::api_value( $format, 'period', HS_Meta_Data::DEFAULTS['period'] );
			if ( is_array( $slice ) && '' !== $period && ( $slice['period'] ?? '' ) === $period && is_array( $slice['rows'] ?? null ) && is_array( $slice['options'] ?? null ) ) {
				$stored[ $format ] = array(
					'state'   => 'ok',
					'period'  => $period,
					'fetched' => (int) ( $slice['fetched'] ?? 0 ),
					'rows'    => array_filter( $slice['rows'], 'is_array' ),
					'options' => array_filter( $slice['options'], 'is_array' ),
				);
			}
		}
		self::$clean = $stored;
		return $stored;
	}

	/**
	 * Whether a selection reads the same slice as the clean page.
	 *
	 * @param array<string, string> $filters Validated filters.
	 */
	private static function is_default( array $filters ): bool {
		return array() === array_intersect_key( array_diff_assoc( $filters, HS_Meta_Data::DEFAULTS ), self::DIMENSIONS );
	}

	/**
	 * Ask the API for a slice. The threshold, class and order are applied here, so they share one answer.
	 *
	 * @param string                $format  Public format value.
	 * @param array<string, string> $filters Validated filters.
	 * @return Slice
	 */
	private static function fetch( string $format, array $filters ): array {
		$query = array(
			'format'    => self::FORMATS[ $format ][0],
			'min_games' => (string) self::FLOOR,
		);
		foreach ( self::DIMENSIONS as $filter => $name ) {
			$query[ $name ] = self::api_value( $format, $filter, $filters[ $filter ] );
		}
		$result = '' !== $query['period'] && class_exists( 'Manacost_Koloda_API' ) ? Manacost_Koloda_API::get( self::PATH, $query, HOUR_IN_SECONDS ) : null;
		$slice  = is_array( $result ) ? self::parse( $result['data'] ?? null, $format, $query ) : null;
		return $slice ?? array(
			'state'   => 'error',
			'period'  => $query['period'],
			'fetched' => 0,
			'rows'    => array(),
			'options' => array(),
		);
	}

	/**
	 * Accept only an answer about the requested slice.
	 *
	 * @param mixed                 $payload Provider body.
	 * @param string                $format  Public format value.
	 * @param array<string, string> $query   Request.
	 * @return Slice|null
	 */
	private static function parse( $payload, string $format, array $query ): ?array {
		$data = is_array( $payload ) ? ( $payload['data'] ?? null ) : null;
		if ( ! is_array( $data ) || ! is_array( $payload['meta'] ?? null ) || ! is_array( $data['items'] ?? null ) || ! is_array( $data['dimensions'] ?? null ) || count( $data['items'] ) > self::MAX_ROWS ) {
			return null;
		}
		foreach ( array_diff_key( $query, array( 'min_games' => true ) ) as $name => $value ) {
			if ( ( $data[ $name ] ?? null ) !== $value ) {
				return null;
			}
		}
		$rows    = self::rows( $data['items'] );
		$fetched = self::time_at( $payload['meta'], 'fetched_at' );
		$ready   = true === ( $data['available'] ?? null ) && array() !== $rows && $fetched > 0;
		return array(
			'state'   => $ready ? 'ok' : 'empty',
			'period'  => $query['period'],
			'fetched' => $fetched,
			'rows'    => $ready ? $rows : array(),
			'options' => self::options( $format, $data['dimensions'] ),
		);
	}

	/**
	 * Valid rows by archetype.
	 *
	 * @param array<mixed> $items Provider rows.
	 * @return array<string, array<string, mixed>>
	 */
	private static function rows( array $items ): array {
		$rows = array();
		foreach ( $items as $row ) {
			$parsed = is_array( $row ) ? self::row( $row ) : null;
			if ( null !== $parsed ) {
				$rows[ self::slug( $parsed['en'] ) ] = $parsed;
			}
		}
		return $rows;
	}

	/**
	 * Numbers of one archetype under the names of the archetype snapshot.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>|null
	 */
	private static function row( array $row ): ?array {
		$name  = self::name_at( $row, 'archetype' );
		$games = self::count_at( $row, 'games' );
		$wr    = self::num_at( $row, 'winrate', 0, 100 );
		if ( '' === $name || null === $games || null === $wr || $games < self::FLOOR ) {
			return null;
		}
		return array(
			'en'    => $name,
			'games' => $games,
			'wr'    => $wr,
			'pop'   => self::num_at( $row, 'popularity', 0, 100 ),
			'turns' => self::num_at( $row, 'turns', 0, 60 ),
			'mins'  => self::num_at( $row, 'duration_minutes', 0, 120 ),
			'climb' => self::num_at( $row, 'climbing_speed', -20, 20 ),
		);
	}

	/**
	 * Which values have data beside the other selected filters. A value that is not here has none in this format.
	 *
	 * @param string       $format     Public format value.
	 * @param array<mixed> $dimensions Provider dimensions.
	 * @return array<string, array<string, bool>>
	 */
	private static function options( string $format, array $dimensions ): array {
		$options = array();
		foreach ( self::DIMENSIONS as $filter => $name ) {
			$options[ $filter ] = array();
			$known              = array();
			if ( 'period' !== $filter ) {
				foreach ( array_keys( self::labels( $filter ) ) as $value ) {
					$known[ self::api_value( $format, $filter, (string) $value ) ] = (string) $value;
				}
			}
			foreach ( is_array( $dimensions[ $name ] ?? null ) ? array_slice( $dimensions[ $name ], 0, 60 ) : array() as $entry ) {
				$api   = is_array( $entry ) ? self::text_at( $entry, 'value' ) : '';
				$value = 'period' === $filter ? self::public_period( $format, $api ) : ( $known[ $api ] ?? null );
				if ( '' !== $api && null !== $value && ( '' !== $value || 'period' !== $filter ) ) {
					$options[ $filter ][ $value ] = true === ( $entry['available'] ?? null );
				}
			}
		}
		return $options;
	}
}
