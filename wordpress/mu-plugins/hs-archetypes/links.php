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
				'terms' => array(),
				'names' => array(),
				'items' => array(),
			);
			foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
				$slug                  = (string) $slug;
				$set['items'][ $slug ] = array( (string) $item['name'], (string) $item['class'] );
				$term                  = (int) ( $item['term']['id'] ?? 0 );
				if ( $term > 0 ) {
					$set['terms'][ $term ] = $slug;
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
			ksort( $set['items'] );
			ksort( $set['names'] );
			foreach ( $set['names'] as $key => $slugs ) {
				$slugs = array_values( array_unique( $slugs ) );
				sort( $slugs );
				$set['names'][ $key ] = $slugs;
			}
			$lookup[ $format ] = $set;
		}
		if ( get_option( self::LOOKUP ) !== $lookup ) {
			update_option( self::LOOKUP, $lookup, false );
			self::$lookup = null;
			do_action( 'hs_archetypes_lookup_updated' );
		}
	}

	/**
	 * Archetype page of a feed deck: by its archetype term, else by its names within its class.
	 *
	 * @param mixed $page Answer of an earlier filter.
	 * @param mixed $deck {format, terms, names, class} of the deck.
	 * @return mixed {url, name, art} or the earlier answer.
	 */
	public static function deck_page( $page, $deck ) {
		if ( is_array( $page ) || ! is_array( $deck ) || HS_Archetypes_Page::disabled() ) {
			return $page;
		}
		$format = (string) ( $deck['format'] ?? '' );
		if ( null === self::$lookup ) {
			$stored       = get_option( self::LOOKUP, array() );
			self::$lookup = is_array( $stored ) ? $stored : array();
		}
		/**
		 * Lookup of the deck's format.
		 *
		 * @var array{terms: array<int, string>, names: array<string, list<string>>, items: array<string, array{0: string, 1: string}>}|null $set
		 */
		$set = self::$lookup[ $format ] ?? null;
		if ( ! is_array( $set ) ) {
			return $page;
		}
		$slug = self::match( $set, $deck );
		if ( '' === $slug || ! isset( $set['items'][ $slug ] ) ) {
			return $page;
		}
		$art = HS_Archetypes_Assets::art( $format, $slug );
		return array(
			'url'  => HS_Archetypes_Page::detail_url( $format, $slug ),
			'name' => $set['items'][ $slug ][0],
			'art'  => (string) ( $art['webp'][128] ?? '' ),
		);
	}

	/**
	 * Slug of the deck's archetype in one format's lookup, or ''.
	 *
	 * @param array{terms: array<int, string>, names: array<string, list<string>>, items: array<string, array{0: string, 1: string}>} $set  Lookup of a format.
	 * @param array<string, mixed>                                                                                                    $deck Deck.
	 */
	private static function match( array $set, array $deck ): string {
		foreach ( (array) ( $deck['terms'] ?? array() ) as $term ) {
			if ( isset( $set['terms'][ (int) $term ] ) ) {
				return $set['terms'][ (int) $term ];
			}
		}
		$class = (string) ( $deck['class'] ?? '' );
		$class = self::DECK_CLASSES[ $class ] ?? $class;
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
		$map = array();
		foreach ( array( 'wild', 'standard' ) as $format ) {
			foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
				$term = (int) ( $item['term']['id'] ?? 0 );
				if ( $term > 0 && ( ! isset( $map[ $term ] ) || 'standard' === $format ) ) {
					$map[ $term ] = array( $format, (string) $slug );
				}
			}
		}
		if ( get_option( self::OPTION ) !== $map ) {
			update_option( self::OPTION, $map, false );
		}
		self::save_lookup( $snapshot );
		self::index_builds( $snapshot );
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
						'path'   => $deck['url'] ?? HS_Archetypes_Page::detail_path( $format, (string) $slug ) . '#hs-arch-decks',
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
		$target = self::target( $term_id );
		if ( null === $target || ! in_array( $mode, array( '', 'standart', 'volnyj' ), true ) ) {
			return '';
		}
		$format = '' === $mode ? $target['format'] : ( 'volnyj' === $mode ? 'wild' : 'standard' );
		$lookup = get_option( self::LOOKUP, array() );
		$slug   = (string) ( $lookup[ $format ]['terms'][ $term_id ] ?? '' );
		return '' !== $slug && null !== HS_Archetypes_Data::item( $format, $slug ) ? HS_Archetypes_Page::detail_path( $format, $slug ) : '';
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
		return $items;
	}

	/**
	 * Links to the site's own pages: the deck archetype page (its English and Russian keys are stored on the
	 * term) and published decks with the same deck code.
	 *
	 * @param array<string, array<string, mixed>> $items Archetypes.
	 * @return array<string, array<string, mixed>>
	 */
	public static function link( array $items ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! taxonomy_exists( 'deck_archetype' ) ) {
			return $items;
		}
		return self::link_decks( self::link_terms( $items ) );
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

	/**
	 * Site deck pages with the same deck code.
	 *
	 * @param array<string, array<string, mixed>> $items Archetypes.
	 * @return array<string, array<string, mixed>>
	 */
	private static function link_decks( array $items ): array {
		global $wpdb;
		$codes = array();
		foreach ( $items as $slug => $item ) {
			foreach ( $item['decks'] as $index => $deck ) {
				$codes[ $deck['code'] ][] = array( $slug, $index );
			}
		}
		foreach ( array_chunk( array_keys( $codes ), 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- hourly cron lookup of published decks by code.
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value AS code, p.ID AS id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'hs_deck' AND p.post_status = 'publish' AND p.post_password = '' WHERE m.meta_key = '_deck_code' AND m.meta_value IN ($marks) AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} flags WHERE flags.post_id = p.ID AND flags.meta_key IN ('_hide_from_feed','_hs_deck_archived') AND flags.meta_value = '1')", $chunk ), ARRAY_A );
			foreach ( (array) $found as $row ) {
				$url = get_permalink( (int) $row['id'] );
				if ( ! is_string( $url ) || '' === $url ) {
					continue;
				}
				foreach ( $codes[ (string) $row['code'] ] ?? array() as list( $slug, $index ) ) {
					$items[ $slug ]['decks'][ $index ]['url'] = wp_make_link_relative( $url );
				}
			}
		}
		return $items;
	}
}
