<?php
/**
 * Public decks and editorial links for the Arena overview.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Read the local feed without invoking its shortcode, sync or voting code. */
final class HS_Arena_Hub_Content {
	/**
	 * Recent completed runs, newest first. Only the public display fields leave the feed.
	 *
	 * @return array<string,list<string>> At most three links per selection.
	 */
	public static function decks(): array {
		if ( ! class_exists( 'Manacost_Arena_Feed' ) ) {
			return array();
		}
		$sets = array();
		foreach ( self::recent() as $row ) {
			$link = self::deck( $row );
			if ( '' !== $link ) {
				$sets[ $row['class_slug'] ][] = $link;
				if ( count( $sets['all'] ?? array() ) < 3 ) {
					$sets['all'][] = $link;
				}
			}
		}
		return $sets;
	}

	/**
	 * Cache public rows briefly, never host-specific markup.
	 *
	 * @return array<int,array<string,string>>
	 */
	private static function recent(): array {
		$cached = wp_cache_get( 'recent_runs', 'hs_arena' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		// The class_created index bounds each branch, even for rarely picked classes.
		$queries = array();
		$cutoff  = time() - 30 * DAY_IN_SECONDS;
		foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
			$queries[] = $wpdb->prepare(
				"(SELECT class_slug, player, created_at, record_label, image_url, api_id
				FROM %i WHERE class_slug = %s AND created_at >= %d
				AND REPLACE(record_label, ' ', '') IN ('12-0','12-1','12-2')
				ORDER BY created_at DESC, api_id DESC LIMIT 3)",
				$wpdb->prefix . 'manacost_arena_images',
				$key,
				$cutoff
			);
		}
		$rows = $wpdb->get_results( implode( ' UNION ALL ', $queries ) . ' ORDER BY created_at DESC, api_id DESC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- The feed has no public query API. Each SELECT is prepared above.
		if ( ! is_array( $rows ) ) {
			return array();
		}
		wp_cache_set( 'recent_runs', $rows, 'hs_arena', 5 * MINUTE_IN_SECONDS );
		return $rows;
	}

	/**
	 * Open the original deck image in the site's lightbox or as a normal link.
	 *
	 * @param array<string,string> $row Public feed fields.
	 */
	private static function deck( array $row ): string {
		$key = $row['class_slug'];
		$url = $row['image_url'];
		if ( ! isset( HS_Arena_Class_Tiers_Data::CLASSES[ $key ] ) || ! preg_match( '~^https://api\.kolodahs\.ru/output/[a-zA-Z0-9_-]+\.(?:jpe?g|webp|png)$~D', $url ) ) {
			return '';
		}
		$name   = HS_Arena_Class_Tiers_Data::name( $key );
		$record = str_replace( array( ' ', '-' ), array( '', '–' ), $row['record_label'] );
		$date   = (string) wp_date( 'd.m.Y', (int) $row['created_at'] );
		$who    = '' === $row['player'] ? $date : $row['player'] . ' · ' . $date;
		return '<a data-deck="' . esc_attr( $key ) . '" data-hs-lightbox data-caption="' . esc_attr( $name . ' · ' . $record . ' · ' . $who ) . '" href="' . esc_url( $url ) . '">'
			. HS_Arena_Hub::art( $key ) . '<span><b>' . esc_html( $name ) . '</b><small>' . esc_html( $who ) . '</small></span>'
			. '<strong>' . esc_html( $record ) . '</strong></a>';
	}

	/** Latest public guides with a fallback to the category itself. */
	public static function guides(): string {
		$term = get_category_by_slug( 'arena-hearthstone' );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$url = get_category_link( $term );
		if ( '' === $url ) {
			return '';
		}
		$query = new WP_Query(
			array(
				'category_name'       => $term->slug,
				'post_type'           => 'post',
				'post_status'         => 'publish',
				'has_password'        => false,
				'posts_per_page'      => 5,
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
		$image = array(
			'alt'     => '',
			'loading' => 'lazy',
		);
		$items = '';
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post || ( class_exists( HS_Link_Only_Posts::class ) && HS_Link_Only_Posts::is_link_only( $post->ID ) ) ) {
				continue;
			}
			$items .= '<a class="ah-guide" href="' . esc_url( (string) get_permalink( $post ) ) . '">'
				. get_the_post_thumbnail( $post, 'thumbnail', $image )
				. '<span><small>' . esc_html( (string) get_the_date( 'd.m.Y', $post ) ) . '</small>' . esc_html( get_the_title( $post ) ) . '</span></a>';
		}
		return '<section><div class="ah-bar"><h2>Гайды по Арене</h2><a href="' . esc_url( $url ) . '">Все статьи</a></div>'
			. ( '' === $items ? '<p>Здесь появятся новые гайды.</p>' : $items ) . '</section>';
	}
}
