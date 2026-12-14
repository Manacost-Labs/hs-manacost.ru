<?php
/**
 * Archetypes: archetype matchups, signature card art and Russian card names from the site dictionary.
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

	/**
	 * Card of the site tooltip dictionary: id, Russian name, rarity; null when unknown.
	 *
	 * @param int    $dbf Card dbf id.
	 * @param string $id  Card id, tried when the dbf is unknown.
	 * @return array{0: string, 1: string, 2: null, 3: string}|null
	 */
	public static function site_card( int $dbf, string $id = '' ): ?array {
		if ( ! function_exists( 'hs_smart_tooltip_get_dictionary' ) ) {
			return null;
		}
		$by_id = (array) ( hs_smart_tooltip_get_dictionary( false )['by_id'] ?? array() );
		$entry = $by_id[ (string) $dbf ] ?? ( '' !== $id ? ( $by_id[ $id ] ?? null ) : null );
		if ( ! is_array( $entry ) || ! is_string( $entry['name'] ?? null ) || ! self::russian( $entry['name'] ) ) {
			return null;
		}
		$card = '' !== $id ? $id : (string) preg_replace( '/\.\w+$/', '', basename( (string) wp_parse_url( (string) ( $entry['img'] ?? '' ), PHP_URL_PATH ) ) );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $card ) ) {
			return null;
		}
		$rarity = is_string( $entry['rarity'] ?? null ) && in_array( $entry['rarity'], array( 'common', 'rare', 'epic', 'legendary' ), true ) ? $entry['rarity'] : '';
		return array( $card, HS_Archetypes_Data::name( $entry['name'] ), null, $rarity );
	}

	/**
	 * Whether a name has Cyrillic letters.
	 *
	 * @param string $name Card name.
	 */
	public static function russian( string $name ): bool {
		return 1 === preg_match( '/\p{Cyrillic}/u', $name );
	}

	// --- Hourly job ---------------------------------------------------------------------

	/**
	 * Matchups, signature cards and a batch of art within the time left.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @param int                  $deadline Unix time to stop downloading at.
	 * @return array{changed: bool, left: bool, downloaded: int}
	 */
	public static function sync( array $snapshot, int $deadline ): array {
		$changed = false;
		foreach ( array_keys( self::DATASETS ) as $format ) {
			$changed = self::import_matchups( $format ) || $changed;
		}
		$index = self::art_index();
		$sig   = self::signatures( $snapshot );
		if ( $sig !== $index['sig'] ) {
			$index['sig'] = $sig;
			$changed      = true;
		}
		$wanted = array_diff( array_unique( array_values( $sig ) ), array_keys( $index['files'] ) );
		$tried  = 0;
		$stored = 0;
		foreach ( $wanted as $id ) {
			if ( time() >= $deadline || $tried >= self::ART_BATCH ) {
				break;
			}
			if ( time() - (int) ( $index['miss'][ $id ] ?? 0 ) < self::MISS_TTL ) {
				continue;
			}
			++$tried;
			$file = self::download( (string) $id );
			if ( null === $file ) {
				$index['miss'][ $id ] = time();
				continue;
			}
			$index['files'][ $id ] = $file;
			unset( $index['miss'][ $id ] );
			$changed = true;
			++$stored;
		}
		$left = count( array_diff( $wanted, array_keys( $index['files'] ), array_keys( array_filter( $index['miss'], static fn( int $at ): bool => time() - $at < self::MISS_TTL ) ) ) ) > 0;
		if ( get_option( self::ART_OPTION ) !== $index ) {
			update_option( self::ART_OPTION, $index, false );
		}
		self::$art = null;
		return array(
			'changed'    => $changed,
			'downloaded' => $stored,
			'left'       => $left,
		);
	}

	/**
	 * Card dictionary entries completed from the site dictionary: missing cards and English-only names.
	 *
	 * @param array<int, array<int, mixed>> $cards Card dictionary keyed by dbf.
	 * @param int[]                         $dbfs  Cards the pages need.
	 * @return array<int, array<int, mixed>>
	 */
	public static function russian_names( array $cards, array $dbfs ): array {
		foreach ( $dbfs as $dbf ) {
			$known = $cards[ $dbf ] ?? null;
			if ( is_array( $known ) && self::russian( (string) $known[1] ) ) {
				continue;
			}
			$site = self::site_card( (int) $dbf, is_array( $known ) ? (string) $known[0] : '' );
			if ( null !== $site ) {
				$cards[ $dbf ] = is_array( $known ) ? array( $known[0], $site[1], $known[2], '' !== (string) $known[3] ? $known[3] : $site[3] ) : $site;
			}
		}
		return $cards;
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
	 * @param string $format Public format value.
	 */
	private static function import_matchups( string $format ): bool {
		$stored = self::matchups( $format );
		if ( null !== $stored && time() - $stored['checked'] < self::MATCHUP_TTL ) {
			return false;
		}
		$result = Manacost_Koloda_API::get( self::DATASETS[ $format ], array(), 300 );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			return false;
		}
		$parsed = self::parse_matchups( $result['data'] ?? null );
		if ( null === $parsed || ( null !== $stored && $parsed['fetched'] < $stored['fetched'] ) ) {
			return false;
		}
		$parsed['checked'] = time();
		update_option( self::MATCHUPS_PREFIX . $format, $parsed, false );
		return null === $stored || $stored['rows'] !== $parsed['rows'] || $stored['pop'] !== $parsed['pop'];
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
