<?php
/**
 * Archetypes: signature card art.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Run by the hourly job; pages only read what it stored. Art is downloaded once per card from the
 * HearthstoneJSON CDN into uploads and served from the site with a version, never through the image proxy.
 */
final class HS_Archetypes_Assets {

	public const ART_OPTION = 'hs_archetypes_art';


	public const ART_SOURCE = 'https://art.hearthstonejson.com/v1/512x/';
	public const ART_DIR    = 'hs-archetypes/art';

	/** Square widths of the stored art: row thumbnails, tier list tiles on dense screens and the masthead. */
	public const WIDTHS = array( 128, self::TILE, 512 );
	private const TILE  = 256;

	private const ART_BATCH = 12;

	/** Files stored before the tile width get it from their own 512 px copy, this many a run. */
	private const TILE_BATCH = 40;

	private const MISS_TTL = DAY_IN_SECONDS;
	private const QUALITY  = 78;
	private const MAX_ART  = 1048576;
	private const MAX_SIDE = 1024;

	/** Files of art no archetype uses any more stay this long: cached feed and page HTML may still show them. */
	private const KEEP_UNUSED = DAY_IN_SECONDS;

	/**
	 * Stored art index, read once per request.
	 *
	 * @var array{sig: array<string, string>, files: array<string, array{at: int, avif: bool, tile?: bool, tried?: int, gone?: int}>, miss: array<string, int>}|null
	 */
	private static $art = null;

	/** Never a signature: the Coin. */
	private const NOT_SIGNATURE = array( 'GAME_005' );

	// --- Pages ----------------------------------------------------------------------

	/**
	 * Art of an archetype: srcset parts by width, or null without stored art.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @return array{id: string, webp: array<int, string>, avif: array<int, string>}|null
	 */
	public static function art( string $format, string $slug ): ?array {
		$index = self::art_index();
		$id    = (string) ( $index['sig'][ $format . ':' . $slug ] ?? '' );
		$file  = '' !== $id ? ( $index['files'][ $id ] ?? null ) : null;
		$base  = self::base_url();
		if ( ! is_array( $file ) || null === $base ) {
			return null;
		}
		$urls = array(
			'id'   => $id,
			'webp' => array(),
			'avif' => array(),
		);
		foreach ( self::WIDTHS as $width ) {
			if ( self::TILE === $width && empty( $file['tile'] ) ) {
				continue;
			}
			$urls['webp'][ $width ] = $base . '/' . $id . '-' . $width . '.webp?ver=' . (int) $file['at'];
			if ( ! empty( $file['avif'] ) ) {
				$urls['avif'][ $width ] = $base . '/' . $id . '-' . $width . '.avif?ver=' . (int) $file['at'];
			}
		}
		return $urls;
	}

	// --- Hourly job ---------------------------------------------------------------------

	/**
	 * Matchups, signature cards and a batch of art within the time given. Runs after the core import was
	 * saved: a failure here never costs that import.
	 *
	 * @param array<string, mixed> $snapshot Saved snapshot.
	 * @param int                  $deadline Unix time to stop downloading at.
	 * @return array{paths: list<string>, left: bool, downloaded: int}
	 */
	public static function sync( array $snapshot, int $deadline ): array {
		$paths = array();
		foreach ( array_keys( HS_Archetypes_Matchups::DATASETS ) as $format ) {
			$paths = array_merge( $paths, HS_Archetypes_Matchups::import( $format, $snapshot ) );
		}
		$index   = self::art_index();
		$sig     = self::signatures( $snapshot );
		$touched = array_keys( array_diff_assoc( $sig, $index['sig'] ) + array_diff_key( $index['sig'], $sig ) );
		$index   = self::forget_unused( $index, $sig );
		$wanted  = array_values( array_diff( array_unique( array_values( $sig ) ), array_keys( $index['files'] ) ) );
		$stored  = 0;
		foreach ( array_slice( array_filter( $wanted, static fn( string $id ): bool => time() - (int) ( $index['miss'][ $id ] ?? 0 ) >= self::MISS_TTL ), 0, self::ART_BATCH ) as $id ) {
			if ( time() >= $deadline ) {
				break;
			}
			// Recorded as a miss before decoding: a card whose decoding kills the run is not retried for a day.
			$index['miss'][ $id ] = time();
			update_option( self::ART_OPTION, $index, false );
			$file = self::download( $id );
			if ( null === $file ) {
				continue;
			}
			$index['files'][ $id ] = $file;
			unset( $index['miss'][ $id ] );
			$touched = array_merge( $touched, array_keys( $sig, $id, true ) );
			++$stored;
		}
		$index['sig'] = $sig;
		$tiled        = array_filter( array_column( $index['files'], 'tile' ) );
		$index        = self::add_tiles( $index, $deadline );
		$tiles_left   = null !== self::dir() && array() !== self::without_tile( $index['files'] );
		$tiles_done   = ! $tiles_left && count( array_filter( array_column( $index['files'], 'tile' ) ) ) > count( $tiled );
		$left         = $tiles_left || array() !== array_diff( $wanted, array_keys( $index['files'] ), array_keys( array_filter( $index['miss'], static fn( int $at ): bool => time() - $at < self::MISS_TTL ) ) );
		if ( get_option( self::ART_OPTION ) !== $index ) {
			update_option( self::ART_OPTION, $index, false );
		}
		self::$art = null;
		if ( $tiles_done ) {
			// The lists printed so far know the small width only. Once for the whole batch, not on every run.
			$paths = array_merge( $paths, array_map( array( HS_Archetypes_Page::class, 'list_path' ), array_keys( HS_Archetypes_Data::FORMATS ) ) );
		}
		if ( array() !== $touched || $tiles_done ) {
			// Feed deck cards show the archetype art in their «Об архетипе» box: their cached HTML is rebuilt.
			do_action( 'hs_archetypes_lookup_updated' );
		}
		return array(
			'paths'      => array_values( array_unique( array_merge( $paths, self::art_paths( $touched ) ) ) ),
			'downloaded' => $stored,
			'left'       => $left,
		);
	}

	/**
	 * Pages showing changed art: each archetype page and the list of its format (row thumbnails).
	 *
	 * @param array<int, string> $keys «format:slug» keys.
	 * @return list<string>
	 */
	private static function art_paths( array $keys ): array {
		$paths = array();
		foreach ( array_unique( $keys ) as $key ) {
			list( $format, $slug ) = array_pad( explode( ':', (string) $key, 2 ), 2, '' );
			$paths[]               = HS_Archetypes_Page::list_path( $format );
			$paths[]               = HS_Archetypes_Page::detail_path( $format, $slug );
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * Drop misses of cards no archetype uses any more, and their files a day after they went out of use:
	 * cached feed cards and pages (up to 12 hours) may still point at them. A card used again keeps its file.
	 *
	 * @param array{sig: array<string, string>, files: array<string, array{at: int, avif: bool, tile?: bool, tried?: int, gone?: int}>, miss: array<string, int>} $index Art index.
	 * @param array<string, string>                                                                                                                               $sig   Current signatures.
	 * @return array{sig: array<string, string>, files: array<string, array{at: int, avif: bool, tile?: bool, tried?: int, gone?: int}>, miss: array<string, int>}
	 */
	private static function forget_unused( array $index, array $sig ): array {
		$used = array_flip( array_values( $sig ) );
		$dir  = self::dir();
		foreach ( $index['files'] as $id => $file ) {
			if ( isset( $used[ $id ] ) ) {
				unset( $index['files'][ $id ]['gone'] );
				continue;
			}
			if ( ! isset( $file['gone'] ) ) {
				$index['files'][ $id ]['gone'] = time();
				continue;
			}
			if ( time() - $file['gone'] < self::KEEP_UNUSED ) {
				continue;
			}
			unset( $index['files'][ $id ] );
			foreach ( null !== $dir ? self::WIDTHS : array() as $width ) {
				foreach ( array( 'webp', 'avif' ) as $type ) {
					$file = $dir . '/' . $id . '-' . $width . '.' . $type;
					if ( is_file( $file ) ) {
						wp_delete_file( $file );
					}
				}
			}
		}
		$index['miss'] = array_intersect_key( $index['miss'], $used );
		return $index;
	}

	/**
	 * Allocate once across both formats. A shared card should lose to a card specific to one build family.
	 * An archetype left without a card repeats the art of its other format, of the deck it varies or of the card
	 * it is called after.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return array<string, string> «format:slug» => card id.
	 */
	public static function signatures( array $snapshot ): array {
		$cards  = HS_Archetypes_Data::cards();
		$ranked = array();
		$usage  = array();
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
				$key            = $format . ':' . $slug;
				$ranked[ $key ] = self::candidates( $key, $item, $cards );
				foreach ( array_keys( $ranked[ $key ] ) as $art ) {
					$usage[ $art ] = ( $usage[ $art ] ?? 0 ) + 1;
				}
			}
		}

		ksort( $ranked );
		$choices  = array();
		$priority = array();
		foreach ( $ranked as $key => $list ) {
			ksort( $list );
			$scores = array();
			foreach ( $list as $art => $candidate ) {
				$scores[ $art ] = $candidate['score'] + 100 / $usage[ $art ];
			}
			arsort( $scores );
			if ( $scores ) {
				$priority[ $key ] = reset( $scores );
			}
			foreach ( array_keys( $scores ) as $art ) {
				$choices[ $key ][ $art ] = $list[ $art ]['id'];
			}
		}

		arsort( $priority );
		$owners = array();
		foreach ( array_keys( $priority ) as $key ) {
			$seen = array();
			self::assign( $key, $choices, $owners, $seen );
		}
		$sig = array();
		foreach ( $owners as $art => $key ) {
			$sig[ $key ] = $choices[ $key ][ $art ];
		}
		$sig += self::borrowed( array_diff_key( $ranked, $sig ), $sig, $snapshot, $cards );
		ksort( $sig );
		return $sig;
	}

	/**
	 * Art of archetypes the assignment left without a card of their own.
	 *
	 * @param array<string, mixed>         $left     Their «format:slug» keys.
	 * @param array<string, string>        $sig      Assigned cards.
	 * @param array<string, mixed>         $snapshot Snapshot.
	 * @param array<int, array<int,mixed>> $cards    Card dictionary.
	 * @return array<string, string> «format:slug» => card id.
	 */
	private static function borrowed( array $left, array $sig, array $snapshot, array $cards ): array {
		$found = array();
		foreach ( array_keys( $left ) as $key ) {
			list( $format, $slug ) = explode( ':', $key, 2 );
			$other                 = 'wild' === $format ? 'standard:' : 'wild:';
			$base                  = (string) preg_replace( '/^(?:(?:std|xl|hl|lc)-)+/', '', $slug );
			$found[ $key ]         = $sig[ $other . $slug ] ?? $sig[ $format . ':' . $base ] ?? $sig[ $other . $base ]
				?? self::named_card( (string) ( $snapshot['formats'][ $format ]['items'][ $slug ]['name'] ?? '' ), $cards );
		}
		return array_filter( $found );
	}

	/**
	 * Legendary card an archetype is called after: the clue left when no card of its own is free.
	 *
	 * @param string                       $title Localized archetype name.
	 * @param array<int, array<int,mixed>> $cards Card dictionary.
	 */
	private static function named_card( string $title, array $cards ): string {
		$found = array();
		foreach ( $cards as $card ) {
			$name = explode( ',', (string) $card[1] )[0];
			// Whole words: «И'Шарадж Охотник» is not about the card «Радж».
			if ( 'legendary' === ( $card[3] ?? '' ) && mb_strlen( $name ) >= 4 && 1 === preg_match( "~(?<![\\p{L}'’])" . preg_quote( $name, '~' ) . '(?!\p{L})~iu', $title ) ) {
				$found[] = (string) $card[0];
			}
		}
		sort( $found );
		return $found[0] ?? '';
	}

	/**
	 * Try free art first. Only move an existing owner when it too can get another portrait.
	 *
	 * @param string                               $key     Archetype.
	 * @param array<string, array<string, string>> $choices Ranked art to card ids.
	 * @param array<string, string>                $owners  Art to archetype.
	 * @param array<string, bool>                  $seen    Visited archetypes in this search.
	 */
	private static function assign( string $key, array $choices, array &$owners, array &$seen ): bool {
		if ( isset( $seen[ $key ] ) ) {
			return false;
		}
		$seen[ $key ] = true;
		$available    = array_diff_key( $choices[ $key ], $owners );
		if ( $available ) {
			$owners[ array_key_first( $available ) ] = $key;
			return true;
		}
		foreach ( array_keys( $choices[ $key ] ) as $art ) {
			if ( self::assign( $owners[ $art ], $choices, $owners, $seen ) ) {
				$owners[ $art ] = $key;
				return true;
			}
		}
		return false;
	}

	/**
	 * Prefer defining cards, then build coverage, distinctiveness and legendary cards.
	 * Mulligan data supplies alternatives while the dictionary fills.
	 *
	 * @param string                       $key   Archetype.
	 * @param array<string, mixed>         $item  Catalog row.
	 * @param array<int, array<int,mixed>> $cards Card dictionary.
	 * @return array<string, array{id: string, score: float}>
	 */
	private static function candidates( string $key, array $item, array $cards ): array {
		list( $format, $slug ) = explode( ':', $key, 2 );
		$analysis              = HS_Archetypes_Data::detail( $format, $slug )['analysis'];
		$list                  = array();
		foreach ( $analysis['cards'] ?? array() as $row ) {
			$id = (string) $row['id'];
			if ( '' !== $id && ! in_array( $id, self::NOT_SIGNATURE, true ) ) {
				$list[ self::art_key( $id ) ] = array(
					'id'    => $id,
					'score' => log( 1 + (int) $row['mn'] ),
				);
			}
		}
		$decks = self::builds( $format, $item );
		$count = array();
		foreach ( $decks as $deck ) {
			foreach ( $deck['cards'] ?? array() as $entry ) {
				$dbf           = (int) $entry[0];
				$count[ $dbf ] = ( $count[ $dbf ] ?? 0 ) + 1;
			}
		}
		foreach ( $count as $dbf => $hits ) {
			$known = $cards[ $dbf ] ?? null;
			if ( ! $known || in_array( $known[0], self::NOT_SIGNATURE, true ) ) {
				continue;
			}
			$id                           = (string) $known[0];
			$list[ self::art_key( $id ) ] = array(
				'id'    => $id,
				'score' => 150 + 200 * $hits / count( $decks ) + ( 'legendary' === $known[3] ? 50 : 0 )
					+ self::affinity( $key, (string) ( $item['name'] ?? '' ), $known ),
			);
		}
		return $list;
	}

	/**
	 * Builds of an archetype: the ones of the catalogue, or those of our own deck feed when it has none.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Catalog row.
	 * @return array<int, array<string, mixed>>
	 */
	private static function builds( string $format, array $item ): array {
		$name = (string) ( $item['en'] ?? '' );
		if ( ! empty( $item['decks'] ) || '' === $name ) {
			return $item['decks'] ?? array();
		}
		/**
		 * Card lists of published decks the detector recognised as this archetype.
		 *
		 * @param array  $lists  Lists of [dbf id, copies] pairs.
		 * @param string $format Public format value.
		 * @param string $name   English archetype name.
		 */
		$lists  = apply_filters( 'hs_morph_archetype_cards', array(), $format, $name );
		$builds = array();
		foreach ( (array) $lists as $list ) {
			$cards = array_values( array_filter( (array) $list, static fn( $entry ): bool => is_array( $entry ) && isset( $entry[0] ) ) );
			if ( array() !== $cards ) {
				$builds[] = array( 'cards' => $cards );
			}
		}
		return $builds;
	}

	/**
	 * Group reprints sharing the original illustration.
	 *
	 * @param string $id Card id.
	 */
	private static function art_key( string $id ): string {
		return (string) preg_replace( '/^(?:CORE_|VAN_)+/', '', strtoupper( $id ) );
	}

	/**
	 * Related builds share finishers. Prefer their distinguishing pieces only while actually played.
	 *
	 * @param string           $key   Archetype.
	 * @param string           $title Localized archetype name.
	 * @param array<int,mixed> $card  Dictionary entry.
	 */
	private static function affinity( string $key, string $title, array $card ): int {
		$preferred = array(
			'standard:c-thun-dh'      => 'BE_013',
			'standard:void-c-thun-dh' => 'BE_014',
			'standard:n-zoth-dh'      => 'BE_017',
			'standard:void-soul-dh'   => 'JAIL_732',
			'standard:void-dh'        => 'JAIL_719',
			'standard:quest-dk'       => 'TLC_433',
			'standard:quest-dh'       => 'TLC_631',
			'standard:quest-priest'   => 'TLC_817',
			'standard:quest-mage'     => 'TLC_460',
			'standard:harold-shaman'  => 'CATA_153',
		);
		if ( ( $preferred[ $key ] ?? '' ) === $card[0] ) {
			return 500;
		}
		$name = mb_strtolower( explode( ',', (string) $card[1] )[0] );
		return mb_strlen( $name ) >= 4 && str_contains( mb_strtolower( $title ), $name ) ? 250 : 0;
	}

	// --- Art files --------------------------------------------------------------------

	/**
	 * Ids of files in use that still lack the tile width. A failed attempt counts again after a day.
	 *
	 * @param array<string, array{at: int, avif: bool, tile?: bool, tried?: int, gone?: int}> $files Stored files.
	 * @return list<string>
	 */
	private static function without_tile( array $files ): array {
		return array_map( 'strval', array_keys( array_filter( $files, static fn( array $file ): bool => empty( $file['tile'] ) && ! isset( $file['gone'] ) && time() - ( $file['tried'] ?? 0 ) >= self::MISS_TTL ) ) );
	}

	/**
	 * Give older files the tile width from their own large copy, without downloading them again.
	 *
	 * @param array{sig: array<string, string>, files: array<string, array{at: int, avif: bool, tile?: bool, tried?: int, gone?: int}>, miss: array<string, int>} $index    Art index.
	 * @param int                                                                                                                                                 $deadline Unix time to stop at.
	 * @return array{sig: array<string, string>, files: array<string, array{at: int, avif: bool, tile?: bool, tried?: int, gone?: int}>, miss: array<string, int>}
	 */
	private static function add_tiles( array $index, int $deadline ): array {
		$dir   = self::dir();
		$batch = null === $dir || time() >= $deadline ? array() : array_slice( self::without_tile( $index['files'] ), 0, self::TILE_BATCH );
		if ( array() === $batch ) {
			return $index;
		}
		// The batch is recorded before the first file is decoded: one that kills the run does not stop every later run.
		$files = $index['files'];
		foreach ( $batch as $id ) {
			$index['files'][ $id ]['tried'] = time();
		}
		update_option( self::ART_OPTION, $index, false );
		foreach ( $batch as $id ) {
			if ( time() >= $deadline ) {
				$index['files'][ $id ] = $files[ $id ];
				continue;
			}
			if ( self::make_tile( $dir . '/' . $id, $files[ $id ]['avif'] ) ) {
				$index['files'][ $id ]['tile'] = true;
				unset( $index['files'][ $id ]['tried'] );
			}
		}
		return $index;
	}

	/**
	 * The tile width of one stored file in the formats it has.
	 *
	 * @param string $base File without its width.
	 * @param bool   $avif Whether the file has AVIF copies.
	 */
	private static function make_tile( string $base, bool $avif ): bool {
		foreach ( $avif ? array( 'webp', 'avif' ) : array( 'webp' ) as $type ) {
			$editor = wp_get_image_editor( $base . '-512.webp' );
			if ( is_wp_error( $editor ) ) {
				return false;
			}
			$editor->set_quality( self::QUALITY );
			if ( is_wp_error( $editor->resize( self::TILE, self::TILE, true ) ) || is_wp_error( $editor->save( $base . '-' . self::TILE . '.' . $type, 'image/' . $type ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Download one card art and store it at every width as webp, plus avif when the editor writes it.
	 *
	 * @param string $id Card id.
	 * @return array{at: int, tile: bool, avif: bool}|null
	 */
	private static function download( string $id ): ?array {
		$dir = self::dir();
		if ( null === $dir || ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) ) {
			return null;
		}
		$response = wp_safe_remote_get(
			self::ART_SOURCE . rawurlencode( $id ) . '.jpg',
			array(
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_ART,
			)
		);
		$body     = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || '' === $body || strlen( $body ) >= self::MAX_ART || ! str_starts_with( $body, "\xFF\xD8" ) ) {
			return null;
		}
		// Card art is 512 px: anything else is not what was asked for and is never handed to the decoder.
		$size = getimagesizefromstring( $body );
		if ( false === $size || IMAGETYPE_JPEG !== $size[2] || $size[0] < 64 || $size[1] < 64 || $size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE ) {
			return null;
		}
		// Imagick picks the decoder by extension: the JPEG goes next to the reserved temp name as .jpg.
		$reserved = wp_tempnam( 'hs-archetypes-art' );
		$temp     = '' !== $reserved ? $reserved . '.jpg' : '';
		if ( '' === $temp || false === file_put_contents( $temp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary file inside the WordPress temp directory.
			if ( '' !== $reserved ) {
				wp_delete_file( $reserved );
			}
			return null;
		}
		$done = array();
		try {
			foreach ( array( 'image/webp', 'image/avif' ) as $mime ) {
				foreach ( self::WIDTHS as $width ) {
					$editor = wp_get_image_editor( $temp );
					if ( is_wp_error( $editor ) || ! $editor->supports_mime_type( $mime ) ) {
						continue 2;
					}
					$editor->set_quality( self::QUALITY );
					$file = $dir . '/' . $id . '-' . $width . '.' . substr( $mime, 6 );
					if ( is_wp_error( $editor->resize( $width, $width, true ) ) || is_wp_error( $editor->save( $file, $mime ) ) || ! is_file( $file ) ) {
						continue 2;
					}
					$done[ $mime ][] = $width;
				}
			}
		} finally {
			wp_delete_file( $temp );
			wp_delete_file( $reserved );
		}
		if ( count( $done['image/webp'] ?? array() ) !== count( self::WIDTHS ) ) {
			return null;
		}
		return array(
			'at'   => time(),
			'tile' => true,
			'avif' => count( $done['image/avif'] ?? array() ) === count( self::WIDTHS ),
		);
	}

	/**
	 * Stored art: signature per archetype, files per card, failed downloads.
	 *
	 * @return array{sig: array<string, string>, files: array<string, array{at: int, avif: bool, tile?: bool, tried?: int, gone?: int}>, miss: array<string, int>}
	 */
	private static function art_index(): array {
		if ( null === self::$art ) {
			$stored    = get_option( self::ART_OPTION, array() );
			$stored    = is_array( $stored ) ? $stored : array();
			self::$art = array(
				'sig'   => is_array( $stored['sig'] ?? null ) ? $stored['sig'] : array(),
				'files' => is_array( $stored['files'] ?? null ) ? $stored['files'] : array(),
				'miss'  => is_array( $stored['miss'] ?? null ) ? $stored['miss'] : array(),
			);
		}
		return self::$art;
	}

	/** Absolute directory of the art, or null when uploads are unavailable. */
	private static function dir(): ?string {
		$uploads = wp_upload_dir( null, false );
		return empty( $uploads['error'] ) ? $uploads['basedir'] . '/' . self::ART_DIR : null;
	}

	/** Public URL of the art directory. */
	private static function base_url(): ?string {
		$uploads = wp_upload_dir( null, false );
		return empty( $uploads['error'] ) ? set_url_scheme( $uploads['baseurl'] ) . '/' . self::ART_DIR : null;
	}
}
