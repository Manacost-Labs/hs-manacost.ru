<?php
/**
 * Missing constructed cards from the public Manacost catalog.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only the background rebuild fetches these pages, after all Koloda sources. */
final class HS_Card_Library_Supplement {

	/**
	 * Fail closed on truncated pages. The sync job retries this page on the next pass.
	 *
	 * @param string $mode Constructed format.
	 * @param int    $page One-based page.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function fetch( string $mode, int $page ) {
		$url      = 'https://api.hs-manacost.ru/v1/cards?collectible=true&sort=dbf&per_page=200&mode=' . rawurlencode( $mode ) . '&page=' . $page;
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 4194304,
			)
		);
		if ( is_wp_error( $response ) || 200 !== $response['response']['code'] ) {
			return new WP_Error( 'cards_api_unavailable' );
		}
		$data  = json_decode( (string) $response['body'], true );
		$meta  = $data['pagination'] ?? array();
		$total = $meta['total'] ?? 0;
		if ( ! is_int( $total ) || $total < 1 || ( $meta['page'] ?? 0 ) !== $page || ( $meta['per_page'] ?? 0 ) !== 200
			|| ( $meta['total_pages'] ?? 0 ) !== (int) ceil( $total / 200 ) || ! is_array( $data['data'] ?? null )
			|| count( $data['data'] ) !== min( 200, $total - 200 * ( $page - 1 ) ) ) {
			return new WP_Error( 'cards_api_incomplete' );
		}
		return array( 'data' => $data );
	}

	/**
	 * Respect both existing keys, including duplicates in this page or the other format.
	 *
	 * @param array<string, mixed> $job Import checkpoint.
	 * @param array<mixed>         $rows API page.
	 * @param string               $mode Requested format.
	 * @return array<string, mixed>
	 */
	public static function append( array $job, array $rows, string $mode ): array {
		$items = array();
		$seen  = array();
		foreach ( $rows as $row ) {
			if ( ! self::eligible( $row, $mode ) ) {
				continue;
			}
			$row['card_id'] = $row['id'] ?? null;
			$identity       = HS_Card_Library_Parse::identity( $row );
			if ( ! $identity ) {
				continue;
			}
			list( $id, $dbf ) = $identity;
			$key              = strtoupper( $id );
			if ( isset( $job['ids'][ $key ] ) || isset( $job['cards']['index'][ $dbf ] ) || isset( $seen[ $key ] ) || isset( $items[ $dbf ] ) ) {
				continue;
			}
			$formats            = $row['formats'];
			$row['card_type']   = array( 'slug' => $row['type'] ?? '' );
			$row['card_set']    = $row['set'] ?? '';
			$row['mana_cost']   = $row['cost'] ?? null;
			$row['minion_type'] = $row['races'][0] ?? null;
			$row['formats']     = array( array( 'slug' => 'wild' ) );
			if ( in_array( 'standard', $formats, true ) ) {
				$row['formats'][] = array( 'slug' => 'standard' );
			}
			$item = HS_Card_Library_Parse::constructed( $row );
			if ( null !== $item ) {
				$items[ $dbf ] = $item;
				$seen[ $key ]  = true;
			}
		}
		$job['added'] = ( $job['added'] ?? 0 ) + count( $items );
		return HS_Card_Library_Build::add_cards( $job, array_values( $items ) );
	}

	/**
	 * Keep only playable constructed rows in the requested format.
	 *
	 * @param mixed  $row API candidate.
	 * @param string $mode Requested format.
	 */
	private static function eligible( $row, string $mode ): bool {
		return is_array( $row ) && true === ( $row['collectible'] ?? false )
			&& null === ( $row['battlegrounds'] ?? null ) && 'BATTLEGROUNDS' !== ( $row['set'] ?? '' )
			&& is_array( $row['formats'] ?? null ) && in_array( $mode, $row['formats'], true );
	}

	/**
	 * Report only committed additions.
	 *
	 * @param bool                 $published Successful catalog commit.
	 * @param array<string, mixed> $job Import checkpoint.
	 */
	public static function report( bool $published, array $job ): void {
		if ( $published && isset( $job['added'] ) ) {
			error_log( 'hs-card-library supplement added ' . (int) $job['added'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- One aggregate count per published catalog.
		}
	}
}
