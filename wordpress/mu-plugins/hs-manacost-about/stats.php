<?php
/**
 * Live numbers for the About page, cached for half a day.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Site counters and authors with at least MIN_POSTS articles in the last 12 months.
 * Read-only queries; the result is a transient
 * that is dropped whenever a post is published so the page never lags far behind.
 *
 * @phpstan-type AboutAuthor array{id: int, name: string, url: string, year: int, total: int}
 * @phpstan-type AboutStats array{posts: int, decks: int, year_posts: int, authors: list<AboutAuthor>}
 */
final class HS_About_Stats {

	public const TRANSIENT   = 'hs_about_stats_v1';
	private const TTL        = 12 * HOUR_IN_SECONDS;
	private const MAX_AUTHOR = 6;
	private const MIN_POSTS  = 5;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'transition_post_status', array( self::class, 'forget_on_publish' ), 10, 3 );
	}

	/**
	 * Drops cached numbers when an article or deck enters or leaves "publish".
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param mixed  $post       Post from the hook.
	 */
	public static function forget_on_publish( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status || ! $post instanceof WP_Post ) {
			return;
		}
		if ( ( 'publish' === $new_status || 'publish' === $old_status ) && in_array( $post->post_type, array( 'post', 'hs_deck' ), true ) ) {
			delete_transient( self::TRANSIENT );
		}
	}

	/**
	 * Cached stats.
	 *
	 * @return array<string, mixed>
	 * @phpstan-return AboutStats
	 */
	public static function get(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['posts'], $cached['decks'], $cached['year_posts'], $cached['authors'] ) ) {
			/**
			 * Stored by collect() below.
			 *
			 * @phpstan-var AboutStats $cached
			 */
			return $cached;
		}
		$stats = self::collect();
		set_transient( self::TRANSIENT, $stats, self::TTL );
		return $stats;
	}

	/**
	 * Fresh stats from the database.
	 *
	 * @return array<string, mixed>
	 * @phpstan-return AboutStats
	 */
	private static function collect(): array {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS );

		$year_posts = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- cached in a transient above.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_date_gmt >= %s",
				$since
			)
		);

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- cached in a transient above.
			$wpdb->prepare(
				"SELECT post_author AS id, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_date_gmt >= %s GROUP BY post_author HAVING n >= %d ORDER BY n DESC LIMIT %d",
				$since,
				self::MIN_POSTS,
				self::MAX_AUTHOR
			)
		);

		$authors = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$user = get_userdata( (int) $row->id );
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$authors[] = array(
				'id'    => (int) $user->ID,
				'name'  => (string) $user->display_name,
				'url'   => (string) get_author_posts_url( (int) $user->ID ),
				'year'  => (int) $row->n,
				'total' => (int) count_user_posts( (int) $user->ID, 'post', true ),
			);
		}

		return array(
			'posts'      => self::published( 'post' ),
			'decks'      => self::published( 'hs_deck' ),
			'year_posts' => $year_posts,
			'authors'    => $authors,
		);
	}

	/**
	 * Published count of a post type; 0 when the type is not registered.
	 *
	 * @param string $type Post type.
	 */
	private static function published( string $type ): int {
		$counts = wp_count_posts( $type );
		return isset( $counts->publish ) ? (int) $counts->publish : 0;
	}

	/** VK community size the owner keeps in «Реклама» settings; '' when unknown. */
	public static function vk_subscribers(): string {
		if ( ! class_exists( 'HS_Ad_Rates_Model' ) ) {
			return '';
		}
		$raw = HS_Ad_Rates_Model::get()['settings']['vk_subscribers'];
		$num = (int) preg_replace( '/\D+/', '', $raw );
		return $num > 0 ? self::short( $num ) : '';
	}

	/**
	 * «8 219» below ten thousand, «107 тыс.» above.
	 *
	 * @param int $num Number.
	 */
	public static function short( int $num ): string {
		if ( $num >= 10000 ) {
			return number_format( (int) round( $num / 1000 ), 0, ',', "\u{00A0}" ) . "\u{00A0}тыс.";
		}
		return number_format( $num, 0, ',', "\u{00A0}" );
	}
}
