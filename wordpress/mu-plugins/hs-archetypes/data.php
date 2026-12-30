<?php
/**
 * Archetypes: the stored data and pure projections for the pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
if ( is_readable( __DIR__ . '/labels.php' ) ) {
	require_once __DIR__ . '/labels.php';
}

/**
 * The hourly import writes small non-autoloaded options, so a page reads only what it shows:
 * - the index: format metadata and the list fields of every archetype (routing, 404s, lists, SEO, sitemap);
 * - one option per rank and period slice with that slice's numbers;
 * - per archetype, decks and site term in one option and history and analysis in another, only for its page;
 * - the import state (detail timestamps), read by the import only;
 * - a card dictionary with the Russian names and mana costs of the cards of the shown decks.
 * No function here makes a network request.
 */
final class HS_Archetypes_Data extends HS_Archetypes_Parse {

	/**
	 * Use the stored labels while the deploy is still copying the new dictionary.
	 *
	 * @return array<string, string>
	 */
	private static function label_keys(): array {
		return class_exists( HS_Archetypes_Labels::class ) ? HS_Archetypes_Labels::by_slug() : array();
	}

	/**
	 * Request-level copy of the index.
	 *
	 * @var array{version: int, updated: int, formats: array<mixed>, shown: array<string, int>}|null
	 */
	private static $index = null;

	/**
	 * Display labels per format for this request.
	 *
	 * @var array<string, array<string, array<string, mixed>>>
	 */
	private static array $display = array();

	/**
	 * Request-level copies of the slices read, keyed by slice key.
	 *
	 * @var array<string, array<mixed>|null>
	 */
	private static $slices = array();

	/**
	 * Request-level copy of the card dictionary.
	 *
	 * @var array<int, array<int, mixed>>|null
	 */
	private static $cards = null;

	/**
	 * Stored index with every key present.
	 *
	 * @return array{version: int, updated: int, formats: array<mixed>, shown: array<string, int>}
	 */
	public static function index(): array {
		if ( null === self::$index ) {
			$stored      = get_option( self::OPTION, array() );
			$stored      = is_array( $stored ) ? $stored : array();
			self::$index = array(
				'version' => 2,
				'updated' => (int) ( $stored['updated'] ?? 0 ),
				'formats' => is_array( $stored['formats'] ?? null ) ? $stored['formats'] : array(),
				'shown'   => is_array( $stored['shown'] ?? null ) ? $stored['shown'] : array(),
			);
			// Normalise once, including snapshots used to rebuild feed and card links after a deploy.
			foreach ( self::$index['formats'] as $format => $meta ) {
				if ( is_array( $meta['items'] ?? null ) ) {
					self::$index['formats'][ $format ]['items'] = self::distinct_names( $meta['items'] );
				}
			}
		}
		return self::$index;
	}

	/**
	 * The whole stored data in one array, for the import only: pages never call it.
	 *
	 * @return array{version: int, updated: int, formats: array<mixed>, slices: array<mixed>, details: array<mixed>}
	 */
	public static function snapshot(): array {
		self::forget();
		$index    = self::index();
		$snapshot = array(
			'version' => $index['version'],
			'updated' => $index['updated'],
			'formats' => $index['formats'],
			'slices'  => array(),
			'details' => array(),
		);
		foreach ( $snapshot['formats'] as $format => $meta ) {
			foreach ( array_keys( (array) ( $meta['items'] ?? array() ) ) as $slug ) {
				$snapshot['formats'][ $format ]['items'][ $slug ] += self::extra( (string) $format, (string) $slug );
			}
		}
		foreach ( self::slices() as $slice ) {
			$stored = get_option( self::slice_option( $slice['format'], $slice['rank'], $slice['period'] ) );
			if ( is_array( $stored ) ) {
				$snapshot['slices'][ self::key( $slice['format'], $slice['rank'], $slice['period'] ) ] = $stored;
			}
		}
		$state                     = get_option( self::STATE_OPTION, array() );
		$snapshot['reports_seen']  = (int) ( $state['reports_seen'] ?? 0 );
		$snapshot['reports_since'] = (int) ( $state['reports_since'] ?? 0 );
		$snapshot['details']       = is_array( $state['details'] ?? null ) ? $state['details'] : array();
		// Earlier versions checked only analysis and history. Queue the new source once,
		// without expiring the whole catalogue or retrying failed attempts on every cron.
		if ( empty( $state['examples'] ) ) {
			foreach ( $snapshot['formats']['standard']['items'] ?? array() as $slug => $item ) {
				if ( empty( $item['decks'] ) && self::indexable( $item ) ) {
					unset( $snapshot['details'][ 'standard:' . $slug ] );
				}
			}
		}
		return $snapshot;
	}

	/**
	 * Split the data into its options; an option whose value did not change is not written again.
	 *
	 * @param array<string, mixed> $snapshot Data in the shape snapshot() returns.
	 */
	public static function save( array $snapshot ): void {
		// Compare with persisted labels, before index() applies any newly released corrections.
		$before = get_option( self::OPTION, array() )['formats'] ?? array();
		$index  = array(
			'version' => 2,
			'updated' => (int) ( $snapshot['updated'] ?? 0 ),
			'formats' => array(),
			'shown'   => array(),
		);
		foreach ( (array) ( $snapshot['formats'] ?? array() ) as $format => $meta ) {
			$index['formats'][ $format ] = self::save_format( (string) $format, $meta, $before[ $format ] ?? array() );
		}
		foreach ( self::slices() as $slice ) {
			$name   = self::slice_option( $slice['format'], $slice['rank'], $slice['period'] );
			$stored = $snapshot['slices'][ self::key( $slice['format'], $slice['rank'], $slice['period'] ) ] ?? null;
			if ( is_array( $stored ) ) {
				self::put( $name, $stored );
				// Keep the stored slice for the importer, but do not offer a previous patch in the filters.
				if ( self::previous_patch( $slice['period'], $stored, $index['formats'], $slice['format'] ) ) {
					continue;
				}
				// Rows with a page, so the list switches skip empty slices without reading them.
				$index['shown'][ self::key( $slice['format'], $slice['rank'], $slice['period'] ) ] = count( array_intersect_key( (array) ( $stored['rows'] ?? array() ), (array) ( $index['formats'][ $slice['format'] ]['items'] ?? array() ) ) );
			} else {
				delete_option( $name );
			}
		}
		self::put(
			self::STATE_OPTION,
			array(
				'details'       => (array) ( $snapshot['details'] ?? array() ),
				'examples'      => true,
				'reports_seen'  => $snapshot['reports_seen'] ?? 0,
				'reports_since' => $snapshot['reports_since'] ?? 0,
			)
		);
		self::put( self::OPTION, $index );
		self::forget();
	}

	/**
	 * Split builds out of the list index and keep publication dates in that same small index.
	 * A new provider timestamp alone does not change all guides. For pre-existing eligible
	 * guides the first listing date is unknown, so only record observed transitions.
	 *
	 * @param string       $format Format key.
	 * @param array<mixed> $meta   Incoming catalogue.
	 * @param array<mixed> $before Previous compact index of this format.
	 * @return array<mixed>
	 */
	private static function save_format( string $format, array $meta, array $before ): array {
		$old     = $before['items'] ?? array();
		$removed = array_diff_key( $old, $meta['items'] );
		$patch   = ( $before['patch'] ?? '' ) !== ( $meta['patch'] ?? '' );
		$changed = $patch || $removed;
		$fetched = (int) ( $before['fetched'] ?? 0 );
		$now     = time();
		$heavy   = array_flip( self::HEAVY );
		$dates   = array(
			'modified'  => true,
			'listed_at' => true,
		);
		foreach ( $meta['items'] as $slug => $item ) {
			$prior               = $old[ $slug ] ?? array();
			$extra               = self::put( self::extra_option( $format, (string) $slug ), array_intersect_key( $item, $heavy ) );
			$current             = array_diff_key( $item, $heavy, $dates );
			$updated             = $patch || $extra || array_diff_key( $prior, $dates ) !== $current;
			$changed             = $changed || $updated;
			$current['modified'] = $updated ? $now : max( $prior['modified'] ?? $fetched, $item['modified'] ?? 0 );
			$listed              = self::listed_at( $current, $prior, $now );
			if ( $listed > 0 ) {
				$current['listed_at'] = $listed;
			}
			$meta['items'][ $slug ] = $current;
		}
		foreach ( array_keys( $removed ) as $slug ) {
			delete_option( self::extra_option( $format, (string) $slug ) );
		}
		$meta['modified'] = $changed ? $now : max( $before['modified'] ?? $fetched, $meta['modified'] ?? 0 );
		return $meta;
	}

	/**
	 * Start of this continuous period of eligibility, zero if unknown or outside the sitemap.
	 *
	 * @param array<mixed> $item  Current item.
	 * @param array<mixed> $prior Prior item if present.
	 * @param int          $now   Publication timestamp.
	 */
	private static function listed_at( array $item, array $prior, int $now ): int {
		if ( ! self::indexable( $item ) ) {
			return 0;
		}
		return ! $prior || ! self::indexable( $prior ) ? $now : (int) ( $prior['listed_at'] ?? 0 );
	}

	/**
	 * Matchup matrices and portraits are published separately, after the main snapshot.
	 *
	 * @param string[] $paths Pages whose content has changed.
	 */
	public static function mark_updated( array $paths ): void {
		$index = self::index();
		$now   = time();
		foreach ( $paths as $path ) {
			$route = HS_Archetypes_Page::route( $path );
			if ( null === $route || ! isset( $index['formats'][ $route['format'] ] ) ) {
				continue;
			}
			$format = $route['format'];
			$slug   = $route['slug'];
			if ( '' === $slug ) {
				$index['formats'][ $format ]['modified'] = $now;
			} elseif ( isset( $index['formats'][ $format ]['items'][ $slug ] ) ) {
				$index['formats'][ $format ]['items'][ $slug ]['modified'] = $now;
			}
		}
		if ( self::index() !== $index ) {
			self::put( self::OPTION, $index );
			self::forget();
		}
	}

	/**
	 * Write a non-autoloaded option unless it already holds the value.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	private static function put( string $name, $value ): bool {
		if ( get_option( $name ) === $value ) {
			return false;
		}
		return update_option( $name, $value, false );
	}

	/** Forget request-level copies (tests and long CLI runs). */
	public static function forget(): void {
		self::$index   = null;
		self::$display = array();
		self::$slices  = array();
		self::$cards   = null;
	}

	/**
	 * Archetypes of a format keyed by slug, with list fields only, or an empty list before the first import.
	 *
	 * @param string $format Public format value.
	 * @return array<string, array<string, mixed>>
	 */
	public static function items( string $format ): array {
		if ( ! isset( self::$display[ $format ] ) ) {
			$items                    = self::index()['formats'][ $format ]['items'] ?? array();
			self::$display[ $format ] = is_array( $items ) ? self::display_items( $items ) : array();
		}
		return self::$display[ $format ];
	}

	/**
	 * Correct the legacy translation on both cached lists and new imports before linking terms.
	 * Keep the original English identity, measurements and URLs.
	 *
	 * @param array<string, array<string, mixed>> $items Catalogue by slug.
	 * @return array<string, array<string, mixed>>
	 */
	public static function distinct_names( array $items ): array {
		return class_exists( HS_Archetypes_Labels::class ) ? HS_Archetypes_Labels::catalogue( $items ) : $items;
	}

	/**
	 * Public lists and guides get the new labels without writing them back
	 * into the import, the term lookup or the archive redirect map.
	 *
	 * @param array<string, array<string, mixed>> $items Catalogue by slug.
	 * @return array<string, array<string, mixed>>
	 */
	public static function display_items( array $items ): array {
		foreach ( self::label_keys() as $slug => $english ) {
			if ( isset( $items[ $slug ]['name'] ) && 0 === strcasecmp( (string) ( $items[ $slug ]['en'] ?? '' ), $english ) ) {
				$items[ $slug ]['name'] = self::display_name( $slug, $items[ $slug ]['name'] );
			}
		}
		return $items;
	}

	/**
	 * Also used by the compact feed lookup, which contains no English names. A newer
	 * editorial translation always wins over a correction of a known dictionary entry.
	 *
	 * @param string $slug Archetype slug.
	 * @param string $name Stored label.
	 */
	public static function display_name( string $slug, string $name ): string {
		$english = self::label_keys()[ $slug ] ?? null;
		return null === $english ? $name : HS_Archetypes_Labels::resolve( $english, $name );
	}

	/**
	 * One archetype of a format, with list fields only.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @return array<string, mixed>|null
	 */
	public static function item( string $format, string $slug ): ?array {
		$item = self::items( $format )[ $slug ] ?? null;
		return is_array( $item ) ? $item : null;
	}

	/**
	 * Decks and site term of an archetype, read by its page only.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @return array{decks: list<array<string, mixed>>, term?: array<string, mixed>}
	 */
	public static function extra( string $format, string $slug ): array {
		$stored = get_option( self::extra_option( $format, $slug ), array() );
		$out    = array( 'decks' => is_array( $stored['decks'] ?? null ) ? array_values( $stored['decks'] ) : array() );
		if ( is_array( $stored['term'] ?? null ) ) {
			$out['term'] = $stored['term'];
		}
		return $out;
	}

	/**
	 * Format metadata: fetched time and patch.
	 *
	 * @param string $format Public format value.
	 * @return array{fetched: int, patch: string}
	 */
	public static function format_meta( string $format ): array {
		$meta = self::index()['formats'][ $format ] ?? array();
		return array(
			'fetched' => (int) ( $meta['fetched'] ?? 0 ),
			'patch'   => (string) ( $meta['patch'] ?? '' ),
		);
	}

	/**
	 * Last substantive update, falling back to the catalogue date for old snapshots.
	 *
	 * @param string $format Format key.
	 * @param string $slug   Empty for the list.
	 */
	public static function modified( string $format, string $slug = '' ): int {
		$meta = self::index()['formats'][ $format ] ?? array();
		$page = '' === $slug ? $meta : ( $meta['items'][ $slug ] ?? array() );
		return (int) ( $page['modified'] ?? $meta['fetched'] ?? 0 );
	}

	/**
	 * Whether a list view has rows, without reading the slice: the rule of rows() from the index.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 */
	public static function has_rows( string $format, string $rank, string $period ): bool {
		$shown = self::index()['shown'][ self::key( $format, $rank, $period ) ] ?? null;
		if ( null === $shown ) {
			return self::DEFAULT_RANK === $rank && self::DEFAULT_PERIOD === $period && array() !== self::items( $format );
		}
		return $shown > 0;
	}

	/**
	 * A failed patch refresh can leave the slice behind the catalogue.
	 *
	 * @param string       $period  Selected period.
	 * @param array<mixed> $stored  Stored statistics.
	 * @param array<mixed> $formats Catalogue by format.
	 * @param string       $format Selected format.
	 */
	private static function previous_patch( string $period, array $stored, array $formats, string $format ): bool {
		return self::DEFAULT_PERIOD === $period && ( $stored['period'] ?? '' ) !== ( $formats[ $format ]['patch'] ?? '' );
	}

	/**
	 * One stored slice.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 * @return array<mixed>|null
	 */
	public static function slice( string $format, string $rank, string $period ): ?array {
		$key = self::key( $format, $rank, $period );
		if ( ! array_key_exists( $key, self::$slices ) ) {
			$slice                = get_option( self::slice_option( $format, $rank, $period ) );
			self::$slices[ $key ] = is_array( $slice ) && is_array( $slice['rows'] ?? null ) && array() !== $slice['rows'] ? $slice : null;
		}
		// If the catalogue advanced before the patch statistics, use its default numbers.
		$stored = self::$slices[ $key ];
		if ( null !== $stored && self::previous_patch( $period, $stored, self::index()['formats'], $format ) ) {
			return null;
		}
		return $stored;
	}

	/**
	 * Stored detail of an archetype: history, analysis and a dated example outside the stats sample.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @return array{fetched: int, history: list<mixed>, analysis: array<mixed>|null, mulligans: array<mixed>, example: array<mixed>|null}
	 */
	public static function detail( string $format, string $slug ): array {
		$stored = get_option( self::detail_option( $format, $slug ), array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'fetched'   => (int) ( $stored['fetched'] ?? 0 ),
			'history'   => is_array( $stored['history'] ?? null ) ? array_values( $stored['history'] ) : array(),
			'mulligans' => is_array( $stored['mulligans'] ?? null ) ? $stored['mulligans'] : array(),
			'analysis'  => is_array( $stored['analysis'] ?? null ) ? $stored['analysis'] : null,
			'example'   => is_array( $stored['example'] ?? null ) ? $stored['example'] : null,
		);
	}

	/**
	 * Catalogue builds take precedence as soon as any appear, even before the next detail import.
	 * The optional example stays out of the statistical catalogue and card library rankings.
	 *
	 * @param array<string, mixed> $item   Archetype including its deck list.
	 * @param array<mixed>|null    $detail Additional data, if loaded.
	 * @return list<array<string, mixed>>
	 */
	public static function builds( array $item, ?array $detail ): array {
		if ( ! $item['decks'] && ( $detail['example']['added'] ?? 0 ) >= time() - self::EXAMPLE_TTL && self::indexable( $item ) ) {
			return array( $detail['example'] );
		}
		return $item['decks'];
	}

	/**
	 * Card dictionary: dbf id => array( card id, Russian name, mana cost, rarity ).
	 *
	 * @return array<int, array<int, mixed>>
	 */
	public static function cards(): array {
		if ( null === self::$cards ) {
			$stored      = get_option( self::CARDS_OPTION, array() );
			self::$cards = is_array( $stored ) ? $stored : array();
		}
		return self::$cards;
	}

	/**
	 * Store the card dictionary without autoloading it.
	 *
	 * @param array<int, array<int, mixed>> $cards Dictionary.
	 */
	public static function save_cards( array $cards ): void {
		self::$cards = null;
		update_option( self::CARDS_OPTION, $cards, false );
	}

	// --- Projections ------------------------------------------------------------------

	/**
	 * Rows of a list view: archetypes of the slice that have a page, with the slice's numbers.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 * @param string $class_slug  Optional class filter before joining statistics.
	 * @return list<array<string, mixed>>
	 */
	public static function rows( string $format, string $rank, string $period, string $class_slug = '' ): array {
		$items = self::items( $format );
		$slice = self::slice( $format, $rank, $period );
		$rows  = array();
		if ( null === $slice ) {
			if ( self::DEFAULT_RANK !== $rank || self::DEFAULT_PERIOD !== $period ) {
				return array();
			}
			// The catalogue holds the default numbers: the list never waits for the meta table.
			foreach ( $items as $item ) {
				if ( '' === $class_slug || $item['class'] === $class_slug ) {
					$rows[] = $item;
				}
			}
			return $rows;
		}
		foreach ( $slice['rows'] as $slug => $numbers ) {
			$item = $items[ $slug ] ?? null;
			if ( null === $item || ( '' !== $class_slug && ( $numbers['class'] ?? $item['class'] ) !== $class_slug ) ) {
				continue;
			}
			$rows[] = array_merge( $item, $numbers, array( 'en' => $item['en'] ) );
		}
		return $rows;
	}

	/**
	 * Apply Morph labels only to the list, before filtering, searching and sorting.
	 * Snapshots: Manacost-Labs/Morph@f620c5559819f807610bd5e9fbdb43f66c64083b data/names/{standard,wild}.json.
	 * Like engine.py, combine both dictionaries and prefer a complete name over modifiers.
	 *
	 * @param list<array<string, mixed>> $rows Catalogue rows.
	 * @return list<array<string, mixed>>
	 */
	private static function morph_rows( array $rows ): array {
		foreach ( $rows as $index => $row ) {
			$label = self::morph_label( (string) ( $row['en'] ?? '' ) );
			if ( '' !== $label && $label !== $row['name'] ) {
				$rows[ $index ]['alias'] = $row['name'];
				$rows[ $index ]['name']  = $label;
			}
		}
		return $rows;
	}

	/**
	 * Both Morph dictionaries, read once per request.
	 *
	 * @return array<string, mixed>
	 */
	private static function morph_names(): array {
		static $names = null;
		if ( null === $names ) {
			$names = array();
			foreach ( array( 'standard', 'wild' ) as $format ) {
				$file = __DIR__ . '/morph-' . $format . '.json';
				$data = is_readable( $file ) ? wp_json_file_decode( $file, array( 'associative' => true ) ) : null;
				if ( is_array( $data ) ) {
					$names = array_replace( $names, $data );
				}
			}
		}
		return $names;
	}

	/**
	 * Morph name of an archetype, '' when the dictionary does not know it.
	 * Spellings from data/renames.json and Wild modifiers from data/formats.json.
	 *
	 * @param string $english Provider name.
	 */
	public static function morph_label( string $english ): string {
		$names     = self::morph_names();
		$plan      = strtr(
			$english,
			array(
				'Bwomsamdi DK'   => 'Bwonsamdi DK',
				'Death Knight'   => 'DK',
				'Demon Hunter'   => 'DH',
				'Shudderwock '   => 'Shudder ',
				"Rock 'n' Roll " => "'n' Roll ",
			)
		);
		$prefix    = '';
		$modifiers = array(
			'XL'  => 'Ренатал ',
			'STD' => '',
			'HL'  => 'Рено ',
		);
		while ( ! isset( $names[ $plan ] ) && str_contains( $plan, ' ' ) ) {
			list( $mark, $rest ) = explode( ' ', $plan, 2 );
			if ( ! isset( $modifiers[ $mark ] ) ) {
				break;
			}
			$prefix .= $modifiers[ $mark ];
			$plan    = $rest;
		}
		$label = $names[ $english ]['ru'] ?? null;
		if ( is_string( $label ) && '' !== $label ) {
			return $label;
		}
		$label = $names[ $plan ]['ru'] ?? null;
		return is_string( $label ) && '' !== $label ? $prefix . $label : '';
	}

	/**
	 * On the main archetypes table, the catalogue also covers the current patch and all ranks.
	 * A partial slice must not remove links or reverse a threshold change. Filtered tables and
	 * the meta page continue to use only the selected sample.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Selected rank.
	 * @param string $period Selected period.
	 * @return list<array<string, mixed>>
	 */
	public static function listing_rows( string $format, string $rank, string $period ): array {
		$rows = self::rows( $format, $rank, $period );
		if ( self::DEFAULT_RANK !== $rank || self::DEFAULT_PERIOD !== $period ) {
			return self::morph_rows( $rows );
		}
		$by_slug = array_column( $rows, null, 'slug' );
		foreach ( self::items( $format ) as $slug => $item ) {
			if ( ! isset( $by_slug[ $slug ] ) || self::indexable( $item ) !== self::indexable( $by_slug[ $slug ] ) ) {
				$by_slug[ $slug ] = $item;
			}
		}
		return self::morph_rows( array_values( $by_slug ) );
	}

	/**
	 * Sort list rows.
	 *
	 * @param list<array<string, mixed>> $rows Rows.
	 * @param string                     $sort winrate, popularity, games or name.
	 * @param string                     $direction Optional asc or desc override.
	 * @return list<array<string, mixed>>
	 */
	public static function sort( array $rows, string $sort, string $direction = '' ): array {
		$field = array(
			'winrate'    => 'wr',
			'popularity' => 'pop',
			'games'      => 'games',
		)[ $sort ] ?? 'pop';
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $sort, $field ): int {
				if ( 'name' === $sort ) {
					return strcmp( mb_strtolower( (string) $a['name'] ), mb_strtolower( (string) $b['name'] ) );
				}
				$order = ( $b[ $field ] ?? -1 ) <=> ( $a[ $field ] ?? -1 );
				return 0 !== $order ? $order : $b['games'] <=> $a['games'];
			}
		);
		if ( ( 'name' === $sort && 'desc' === $direction ) || ( 'name' !== $sort && 'asc' === $direction ) ) {
			return array_reverse( $rows );
		}
		return $rows;
	}

	/**
	 * All-rank patch leaders for the deck feed and overview. Ties favour larger samples.
	 *
	 * @param string $format Public format value.
	 * @return array{top: list<array<string, mixed>>, by_class: array<string, array<string, mixed>>}
	 */
	public static function leaders( string $format = self::DEFAULT_FORMAT ): array {
		$result = array(
			'top'      => array(),
			'by_class' => array(),
		);
		if ( ! isset( self::FORMATS[ $format ] ) || HS_Archetypes_Page::disabled() ) {
			return $result;
		}
		$rows = self::rows( $format, self::DEFAULT_RANK, self::DEFAULT_PERIOD );
		foreach ( self::sort( $rows, 'winrate' ) as $row ) {
			if ( null === $row['wr'] || ! self::indexable( $row ) || ! self::indexable( self::items( $format )[ $row['slug'] ] ) ) {
				continue;
			}
			$class = (string) $row['class'];
			if ( count( $result['top'] ) >= 5 && isset( $result['by_class'][ $class ] ) ) {
				continue;
			}
			$row['url'] = HS_Archetypes_Page::detail_url( $format, (string) $row['slug'] );
			if ( count( $result['top'] ) < 5 ) {
				$result['top'][] = $row;
			}
			if ( isset( self::CLASSES[ $class ] ) ) {
				$result['by_class'][ $class ] ??= $row;
			}
		}
		return $result;
	}

	/**
	 * Difference between daily snapshots, never a comparison of overlapping day/week aggregates.
	 *
	 * @param list<array{t: int, games: int, wr: float|null, pop: float|null}> $history Validated daily points.
	 * @return array{t?: int, wr?: float, pop?: float}
	 */
	public static function weekly_change( array $history ): array {
		$last = array_pop( $history );
		if ( null === $last || $last['games'] < self::MIN_GAMES ) {
			return array();
		}
		$target = gmdate( 'Y-m-d', $last['t'] - 7 * DAY_IN_SECONDS );
		foreach ( $history as $point ) {
			if ( gmdate( 'Y-m-d', $point['t'] ) !== $target || $point['games'] < self::MIN_GAMES ) {
				continue;
			}
			$change = array( 't' => $last['t'] );
			foreach ( array( 'wr', 'pop' ) as $field ) {
				if ( isset( $last[ $field ], $point[ $field ] ) ) {
					$change[ $field ] = round( $last[ $field ] - $point[ $field ], 1 );
				}
			}
			return $change;
		}
		return array();
	}

	/**
	 * Share of games and weighted winrate of every class in a set of rows.
	 *
	 * @param list<array<string, mixed>> $rows Rows of one slice.
	 * @return array<string, array{share: float, wr: float|null, games: int}>
	 */
	public static function class_totals( array $rows ): array {
		$all    = array_sum( array_map( static fn( array $row ): int => (int) $row['games'], $rows ) );
		$totals = array();
		foreach ( $rows as $row ) {
			$class = (string) $row['class'];
			if ( '' === $class ) {
				continue;
			}
			$totals[ $class ]         ??= array(
				'games' => 0,
				'wins'  => 0.0,
				'wrn'   => 0,
			);
			$totals[ $class ]['games'] += (int) $row['games'];
			if ( null !== $row['wr'] ) {
				$totals[ $class ]['wins'] += $row['wr'] * $row['games'];
				$totals[ $class ]['wrn']  += (int) $row['games'];
			}
		}
		$out = array();
		foreach ( self::CLASSES as $class => $label ) {
			if ( ! isset( $totals[ $class ] ) ) {
				continue;
			}
			$out[ $class ] = array(
				'share' => $all > 0 ? round( 100 * $totals[ $class ]['games'] / $all, 1 ) : 0.0,
				'wr'    => $totals[ $class ]['wrn'] > 0 ? round( $totals[ $class ]['wins'] / $totals[ $class ]['wrn'], 1 ) : null,
				'games' => $totals[ $class ]['games'],
			);
		}
		return $out;
	}

	/**
	 * Numbers of one archetype in every rank bracket of a period.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @param string $period Public period value.
	 * @return array<string, array<string, mixed>>
	 */
	public static function by_rank( string $format, string $slug, string $period ): array {
		$out = array();
		foreach ( array_keys( self::RANKS ) as $rank ) {
			$row = self::slice( $format, $rank, $period )['rows'][ $slug ] ?? null;
			if ( is_array( $row ) ) {
				$out[ $rank ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Whether the archetype page has enough data to be indexed.
	 *
	 * @param array<string, mixed> $item Archetype.
	 */
	public static function indexable( array $item ): bool {
		return (int) $item['games'] >= self::INDEX_GAMES;
	}

	/**
	 * Extra cards belong to the list view only. Keep them out of deck counts and the mana curve.
	 *
	 * @param string $code Deck string.
	 * @return list<int>
	 */
	public static function sideboard_ids( string $code ): array {
		$ids = apply_filters( 'hs_decks_sideboard_ids', array(), $code );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * Use imported costs first. Only the archetype page needs the site fallback.
	 *
	 * @param int   $dbf Card id.
	 * @param mixed $cost Cost from the snapshot or mulligan stats.
	 * @param bool  $snapshot_only Avoid an additional dictionary read.
	 */
	private static function deck_cost( int $dbf, $cost, bool $snapshot_only ): ?int {
		if ( is_numeric( $cost ) ) {
			return (int) $cost;
		}
		return $snapshot_only ? null : HS_Archetypes_Names::mana( $dbf );
	}

	/**
	 * Cards of a deck in display order (cost, then name), with names from the card dictionary;
	 * null while any card is still unknown.
	 *
	 * @param array<string, mixed>             $deck  Deck.
	 * @param array<int, array<string, mixed>> $stats Mulligan rows of the archetype keyed by dbf, as a fallback.
	 * @param bool                             $snapshot_only Avoid the full site dictionaries on library pages.
	 * @return list<array{dbf: int, id: string, name: string, cost: int|null, rarity: string, n: int}>|null
	 */
	public static function deck_cards( array $deck, array $stats = array(), bool $snapshot_only = false ): ?array {
		$dictionary = self::cards();
		$cards      = array();
		foreach ( $deck['cards'] as list( $dbf, $copies ) ) {
			$known = $dictionary[ $dbf ] ?? null;
			if ( ! $snapshot_only && ( ! is_array( $known ) || ! HS_Archetypes_Names::russian( (string) $known[1] ) ) ) {
				$site  = HS_Archetypes_Names::site_card( (int) $dbf, is_array( $known ) ? (string) $known[0] : '' );
				$known = null !== $site ? array( $site[0], $site[1], is_array( $known ) ? $known[2] : null, is_array( $known ) && '' !== (string) $known[3] ? $known[3] : $site[3] ) : $known;
			}
			if ( ! is_array( $known ) ) {
				return null;
			}
			$cards[] = array(
				'dbf'    => (int) $dbf,
				'id'     => (string) $known[0],
				'name'   => (string) $known[1],
				'cost'   => self::deck_cost( (int) $dbf, $known[2] ?? $stats[ $dbf ]['cost'] ?? null, $snapshot_only ),
				'rarity' => (string) $known[3],
				'n'      => (int) $copies,
			);
		}
		usort(
			$cards,
			static function ( array $a, array $b ): int {
				$order = ( $a['cost'] ?? 99 ) <=> ( $b['cost'] ?? 99 );
				return 0 !== $order ? $order : strcmp( $a['name'], $b['name'] );
			}
		);
		return $cards;
	}

	/**
	 * Russian card name from the dictionary, else the provider's English name.
	 *
	 * @param array<string, mixed> $stat Mulligan row.
	 */
	public static function card_name( array $stat ): string {
		$known = self::cards()[ $stat['dbf'] ] ?? null;
		if ( is_array( $known ) && HS_Archetypes_Names::russian( (string) $known[1] ) ) {
			return (string) $known[1];
		}
		// Not imported yet: the site's own card dictionary has the Russian name.
		$site = HS_Archetypes_Names::site_card( (int) $stat['dbf'], (string) ( $stat['id'] ?? '' ) );
		if ( null !== $site ) {
			return $site[1];
		}
		return is_array( $known ) ? (string) $known[1] : (string) $stat['en'];
	}
}
