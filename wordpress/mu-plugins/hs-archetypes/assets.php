<?php
/**
 * Archetypes: archetype matchups and signature card art.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Run by the hourly job; pages only read what it stored. Art is downloaded once per card from the
 * HearthstoneJSON CDN into uploads and served from the site with a version, never through the image proxy.
 */
final class HS_Archetypes_Assets {

	public const MATCHUPS_PREFIX = 'hs_archetypes_m_';
	public const ART_OPTION      = 'hs_archetypes_art';

	/** Public format => Data API dataset of the legend archetype matchup matrix. */
	public const DATASETS = array(
		'standard' => '/datasets/hsguru_matchups_legend',
		'wild'     => '/datasets/hsguru_matchups_wild_legend',
	);

	public const ART_SOURCE = 'https://art.hearthstonejson.com/v1/512x/';
	public const ART_DIR    = 'hs-archetypes/art';

	/** Square widths of the stored art: row thumbnails and the masthead. */
	public const WIDTHS = array( 128, 512 );

	private const MATCHUP_TTL = 50 * MINUTE_IN_SECONDS;
	private const ART_BATCH   = 12;
	private const MISS_TTL    = DAY_IN_SECONDS;
	private const QUALITY     = 78;
	private const MAX_ART     = 1048576;
	private const MAX_SIDE    = 1024;

	/**
	 * Stored art index, read once per request.
	 *
	 * @var array{sig: array<string, string>, files: array<string, array{at: int, avif: bool}>, miss: array<string, int>}|null
	 */
	private static $art = null;

	/** Never a signature: the Coin. */
	private const NOT_SIGNATURE = array( 'GAME_005' );

	// --- Pages ----------------------------------------------------------------------

	/**
	 * Matchups of one format: opponent popularity and, per archetype, its winrate against each opponent.
	 *
	 * @param string $format Public format value.
	 * @return array{fetched: int, checked: int, pop: array<string, float>, rows: array<string, array<string, float>>}|null
	 */
	public static function matchups( string $format ): ?array {
		$stored = get_option( self::MATCHUPS_PREFIX . $format );
		if ( ! is_array( $stored ) || ! is_array( $stored['rows'] ?? null ) || ! is_array( $stored['pop'] ?? null ) ) {
			return null;
		}
		return array(
			'fetched' => (int) ( $stored['fetched'] ?? 0 ),
			'checked' => (int) ( $stored['checked'] ?? 0 ),
			'pop'     => $stored['pop'],
			'rows'    => $stored['rows'],
		);
	}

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
		foreach ( array_keys( self::DATASETS ) as $format ) {
			$paths = array_merge( $paths, self::import_matchups( $format, $snapshot ) );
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
		$left         = array() !== array_diff( $wanted, array_keys( $index['files'] ), array_keys( array_filter( $index['miss'], static fn( int $at ): bool => time() - $at < self::MISS_TTL ) ) );
		if ( get_option( self::ART_OPTION ) !== $index ) {
			update_option( self::ART_OPTION, $index, false );
		}
		self::$art = null;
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
	 * Drop files and misses of cards no archetype uses any more; their files are deleted.
	 *
	 * @param array{sig: array<string, string>, files: array<string, array{at: int, avif: bool}>, miss: array<string, int>} $index Art index.
	 * @param array<string, string>                                                                                         $sig   Current signatures.
	 * @return array{sig: array<string, string>, files: array<string, array{at: int, avif: bool}>, miss: array<string, int>}
	 */
	private static function forget_unused( array $index, array $sig ): array {
		$used = array_flip( array_values( $sig ) );
		$dir  = self::dir();
		foreach ( array_keys( array_diff_key( $index['files'], $used ) ) as $id ) {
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
	 * Signature card of every archetype, as HearthPulse picks it: the card most often in the opening hand
	 * (mulligan statistics). Without statistics (Wild), the card found in most builds, legendary first.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return array<string, string> «format:slug» => card id.
	 */
	public static function signatures( array $snapshot ): array {
		$cards = HS_Archetypes_Data::cards();
		$sig   = array();
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
				$id = self::from_mulligan( HS_Archetypes_Data::detail( $format, (string) $slug )['analysis'] ?? null );
				if ( '' === $id ) {
					$id = self::from_decks( array_values( array_filter( (array) ( $item['decks'] ?? array() ), 'is_array' ) ), $cards );
				}
				if ( '' !== $id ) {
					$sig[ $format . ':' . $slug ] = $id;
				}
			}
		}
		ksort( $sig );
		return $sig;
	}

	/**
	 * Card with the most opening hands.
	 *
	 * @param mixed $analysis Stored analysis.
	 */
	private static function from_mulligan( $analysis ): string {
		$best = null;
		foreach ( is_array( $analysis ) ? (array) ( $analysis['cards'] ?? array() ) : array() as $card ) {
			if ( '' !== (string) $card['id'] && ! in_array( $card['id'], self::NOT_SIGNATURE, true ) && ( null === $best || (int) $card['mn'] > (int) $best['mn'] ) ) {
				$best = $card;
			}
		}
		return null === $best ? '' : (string) $best['id'];
	}

	/**
	 * Card in most builds; legendary, then higher cost wins a tie.
	 *
	 * @param list<array<string, mixed>>    $decks Builds.
	 * @param array<int, array<int, mixed>> $cards Card dictionary.
	 */
	private static function from_decks( array $decks, array $cards ): string {
		$score = array();
		foreach ( $decks as $deck ) {
			foreach ( (array) ( $deck['cards'] ?? array() ) as $entry ) {
				$known = $cards[ (int) $entry[0] ] ?? null;
				if ( ! is_array( $known ) || in_array( $known[0], self::NOT_SIGNATURE, true ) ) {
					continue;
				}
				$score[ (string) $known[0] ] = ( $score[ (string) $known[0] ] ?? 0 ) + 1000 + ( 'legendary' === $known[3] ? 100 : 0 ) + (int) $known[2];
			}
		}
		arsort( $score );
		return (string) ( array_key_first( $score ) ?? '' );
	}

	/**
	 * Import the matchup matrix of a format when the stored one is old; a bad answer keeps it.
	 *
	 * @param string               $format   Public format value.
	 * @param array<string, mixed> $snapshot Saved snapshot: the archetypes with a page.
	 * @return list<string> Paths of the archetype pages whose matchups changed.
	 */
	private static function import_matchups( string $format, array $snapshot ): array {
		$stored = self::matchups( $format );
		if ( null !== $stored && time() - $stored['checked'] < self::MATCHUP_TTL ) {
			return array();
		}
		$result = Manacost_Koloda_API::get( self::DATASETS[ $format ], array(), 300 );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			return array();
		}
		$parsed = self::parse_matchups( $result['data'] ?? null );
		if ( null === $parsed || ( null !== $stored && $parsed['fetched'] < $stored['fetched'] ) ) {
			return array();
		}
		// Only archetypes with a page: an archetype page reads its own row, not the whole matrix.
		$slugs = array();
		foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
			$slugs[ (string) ( $item['en'] ?? '' ) ] = (string) $slug;
		}
		unset( $slugs[''] );
		$parsed['pop']     = array_intersect_key( $parsed['pop'], $slugs );
		$parsed['rows']    = array_map( static fn( array $row ): array => array_intersect_key( $row, $slugs ), array_intersect_key( $parsed['rows'], $slugs ) );
		$parsed['checked'] = time();
		update_option( self::MATCHUPS_PREFIX . $format, $parsed, false );
		// Only pages whose own row changed are purged; shares alone wait for the next row change or cache expiry.
		$paths = array();
		foreach ( $slugs as $name => $slug ) {
			if ( ( $stored['rows'][ $name ] ?? null ) !== ( $parsed['rows'][ $name ] ?? null ) ) {
				$paths[] = HS_Archetypes_Page::detail_path( $format, $slug );
			}
		}
		return $paths;
	}

	/**
	 * Validate the matrix: header names, a popularity row, then «winrate, archetype, cells…».
	 *
	 * @param mixed $payload Dataset body.
	 * @return array{fetched: int, pop: array<string, float>, rows: array<string, array<string, float>>}|null
	 */
	public static function parse_matchups( $payload ): ?array {
		$table = is_array( $payload ) ? ( $payload['data']['tables'][0] ?? null ) : null;
		if ( ! is_array( $table ) || ! is_array( $table['headers'] ?? null ) || ! is_array( $table['rows'] ?? null ) || count( $table['rows'] ) < 3 ) {
			return null;
		}
		$names = array_map( array( HS_Archetypes_Data::class, 'name' ), array_slice( $table['headers'], 2, 200 ) );
		$pop   = self::shares( (array) $table['rows'][0], $names );
		$rows  = array();
		foreach ( array_slice( $table['rows'], 1, 200 ) as $row ) {
			$name = is_array( $row ) ? HS_Archetypes_Data::name( $row[1] ?? null ) : '';
			if ( '' !== $name ) {
				$rows[ $name ] = self::rates( $row, $names, $name );
			}
		}
		$rows = array_filter( $rows );
		if ( count( $rows ) < 2 ) {
			return null;
		}
		return array(
			'fetched' => max( HS_Archetypes_Data::time( $payload['fetched_at'] ?? $payload['data']['fetched_at'] ?? null ), 1 ),
			'pop'     => $pop,
			'rows'    => $rows,
		);
	}

	/**
	 * Popularity row: a label cell, then the share of every column archetype.
	 *
	 * @param array<int, mixed> $row   First row.
	 * @param string[]          $names Column archetypes.
	 * @return array<string, float>
	 */
	private static function shares( array $row, array $names ): array {
		$pop = array();
		foreach ( array_slice( array_values( $row ), 1 ) as $index => $value ) {
			$share = HS_Archetypes_Data::number( str_replace( '%', '', (string) $value ), 0, 100 );
			if ( '' !== ( $names[ $index ] ?? '' ) && null !== $share ) {
				$pop[ $names[ $index ] ] = $share;
			}
		}
		return $pop;
	}

	/**
	 * Winrates of one archetype against the column archetypes; empty and invalid cells are left out.
	 *
	 * @param array<int, mixed> $row   «winrate, archetype, cells…».
	 * @param string[]          $names Column archetypes.
	 * @param string            $own   The row's archetype.
	 * @return array<string, float>
	 */
	private static function rates( array $row, array $names, string $own ): array {
		$rates = array();
		foreach ( array_slice( array_values( $row ), 2 ) as $index => $value ) {
			$rate = '' === (string) $value ? null : HS_Archetypes_Data::number( $value, 0, 100 );
			if ( null !== $rate && '' !== ( $names[ $index ] ?? '' ) && $names[ $index ] !== $own ) {
				$rates[ $names[ $index ] ] = $rate;
			}
		}
		return $rates;
	}

	// --- Art files --------------------------------------------------------------------

	/**
	 * Download one card art and store it at every width as webp, plus avif when the editor writes it.
	 *
	 * @param string $id Card id.
	 * @return array{at: int, avif: bool}|null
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
			'avif' => count( $done['image/avif'] ?? array() ) === count( self::WIDTHS ),
		);
	}

	/**
	 * Stored art: signature per archetype, files per card, failed downloads.
	 *
	 * @return array{sig: array<string, string>, files: array<string, array{at: int, avif: bool}>, miss: array<string, int>}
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
