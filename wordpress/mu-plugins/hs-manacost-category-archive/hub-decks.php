<?php
/**
 * «Свежие колоды» block of hub pages: newest feed-visible decks of a deck feed mode.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads decks of the deck feed plugin (post type hs_deck); renders nothing when the plugin is inactive.
 */
final class HS_Category_Archive_Hub_Decks {

	/** Decks in the «Свежие колоды» sidebar block. */
	public const LIMIT = 5;

	public const TTL = 15 * MINUTE_IN_SECONDS;

	/** Deck class slugs (taxonomy deck_class of the deck feed) mapped to class keys. */
	public const CLASSES = array(
		'death-knight'       => 'deathknight',
		'oxotnik-na-demonov' => 'demonhunter',
		'druid'              => 'druid',
		'oxotnik'            => 'hunter',
		'mag'                => 'mage',
		'paladin'            => 'paladin',
		'zhrec'              => 'priest',
		'razbojnik'          => 'rogue',
		'shaman'             => 'shaman',
		'chernoknizhnik'     => 'warlock',
		'voin'               => 'warrior',
	);

	/**
	 * «Свежие колоды» of a deck feed mode with links to the whole feed and to statistics.
	 *
	 * @param string                                       $mode  Deck mode slug.
	 * @param list<array{0: string, 1: string, 2: string}> $links Hub shortcut links; the first is the deck feed.
	 * @return array<string, mixed>
	 */
	public static function block( string $mode, array $links ): array {
		$term = get_term_by( 'slug', $mode, 'deck_mode' );
		return array(
			'kind'  => 'decks',
			'decks' => self::decks( $mode ),
			'total' => $term instanceof WP_Term ? (int) $term->count : 0,
			'links' => $links,
		);
	}

	/**
	 * Newest decks of a mode that the deck feed shows (not hidden, not archived); the IDs are cached briefly.
	 *
	 * @param string $mode Deck mode slug.
	 * @return list<array{title: string, url: string, class: string, dust: int, wins: int, losses: int, time: int}>
	 */
	private static function decks( string $mode ): array {
		$decks = array();
		foreach ( self::deck_ids( $mode ) as $id ) {
			$deck = get_post( $id );
			if ( ! $deck instanceof WP_Post || 'publish' !== $deck->post_status ) {
				continue;
			}
			$classes = get_the_terms( $deck, 'deck_class' );
			$class   = is_array( $classes ) && isset( $classes[0] ) ? ( self::CLASSES[ $classes[0]->slug ] ?? '' ) : '';
			$decks[] = array(
				'title'  => html_entity_decode( get_the_title( $deck ), ENT_QUOTES, 'UTF-8' ),
				'url'    => (string) get_permalink( $deck ),
				'class'  => $class,
				'dust'   => (int) get_post_meta( $deck->ID, '_dust_cost', true ),
				'wins'   => (int) get_post_meta( $deck->ID, '_deck_wins', true ),
				'losses' => (int) get_post_meta( $deck->ID, '_deck_losses', true ),
				'time'   => (int) get_post_time( 'U', true, $deck ),
			);
		}
		return $decks;
	}

	/**
	 * IDs of the newest feed-visible decks of a mode.
	 *
	 * @param string $mode Deck mode slug.
	 * @return list<int>
	 */
	private static function deck_ids( string $mode ): array {
		$key    = 'hs_cat_hub_deck_ids_' . $mode;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return array_values( array_map( 'intval', $cached ) );
		}
		$query = new WP_Query(
			array(
				'post_type'           => 'hs_deck',
				'post_status'         => 'publish',
				'posts_per_page'      => self::LIMIT * 3,
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
				'fields'              => 'ids',
				'tax_query'           => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one small cached query per mode.
					array(
						'taxonomy' => 'deck_mode',
						'field'    => 'slug',
						'terms'    => array( $mode ),
					),
				),
			)
		);
		$ids   = array();
		foreach ( $query->posts as $post ) {
			$id = $post instanceof WP_Post ? $post->ID : $post;
			if ( '1' !== get_post_meta( $id, '_hide_from_feed', true ) && '1' !== get_post_meta( $id, '_hs_deck_archived', true ) ) {
				$ids[] = $id;
			}
			if ( count( $ids ) >= self::LIMIT ) {
				break;
			}
		}
		set_transient( $key, $ids, self::TTL );
		return $ids;
	}
}
