<?php
/**
 * Import full cosmetic records outside page requests.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A separate manifest for each kind lets a failed feed keep its last good version. */
trait HS_Cosmetics_Sync {
	/** Schedule on first use. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( 'hs_cosmetics_sync' ) && ! self::disabled() ) {
			wp_schedule_event( time() + 60, 'twicedaily', 'hs_cosmetics_sync' );
		}
	}

	/** React to a switch without affecting other tools. */
	public static function switched(): void {
		wp_clear_scheduled_hook( 'hs_cosmetics_sync' );
		wp_clear_scheduled_hook( 'hs_cosmetics_translate' );
		foreach ( array_keys( HS_Cosmetics_Data::KINDS ) as $kind ) {
			self::purge( $kind, array_keys( HS_Cosmetics_Data::snapshot( $kind )['items'] ?? array() ) );
		}
	}

	/**
	 * Invalidate only affected URLs on both domains.
	 *
	 * @param string                $kind Collection.
	 * @param array<int,int|string> $ids Changed details.
	 */
	private static function purge( string $kind, array $ids ): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$base  = '/cosmetics/' . $kind . '/';
		$paths = array( $base, '/sitemap-cosmetics.xml' );
		if ( 'heroes' === $kind ) {
			$paths[] = '/cosmetics/';
		}
		foreach ( $ids as $id ) {
			$paths[] = $base . $id . '/';
		}
		$urls = array();
		foreach ( $paths as $path ) {
			$urls[] = home_url( $path );
			if ( 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
				$urls[] = 'https://hs-manacost.com' . $path;
			}
		}
		rocket_clean_files( $urls );
	}

	/** Cron entry point. */
	public static function sync(): void {
		if ( self::disabled() || get_transient( 'hs_cosmetics_lock' ) ) {
			return;
		}
		set_transient( 'hs_cosmetics_lock', 1, 900 );
		try {
			$stats = array();
			foreach ( array_keys( HS_Cosmetics_Data::KINDS ) as $kind ) {
				$stats[ $kind ] = self::import( $kind );
			}
			self::queue_names();
			do_action( 'hs_cosmetics_sync_result', $stats );
		} finally {
			delete_transient( 'hs_cosmetics_lock' );
		}
	}

	/**
	 * Read and validate all pages of one catalogue.
	 *
	 * @param string $kind Collection.
	 */
	private static function import( string $kind ): bool {
		$old       = HS_Cosmetics_Data::snapshot( $kind );
		$path      = '/api/v1/' . ( 'heroes' === $kind ? 'hero-skins' : $kind );
		$pages     = 1;
		$items     = array();
		$chunks    = array();
		$relations = array();
		$total     = 0;
		$fetched   = time();
		for ( $page = 1; $page <= $pages; ++$page ) {
			$result = Manacost_Koloda_API::get(
				$path,
				array(
					'page'     => $page,
					'per_page' => 25,
				),
				300
			);
			if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
				return false;
			}
			$body    = $result['data'] ?? array();
			$fetched = min( $fetched, (int) ( $result['fetched_at'] ?? 0 ) );
			if ( 1 === $page ) {
				$pages = (int) ( $body['pagination']['total_pages'] ?? 0 );
				$total = (int) ( $body['pagination']['total'] ?? 0 );
				if ( 'coins' === $kind ) {
					$relations = self::relations( $body['relations'] ?? $body['data'][0] ?? null );
				}
			}
			if ( ! self::valid_page( $body, $page, $pages, $total ) || ! self::collect( $kind, $body['data'], $items, $chunks, $old ) ) {
				return false;
			}
		}
		if ( count( $items ) !== $total || $fetched < ( $old['fetched'] ?? 1 ) ) {
			return false;
		}
		uasort( $items, static fn( $a, $b ) => array( $b['date'], $b['created'], $b['dbf'], $b['id'] ) <=> array( $a['date'], $a['created'], $a['dbf'], $a['id'] ) );
		return self::publish( $kind, compact( 'items', 'fetched', 'relations' ), $chunks, $old );
	}

	/**
	 * Reject partial, inconsistent or excessive pagination.
	 *
	 * @param mixed $body Provider envelope.
	 * @param int   $page Requested page.
	 * @param int   $pages Expected page count.
	 * @param int   $total Expected item count.
	 */
	private static function valid_page( $body, int $page, int $pages, int $total ): bool {
		$meta = $body['pagination'] ?? array();
		return $pages > 0 && $pages <= 80 && (int) ceil( $total / 25 ) === $pages
			&& ( $meta['page'] ?? 0 ) === $page
			&& ( $meta['total'] ?? 0 ) === $total
			&& ( $meta['total_pages'] ?? 0 ) === $pages
			&& is_array( $body['data'] ?? null )
			&& count( $body['data'] ) === min( 25, $total - 25 * ( $page - 1 ) );
	}

	/**
	 * Retain the two shared relationship lists.
	 *
	 * @param mixed $source Relation lists shared by all coins.
	 * @return array<string,mixed>
	 */
	private static function relations( $source ): array {
		return array_intersect_key(
			(array) $source,
			array(
				'generated_by_cards' => 1,
				'related_cards'      => 1,
			)
		);
	}

	/**
	 * Validate a complete page before staging detail records.
	 *
	 * @param string                 $kind Kind.
	 * @param array<int,mixed>       $rows API page.
	 * @param array<array-key,mixed> $items Compact index.
	 * @param array<string,mixed>    $chunks Content-addressed detail batches.
	 * @param array<string,mixed>    $old Previous snapshot.
	 */
	private static function collect( string $kind, array $rows, array &$items, array &$chunks, array $old ): bool {
		$batch = array();
		foreach ( $rows as $row ) {
			$item = is_array( $row ) ? HS_Cosmetics_Data::summary( $kind, $row ) : array();
			if ( ! $item || isset( $items[ $item['id'] ] ) ) {
				return false;
			}
			$id = $item['id'];
			if ( $item['updated'] < ( $old['items'][ $id ]['updated'] ?? '' ) ) {
				return false;
			}
			$batch[ $id ]   = array_intersect_key( $row, array_flip( array( 'health', 'character', 'actor', 'artist', 'categories', 'images', 'gallery', 'sounds', 'text', 'flavor' ) ) );
			$item['digest'] = hash( 'sha256', (string) wp_json_encode( $batch[ $id ] ) );
			$items[ $id ]   = $item;
		}
		$name            = 'hs_cosmetics_detail_' . hash( 'sha256', (string) wp_json_encode( $batch ) );
		$chunks[ $name ] = $batch;
		foreach ( array_keys( $batch ) as $id ) {
			$items[ $id ]['chunk'] = $name;
		}
		return true;
	}

	/**
	 * Switch the index only after every detail batch is available.
	 *
	 * @param string              $kind Kind.
	 * @param array<string,mixed> $next New snapshot.
	 * @param array<string,mixed> $chunks Detail options.
	 * @param array<string,mixed> $old Previous snapshot.
	 */
	private static function publish( string $kind, array $next, array $chunks, array $old ): bool {
		$previous = $old['items'] ?? array();
		$held     = array_unique( array_column( $previous, 'chunk' ) );
		foreach ( $chunks as $key => $chunk ) {
			if ( ! update_option( $key, $chunk, false ) && get_option( $key ) !== $chunk ) {
				return false;
			}
		}
		if ( ! update_option( 'hs_cosmetics_' . $kind, $next, false ) && get_option( 'hs_cosmetics_' . $kind ) !== $next ) {
			return false;
		}
		foreach ( array_diff( $held, array_keys( $chunks ) ) as $key ) {
			if ( is_string( $key ) && preg_match( '/^hs_cosmetics_detail_[a-f0-9]{64}$/D', $key ) ) {
				delete_option( $key );
			}
		}
		$changed = array();
		foreach ( $previous + $next['items'] as $id => $_item ) {
			$before = $previous[ $id ] ?? array();
			$after  = $next['items'][ $id ] ?? array();
			unset( $before['chunk'], $after['chunk'] );
			if ( $before !== $after ) {
				$changed[] = $id;
			}
		}
		if ( $changed || ( $old['relations'] ?? array() ) !== $next['relations'] ) {
			self::purge( $kind, $previous ? $changed : array() );
		}
		return true;
	}

	/** Translate in small follow-up jobs instead of hundreds of requests per refresh. */
	private static function queue_names(): void {
		if ( ! wp_next_scheduled( 'hs_cosmetics_translate' ) && ! self::disabled() ) {
			wp_schedule_single_event( time() + 60, 'hs_cosmetics_translate' );
		}
	}

	/** Only constructed cards carry localized names for most hero skins. */
	public static function translate(): void {
		if ( self::disabled() ) {
			return;
		}
		$names   = (array) get_option( 'hs_cosmetics_names', array() );
		$rows    = HS_Cosmetics_Data::snapshot( 'heroes' )['items'] ?? array();
		$pending = array_diff_key( array_filter( $rows, static fn( $row ) => ! $row['name'] ), $names );
		$changed = array();
		foreach ( array_slice( $pending, 0, 15, true ) as $id => $row ) {
			$response = Manacost_Koloda_API::get( '/api/v1/constructed-cards/' . $id, array(), 300 );
			if ( is_wp_error( $response ) ) {
				if ( 'koloda_http_404' !== $response->get_error_code() ) {
					break;
				}
				$names[ $id ] = '';
				continue;
			}
			$card = $response['data']['data'] ?? array();
			if ( ( $card['card_id'] ?? '' ) !== $id ) {
				continue;
			}
			$names[ $id ] = HS_Cosmetics_Data::text( $card['name']['ru'] ?? '' );
			if ( '' !== $names[ $id ] ) {
				$changed[] = $id;
			}
		}
		if ( $pending && update_option( 'hs_cosmetics_names', $names, false ) ) {
			self::purge( 'heroes', $changed );
			if ( count( $pending ) > 15 ) {
				self::queue_names();
			}
		}
	}
}
