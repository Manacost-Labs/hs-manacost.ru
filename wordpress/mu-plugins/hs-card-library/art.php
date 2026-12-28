<?php
/**
 * Card library: card art served from the site.
 *
 * Readers in Russia often cannot reach the art hosts, and the site's image proxy is rate limited, so it
 * cannot carry a page of 48 images. Each picture the library shows is downloaded once into uploads
 * and served from there under a name derived from its source (a new source gives a new file, so the
 * file never goes stale). A page that shows a picture not stored yet points it at its source, keeps the
 * proxy as a one-image fallback and queues the download; one background job fetches the queue about
 * half a minute later, and the hourly sync stores the remaining cards, most played first.
 *
 * When the local Manacost HQ index has no match, card renders come from the HearthstoneJSON render of the card id first: the provider's picture of
 * some cards is a hero portrait without the card frame (Lone Ranger Reno, WW_0700). The provider's
 * picture is the fallback for cards the render does not have yet, or has without transparency (art-frames.php).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-card-data/image.php';
require_once __DIR__ . '/art-frames.php';

/**
 * Downloaded card art.
 */
final class HS_Card_Library_Art {

	public const HOOK = 'hs_card_library_art';

	/** Folder in uploads. */
	public const DIR = 'hs-card-library/art';

	/** Public render of a card id, and its square art (the table strip is cut from it). */
	public const RENDER = 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/';
	public const ART    = 'https://art.hearthstonejson.com/v1/256x/';

	/** Strip of the square art kept for the table: the band across the face, inside the white side bands of newer art. */
	private const STRIP = array( 40, 92, 176, 40 );

	private const QUEUE_OPTION = 'hs_card_library_art_queue';
	private const MISS_OPTION  = 'hs_card_library_art_miss';
	private const PURGE_KEY    = 'hs_card_library_art_purged';
	private const LOCK         = 'hs_card_library_art_lock';
	private const LOCK_TTL     = 180;
	private const DELAY        = 30;
	private const STEP         = 2 * MINUTE_IN_SECONDS;
	private const QUEUE_MAX    = 1500;
	private const MISS_MAX     = 3000;
	private const MISS_TTL     = DAY_IN_SECONDS;
	private const BUDGET       = 25;
	private const PARALLEL     = 8;
	private const PURGE_EVERY  = 10 * MINUTE_IN_SECONDS;

	/** Pictures of one page that may fall back to the rate-limited proxy: the first few only. */
	private const FALLBACKS = 8;

	/** Valid cache key: kind (card, tile, other) and the md5 of the sources. */
	private const KEY = '/^[ctu][0-9a-f]{32}$/D';

	/** Hosts the job downloads from. */
	private const HOSTS = array( 'art.hearthstonejson.com', 'api.kolodahearthstone.com' );

	/** Our picture server: only a replacement of a card on black is taken from it, pages use it directly. */
	private const OWN_HOST = 'api.hs-manacost.ru';

	/**
	 * Pictures this request showed from their source, by key.
	 *
	 * @var array<string, string[]>
	 */
	private static array $wanted = array();

	/**
	 * Base folder and URL of the art, resolved once.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private static ?array $base = null;

	/**
	 * Proxy fallbacks handed out in this request.
	 *
	 * @var int
	 */
	private static int $fallbacks = 0;

	/** Hooks. */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_action( 'hs_card_library_sync_result', array( self::class, 'wake' ) );
		add_filter( 'hs_card_tile_art', array( self::class, 'tile_art' ), 10, 2 );
	}

	/**
	 * Use the cached strip and, unless already supplied, the crop as a single fallback.
	 *
	 * @param array{string, string|null} $art Framed strip and optional replacement.
	 * @param string                     $id  Card ID.
	 * @return array{string, string}
	 */
	public static function tile_art( array $art, string $id ): array {
		return array( self::url( $art[0], false )[0], $art[1] ?? self::tile( $id )[0] );
	}

	/** Cron entry: the action passes no budget. */
	public static function cron(): void {
		self::run();
		HS_Card_Library_Sync::refresh_related();
	}

	/** After each import pass: store the pictures of new cards. */
	public static function wake(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	// --- Markup -----------------------------------------------------------------------

	/**
	 * Address of a constructed card's picture and its fallback.
	 *
	 * @param array<string, mixed> $card     Card row (id, img).
	 * @param bool                 $fallback Reserve a proxy fallback only for a displayed image.
	 * @return array{0: string, 1: string} Source and fallback ('' when the picture is stored).
	 */
	public static function card( array $card, bool $fallback = true ): array {
		$id  = (string) ( $card['id'] ?? '' );
		$img = (string) ( $card['img'] ?? '' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) ) {
			return $fallback ? self::url( $img ) : array( $img, '' );
		}
		$render  = self::RENDER . $id . '.png';
		$sources = self::sources( $render, $img );
		$hq      = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id ) : '';
		if ( '' !== $hq ) {
			$local = self::local( 'c' . md5( implode( '|', $sources ) ) );
			return array( $hq, $local ? $local : ( $img ? $img : $render ) );
		}
		// Until the render is stored, use the provider's picture (it loads in Russia). Tooltips need no proxy.
		return self::pick( 'c' . md5( implode( '|', $sources ) ), $sources, '' === $img ? $render : $img, $fallback ? $render : '' );
	}

	/**
	 * Sources of a card picture in order: the render, then the provider's picture.
	 *
	 * @param string $render Render of the card.
	 * @param string $img    Provider's picture or ''.
	 * @return string[]
	 */
	private static function sources( string $render, string $img ): array {
		return $img === $render || '' === $img ? array( $render ) : array( $render, $img );
	}

	/**
	 * Keys under which the whole picture of a card may be stored: the tile, and the renders of a token and the lightbox.
	 *
	 * @param string               $id   Card id.
	 * @param array<string, mixed> $card Card row.
	 * @return string[]
	 */
	public static function card_keys( string $id, array $card ): array {
		$render = self::RENDER . $id . '.png';
		return array( 'c' . md5( implode( '|', self::sources( $render, (string) ( $card['img'] ?? '' ) ) ) ), 'u' . md5( $render ), 'u' . md5( self::big( $id ) ) );
	}

	/**
	 * Full-size picture of a constructed card for the lightbox: indexed full or stored legacy render, else its
	 * source (queued for download). Never the proxy: a page of links to it would be crawled.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	public static function full( array $card ): string {
		$id = (string) ( $card['id'] ?? '' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) ) {
			return (string) ( $card['img'] ?? '' );
		}
		$hq = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, 0 ) : '';
		if ( '' !== $hq ) {
			return $hq;
		}
		$url = self::big( $id );
		return self::pick( 'u' . md5( $url ), array( $url ), $url, '' )[0];
	}

	/**
	 * 512 px render of a card id.
	 *
	 * @param string $id Card id.
	 */
	public static function big( string $id ): string {
		return str_replace( '/256x/', '/512x/', self::RENDER ) . $id . '.png';
	}

	/**
	 * Strip of a card's art for the table. The game's own tile strips fade to a flat colour on the left,
	 * which reads as a gap in a small box, so the strip is cut from the square art instead; until it is
	 * stored the square art fills the box (object-fit).
	 *
	 * @param string $id Card id.
	 * @return array{0: string, 1: string}
	 */
	public static function tile( string $id ): array {
		$url = self::ART . rawurlencode( $id ) . '.jpg';
		return self::pick( 't' . md5( $url ), array( $url ), $url, $url );
	}

	/**
	 * Any other library picture (Battlegrounds renders) by its source address.
	 *
	 * @param string $url      Source.
	 * @param bool   $fallback Reserve a proxy retry for visible pictures only.
	 * @return array{0: string, 1: string}
	 */
	public static function url( string $url, bool $fallback = true ): array {
		// The BG atlas omits this anomaly. Keep the replacement out of the server download allowlist.
		foreach ( array( 256, 512 ) as $size ) {
			if ( 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/' . $size . 'x/BG27_Anomaly_753.png' === $url ) {
				$local = self::local( 'u' . md5( $url ) );
				$webp  = 'https://api.hs-manacost.ru/v1/renders/BG27_Anomaly_753/normal_' . $size . '.webp?v=8b9e68bfdb4d';
				return array( '' !== $local ? $local : $webp, '' );
			}
		}
		if ( '' === $url || ! self::allowed( $url ) ) {
			return array( $url, '' );
		}
		return self::pick( 'u' . md5( $url ), array( $url ), $url, $fallback ? $url : '' );
	}

	/**
	 * Attributes that swap a failed picture to its fallback once, then hide it over the placeholder.
	 *
	 * @param string $fallback Fallback URL or ''.
	 */
	public static function attributes( string $fallback ): string {
		return HS_Card_Image::attributes( $fallback );
	}

	/**
	 * Stored file, or the source with the proxy as fallback (and a queued download).
	 *
	 * @param string   $key     Cache key.
	 * @param string[] $sources Download sources in order.
	 * @param string   $direct  Address the reader loads until the file is stored.
	 * @param string   $proxied Address the proxy fetches when that fails ('' for none).
	 * @return array{0: string, 1: string}
	 */
	private static function pick( string $key, array $sources, string $direct, string $proxied ): array {
		$local = self::local( $key );
		if ( '' !== $local ) {
			return array( $local, '' );
		}
		if ( array() === self::$wanted ) {
			add_action( 'shutdown', array( self::class, 'enqueue' ) );
		}
		self::$wanted[ $key ] = $sources;
		// The proxy is rate limited and shares its limit with page loads: only the first pictures of a
		// page may fall back to it.
		return array( $direct, '' !== $proxied && self::$fallbacks++ < self::FALLBACKS ? self::proxy( $proxied ) : '' );
	}

	/**
	 * Site proxy address of a picture, or '' when the tooltip plugin is off.
	 *
	 * @param string $url Picture.
	 */
	private static function proxy( string $url ): string {
		return function_exists( 'hs_smart_tooltip_image_proxy_url' ) && str_starts_with( $url, 'https://art.hearthstonejson.com/' ) ? (string) hs_smart_tooltip_image_proxy_url( $url ) : '';
	}

	/**
	 * Public URL of a stored picture, or ''.
	 *
	 * @param string $key Cache key.
	 */
	public static function local( string $key ): string {
		$base = self::base();
		if ( null === $base ) {
			return '';
		}
		// Browsers and edges keep a picture for a year: the replacement of an opaque card has a name of its own.
		foreach ( 't' === $key[0] ? array( false ) : array( true, false ) as $clear ) {
			$file = self::file( $key, $clear );
			if ( is_file( $base[0] . '/' . $file ) ) {
				return $base[1] . '/' . $file;
			}
		}
		return '';
	}

	/**
	 * Path of a key inside the art folder: one level of folders keeps each folder small.
	 *
	 * @param string $key   Cache key.
	 * @param bool   $clear Replacement of a picture stored without transparency.
	 */
	private static function file( string $key, bool $clear = false ): string {
		return substr( $key, 0, 1 ) . '/' . substr( $key, 1, 2 ) . '/' . $key . ( $clear ? '-clear' : '' ) . '.webp';
	}

	/**
	 * File of a key on the disk, or '' when uploads are unavailable.
	 *
	 * @param string $key   Cache key.
	 * @param bool   $clear Replacement of a picture stored without transparency.
	 */
	public static function path( string $key, bool $clear = false ): string {
		$base = self::base();
		return null === $base ? '' : $base[0] . '/' . self::file( $key, $clear );
	}

	/**
	 * Folder and URL of the art, or null when uploads are unavailable.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function base(): ?array {
		if ( null === self::$base ) {
			$uploads    = wp_upload_dir( null, false );
			self::$base = empty( $uploads['error'] ) ? array( $uploads['basedir'] . '/' . self::DIR, set_url_scheme( $uploads['baseurl'] ) . '/' . self::DIR ) : array( '', '' );
		}
		return '' === self::$base[0] ? null : self::$base;
	}

	/**
	 * Whether a source is on an art host.
	 *
	 * @param string $url Source.
	 */
	private static function allowed( string $url ): bool {
		return str_starts_with( $url, 'https://' ) && in_array( wp_parse_url( $url, PHP_URL_HOST ), self::HOSTS, true );
	}

	// --- Queue ------------------------------------------------------------------------

	/**
	 * Queue the pictures this request showed from their source and wake the job. Under the job's
	 * lock, so a page view never overwrites what the job just took off the queue (or the reverse);
	 * while the job runs the pictures wait for the next view, or for the job's own prefill.
	 */
	public static function enqueue(): void {
		$wanted          = self::$wanted;
		self::$wanted    = array();
		self::$fallbacks = 0;
		if ( array() === $wanted || wp_installing() ) {
			return;
		}
		// Most views show pictures already queued: those read the queue and write nothing.
		$queue  = get_option( self::QUEUE_OPTION, array() );
		$wanted = array_diff_key( $wanted, is_array( $queue ) ? $queue : array(), self::misses() );
		if ( array() === $wanted ) {
			return;
		}
		$token = HS_Card_Library_Store::lock( self::LOCK, self::LOCK_TTL );
		if ( '' === $token ) {
			return;
		}
		try {
			self::add( $wanted );
		} finally {
			HS_Card_Library_Store::unlock( self::LOCK, $token );
		}
	}

	/**
	 * Add pictures to the queue (the caller holds the lock).
	 *
	 * @param array<string, string[]> $wanted Key => sources.
	 */
	private static function add( array $wanted ): void {
		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? $queue : array();
		$miss  = self::misses();
		$added = false;
		foreach ( $wanted as $key => $sources ) {
			if ( ! isset( $queue[ $key ] ) && ! isset( $miss[ $key ] ) && count( $queue ) < self::QUEUE_MAX ) {
				$queue[ $key ] = $sources;
				$added         = true;
			}
		}
		if ( ! $added ) {
			return;
		}
		update_option( self::QUEUE_OPTION, $queue, false );
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::HOOK );
		}
	}

	/**
	 * Recently failed keys (not retried for a day).
	 *
	 * @return array<string, int>
	 */
	private static function misses(): array {
		$miss = get_option( self::MISS_OPTION, array() );
		$miss = is_array( $miss ) ? $miss : array();
		$now  = time();
		return array_filter( $miss, static fn( $at ): bool => is_int( $at ) && $now - $at < self::MISS_TTL );
	}

	// --- Job --------------------------------------------------------------------------

	/**
	 * Download the queue, then the pictures of the most played cards still missing, within a time budget.
	 *
	 * @param int $budget Seconds.
	 * @return array{stored: int, failed: int, left: int, replaced: int}
	 */
	public static function run( int $budget = self::BUDGET ): array {
		$result = array(
			'stored'   => 0,
			'failed'   => 0,
			'left'     => 0,
			'replaced' => 0,
		);
		if ( null === self::base() || HS_Card_Library_Page::disabled() ) {
			return $result;
		}
		$token = HS_Card_Library_Store::lock( self::LOCK, self::LOCK_TTL );
		if ( '' === $token ) {
			// A page view is adding to the queue (or another run is busy): come back shortly.
			if ( false === wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_single_event( time() + self::DELAY, self::HOOK );
			}
			$result['left'] = -1;
			return $result;
		}
		try {
			$until = microtime( true ) + $budget;
			$queue = get_option( self::QUEUE_OPTION, array() );
			$queue = is_array( $queue ) ? $queue : array();
			$miss  = self::misses();
			$jobs  = array();
			foreach ( $queue as $key => $sources ) {
				if ( is_string( $key ) && 1 === preg_match( self::KEY, $key ) && is_array( $sources ) && ! isset( $miss[ $key ] ) ) {
					$jobs[ $key ] = array_values( array_filter( $sources, 'is_string' ) );
				}
			}
			$jobs  += self::prefill( $miss, $jobs );
			$done   = self::fetch( $jobs, $until, $miss );
			$result = array(
				'stored'   => count( $done['stored'] ),
				'failed'   => count( $done['failed'] ),
				'left'     => count( $jobs ) - count( $done['stored'] ) - count( $done['failed'] ),
				'replaced' => 0,
			);
			// Requests that queued more while the job ran keep their entries.
			$queue = get_option( self::QUEUE_OPTION, array() );
			$queue = array_diff_key( is_array( $queue ) ? $queue : array(), $done['stored'], $done['failed'] );
			update_option( self::QUEUE_OPTION, $queue, false );
			if ( array() !== $done['failed'] ) {
				$miss = array_slice( $done['failed'] + $miss, 0, self::MISS_MAX, true );
				update_option( self::MISS_OPTION, $miss, false );
			}
			// New pictures come first; the time they leave goes to cards stored without transparency.
			$frames             = HS_Card_Library_Art_Frames::repair( $until );
			$result['replaced'] = $frames['replaced'];
			// The queue comes back soon; the rest of the library follows in steps until every card is stored.
			if ( ( array() !== $queue || $result['left'] > 0 || ! $frames['over'] ) && false === wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_single_event( time() + ( array() !== $queue ? self::DELAY : self::STEP ), self::HOOK );
			}
			if ( $result['stored'] + $result['replaced'] > 0 && false === get_transient( self::PURGE_KEY ) ) {
				// Cached pages still point at the sources: they are rebuilt with the stored files.
				set_transient( self::PURGE_KEY, 1, self::PURGE_EVERY );
				HS_Card_Library_Page::purge();
			}
		} finally {
			HS_Card_Library_Store::unlock( self::LOCK, $token );
		}
		do_action( 'hs_card_library_art_result', $result );
		return $result;
	}

	/**
	 * Missing pictures of the constructed library, most played first: tiles, then card renders, then
	 * the Battlegrounds renders.
	 *
	 * @param array<string, int>      $miss Recent failures.
	 * @param array<string, string[]> $jobs Jobs already planned.
	 * @return array<string, string[]>
	 */
	private static function prefill( array $miss, array $jobs ): array {
		$cards = HS_Card_Library_Snapshot::cards( 'wild' );
		$stats = HS_Card_Library_Snapshot::stats( 'wild' );
		$pop   = array();
		foreach ( $cards as $dbf => $card ) {
			$pop[ $dbf ] = (float) ( $stats['rows'][ $dbf ]['pop'] ?? 0 );
		}
		arsort( $pop );
		// pick() records every picture that is not stored yet in $wanted: collect them from there.
		$shown        = self::$wanted;
		self::$wanted = array();
		foreach ( array_keys( $pop ) as $dbf ) {
			self::tile( (string) ( $cards[ $dbf ]['id'] ?? '' ) );
		}
		// Tiles of the other pages that print card tiles (the Arena modules list their cards).
		foreach ( (array) apply_filters( 'hs_card_tile_ids', array() ) as $id ) {
			if ( is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) ) {
				self::tile( $id );
			}
		}
		foreach ( array_keys( $pop ) as $dbf ) {
			self::card( $cards[ $dbf ] );
		}
		foreach ( array_keys( $pop ) as $dbf ) {
			self::full( $cards[ $dbf ] );
		}
		foreach ( HS_Card_Library_Data::BG_KINDS as $info ) {
			foreach ( HS_Card_Library_Snapshot::bg_cards( $info[0] ) as $card ) {
				self::url( (string) ( $card['img'] ?? '' ) );
			}
		}
		$todo         = self::$wanted;
		self::$wanted = $shown;
		return array_diff_key( $todo, $miss, $jobs );
	}

	/**
	 * Download jobs in parallel rounds; a failed source moves on to the job's next source, and so does a card
	 * on a painted background. That one is kept only when no source has a better picture.
	 *
	 * @param array<string, string[]> $jobs  Key => sources.
	 * @param float                   $until Deadline.
	 * @param array<string, int>      $miss  Recent failures (unused sources are not retried).
	 * @return array{stored: array<string, true>, failed: array<string, int>}
	 */
	private static function fetch( array $jobs, float $until, array $miss ): array {
		$stored  = array();
		$failed  = array();
		$pending = array();
		$opaque  = array();
		foreach ( $jobs as $key => $sources ) {
			if ( ! isset( $miss[ $key ] ) ) {
				$pending[ $key ] = 0;
			}
		}
		while ( array() !== $pending && microtime( true ) < $until ) {
			$round = array_slice( $pending, 0, self::PARALLEL, true );
			$urls  = array();
			foreach ( $round as $key => $at ) {
				$urls[ $key ] = $jobs[ $key ][ $at ] ?? '';
			}
			foreach ( HS_Card_Library_Art_Files::download( $urls, array_merge( self::HOSTS, array( self::OWN_HOST ) ) ) as $key => $body ) {
				$at = $round[ $key ];
				unset( $pending[ $key ] );
				if ( '' !== $body && HS_Card_Library_Art_Frames::expected( $key, $urls[ $key ] ) && HS_Card_Library_Art_Frames::opaque( $body ) ) {
					$opaque[ $key ] ??= $body;
					$jobs[ $key ]     = HS_Card_Library_Art_Frames::with_provider( $jobs[ $key ], $at );
					$body             = '';
				}
				if ( '' !== $body && self::store( $key, $body ) ) {
					$stored[ $key ] = true;
				} elseif ( isset( $jobs[ $key ][ $at + 1 ] ) ) {
					$pending[ $key ] = $at + 1;
				} elseif ( isset( $opaque[ $key ] ) && self::store( $key, $opaque[ $key ] ) ) {
					$stored[ $key ] = true;
					HS_Card_Library_Art_Frames::later( $jobs[ $key ] );
				} else {
					$failed[ $key ] = time();
				}
			}
		}
		return array(
			'stored' => $stored,
			'failed' => $failed,
		);
	}

	/**
	 * Store a downloaded picture under its key (the table strip cropped from the square art).
	 *
	 * @param string $key  Cache key.
	 * @param string $body Downloaded bytes.
	 */
	private static function store( string $key, string $body ): bool {
		$base = self::base();
		return null !== $base && 1 === preg_match( self::KEY, $key ) && HS_Card_Library_Art_Files::store( $base[0] . '/' . self::file( $key ), $body, 't' === $key[0] ? self::STRIP : null );
	}
}
