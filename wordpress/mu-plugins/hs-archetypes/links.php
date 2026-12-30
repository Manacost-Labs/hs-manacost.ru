<?php
/**
 * Archetypes: links between the statistics and the site's own pages (deck archetype terms and decks), and the
 * Russian names of the site dictionary.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mapped archives share one landing page with the statistics. Unmatched terms stay on the deck feed.
 */
final class HS_Archetypes_Links {

	public const OPTION = 'hs_archetypes_terms';

	/** Per format: archetype pages by term id and by name key, with their names and classes, for deck cards. */
	public const LOOKUP = 'hs_archetypes_lookup';

	/** Deck classes of the decks plugin that differ from the class keys here. */
	private const DECK_CLASSES = array(
		'dh' => 'demonhunter',
		'dk' => 'deathknight',
	);

	/**
	 * Lookup read once per request.
	 *
	 * @var array<string, array{terms: array<int, string>, names: array<string, list<string>>, items: array<string, array{0: string, 1: string}>}>|null
	 */
	private static ?array $lookup = null;

	/** Hook registration. */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'redis_object_cache_flush', array( self::class, 'warm_builds' ), 10, 0 );
		}
		add_action( 'template_redirect', array( self::class, 'redirect_archive' ), 2 );
		add_filter( 'hs_decks_archetype_page', array( self::class, 'deck_page' ), 10, 2 );
	}

	/**
	 * Store the deck card lookup; a change tells the decks plugin to rebuild its cached feed.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 */
	private static function save_lookup( array $snapshot ): void {
		$normalize = static fn( string $name ): string => trim( (string) apply_filters( 'hs_archetypes_term_key', '', $name ) );
		$lookup    = array();
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			$set = array(
				'terms'     => array(),
				'names'     => array(),
				'items'     => array(),
				'redirects' => array(),
			);
			foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
				$slug                  = (string) $slug;
				$set['items'][ $slug ] = array( (string) $item['name'], (string) $item['class'] );
				$term                  = (int) ( $item['term']['id'] ?? 0 );
				if ( $term > 0 ) {
					// When two names share a term, retain the archive regardless of API ordering.
					if ( isset( $set['terms'][ $term ] ) ) {
						$set['terms'][ $term ] = '';
						unset( $set['redirects'][ $term ] );
					} else {
						$set['terms'][ $term ] = $slug;
					}
					if ( '' !== $set['terms'][ $term ] && HS_Archetypes_Data::indexable( $item ) ) {
						$set['redirects'][ $term ] = (string) ( $item['term']['url'] ?? '' );
					}
				}
				foreach ( array_unique( array( $normalize( (string) $item['en'] ), $normalize( (string) $item['name'] ) ) ) as $key ) {
					if ( '' !== $key ) {
						$set['names'][ $key ][] = $slug;
					}
				}
			}
			// Stored in a fixed order: the same archetypes in another API order are no change, so the feed
			// cache is only rebuilt when a link really changes.
			ksort( $set['terms'] );
			ksort( $set['redirects'] );
			ksort( $set['items'] );
			ksort( $set['names'] );
			foreach ( $set['names'] as $key => $slugs ) {
				$slugs = array_values( array_unique( $slugs ) );
				sort( $slugs );
				$set['names'][ $key ] = $slugs;
			}
			$lookup[ $format ] = $set;
		}
		self::save_default_terms( $lookup );
		$previous = get_option( self::LOOKUP );
		if ( $previous !== $lookup ) {
			update_option( self::LOOKUP, $lookup, false );
			self::$lookup = null;
			self::invalidate_archives( is_array( $previous ) ? $previous : array() );
			do_action( 'hs_archetypes_lookup_updated' );
		}
	}

	/**
	 * Prefer Standard for bare archive links. Never let a shared Standard term
	 * fall through to a different format just because its mapping is ambiguous.
	 *
	 * @param array<string, mixed> $lookup Verified term mappings by format.
	 */
	private static function save_default_terms( array $lookup ): void {
		$map = array();
		foreach ( array( 'wild', 'standard' ) as $format ) {
			foreach ( $lookup[ $format ]['terms'] as $term => $slug ) {
				if ( '' === $slug ) {
					unset( $map[ $term ] );
				} else {
					$map[ $term ] = array( $format, $slug );
				}
			}
		}
		if ( get_option( self::OPTION ) !== $map ) {
			update_option( self::OPTION, $map, false );
		}
	}

	/**
	 * The legacy sitemap excludes redirected archives. Its short cache and stored archive
	 * pages must follow a route change on the same import.
	 *
	 * @param array<mixed> $previous Previous lookup or empty when the section is toggled.
	 */
	public static function invalidate_archives( array $previous = array() ): void {
		$current = get_option( self::LOOKUP, array() );
		$paths   = array( '/sitemap-deck-archetypes.xml' );
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			$old = $previous[ $format ]['redirects'] ?? array();
			$new = $current[ $format ]['redirects'] ?? array();
			foreach ( array_merge( array_diff_assoc( $old, $new ), array_diff_assoc( $new, $old ) ) as $path ) {
				if ( is_string( $path ) && preg_match( '~^/deck-archetype/[a-zA-Z0-9_%\p{L}-]+/$~uD', $path ) ) {
					$paths[] = $path;
				}
			}
		}
		delete_transient( 'hs_seo_archetype_sitemap_urls_v2' );
		HS_Archetypes_Page::purge( array_values( array_unique( $paths ) ) );
	}

	/**
	 * A saved title may already identify a different archetype after a manual reassignment.
	 *
	 * @param string $source English key recorded by a previous import.
	 * @param string $title  Current stored title.
	 */
	public static function conflicting_title( string $source, string $title ): bool {
		$key = trim( (string) apply_filters( 'hs_archetypes_term_key', '', $title ) );
		if ( '' === $key ) {
			return false;
		}
		$slug = HS_Archetypes_Values::slug( $source );
		foreach ( self::lookup() as $set ) {
			$matches = $set['names'][ $key ] ?? array();
			if ( isset( $set['items'][ $slug ] ) && $matches && ! in_array( $slug, $matches, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve compact deck names without loading the complete statistics.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function lookup(): array {
		if ( null === self::$lookup ) {
			$stored       = get_option( self::LOOKUP, array() );
			self::$lookup = is_array( $stored ) ? $stored : array();
		}
		return self::$lookup;
	}

	/**
	 * Archetype page of a feed deck: by the archetype of its code, else by its term, else by its names within its class.
	 *
	 * @param mixed $page Answer of an earlier filter.
	 * @param mixed $deck {format, terms, names, class, identity} of the deck.
	 * @return mixed {url, name, art} or the earlier answer.
	 */
	public static function deck_page( $page, $deck ) {
		if ( is_array( $page ) || ! is_array( $deck ) || HS_Archetypes_Page::disabled() ) {
			return $page;
		}
		$format = (string) ( $deck['format'] ?? '' );
		/**
		 * Lookup of the deck's format.
		 *
		 * @var array{terms: array<int, string>, names: array<string, list<string>>, items: array<string, array{0: string, 1: string}>}|null $set
		 */
		$set = self::lookup()[ $format ] ?? null;
		if ( ! is_array( $set ) ) {
			return $page;
		}
		$slug = self::match_code( $set, $deck );
		$slug = '' !== $slug ? $slug : self::match( $set, $deck );
		if ( '' === $slug || ! isset( $set['items'][ $slug ] ) ) {
			return $page;
		}
		$art = HS_Archetypes_Assets::art( $format, $slug );
		return array(
			'url'  => HS_Archetypes_Page::detail_url( $format, $slug ),
			'name' => HS_Archetypes_Data::display_name( $slug, $set['items'][ $slug ][0] ),
			'art'  => (string) ( $art['webp'][128] ?? '' ),
		);
	}

	/**
	 * Slug of the archetype hs-morph read from the deck code, within the class of the deck, or ''.
	 *
	 * @param array{terms: array<int, string>, names: array<string, list<string>>, items: array<string, array{0: string, 1: string}>} $set  Lookup of a format.
	 * @param array<string, mixed>                                                                                                    $deck Deck.
	 */
	private static function match_code( array $set, array $deck ): string {
		$class = (string) ( $deck['class'] ?? '' );
		$class = self::DECK_CLASSES[ $class ] ?? $class;
		$slug  = (string) apply_filters( 'hs_morph_catalogue_slug', '', (string) ( $deck['identity'] ?? '' ), (string) ( $deck['format'] ?? '' ), array_keys( $set['items'] ) );
		$own   = $set['items'][ $slug ][1] ?? null;
		return null !== $own && ( '' === $class || '' === $own || $own === $class ) ? $slug : '';
	}

	/**
	 * Slug of the deck's archetype in one format's lookup, or ''.
	 *
	 * @param array{terms: array<int, string>, names: array<string, list<string>>, items: array<string, array{0: string, 1: string}>} $set  Lookup of a format.
	 * @param array<string, mixed>                                                                                                    $deck Deck.
	 */
	private static function match( array $set, array $deck ): string {
		$class = (string) ( $deck['class'] ?? '' );
		$class = self::DECK_CLASSES[ $class ] ?? $class;
		foreach ( (array) ( $deck['terms'] ?? array() ) as $term ) {
			$slug = $set['terms'][ (int) $term ] ?? '';
			$own  = $set['items'][ $slug ][1] ?? '';
			if ( '' !== $slug && ( '' === $class || '' === $own || $own === $class ) ) {
				return $slug;
			}
		}
		foreach ( (array) ( $deck['names'] ?? array() ) as $name ) {
			$key = trim( (string) apply_filters( 'hs_archetypes_term_key', '', (string) $name ) );
			foreach ( '' !== $key ? ( $set['names'][ $key ] ?? array() ) : array() as $slug ) {
				$own = $set['items'][ $slug ][1] ?? '';
				if ( '' === $class || '' === $own || $own === $class ) {
					return $slug;
				}
			}
		}
		return '';
	}

	/**
	 * Store term id => array( format, slug ) for every linked archetype, Standard first.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 */
	public static function save( array $snapshot ): void {
		self::save_lookup( $snapshot );
		self::index_builds( $snapshot );
	}

	/** Refill the card index after the deploy's CLI flush, before page caches warm. */
	public static function warm_builds(): void {
		if ( ! HS_Archetypes_Page::disabled() ) {
			self::index_builds( HS_Archetypes_Data::snapshot() );
		}
	}

	/**
	 * Index the most played build containing each card per archetype while the importer
	 * already holds the decks. A detail page reads just one small partition.
	 *
	 * @param array<string, mixed> $snapshot Imported archetypes.
	 */
	private static function index_builds( array $snapshot ): void {
		$parts = array_fill( 0, 32, array() );
		foreach ( array( 'standard', 'wild' ) as $format ) {
			foreach ( $snapshot['formats'][ $format ]['items'] ?? array() as $slug => $item ) {
				$key = $format . '/' . $slug;
				foreach ( $item['decks'] ?? array() as $deck ) {
					$row = array(
						'name'   => $item['name'],
						'format' => $format,
						'class'  => $deck['class'] ?? $item['class'],
						'slug'   => $slug,
						'code'   => $deck['code'],
						'games'  => $deck['games'],
						'wr'     => $deck['wr'],
					);
					foreach ( $deck['cards'] as list( $dbf ) ) {
						$parts[ $dbf % 32 ][ $dbf ][ $key ] ??= $row;
					}
				}
			}
		}
		foreach ( $parts as $part => $cards ) {
			foreach ( $cards as $dbf => $builds ) {
				usort( $builds, static fn( array $a, array $b ): int => $b['games'] <=> $a['games'] );
				$cards[ $dbf ] = array_slice( $builds, 0, 4 );
			}
			set_transient( 'hs_arch_card_builds_' . $part, $cards, 2 * DAY_IN_SECONDS );
		}
	}

	/**
	 * Most played archetype builds for a card.
	 *
	 * @param int $dbf Constructed card DBF.
	 * @return list<array<string, mixed>>
	 */
	public static function for_card( int $dbf ): array {
		if ( HS_Archetypes_Page::disabled() ) {
			return array();
		}
		$part = get_transient( 'hs_arch_card_builds_' . ( $dbf % 32 ) );
		return $part[ $dbf ] ?? array();
	}

	/**
	 * Archetype page of a deck archetype term.
	 *
	 * @param int $term_id Term id.
	 * @return array{url: string, format: string}|null
	 */
	public static function target( int $term_id ): ?array {
		if ( HS_Archetypes_Page::disabled() ) {
			return null;
		}
		$map  = get_option( self::OPTION, array() );
		$link = is_array( $map ) ? ( $map[ $term_id ] ?? null ) : null;
		if ( ! is_array( $link ) || ! isset( HS_Archetypes_Data::FORMATS[ $link[0] ?? '' ] ) || ! HS_Archetypes_Data::valid_slug( (string) ( $link[1] ?? '' ) ) ) {
			return null;
		}
		return array(
			'url'    => HS_Archetypes_Page::detail_url( $link[0], $link[1] ),
			'format' => $link[0],
		);
	}

	/**
	 * Only redirect to a live page for the requested format.
	 *
	 * @param int    $term_id Term id.
	 * @param string $mode    Deck feed format.
	 */
	public static function archive_path( int $term_id, string $mode ): string {
		if ( HS_Archetypes_Page::disabled() || ! in_array( $mode, array( '', 'standart', 'volnyj' ), true ) ) {
			return '';
		}
		$format = '' === $mode ? ( self::target( $term_id )['format'] ?? '' ) : ( 'volnyj' === $mode ? 'wild' : 'standard' );
		$lookup = get_option( self::LOOKUP, array() );
		// Old snapshots lack the uniqueness check. Wait for the next local lookup rebuild.
		if ( ! isset( $lookup[ $format ]['redirects'][ $term_id ] ) ) {
			return '';
		}
		$slug = (string) ( $lookup[ $format ]['terms'][ $term_id ] ?? '' );
		$item = '' !== $slug ? HS_Archetypes_Data::item( $format, $slug ) : null;
		return null !== $item && HS_Archetypes_Data::indexable( $item ) ? HS_Archetypes_Page::detail_path( $format, $slug ) : '';
	}

	/** Preserve feeds, unsupported modes and terms outside the catalogue. */
	public static function redirect_archive(): void {
		if ( ! is_tax( 'deck_archetype' ) || is_feed() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		$mode = $_GET['hs_mode'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read-only, strict allowlist in archive_path.
		$path = is_string( $mode ) ? self::archive_path( get_queried_object_id(), $mode ) : '';
		if ( '' !== $path && wp_safe_redirect( $path, 301, 'Manacost' ) ) {
			exit;
		}
	}

	/**
	 * Russian archetype names from the site's archetype dictionary (the decks plugin keeps it fresh).
	 *
	 * @param array<string, array<string, mixed>> $items Archetypes.
	 * @return array<string, array<string, mixed>>
	 */
	public static function translate( array $items ): array {
		foreach ( $items as $slug => $item ) {
			// Filled by decks-adapter.php from the site dictionary of the decks plugin.
			$russian = trim( (string) apply_filters( 'hs_archetypes_russian_name', '', (string) $item['en'] ) );
			if ( '' !== $russian && mb_strlen( $russian ) <= 80 ) {
				$items[ $slug ]['name'] = wp_strip_all_tags( $russian );
			}
		}
		return HS_Archetypes_Data::distinct_names( $items );
	}

	/**
	 * Links to the site's own pages: the deck archetype page (its English and Russian keys are stored on the
	 * term).
	 *
	 * @param array<string, array<string, mixed>> $items Archetypes.
	 * @return array<string, array<string, mixed>>
	 */
	public static function link( array $items ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! taxonomy_exists( 'deck_archetype' ) ) {
			return $items;
		}
		return self::link_terms( $items );
	}

	/**
	 * The deck archetype term of each archetype, the one with most decks when several keys match.
	 *
	 * @param array<string, array<string, mixed>> $items Archetypes.
	 * @return array<string, array<string, mixed>>
	 */
	private static function link_terms( array $items ): array {
		global $wpdb;
		// The decks plugin's term key, via decks-adapter.php.
		$normalize = static fn( string $name ): string => trim( (string) apply_filters( 'hs_archetypes_term_key', '', $name ) );
		$keys      = array();
		foreach ( $items as $slug => $item ) {
			foreach ( array_unique( array( $normalize( (string) $item['en'] ), $normalize( (string) $item['name'] ) ) ) as $key ) {
				if ( '' !== $key ) {
					$keys[ $key ][] = $slug;
				}
			}
		}
		foreach ( array_chunk( array_keys( $keys ), 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- hourly cron lookup of term keys; placeholders built from the chunk size.
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value AS k, tt.term_id AS id, tt.count AS n FROM {$wpdb->termmeta} m INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = m.term_id AND tt.taxonomy = 'deck_archetype' WHERE m.meta_key = '_hs_archetype_key' AND tt.count > 0 AND m.meta_value IN ($marks)", $chunk ), ARRAY_A );
			foreach ( (array) $found as $row ) {
				$term = get_term( (int) $row['id'], 'deck_archetype' );
				if ( ! $term instanceof WP_Term ) {
					continue;
				}
				$url = get_term_link( $term );
				if ( ! is_string( $url ) || '' === $url ) {
					continue;
				}
				foreach ( $keys[ (string) $row['k'] ] ?? array() as $slug ) {
					if ( ! isset( $items[ $slug ]['term'] ) || $items[ $slug ]['term']['n'] < (int) $row['n'] ) {
						$items[ $slug ]['term'] = array(
							'id'   => (int) $term->term_id,
							'url'  => wp_make_link_relative( $url ),
							'name' => wp_strip_all_tags( $term->name ),
							'n'    => (int) $row['n'],
						);
					}
				}
			}
		}
		return $items;
	}
}
