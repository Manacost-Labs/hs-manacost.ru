<?php
/**
 * Card library: reading the stored snapshots.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Access to the snapshots the hourly import keeps in non-autoloaded options. Pages read only the chunks they show: a list its format, a card page the index and one chunk.
 */
final class HS_Card_Library_Snapshot {


	/**
	 * Manifest of the constructed catalog: chunk options by format group and class, the dbf and
	 * card id indexes, counts and the import time. Chunk texts and search forms sit next to each
	 * chunk under the same name with «_t» and «_s».
	 */
	public const CARDS_OPTION = 'hs_card_library_cards';

	/** Manifest of the deck statistics slices; each slice is split by dbf into STATS_PARTS options. */
	public const STATS_OPTION = 'hs_card_library_stats';

	/** Parts of one statistics slice. */
	public const STATS_PARTS = 4;

	/** Public periods. Keep weekly keys compatible with existing installations. */
	public const WINDOWS = array(
		'7'     => 'LAST_7_DAYS',
		'1'     => 'LAST_1_DAY',
		'3'     => 'LAST_3_DAYS',
		'patch' => 'CURRENT_PATCH',
	);

	/** Build the storage key for a statistics window.
	 *
	 * @param string $format Format.
	 * @param string $rank Rank.
	 * @param string $period Public period.
	 */
	public static function window_key( string $format, string $rank, string $period ): string {
		return $format . ':' . $rank . ( '7' === $period ? '' : ':' . $period );
	}

	/** Manifest of the Battlegrounds cards: chunk options by kind and the dbf index. */
	public const BG_OPTION = 'hs_card_library_bg';

	/** Statistics of the Battlegrounds kinds. */
	public const BG_STATS_OPTION = 'hs_card_library_bg_stats';

	/**
	 * Request-level cache of the options a page reads more than once.
	 *
	 * @var array<string, array<int|string, mixed>>
	 */
	private static $cache = array();

	/**
	 * Request-level cache of merged card lists.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static $lists = array();

	/**
	 * Request-level cache of validated statistics slices.
	 *
	 * @var array<string, array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null>
	 */
	private static $slices = array();

	/** Forget the request cache (tests and the import). */
	public static function forget(): void {
		self::$cache  = array();
		self::$lists  = array();
		self::$slices = array();
	}

	/**
	 * Stored option, read once per request.
	 *
	 * @param string $name Option name.
	 * @return array<int|string, mixed>
	 */
	private static function read( string $name ): array {
		if ( ! array_key_exists( $name, self::$cache ) ) {
			$value                = get_option( $name, array() );
			self::$cache[ $name ] = is_array( $value ) ? $value : array();
		}
		return self::$cache[ $name ];
	}

	/**
	 * Option read without keeping a second copy in the request cache (large merges).
	 *
	 * @param string $name Option name.
	 * @return array<int|string, mixed>
	 */
	private static function peek( string $name ): array {
		$value = self::$cache[ $name ] ?? get_option( $name, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Read the published variant label.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	public static function variant( array $card ): string {
		$data = self::read( isset( $card['kind'] ) ? self::BG_OPTION : self::CARDS_OPTION );
		$key  = ( $card['kind'] ?? 'card' ) . ':' . $card['dbf'];
		return (string) ( $data['variants'][ $key ] ?? '' );
	}

	/**
	 * Valid manifest of the constructed catalog or of the Battlegrounds cards.
	 *
	 * @param string $name Manifest option.
	 * @return array{fetched: int, count: int, std: int, index: string, ids: string, counts: array<string, int>, chunks: list<array{0: string, 1: string, 2: int}>}
	 */
	public static function manifest( string $name ): array {
		$raw    = self::read( $name );
		$chunks = array();
		foreach ( is_array( $raw['chunks'] ?? null ) ? $raw['chunks'] : array() as $chunk ) {
			if ( is_array( $chunk ) && is_string( $chunk[0] ?? null ) && is_string( $chunk[1] ?? null ) ) {
				$chunks[] = array( $chunk[0], $chunk[1], (int) ( $chunk[2] ?? 0 ) );
			}
		}
		return array(
			'fetched' => (int) ( $raw['fetched'] ?? 0 ),
			'count'   => (int) ( $raw['count'] ?? 0 ),
			'std'     => (int) ( $raw['std'] ?? 0 ),
			'index'   => (string) ( $raw['index'] ?? '' ),
			'ids'     => (string) ( $raw['ids'] ?? '' ),
			'counts'  => array_map( 'intval', is_array( $raw['counts'] ?? null ) ? $raw['counts'] : array() ),
			'chunks'  => $chunks,
		);
	}

	/**
	 * Rows of every chunk whose partition passes the test, keyed by dbf.
	 *
	 * @param string   $manifest Manifest option.
	 * @param callable $wanted   Partition test.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( string $manifest, callable $wanted ): array {
		$names = array();
		foreach ( self::manifest( $manifest )['chunks'] as $chunk ) {
			if ( $wanted( $chunk[1] ) ) {
				$names[] = $chunk[0];
			}
		}

		// Prime only the selected partitions. Bound the size of each cold-cache query.
		$rows = array();
		foreach ( array_chunk( $names, 4 ) as $batch ) {
			if ( count( $batch ) > 1 && function_exists( 'wp_prime_option_caches' ) ) {
				wp_prime_option_caches( $batch );
			}
			foreach ( $batch as $name ) {
				foreach ( self::peek( $name ) as $dbf => $row ) {
					if ( is_int( $dbf ) && is_array( $row ) ) {
						$rows[ $dbf ] = $row;
					}
				}
			}
		}
		ksort( $rows );
		return $rows;
	}

	/**
	 * Constructed cards of a format keyed by dbf: Standard reads only the Standard chunks.
	 *
	 * @param string $format Public format.
	 * @return array<int, array<string, mixed>>
	 */
	public static function cards( string $format = 'wild' ): array {
		$key = 'cards:' . $format;
		if ( ! isset( self::$lists[ $key ] ) ) {
			$standard            = 'standard' === $format;
			self::$lists[ $key ] = self::rows( self::CARDS_OPTION, static fn( string $part ): bool => ! $standard || str_starts_with( $part, 'std:' ) );
		}
		return self::$lists[ $key ];
	}

	/**
	 * Constructed cards of one class (related cards on a card page).
	 *
	 * @param string $hero_class Provider class enum.
	 * @param bool   $standard   Only Standard cards.
	 * @return array<int, array<string, mixed>>
	 */
	public static function class_cards( string $hero_class, bool $standard ): array {
		return self::rows( self::CARDS_OPTION, static fn( string $part ): bool => 'std:' . $hero_class === $part || ( ! $standard && 'wild:' . $hero_class === $part ) );
	}

	/**
	 * Number of constructed cards of a format, from the manifest.
	 *
	 * @param string $format Public format.
	 */
	public static function card_count( string $format = 'wild' ): int {
		$manifest = self::manifest( self::CARDS_OPTION );
		return 'standard' === $format ? $manifest['std'] : $manifest['count'];
	}

	/** Time of the constructed catalog import, or zero. */
	public static function cards_fetched(): int {
		return self::manifest( self::CARDS_OPTION )['fetched'];
	}

	/**
	 * Chunk option of a card, found through the manifest index.
	 *
	 * @param string $manifest Manifest option.
	 * @param int    $dbf      Card dbf id.
	 * @param string $kind     Battlegrounds kind, or '' for constructed cards.
	 */
	private static function chunk_of( string $manifest, int $dbf, string $kind = '' ): string {
		$data  = self::manifest( $manifest );
		$index = '' === $data['index'] ? array() : self::read( $data['index'] );
		$at    = '' === $kind ? ( $index[ $dbf ] ?? null ) : ( $index[ $kind ][ $dbf ] ?? null );
		return is_int( $at ) && isset( $data['chunks'][ $at ] ) ? $data['chunks'][ $at ][0] : '';
	}

	/**
	 * One constructed card: the index and one chunk.
	 *
	 * @param int $dbf Card dbf id.
	 * @return array<string, mixed>|null
	 */
	public static function card( int $dbf ): ?array {
		$chunk = self::chunk_of( self::CARDS_OPTION, $dbf );
		$row   = '' === $chunk ? null : ( self::read( $chunk )[ $dbf ] ?? null );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Constructed card by its game id (old addresses carry it).
	 *
	 * @param string $id Card id.
	 * @return array<string, mixed>|null
	 */
	public static function card_by_id( string $id ): ?array {
		$ids = self::manifest( self::CARDS_OPTION )['ids'];
		$dbf = '' === $ids ? null : ( self::read( $ids )[ strtoupper( $id ) ] ?? null );
		return is_int( $dbf ) ? self::card( $dbf ) : null;
	}

	/**
	 * Card text in search form, from the search option next to the card's chunk.
	 *
	 * @param int $dbf Card dbf id.
	 */
	public static function search_text( int $dbf ): string {
		$chunk = self::chunk_of( self::CARDS_OPTION, $dbf );
		return '' === $chunk ? '' : (string) ( self::read( $chunk . '_s' )[ $dbf ] ?? '' );
	}

	/**
	 * Long texts of one card.
	 *
	 * @param int $dbf Card dbf id.
	 * @return array{text: string, flavor: string, artist: string, media: string}
	 */
	public static function texts( int $dbf ): array {
		$chunk = self::chunk_of( self::CARDS_OPTION, $dbf );
		$row   = '' === $chunk ? null : ( self::read( $chunk . '_t' )[ $dbf ] ?? null );
		return array(
			'text'   => is_array( $row ) ? (string) ( $row['text'] ?? '' ) : '',
			'flavor' => is_array( $row ) ? (string) ( $row['flavor'] ?? '' ) : '',
			'media'  => is_array( $row ) ? (string) ( $row['media'] ?? '' ) : '',
			'artist' => is_array( $row ) ? (string) ( $row['artist'] ?? '' ) : '',
		);
	}

	/**
	 * Option name of one part of a statistics slice generation.
	 *
	 * @param string $key  Slice key format:rank.
	 * @param string $gen  Generation written by one refresh.
	 * @param int    $part Part number.
	 */
	public static function stats_part( string $key, string $gen, int $part ): string {
		return self::STATS_OPTION . '_' . str_replace( ':', '_', $key ) . '_' . $gen . '_' . $part;
	}

	/**
	 * Options of every published statistics part.
	 *
	 * @return list<string>
	 */
	public static function stats_parts(): array {
		$names = array();
		foreach ( self::read( self::STATS_OPTION ) as $key => $info ) {
			if ( ! is_array( $info ) || ! is_string( $info['gen'] ?? null ) ) {
				continue;
			}
			for ( $part = 0; $part < self::STATS_PARTS; $part++ ) {
				$names[] = self::stats_part( (string) $key, $info['gen'], $part );
			}
		}
		return $names;
	}

	/**
	 * Manifest entry of a statistics slice: import time and row count, or null without data.
	 *
	 * @param string $format Public format.
	 * @param string $rank   Public rank.
	 * @param string $period Public period.
	 * @return array{fetched: int, count: int, gen: string}|null
	 */
	public static function stats_info( string $format, string $rank = HS_Card_Library_Data::DEFAULT_RANK, string $period = '' ): ?array {
		$period = '' === $period ? self::default_period( $format, $rank ) : $period;
		$info   = self::read( self::STATS_OPTION )[ self::window_key( $format, $rank, $period ) ] ?? null;
		if ( ! is_array( $info ) || (int) ( $info['count'] ?? 0 ) < 1 || ! is_string( $info['gen'] ?? null ) ) {
			return null;
		}
		return array(
			'fetched' => (int) ( $info['fetched'] ?? 0 ),
			'count'   => (int) $info['count'],
			'gen'     => $info['gen'],
		);
	}

	/**
	 * Statistics of one format and rank: fetched time and rows keyed by dbf.
	 *
	 * @param string $format Public format.
	 * @param string $rank   Public rank.
	 * @param string $period Public period.
	 * @return array{fetched: int, rows: array<int, array<string, mixed>>}|null
	 */
	public static function stats( string $format, string $rank = HS_Card_Library_Data::DEFAULT_RANK, string $period = '' ): ?array {
		$period = '' === $period ? self::default_period( $format, $rank ) : $period;
		$key    = 'deck:' . self::window_key( $format, $rank, $period );
		if ( ! array_key_exists( $key, self::$slices ) ) {
			$info = self::stats_info( $format, $rank, $period );
			$rows = array();
			for ( $part = 0; null !== $info && $part < self::STATS_PARTS; $part++ ) {
				$rows += self::valid_rows( self::peek( self::stats_part( self::window_key( $format, $rank, $period ), $info['gen'], $part ) ) );
			}
			self::$slices[ $key ] = null === $info || array() === $rows ? null : array(
				'fetched' => $info['fetched'],
				'label'   => '',
				'rows'    => $rows,
			);
		}
		$slice = self::$slices[ $key ];
		return null === $slice ? null : array(
			'fetched' => $slice['fetched'],
			'rows'    => $slice['rows'],
		);
	}

	/**
	 * Statistics row of one card: reads one part of the slice.
	 *
	 * @param string $format Public format.
	 * @param string $rank   Public rank.
	 * @param int    $dbf    Card dbf id.
	 * @param string $period Public period.
	 * @return array<string, mixed>|null
	 */
	public static function stat( string $format, string $rank, int $dbf, string $period = '' ): ?array {
		$period = '' === $period ? self::default_period( $format, $rank ) : $period;
		$info   = self::stats_info( $format, $rank, $period );
		if ( null === $info ) {
			return null;
		}
		$row = self::read( self::stats_part( self::window_key( $format, $rank, $period ), $info['gen'], $dbf % self::STATS_PARTS ) )[ $dbf ] ?? null;
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Rows keyed by integer dbf.
	 *
	 * @param array<int|string, mixed> $rows Stored rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function valid_rows( array $rows ): array {
		return array_filter( $rows, static fn( $row, $dbf ): bool => is_int( $dbf ) && is_array( $row ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * A stored Battlegrounds statistics slice, or null when it is missing or empty.
	 *
	 * @param mixed $slice Stored value.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	private static function slice( $slice ): ?array {
		if ( ! is_array( $slice ) || ! is_array( $slice['rows'] ?? null ) ) {
			return null;
		}
		$rows = self::valid_rows( $slice['rows'] );
		return array() === $rows ? null : array(
			'fetched' => (int) ( $slice['fetched'] ?? 0 ),
			'label'   => (string) ( $slice['label'] ?? '' ),
			'rows'    => $rows,
		);
	}

	/**
	 * Battlegrounds import time and card count of every kind.
	 *
	 * @return array{fetched: int, counts: array<string, int>}
	 */
	public static function bg(): array {
		$manifest = self::manifest( self::BG_OPTION );
		return array(
			'fetched' => $manifest['fetched'],
			'counts'  => array_filter( $manifest['counts'] ),
		);
	}

	/**
	 * Battlegrounds cards of one kind keyed by dbf.
	 *
	 * @param string $kind Kind key (minion, spell, …).
	 * @return array<int, array<string, mixed>>
	 */
	public static function bg_cards( string $kind ): array {
		$key = 'bg-cards:' . $kind;
		if ( ! isset( self::$lists[ $key ] ) ) {
			self::$lists[ $key ] = self::rows( self::BG_OPTION, static fn( string $part ): bool => $part === $kind );
		}
		return self::$lists[ $key ];
	}

	/**
	 * One Battlegrounds card: the index and one chunk.
	 *
	 * @param string $kind Kind key.
	 * @param int    $dbf  Card dbf id.
	 * @return array<string, mixed>|null
	 */
	public static function bg_card( string $kind, int $dbf ): ?array {
		if ( isset( self::$lists[ 'bg-cards:' . $kind ] ) ) {
			return self::$lists[ 'bg-cards:' . $kind ][ $dbf ] ?? null;
		}
		$chunk = self::chunk_of( self::BG_OPTION, $dbf, $kind );
		$row   = '' === $chunk ? null : ( self::read( $chunk )[ $dbf ] ?? null );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Statistics of one Battlegrounds kind.
	 *
	 * @param string $kind Kind key.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	public static function bg_stats( string $kind ): ?array {
		$key = 'bg-stats:' . $kind;
		if ( ! array_key_exists( $key, self::$slices ) ) {
			self::$slices[ $key ] = self::slice( self::read( self::BG_STATS_OPTION )[ $kind ] ?? null );
		}
		return self::$slices[ $key ];
	}

	/**
	 * Use the weekly snapshot until the first patch import for this format and rank.
	 *
	 * @param string $format Public format.
	 * @param string $rank   Rank group.
	 */
	public static function default_period( string $format, string $rank = HS_Card_Library_Data::DEFAULT_RANK ): string {
		return null !== self::stats_info( $format, $rank, 'patch' ) ? 'patch' : '7';
	}

	/**
	 * Describe the same window that supplies the default metrics.
	 *
	 * @param string $format Public format.
	 * @param string $rank   Rank group.
	 */
	public static function default_period_label( string $format, string $rank = HS_Card_Library_Data::DEFAULT_RANK ): string {
		return 'patch' === self::default_period( $format, $rank ) ? 'текущий патч' : '7 дней';
	}

	/**
	 * Keep golden-only samples even when the regular slice has no rows.
	 *
	 * @param array<string,mixed> $card Local Battlegrounds card.
	 * @return array{normal: array<string,mixed>, golden: array<string,mixed>}
	 */
	public static function minion_finishes( array $card ): array {
		$dbf   = (int) ( $card['dbf'] ?? 0 );
		$stats = ! empty( $card['pool'] ) ? self::read( self::BG_STATS_OPTION )['minion'] ?? array() : array();
		return array(
			'normal' => $stats['rows'][ $dbf ] ?? array(),
			'golden' => $stats['golden'][ $dbf ] ?? array(),
		);
	}

	/**
	 * No network on hover. Guide and evolution references come from CardDefs.
	 *
	 * @param array<string,mixed> $card Local Battlegrounds card.
	 * @return array<string,mixed>
	 */
	public static function minion_panel( array $card ): array {
		static $index = null;
		if ( null === $index ) {
			$file = __DIR__ . '/bg-panel.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled, local dictionary only.
			$index = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		}
		$dbf   = (int) ( $card['dbf'] ?? 0 );
		$entry = $index[ $dbf ] ?? array();
		$stats = self::minion_finishes( $card );
		$panel = array(
			'normal' => self::panel_variant( $entry[0] ?? $card['id'] ?? '', $stats['normal'] ),
			'golden' => self::panel_variant( $entry[1] ?? '', $stats['golden'] ),
			'tokens' => array(),
		);
		foreach ( $entry[2] ?? array() as $id => $name ) {
			$url = HS_Card_Renders::url( (string) $id, 512 );
			if ( '' !== $url ) {
				$panel['tokens'][] = array(
					'name' => $name,
					'url'  => $url,
				);
			}
		}
		return $panel;
	}

	/**
	 * Expose a complete sample or an explicit missing flag.
	 *
	 * @param string              $id  Version ID.
	 * @param array<string,mixed> $row Independent version sample.
	 * @return array<string,mixed>
	 */
	private static function panel_variant( string $id, array $row ): array {
		return array(
			'url'        => HS_Card_Renders::url( $id, 512 ),
			'available'  => isset( $row['combat'], $row['impact'], $row['pop'] ),
			'winrate'    => $row['combat'] ?? null,
			'impact'     => $row['impact'] ?? null,
			'popularity' => $row['pop'] ?? null,
		);
	}
}
