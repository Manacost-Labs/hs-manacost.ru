<?php
/**
 * Battlegrounds strategy guides.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/** Public catalog overlay, separate editorial pins and a bounded background queue. */
final class Automation {
	public const HOOK   = 'hs_bg_strategies_guides';
	public const MANUAL = 'hs_bg_strategies_manual';
	public const STATUS = 'hs_bg_strategies_progress';
	private const LIVE  = 'hs_bg_strategies_generated';
	private const LOCK  = 'hs_bg_strategies_generating';
	private const DAILY = 8;

	/**
	 * Read the published version before applying editorial overrides.
	 *
	 * @param array<string,mixed> $data Bundled snapshot.
	 * @return array<string,mixed>
	 */
	public static function apply( array $data ): array {
		$live          = get_option( self::LIVE, array() );
		$data['cards'] = ( $live['cards'] ?? array() ) + $data['cards'];
		foreach ( $live['rows'] ?? array() as $slug => $row ) {
			if ( 'example' === ( $row['boards'][0]['code'] ?? '' ) ) {
				$recorded = Examples::recorded( $slug, $row, $data['cards'], $data['rows'][ $slug ]['boards'] ?? array() );
				if ( $recorded ) {
					$row['boards'] = $recorded;
				}
			}
			$data['rows'][ $slug ] = $row + ( $data['rows'][ $slug ] ?? array() );
		}
		foreach ( get_option( self::MANUAL, array() ) as $slug => $copy ) {
			if ( isset( $data['rows'][ $slug ] ) ) {
				$data['rows'][ $slug ] = array_intersect_key( $copy, Writer::FIELDS ) + $data['rows'][ $slug ];
			}
		}
		return $data;
	}

	/** Never send test-site data or duplicate jobs from the mirror. */
	private static function enabled(): bool {
		return 'production' === wp_get_environment_type()
			&& 'hs-manacost.ru' === wp_parse_url( home_url( '/' ), PHP_URL_HOST )
			&& ! ( defined( 'HS_BG_STRATEGIES_AI_DISABLED' ) && HS_BG_STRATEGIES_AI_DISABLED )
			&& ! ( defined( 'HS_BG_STRATEGIES_SYNC_DISABLED' ) && HS_BG_STRATEGIES_SYNC_DISABLED )
			&& ! ( defined( 'MANACOST_KOLODA_API_ENABLED' ) && ! MANACOST_KOLODA_API_ENABLED );
	}

	/** One shared production cron. */
	public static function schedule(): void {
		if ( self::enabled() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Reserve an independent lock before fetching public inputs or billing a draft. */
	public static function run(): void {
		if ( ! self::enabled() || ! class_exists( \Manacost_Koloda_API::class ) || get_transient( 'hs_bg_writer_cooldown' ) ) {
			return;
		}
		$now  = time();
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock && $lock <= $now - 600 ) {
			delete_option( self::LOCK );
		}
		if ( ! add_option( self::LOCK, $now, '', false ) ) {
			return;
		}
		try {
			self::scan( $now );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Scan public feeds every six hours while idle, including patch changes. Never send ratings to AI.
	 *
	 * @param int $now UTC timestamp.
	 */
	private static function scan( int $now ): void {
		$state = get_option( self::STATUS, array() );
		if ( $now < ( $state['next'] ?? 0 ) ) {
			return;
		}
		$key = Writer::key();
		if ( ! $key ) {
			self::status( $state, 'key' );
			return;
		}
		$feeds = Sources::read();
		$pool  = $feeds ? Library::pool() : array();
		if ( ! $pool ) {
			self::status( $state, 'feed' );
			return;
		}
		$patch   = \HS_BG_Strategies_Sync::fetch( '/api/patches', array( 'limit' => 1 ) );
		$version = $patch['patches'][0]['version'] ?? '';
		if ( is_string( $version ) && preg_match( '/^[0-9.]{3,30}$/D', $version ) ) {
			$state['patch'] = $version;
		}
		self::process( $feeds, $pool, $state, $key );
	}

	/**
	 * Select at most one changed guide per run.
	 *
	 * @param array<string,mixed> $feeds Public compositions.
	 * @param array<string,mixed> $pool Current minions.
	 * @param array<string,mixed> $state Last checkpoint.
	 * @param string              $key Runtime credential.
	 */
	public static function process( array $feeds, array $pool, array $state, string $key ): void {
		$catalog          = \HS_BG_Strategies::catalog();
		$base             = \HS_BG_Strategies::bundled();
		$live             = get_option( self::LIVE, array() );
		$pins             = get_option( self::MANUAL, array() );
		$rows             = Sources::candidates( $catalog['rows'], $feeds, $pool );
		$state['blocked'] = 0;
		$state['review']  = array();
		$state['retry']   = array_slice( $state['retry'] ?? array(), -256, null, true );
		foreach ( $rows as $slug => $row ) {
			if ( isset( $pins[ $slug ] ) ) {
				continue;
			}
			$facts  = Library::facts( $row, $pool );
			$before = $live['hashes'][ $slug ] ?? self::baseline( $base, $slug );
			$hash   = self::signature( $row, $facts );
			if ( $hash === $before ) {
				unset( $state['retry'][ $hash ] );
				continue;
			}
			if ( ! $facts || ! self::ready( $state, $hash ) ) {
				if ( ( $state['retry'][ $hash ]['attempts'] ?? 0 ) >= 3 ) {
					$state['review'][] = $slug;
				}
				++$state['blocked'];
				continue;
			}
			if ( ! self::reserve( $state, $hash ) ) {
				self::status( $state, 'limit' );
				return;
			}
			$result = self::publish( $slug, $row, $catalog, $pool, $key );
			if ( $result ) {
				$live['rows'][ $slug ]   = $result['row'];
				$live['hashes'][ $slug ] = $hash;
				$live['cards']           = $result['cards'] + ( $live['cards'] ?? array() );
				if ( update_option( self::LIVE, $live, false ) ) {
					unset( $state['retry'][ $hash ] );
					\HS_BG_Strategies_Sync::purge( true, array( $slug ) );
					self::status( $state, 'published' );
					return;
				}
			}
			self::status( $state, 'deferred' );
			return;
		}
		self::status( $state, $state['blocked'] ? 'blocked' : 'current' );
	}

	/**
	 * Compare against the bundled editorial revision before the first publication.
	 *
	 * @param array<string,mixed> $base Editorial catalog.
	 * @param string              $slug Route.
	 */
	private static function baseline( array $base, string $slug ): string {
		if ( ! isset( $base['rows'][ $slug ] ) ) {
			return '';
		}
		$row = $base['rows'][ $slug ];
		return self::signature( $row, Library::facts( $row, $base['cards'] ) );
	}

	/**
	 * Ignore ordering, provider dates and ranking fluctuations.
	 *
	 * @param array<string,mixed> $row Strategy.
	 * @param array<string,mixed> $facts Localized cards.
	 */
	private static function signature( array $row, array $facts ): string {
		$sets = array();
		foreach ( $row['sources'] as $src => $entry ) {
			sort( $entry['ids'] );
			sort( $entry['extra'] );
			$sets[ $src ] = array( $entry['id'], $entry['ids'], $entry['extra'] );
		}
		ksort( $sets );
		ksort( $facts );
		return hash( 'sha256', (string) wp_json_encode( array( $sets, $facts ) ) );
	}

	/**
	 * Back off between rejected drafts and stop after three attempts per revision.
	 *
	 * @param array<string,mixed> $state Checkpoint.
	 * @param string              $hash Input version.
	 */
	private static function ready( array $state, string $hash ): bool {
		$retry = $state['retry'][ $hash ] ?? array();
		return ! $retry || ( $retry['attempts'] < 3 && $retry['at'] <= time() );
	}

	/**
	 * Persist before billing so a timeout cannot replay the same job immediately.
	 *
	 * @param array<string,mixed> $state Checkpoint.
	 * @param string              $hash Input version.
	 */
	private static function reserve( array &$state, string $hash ): bool {
		$today = gmdate( 'Y-m-d' );
		$count = ( $state['day'] ?? '' ) === $today ? $state['count'] : 0;
		if ( $count >= self::DAILY ) {
			return false;
		}
		$retry                   = $state['retry'][ $hash ] ?? array();
		$attempts                = ( $retry['attempts'] ?? 0 ) + 1;
		$state['day']            = $today;
		$state['count']          = $count + 1;
		$state['retry'][ $hash ] = array(
			'attempts' => $attempts,
			'at'       => time() + 6 * HOUR_IN_SECONDS,
		);
		return update_option( self::STATUS, $state, false );
	}

	/**
	 * Assemble a complete verified entry before touching the published catalog.
	 *
	 * @param string              $slug Route.
	 * @param array<string,mixed> $row Candidate.
	 * @param array<string,mixed> $catalog Current catalog.
	 * @param array<string,mixed> $pool Minions.
	 * @param string              $key Runtime credential.
	 * @return array<string,mixed>
	 */
	private static function publish( string $slug, array $row, array $catalog, array $pool, string $key ): array {
		$others = $catalog['rows'];
		unset( $others[ $slug ] );
		$ids  = array_merge( ...array_column( $row['sources'], 'ids' ) );
		$free = array_diff( $ids, array_column( $others, 'portrait' ) );
		if ( ! $free ) {
			return array();
		}
		$facts = Library::facts( $row, $pool );
		$copy  = Writer::draft( $key, $row['tribe'], $facts );
		if ( ! $copy || in_array( $copy['title'], array_column( $others, 'title' ), true ) || ! Writer::approve( $key, $facts, $copy ) ) {
			return array();
		}
		$cards = Library::assets( $facts, $pool, $catalog['cards'] );
		if ( ! $cards || isset( get_option( self::MANUAL, array() )[ $slug ] ) ) {
			return array();
		}
		$row['portrait'] = in_array( $row['portrait'] ?? '', $free, true ) ? $row['portrait'] : reset( $free );
		$row['cover']    = $cards[ $row['portrait'] ]['art'];
		$row['boards']   = Examples::boards( $row, $cards + $catalog['cards'], $catalog['rows'][ $slug ] ?? array() );
		$row             = $copy + array_intersect_key( $row, array_flip( array( 'game', 'tribe', 'alias', 'portrait', 'cover', 'boards', 'sources' ) ) );
		return compact( 'row', 'cards' );
	}

	/**
	 * Save aggregate status and the next scan time.
	 *
	 * @param array<string,mixed> $state Checkpoint.
	 * @param string              $result Redacted outcome.
	 */
	private static function status( array $state, string $result ): void {
		$state['result']  = $result;
		$state['checked'] = time();
		$state['next']    = time() + ( 'current' === $result ? 6 : 1 ) * HOUR_IN_SECONDS;
		update_option( self::STATUS, $state, false );
	}
}
