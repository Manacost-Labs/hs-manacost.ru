<?php
/**
 * Battlegrounds strategy guides.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/** Current localized Battlegrounds minions, independent of the model. */
final class Library {
	/**
	 * Require a complete, consistent set of pages.
	 *
	 * @return array<string,mixed>
	 */
	public static function pool(): array {
		$cards = array();
		$total = 0;
		for ( $page = 1; $page <= 10; ++$page ) {
			$data  = \HS_BG_Strategies_Sync::fetch(
				'/api/v1/cards',
				array(
					'in_pool'   => 1,
					'card_type' => 'minion',
					'per_page'  => 100,
					'page'      => $page,
				)
			);
			$meta  = $data['pagination'] ?? array();
			$total = $total ? $total : ( $meta['total'] ?? 0 );
			if ( ! $total || ( $meta['total'] ?? null ) !== $total || ( $meta['page'] ?? null ) !== $page || ! is_array( $data['data'] ?? null ) ) {
				break;
			}
			$cards += self::normalize( $data['data'] );
			if ( ( $meta['total_pages'] ?? 0 ) === $page ) {
				return count( $cards ) === $total ? $cards : array();
			}
		}
		return array();
	}

	/**
	 * Extract Russian text and current base characteristics.
	 *
	 * @param array<mixed> $items Current minions.
	 * @return array<string,mixed>
	 */
	public static function normalize( array $items ): array {
		$cards = array();
		foreach ( $items as $item ) {
			$id   = $item['card_id'] ?? '';
			$name = $item['name']['ru'] ?? '';
			$raw  = $item['text_ru'] ?? '';
			if ( ! is_string( $id ) || ! preg_match( '/^[a-zA-Z0-9_]{2,64}$/D', $id ) || ! is_string( $name ) || ! is_string( $raw ) ) {
				continue;
			}
			$parts        = preg_split( '/\R(?:Механики|EN):/u', $raw );
			$cards[ $id ] = array(
				'name' => wp_strip_all_tags( $name ),
				'text' => \HS_BG_Timewarp_Card::text( $parts[0] ?? '' ),
				'tier' => $item['tavern_tier'] ?? null,
				'atk'  => $item['attack'] ?? null,
				'hp'   => $item['health'] ?? null,
			);
		}
		return $cards;
	}

	/**
	 * Core sets first, then supporting cards. Order, ratings and sample sizes never trigger generation.
	 *
	 * @param array<string,mixed> $row Strategy.
	 * @param array<string,mixed> $cards Available minions.
	 * @return array<string,mixed>
	 */
	public static function facts( array $row, array $cards ): array {
		$facts = array();
		foreach ( array( 'ids', 'extra' ) as $role ) {
			foreach ( $row['sources'] as $entry ) {
				foreach ( $entry[ $role ] as $id ) {
					$card = $cards[ $id ] ?? null;
					if ( ! self::complete( $card ) ) {
						return array();
					}
					$facts[ $id ] ??= array( $role, $card['name'], $card['text'], $card['tier'], $card['atk'], $card['hp'] );
				}
			}
		}
		return $facts;
	}

	/**
	 * Never present absent stats or untranslated effects to the writer as facts.
	 *
	 * @param array<string,mixed>|null $card Current minion.
	 */
	private static function complete( ?array $card ): bool {
		return is_int( $card['tier'] ?? null ) && $card['tier'] >= 1 && $card['tier'] <= 7
			&& is_int( $card['atk'] ?? null ) && $card['atk'] >= 0
			&& is_int( $card['hp'] ?? null ) && $card['hp'] > 0
			&& preg_match( '/[а-яё]/iu', $card['name'] ?? '' ) && preg_match( '/[а-яё]/iu', $card['text'] ?? '' );
	}

	/**
	 * Store only the cards used by published entries. Keep first-party art for the PNG canvas.
	 *
	 * @param array<string,mixed> $facts Relevant IDs.
	 * @param array<string,mixed> $pool Current minions.
	 * @param array<string,mixed> $known Catalog.
	 * @return array<string,mixed>
	 */
	public static function assets( array $facts, array $pool, array $known ): array {
		$result = array();
		foreach ( $facts as $id => $fact ) {
			$card         = $pool[ $id ];
			$old          = $known[ $id ] ?? array();
			$card['art']  = $old['art'] ?? self::image( $id, 'webp' );
			$card['full'] = ! empty( $old['full'] ) && ! array_diff_assoc( $pool[ $id ], $old ) ? $old['full'] : self::image( $id, 'png' );
			if ( ! $card['art'] || ! $card['full'] ) {
				return array();
			}
			$result[ $id ] = $card;
		}
		return $result;
	}

	/**
	 * Fixed host and content-addressed paths only. Never fetch images on a page request.
	 *
	 * @param string $id Validated card identifier.
	 * @param string $format Format.
	 */
	private static function image( string $id, string $format ): string {
		$url      = 'png' === $format ? \HS_BG_Games_Render::card_image( $id, 256 ) : \HS_BG_Games_Render::art( $id );
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 4,
				'redirection'         => 0,
				'limit_response_size' => 524288,
			)
		);
		$bytes    = wp_remote_retrieve_body( $response );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! $bytes || strlen( $bytes ) >= 524288 ) {
			return '';
		}
		$info = getimagesizefromstring( $bytes );
		if ( ( $info['mime'] ?? '' ) !== 'image/' . $format || 256 !== $info[0] || $info[1] > 512 ) {
			return '';
		}
		$uploads = wp_get_upload_dir();
		$path    = 'hs-bg-strategies/' . hash( 'sha256', $bytes ) . '.' . $format;
		$file    = $uploads['basedir'] . '/' . $path;
		if ( $uploads['error'] || ! wp_mkdir_p( dirname( $file ) ) ) {
			return '';
		}
		if ( ! is_file( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Immutable public artwork outside the release.
			if ( strlen( $bytes ) !== file_put_contents( $file, $bytes, LOCK_EX ) ) {
				wp_delete_file( $file );
				return '';
			}
		}
		return hash_file( 'sha256', $file ) === hash( 'sha256', $bytes ) ? $path : '';
	}
}
