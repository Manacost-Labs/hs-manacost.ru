<?php
/**
 * Posts the new site header shows: the fresh articles of a dropdown card, the newest Battlegrounds meta report and
 * the card picture.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Queries for the header's dynamic links and cards (cached by core's object cache). */
final class HS_Manacost_Site_Header_Posts {

	/** A «fresh» article for a dropdown card is at most this old; older means the card shows its tool instead. */
	private const FRESH_DAYS = 30;

	/**
	 * Newest public articles in the categories (by slug, with subcategories) that are fresh.
	 *
	 * @param array<int, string> $slugs Category slugs.
	 * @param int                $count How many.
	 * @return array<int, WP_Post>
	 */
	public static function latest( array $slugs, int $count ): array {
		if ( ! $slugs ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => $count,
				'orderby'        => 'date',
				'order'          => 'DESC',
				// A whole day, not «now», so the query (and its object-cache key) stays the same all day.
				'date_query'     => array( array( 'after' => gmdate( 'Y-m-d', time() - self::FRESH_DAYS * DAY_IN_SECONDS ) ) ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one row by date, cached by core.
				'tax_query'      => array(
					array(
						'taxonomy'         => 'category',
						'field'            => 'slug',
						'terms'            => array_map( 'strval', $slugs ),
						'include_children' => true,
					),
				),
			)
		);
		return array_values( $posts );
	}

	/**
	 * Newest Battlegrounds meta report (in both «Мета-отчёт недели» and «Поля сражений»), or the fallback.
	 *
	 * @param string $fallback Site path when there is none.
	 */
	public static function bg_meta_url( string $fallback ): string {
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one row by date, cached by core.
				'tax_query'      => array(
					'relation' => 'AND',
					array(
						'taxonomy' => 'category',
						'field'    => 'slug',
						'terms'    => array( 'meta-game' ),
					),
					array(
						'taxonomy' => 'category',
						'field'    => 'slug',
						'terms'    => array( 'polya-srazhenij' ),
					),
				),
			)
		);
		$post  = $posts[0] ?? null;
		return $post instanceof WP_Post ? (string) get_permalink( $post ) : $fallback;
	}

	/**
	 * Card picture: the 300px thumbnail and the 533px crop for sharp screens, lazy.
	 *
	 * @param int $image Attachment id.
	 */
	public static function picture( int $image ): string {
		$small = $image ? wp_get_attachment_image_src( $image, 'medium' ) : false;
		// A missing size falls back to the original, which can be several megabytes.
		if ( ! $small || ( empty( $small[3] ) && $small[1] > 600 ) ) {
			return '';
		}
		$large  = wp_get_attachment_image_src( $image, 'td_533x261' );
		$srcset = $large && ! empty( $large[3] ) ? ' srcset="' . esc_url( $small[0] ) . ' ' . (int) $small[1] . 'w, ' . esc_url( $large[0] ) . ' ' . (int) $large[1] . 'w" sizes="320px"' : '';
		return '<img src="' . esc_url( $small[0] ) . '"' . $srcset . ' width="' . (int) $small[1] . '" height="' . (int) $small[2] . '" alt="" loading="lazy" decoding="async">';
	}
}
