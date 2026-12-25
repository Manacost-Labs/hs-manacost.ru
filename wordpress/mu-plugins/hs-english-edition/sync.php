<?php
/**
 * English edition: background reading of the list of translations.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: reads the list every 15 minutes and drops cached copies of the articles whose
 * translation changed. Page views only read the stored list; they never call manacost.net.
 *
 * @phpstan-type State array{articles: array<int, string>, skipped: int, purge: list<int>, doubt: array{hash: string, times: int}, updated: int, checked: int, error: string, failing: int, reported: int}
 */
final class HS_English_Edition_Sync {

	public const HOOK     = 'hs_english_edition_sync';
	public const OPTION   = 'hs_english_edition';
	public const SCHEDULE = 'hs_english_edition_quarter';

	private const SOURCE    = 'https://manacost.net/originals.json';
	private const TIMEOUT   = 5;
	private const MAX_BYTES = 524288;
	private const TRUST     = 4;
	private const PORTION   = 20;
	private const LASTING   = HOUR_IN_SECONDS;
	private const REPEAT    = 6 * HOUR_IN_SECONDS;
	private const HOSTS     = array( 'hs-manacost.ru', 'hs-manacost.com' );

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes: a withdrawn translation must not stay linked for long.
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * Quarter-hour interval.
	 *
	 * @param mixed $schedules Registered schedules.
	 * @return mixed
	 */
	public static function schedules( $schedules ) {
		if ( is_array( $schedules ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => 'Every 15 minutes (English edition)',
			);
		}
		return $schedules;
	}

	/** Book the recurring job. */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/** Cron entry point. */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Address of the English translation of an article.
	 *
	 * @param int $post_id Post id.
	 * @return string Address, or an empty string.
	 */
	public static function url( int $post_id ): string {
		$state    = get_option( self::OPTION );
		$articles = is_array( $state ) ? ( $state['articles'] ?? null ) : null;
		$url      = is_array( $articles ) ? ( $articles[ $post_id ] ?? '' ) : '';
		return HS_English_Edition_Map::is_address( $url ) ? $url : '';
	}

	/**
	 * One bounded pass: read the list, store it, drop cached copies of a portion of articles.
	 *
	 * @return array{articles: int, skipped: int, changed: int, purged: int, queued: int, error: string}
	 */
	public static function run(): array {
		$state            = self::state();
		$state['checked'] = time();
		$changed          = array();
		$answer           = self::fetch();
		if ( is_string( $answer ) ) {
			// Keep the stored list: a failed reading never removes a link.
			$state['error'] = $answer;
		} else {
			$state['skipped'] = $answer['skipped'];
			if ( self::is_doubtful( $state, $answer['articles'] ) ) {
				$state['error'] = 'shrunk';
			} else {
				$changed           = HS_English_Edition_Map::changed( $state['articles'], $answer['articles'] );
				$state['articles'] = $answer['articles'];
				$state['doubt']    = self::no_doubt();
				$state['error']    = '';
				if ( array() !== $changed ) {
					$state['updated'] = $state['checked'];
					$state['purge']   = array_values( array_unique( array_merge( $state['purge'], $changed ) ) );
				}
			}
		}
		$state = self::report( $state );
		// The new list goes first: a page rebuilt right after its copy is dropped must already see it.
		self::save( $state );

		$purged = 0;
		if ( array() !== $state['purge'] ) {
			$purged         = self::purge( array_slice( $state['purge'], 0, self::PORTION ) );
			$state['purge'] = array_slice( $state['purge'], self::PORTION );
			self::save( $state );
		}

		$stats = array(
			'articles' => count( $state['articles'] ),
			'skipped'  => $state['skipped'],
			'changed'  => count( $changed ),
			'purged'   => $purged,
			'queued'   => count( $state['purge'] ),
			'error'    => $state['error'],
		);
		do_action( 'hs_english_edition_sync_result', $stats );
		return $stats;
	}

	/**
	 * Read the published list.
	 *
	 * @return array{articles: array<int, string>, skipped: int}|string The list, or a short error code.
	 */
	private static function fetch() {
		$response = wp_safe_remote_get(
			self::SOURCE,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'Mozilla/5.0 (compatible; hs-manacost-english-edition/1.0)',
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'http_error';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return 'http_' . $code;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BYTES ) {
			return 'too_large';
		}
		return HS_English_Edition_Map::parse( $body ) ?? 'malformed';
	}

	/**
	 * Tell the PHP log about a problem that lasts: an hour of failed readings or skipped entries,
	 * then once per six hours. A short failure mends itself and stays quiet.
	 *
	 * @param array<string, mixed> $state State after a reading.
	 * @phpstan-param State $state
	 * @return State
	 */
	private static function report( array $state ): array {
		if ( '' === $state['error'] && 0 === $state['skipped'] ) {
			$state['failing'] = 0;
			return $state;
		}
		if ( 0 === $state['failing'] ) {
			$state['failing'] = $state['checked'];
		}
		if ( $state['checked'] - $state['failing'] >= self::LASTING && $state['checked'] - $state['reported'] >= self::REPEAT ) {
			$state['reported'] = $state['checked'];
			$line              = sprintf(
				'hs-english-edition: error=%s skipped=%d kept=%d since %s UTC',
				'' === $state['error'] ? 'none' : $state['error'],
				$state['skipped'],
				count( $state['articles'] ),
				gmdate( 'Y-m-d H:i', $state['failing'] )
			);
			error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a lasting failure must reach the server log, not only the stored state.
		}
		return $state;
	}

	/**
	 * Whether a list that lost most of its articles still has to prove itself. The same answer
	 * is trusted after four readings; failed requests between them neither help nor hurt.
	 *
	 * @param array<string, mixed> $state  Stored state; the count of repeats is updated.
	 * @param array<int, string>   $answer New list.
	 * @phpstan-param State $state
	 */
	private static function is_doubtful( array &$state, array $answer ): bool {
		if ( ! HS_English_Edition_Map::shrinks( $state['articles'], $answer ) ) {
			return false;
		}
		$hash           = md5( (string) wp_json_encode( $answer ) );
		$times          = $hash === $state['doubt']['hash'] ? $state['doubt']['times'] + 1 : 1;
		$state['doubt'] = array(
			'hash'  => $hash,
			'times' => $times,
		);
		return $times < self::TRUST;
	}

	/**
	 * Drop WP Rocket copies of articles on both public hosts.
	 *
	 * @param int[] $post_ids Articles.
	 * @return int Articles that have a public page.
	 */
	private static function purge( array $post_ids ): int {
		$lists = array_filter( array_map( array( self::class, 'addresses' ), $post_ids ) );
		if ( array() !== $lists && function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( array_merge( ...array_values( $lists ) ) );
		}
		return count( $lists );
	}

	/**
	 * Public addresses of an article; none for a draft or a deleted post.
	 *
	 * @param int $post_id Post id.
	 * @return list<string>
	 */
	private static function addresses( int $post_id ): array {
		$url = 'publish' === get_post_status( $post_id ) ? get_permalink( $post_id ) : false;
		if ( ! is_string( $url ) ) {
			return array();
		}
		if ( ! in_array( wp_parse_url( $url, PHP_URL_HOST ), self::HOSTS, true ) ) {
			return array( $url );
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return array_map( static fn( string $host ): string => 'https://' . $host . $path, self::HOSTS );
	}

	/**
	 * Stored state; damaged parts are dropped instead of reaching a page.
	 *
	 * @return State
	 */
	private static function state(): array {
		$state    = get_option( self::OPTION );
		$state    = is_array( $state ) ? $state : array();
		$articles = is_array( $state['articles'] ?? null ) ? $state['articles'] : array();
		$articles = array_filter( $articles, array( HS_English_Edition_Map::class, 'is_address' ) );
		$doubt    = is_array( $state['doubt'] ?? null ) ? $state['doubt'] + self::no_doubt() : self::no_doubt();
		return array(
			'articles' => array_filter( $articles, 'is_int', ARRAY_FILTER_USE_KEY ),
			'skipped'  => (int) ( $state['skipped'] ?? 0 ),
			'purge'    => array_values( array_filter( is_array( $state['purge'] ?? null ) ? $state['purge'] : array(), 'is_int' ) ),
			'doubt'    => array(
				'hash'  => (string) $doubt['hash'],
				'times' => (int) $doubt['times'],
			),
			'updated'  => (int) ( $state['updated'] ?? 0 ),
			'checked'  => (int) ( $state['checked'] ?? 0 ),
			'error'    => (string) ( $state['error'] ?? '' ),
			'failing'  => (int) ( $state['failing'] ?? 0 ),
			'reported' => (int) ( $state['reported'] ?? 0 ),
		);
	}

	/**
	 * No doubtful answer seen.
	 *
	 * @return array{hash: string, times: int}
	 */
	private static function no_doubt(): array {
		return array(
			'hash'  => '',
			'times' => 0,
		);
	}

	/**
	 * Store the state outside autoload.
	 *
	 * @param array<string, mixed> $state State.
	 * @phpstan-param State $state
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
