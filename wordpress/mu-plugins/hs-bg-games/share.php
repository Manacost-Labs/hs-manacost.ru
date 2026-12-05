<?php
/**
 * Battlegrounds games: the share picture of a game, /battleground/games/{id}/share/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The picture is drawn once with GD (see HS_BG_Games_Share_Image) and kept in wp-content/cache until the
 * game changes. Card art is fetched from HearthstoneJSON by the server only while a missing picture is
 * drawn, within a short budget; a picture that lacks some art is served but not kept, so a later request
 * tries again. The same address is the og:image of the game page.
 */
final class HS_BG_Games_Share {

	/** Bump to redraw every kept picture. */
	public const VERSION = '1';

	private const ART_HOST  = 'https://art.hearthstonejson.com/v1/';
	private const MAX_ART   = 1048576;
	private const TIMEOUT   = 5;
	private const BUDGET    = 15;
	private const KEEP_DAYS = 30;
	private const LOCK_TTL  = 60;
	private const MISSES    = 'hs_bg_games_share_missing';
	private const MISS_TTL  = 21600;

	/**
	 * Start of the current drawing, for the art budget.
	 *
	 * @var int
	 */
	private static $started = 0;

	/**
	 * Whether art was missing in the current drawing.
	 *
	 * @var bool
	 */
	private static $missing = false;

	/** Whether pictures are drawn and offered (HS_BG_GAMES_SHARE_ENABLED false switches them off). */
	public static function enabled(): bool {
		return ( ! defined( 'HS_BG_GAMES_SHARE_ENABLED' ) || false !== constant( 'HS_BG_GAMES_SHARE_ENABLED' ) )
			&& function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagettftext' ) && function_exists( 'imagecreatefromwebp' );
	}

	/**
	 * Address of the picture of a game.
	 *
	 * @param array<string, mixed> $game Stored game.
	 */
	public static function url( array $game ): string {
		// No file extension: the web server answers *.jpg paths from disk and never asks WordPress.
		return home_url( HS_BG_Games_Page::PATH . substr( (string) $game['id'], 0, 8 ) . '/share/' );
	}

	/**
	 * File name offered for the download.
	 *
	 * @param array<string, mixed> $game Stored game.
	 */
	public static function filename( array $game ): string {
		return 'manacost-bg-' . substr( (string) $game['id'], 0, 8 ) . '.jpg';
	}

	/**
	 * Send the picture of a game and stop.
	 *
	 * @param array<string, mixed> $game Stored game.
	 */
	public static function serve( array $game ): void {
		$file  = self::path( $game );
		$kept  = is_file( $file );
		$bytes = $kept ? (string) file_get_contents( $file ) : self::create( $game, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local cache file.
		if ( '' === $bytes ) {
			status_header( 503 );
			header( 'Retry-After: 30' );
			nocache_headers();
			exit;
		}
		status_header( 200 );
		header( 'Content-Type: image/jpeg' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		// A picture drawn without some art is not kept: caches must not hold it either.
		header( 'Cache-Control: ' . ( $kept || is_file( $file ) ? 'public, max-age=86400' : 'no-store' ) );
		header( 'Content-Disposition: inline; filename="' . self::filename( $game ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JPEG bytes.
		exit;
	}

	/**
	 * Draw a missing picture; kept only when every piece of art was there.
	 *
	 * @param array<string, mixed> $game Stored game.
	 * @param string               $file Cache file.
	 * @return string JPEG bytes or '' when drawing is busy or failed.
	 */
	private static function create( array $game, string $file ): string {
		if ( ! self::lock( $file ) ) {
			return '';
		}
		try {
			self::$started = time();
			self::$missing = false;
			$image         = HS_BG_Games_Share_Image::draw( $game );
			if ( null === $image ) {
				return '';
			}
			ob_start();
			imagejpeg( $image, null, 88 );
			$bytes = (string) ob_get_clean();
			imagedestroy( $image );
			if ( '' !== $bytes && ! self::missing() && wp_mkdir_p( dirname( $file ) ) ) {
				$temp = $file . '.' . wp_generate_password( 8, false ) . '.tmp';
				if ( false !== file_put_contents( $temp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local cache file, renamed into place.
					rename( $temp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace inside the cache directory.
				}
			}
			return $bytes;
		} finally {
			self::unlock( $file );
		}
	}

	/** Whether art was missing in the current drawing. */
	private static function missing(): bool {
		return self::$missing;
	}

	/**
	 * Card art as a GD image: the kept copy, or a fresh download within the drawing budget.
	 *
	 * @param string $card Card id.
	 * @param int    $size 256 or 512.
	 * @return GdImage|null
	 */
	public static function art( string $card, int $size ) {
		if ( ! HS_BG_Games_Replay::valid_id( $card ) ) {
			return null;
		}
		$size = 512 === $size ? 512 : 256;
		$file = self::dir() . '/art/' . $size . '/' . $card . '.webp';
		if ( ! is_file( $file ) && ! self::fetch( $card, $size, $file ) ) {
			self::$missing = true;
			return null;
		}
		$image = @imagecreatefromwebp( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken file is handled below.
		if ( false === $image ) {
			wp_delete_file( $file );
			self::$missing = true;
			return null;
		}
		return $image;
	}

	/**
	 * Download art unless it was missing a short while ago; a failed download is remembered for six hours.
	 *
	 * @param string $card Card id.
	 * @param int    $size 256 or 512.
	 * @param string $file Cache file.
	 */
	private static function fetch( string $card, int $size, string $file ): bool {
		$misses = get_transient( self::MISSES );
		$misses = is_array( $misses ) ? $misses : array();
		if ( (int) ( $misses[ $card ] ?? 0 ) > time() || time() - self::$started > self::BUDGET ) {
			return false;
		}
		if ( self::download( self::ART_HOST . $size . 'x/' . rawurlencode( $card ) . '.webp', $file ) ) {
			return true;
		}
		$misses[ $card ] = time() + self::MISS_TTL;
		$misses          = array_filter( $misses, static fn( $until ): bool => (int) $until > time() );
		set_transient( self::MISSES, array_slice( $misses, -500, null, true ), self::MISS_TTL );
		return false;
	}

	/**
	 * Download one art file into the cache.
	 *
	 * @param string $url  HearthstoneJSON address.
	 * @param string $file Cache file.
	 */
	private static function download( string $url, string $file ): bool {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_ART,
				'user-agent'          => 'hs-manacost-bg-share/' . self::VERSION,
			)
		);
		$body     = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
		$type     = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'content-type' );
		$type     = is_string( $type ) ? $type : '';
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || 'image/webp' !== $type || '' === $body || strlen( $body ) >= self::MAX_ART ) {
			do_action( 'hs_bg_games_share_art', is_wp_error( $response ) ? 'transport' : 'http_' . (int) wp_remote_retrieve_response_code( $response ) );
			return false;
		}
		if ( ! wp_mkdir_p( dirname( $file ) ) ) {
			return false;
		}
		$temp = $file . '.' . wp_generate_password( 8, false ) . '.tmp';
		return false !== file_put_contents( $temp, $body ) && rename( $temp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- local cache file, renamed into place.
	}

	/**
	 * Remove pictures of games no longer stored or pinned (and outdated drawings), art downloaded more than a
	 * month ago (fetched again when a new picture needs it) and leftovers of interrupted writes.
	 *
	 * @param list<array<string, mixed>> $games Stored and pinned games.
	 */
	public static function cleanup( array $games ): int {
		$keep  = array_flip( array_map( array( self::class, 'path' ), $games ) );
		$files = array();
		foreach ( (array) glob( self::dir() . '/*.jpg' ) as $file ) {
			$files[ (string) $file ] = ! isset( $keep[ (string) $file ] );
		}
		foreach ( array(
			'/art/*/*.webp' => self::KEEP_DAYS * DAY_IN_SECONDS,
			'/*.tmp'        => HOUR_IN_SECONDS,
			'/art/*/*.tmp'  => HOUR_IN_SECONDS,
		) as $pattern => $age ) {
			foreach ( (array) glob( self::dir() . $pattern ) as $file ) {
				$time                    = filemtime( (string) $file );
				$files[ (string) $file ] = false !== $time && $time < time() - $age;
			}
		}
		$removed = 0;
		foreach ( array_keys( array_filter( $files ) ) as $file ) {
			wp_delete_file( (string) $file );
			++$removed;
		}
		return $removed;
	}

	/** Host printed on pictures: always the primary site, whichever host drew them. */
	public static function host(): string {
		return defined( 'MANACOST_PRIMARY_HOST' ) ? (string) constant( 'MANACOST_PRIMARY_HOST' ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Cache file of a game picture; the name changes whenever the drawn data or the drawing changes.
	 *
	 * @param array<string, mixed> $game Stored game.
	 */
	public static function path( array $game ): string {
		$names = array( HS_BG_Games_Render::hero_name( $game ) );
		foreach ( is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array() as $pick ) {
			$names[] = is_array( $pick ) ? HS_BG_Games_Render::chrono_name( (string) ( $pick['id'] ?? '' ) ) : '';
		}
		// Names resolved later (catalog) and the printed host change the picture, so they are part of its key.
		$drawn = array( self::VERSION, self::host(), $names, $game['id'], $game['hero'], $game['rating'], $game['tribe'], $game['turns'], $game['played_at'], $game['final'], $game['timewarp'] );
		return self::dir() . '/' . substr( (string) $game['id'], 0, 8 ) . '-' . substr( hash( 'sha256', (string) wp_json_encode( $drawn ) ), 0, 16 ) . '.jpg';
	}

	/** Cache directory. */
	private static function dir(): string {
		return WP_CONTENT_DIR . '/cache/hs-bg-games';
	}

	/**
	 * One drawing per picture at a time.
	 *
	 * @param string $file Cache file.
	 */
	private static function lock( string $file ): bool {
		$key = 'hs_bg_share_' . md5( $file );
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $key, 1, 'hs_bg_games', self::LOCK_TTL );
		}
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, self::LOCK_TTL );
		return true;
	}

	/**
	 * Release the drawing lock.
	 *
	 * @param string $file Cache file.
	 */
	private static function unlock( string $file ): void {
		$key = 'hs_bg_share_' . md5( $file );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, 'hs_bg_games' );
			return;
		}
		delete_transient( $key );
	}
}
