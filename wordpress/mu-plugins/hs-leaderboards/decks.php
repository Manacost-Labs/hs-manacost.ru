<?php
/**
 * Decks of ladder players: the site's own feed and the saved decks of streamers, matched by nickname.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** The hourly import keeps deck IDs by nickname, so a table never searches the feed. */
final class HS_Leaderboards_Decks {
	public const OPTION = 'hs_leaderboards_decks';
	/** Constructed modes: the feed has no decks for the others. */
	public const MODES = array( 'standard', 'wild' );
	private const KEEP = 24;
	private const SHOW = 6;
	/** Placeholders the feed stores instead of an author. */
	private const NOBODY = array( 'unknown', 'unk', 'none', 'noauthor' );

	/**
	 * Nickname without channel endings: «Onkrad_HS» and «Onkrad» are one player.
	 *
	 * @param string $name Any spelling.
	 */
	public static function key( string $name ): string {
		$name = (string) preg_replace( '/[_ ]+(?:hs|tv|ttv|gaming|hearthstone)$/iu', '', rtrim( $name, '_ ' ) );
		$key  = HS_Leaderboards_Board::nick( $name );
		return mb_strlen( $key ) < 2 || in_array( $key, self::NOBODY, true ) ? '' : $key;
	}

	/** Read the authors of all decks the feed shows, newest first. True when the list has changed. */
	public static function refresh(): bool {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One bounded read an hour; the result is the stored index.
			"SELECT p.ID AS id, m.meta_value AS name FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE m.meta_key IN ('_deck_player', '_deck_streamer') AND m.meta_value <> ''
			AND p.post_type = 'hs_deck' AND p.post_status = 'publish' AND p.post_password = ''
			AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} h WHERE h.post_id = p.ID AND h.meta_key IN ('_hide_from_feed', '_hs_deck_archived') AND h.meta_value = '1')
			ORDER BY p.post_date_gmt DESC, p.ID DESC LIMIT 30000",
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! $rows ) {
			return false;
		}
		$index = array();
		foreach ( $rows as $row ) {
			$key = self::key( (string) $row['name'] );
			$id  = (int) $row['id'];
			if ( '' !== $key && count( $index[ $key ] ?? array() ) < self::KEEP && ! in_array( $id, $index[ $key ] ?? array(), true ) ) {
				$index[ $key ][] = $id;
			}
		}
		return self::index() !== $index && update_option( self::OPTION, $index, false );
	}

	/**
	 * Deck IDs by nickname.
	 *
	 * @return array<array-key,int[]>
	 */
	public static function index(): array {
		$index = get_option( self::OPTION, array() );
		return is_array( $index ) ? $index : array();
	}

	/**
	 * Section with the latest decks, or an empty string for a player without any.
	 *
	 * @param string              $name Player.
	 * @param string              $mode Viewed mode: its decks come first.
	 * @param array<string,mixed> $face Channel of the player, when known.
	 */
	public static function section( string $name, string $mode, array $face ): string {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return '';
		}
		$own   = self::from_feed( self::index()[ self::key( $name ) ] ?? array() );
		$decks = array();
		foreach ( array_merge( $own, (array) apply_filters( 'hs_leaderboards_player_decks', array(), (string) ( $face['slug'] ?? '' ) ) ) as $deck ) {
			$decks[ $deck['code'] ] ??= $deck;
		}
		usort(
			$decks,
			static fn( array $a, array $b ): int => array( $b['format'] === $mode, $b['played'] ) <=> array( $a['format'] === $mode, $a['played'] )
		);
		$rows = (array) apply_filters( 'hs_leaderboards_deck_rows', array(), array_slice( $decks, 0, self::SHOW ) );
		$html = $rows ? (string) apply_filters(
			'hs_decks_embed',
			'',
			array(
				'rows' => $rows,
				'wrap' => 'lb-feed',
			)
		) : '';
		if ( '' === $html ) {
			return '';
		}
		$url  = (string) ( $face['url'] ?? '' );
		$more = '' === $url ? '' : '<a class="lb-more" href="' . esc_url( $url ) . '">Все колоды и винрейт на странице стримера</a>';
		return '<section class="lb-decks" id="lb-decks">' . HS_Tool_Controls::section( 'Колоды игрока', count( $decks ) > self::SHOW ? 'последние ' . self::SHOW : '' )
			. hs_deck_view_switch() . $html . $more . '</section>';
	}

	/**
	 * Feed posts as deck records of the streamers' section.
	 *
	 * @param int[] $ids Published decks, newest first.
	 * @return list<array<string,mixed>>
	 */
	private static function from_feed( array $ids ): array {
		$decks = array();
		if ( $ids ) {
			_prime_post_caches( $ids );
		}
		foreach ( $ids as $id ) {
			// A deck may have left the feed since the last import.
			if ( '1' === get_post_meta( $id, '_hide_from_feed', true ) || '1' === get_post_meta( $id, '_hs_deck_archived', true ) ) {
				continue;
			}
			$post = get_post( $id );
			$code = trim( (string) get_post_meta( $id, '_deck_code', true ) );
			$data = HS_Archetypes_Data::decode( $code );
			$hero = self::hero( $id );
			if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password || ! $data || '' === $hero ) {
				continue;
			}
			$decks[] = array(
				'code'   => $code,
				'class'  => $hero,
				'format' => 1 === $data['format'] ? 'wild' : 'standard',
				'name'   => '',
				'label'  => get_the_title( $post ),
				'url'    => (string) get_permalink( $post ),
				'played' => (int) get_post_time( 'U', true, $post ),
				'peak'   => (int) preg_replace( '/\D+/', '', (string) get_post_meta( $id, '_deck_peak', true ) ),
				'wins'   => (int) get_post_meta( $id, '_deck_wins', true ),
				'losses' => (int) get_post_meta( $id, '_deck_losses', true ),
			);
		}
		return $decks;
	}

	/**
	 * Class key of a feed deck by the Russian name of its term.
	 *
	 * @param int $id Deck.
	 */
	private static function hero( int $id ): string {
		$terms = get_the_terms( $id, 'deck_class' );
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$hero = array_search( mb_strtolower( $term->name ), array_map( 'mb_strtolower', HS_Archetypes_Data::CLASSES ), true );
			if ( is_string( $hero ) ) {
				return $hero;
			}
		}
		return '';
	}
}
