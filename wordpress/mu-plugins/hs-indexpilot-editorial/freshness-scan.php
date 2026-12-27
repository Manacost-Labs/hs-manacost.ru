<?php
/**
 * Local patch matching. Never render shortcodes or request remote card data.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolve editor input against the local card and archetype dictionaries.
 *
 * @phpstan-type Task array{title:string, reasons:list<string>, views:int|null}
 */
final class HS_IndexPilot_Freshness_Scan {
	/**
	 * Normalize one name or identifier per line.
	 *
	 * @param string $text Editor input.
	 * @return list<string>
	 */
	public static function lines( string $text ): array {
		$lines = array_map( 'trim', explode( "\n", $text ) );
		return array_values( array_unique( array_diff( $lines, array( '' ) ) ) );
	}

	/**
	 * Associate every alias with its source reason.
	 *
	 * @param string[] $cards Changed cards.
	 * @param string[] $archetypes Changed archetypes.
	 * @return array<string,list<string>>
	 */
	private static function aliases( array $cards, array $archetypes ): array {
		$aliases = array();
		foreach ( $cards as $card ) {
			$aliases[ 'Карта — ' . $card ] = array( $card );
		}
		foreach ( $archetypes as $name ) {
			$aliases[ 'Архетип — ' . $name ] = array( $name );
		}
		if ( ! class_exists( 'HS_Archetypes_Data' ) ) {
			return $aliases;
		}
		$lookup = array_flip( array_map( 'mb_strtolower', $cards ) );
		foreach ( HS_Archetypes_Data::cards() as $row ) {
			$id   = (string) ( $row[0] ?? '' );
			$name = (string) ( $row[1] ?? '' );
			$key  = $lookup[ mb_strtolower( $id ) ] ?? $lookup[ mb_strtolower( $name ) ] ?? null;
			if ( null !== $key && '' !== $id && '' !== $name ) {
				$label             = 'Карта — ' . $cards[ $key ];
				$aliases[ $label ] = array_values( array_unique( array_merge( $aliases[ $label ], array( $id, $name ) ) ) );
			}
		}
		foreach ( array( 'standard', 'wild' ) as $format ) {
			$aliases = self::archetypes( $aliases, $archetypes, $format );
		}
		return $aliases;
	}

	/**
	 * Older articles may use the saved translation instead of today's public name.
	 *
	 * @param array<string,list<string>> $aliases Labels and lookup terms.
	 * @param string[]                   $archetypes Changed archetypes.
	 * @param string                     $format Game format.
	 * @return array<string,list<string>>
	 */
	private static function archetypes( array $aliases, array $archetypes, string $format ): array {
		$lookup = array_flip( array_map( 'mb_strtolower', $archetypes ) );
		$stored = HS_Archetypes_Data::index()['formats'][ $format ]['items'] ?? array();
		foreach ( HS_Archetypes_Data::items( $format ) as $slug => $item ) {
			$names = array( (string) $slug );
			foreach ( array( $item['name'] ?? '', $item['en'] ?? '', $stored[ $slug ]['name'] ?? '' ) as $name ) {
				if ( is_string( $name ) && '' !== $name && ! in_array( $name, $names, true ) ) {
					$names[] = $name;
				}
			}
			foreach ( $names as $alias ) {
				$key = $lookup[ mb_strtolower( $alias ) ] ?? null;
				if ( null !== $key ) {
					$label             = 'Архетип — ' . $archetypes[ $key ];
					$aliases[ $label ] = array_values( array_unique( array_merge( $aliases[ $label ], $names ) ) );
				}
			}
		}
		return $aliases;
	}

	/**
	 * Match complete words, including Cyrillic and card IDs in stored markup.
	 *
	 * @param string                     $text Raw title and content.
	 * @param array<string,list<string>> $aliases Labels and lookup terms.
	 * @return list<string>
	 */
	private static function reasons( string $text, array $aliases ): array {
		$reasons = array();
		foreach ( $aliases as $reason => $terms ) {
			foreach ( $terms as $term ) {
				if ( preg_match( '/(?<![\pL\pN_])' . preg_quote( $term, '/' ) . '(?![\pL\pN_])/iu', $text ) ) {
					$reasons[] = $reason;
					break;
				}
			}
		}
		return $reasons;
	}

	/**
	 * Explicit scan only. Use WordPress bulk meta priming for traffic.
	 *
	 * @param string[] $cards Changed cards.
	 * @param string[] $archetypes Changed archetypes.
	 * @return array<int,Task>
	 */
	public static function run( array $cards, array $archetypes ): array {
		$aliases  = self::aliases( $cards, $archetypes );
		$articles = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => 100,
				'orderby'                => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'update_post_term_cache' => false,
				'update_post_meta_cache' => true,
			)
		);
		$tasks    = array();
		foreach ( $articles as $article ) {
			$reasons = self::reasons( $article->post_title . "\n" . $article->post_content, $aliases );
			if ( ! $reasons ) {
				continue;
			}
			$views                 = get_post_meta( $article->ID, 'post_views_count', true );
			$tasks[ $article->ID ] = array(
				'title'   => $article->post_title,
				'reasons' => $reasons,
				'views'   => is_numeric( $views ) ? max( 0, (int) $views ) : null,
			);
		}
		return $tasks;
	}
}
