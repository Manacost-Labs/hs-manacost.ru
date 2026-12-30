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
	/** Decks of the leaders on one page. */
	private const LEADERS = 24;
	/** Fields of a deck record the feed row needs. */
	private const FIELDS = array( 'id', 'code', 'class', 'format', 'name', 'label', 'url', 'played', 'peak', 'latest', 'wins', 'losses', 'vod', 'vod_title' );
	/** Placeholders the feed stores instead of an author. */
	private const NOBODY = array( 'unknown', 'unk', 'none', 'noauthor' );

	/**
	 * Nickname without channel endings: «Onkrad_HS» and «Onkrad» are one player.
	 *
	 * @param string $name Any spelling.
	 */
	public static function key( string $name ): string {
		$key = HS_Leaderboards_Board::nick( self::plain( $name ) );
		return mb_strlen( $key ) < 2 || in_array( $key, self::NOBODY, true ) ? '' : $key;
	}

	/**
	 * Nickname as the player writes it, without a channel ending.
	 *
	 * @param string $name Any spelling.
	 */
	private static function plain( string $name ): string {
		return (string) preg_replace( '/[_ ]+(?:hs|tv|ttv|gaming|hearthstone)$/iu', '', rtrim( $name, '_ ' ) );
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
	 * Section with the latest decks, or the way to the decks of others for a player without any.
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
		$decks = self::unique( array_merge( $own, (array) apply_filters( 'hs_leaderboards_player_decks', array(), (string) ( $face['slug'] ?? '' ) ) ) );
		$main  = self::main( $decks );
		usort(
			$main,
			static fn( array $a, array $b ): int => array( $b['format'] === $mode, $b['last'] ) <=> array( $a['format'] === $mode, $a['last'] )
		);
		$shown = array_slice( $main, 0, self::SHOW );
		$rows  = array_values( (array) apply_filters( 'hs_leaderboards_deck_rows', array(), $shown ) );
		foreach ( $rows as $index => $row ) {
			$others = $shown[ $index ]['others'];
			if ( $others ) {
				$rows[ $index ]['played_html'] = $row['played_html'] . ' · ещё ' . $others . ' ' . HS_Archetypes_Render_Parts::plural( $others, 'похожая', 'похожие', 'похожих' );
			}
		}
		$html = self::feed( $rows, 'lb-feed' );
		if ( '' === $html ) {
			return $shown ? '' : '<section class="lb-decks" id="lb-decks">' . HS_Tool_Controls::section( 'Колоды игрока' ) . '<p>Колод этого игрока на сайте пока нет. '
				. '<a class="lb-more" href="' . esc_url(
					HS_Leaderboards_Board::url(
						array(
							'mode' => $mode,
							'view' => 'decks',
						)
					)
				) . '">Колоды других лидеров</a></p></section>';
		}
		$url  = (string) ( $face['url'] ?? '' );
		$text = 'Все колоды и винрейт на странице стримера';
		if ( '' === $url && count( $decks ) > count( $shown ) ) {
			$url  = add_query_arg( array( 'hs_search' => rawurlencode( self::plain( $name ) ) ), (string) apply_filters( 'hs_decks_feed_url', home_url( '/hearthstone-top-decks/' ) ) );
			$text = 'Все колоды игрока';
		}
		$more = '' === $url ? '' : '<a class="lb-more" href="' . esc_url( $url ) . '">' . $text . '</a>';
		return '<section class="lb-decks" id="lb-decks">' . HS_Tool_Controls::section( 'Колоды игрока', count( $main ) > self::SHOW ? 'последние ' . self::SHOW : '' )
			. hs_deck_view_switch() . $html . $more . '</section>';
	}

	/**
	 * One record of each code: the post of the feed stays, with the last game and the fuller score of both sources.
	 *
	 * @param array<mixed> $decks Deck records, the feed first.
	 * @return list<array<string,mixed>>
	 */
	private static function unique( array $decks ): array {
		$unique = array();
		foreach ( $decks as $deck ) {
			$same           = $unique[ $deck['code'] ] ?? $deck;
			$score          = self::games( $deck ) > self::games( $same ) ? $deck : $same;
			$same['played'] = max( $same['played'], $deck['played'] );
			$same['wins']   = $score['wins'] ?? null;
			$same['losses'] = $score['losses'] ?? null;

			$unique[ $deck['code'] ] = $same;
		}
		return array_values( $unique );
	}

	/**
	 * Recorded games of a deck.
	 *
	 * @param array<string,mixed> $deck Deck record.
	 */
	private static function games( array $deck ): int {
		return (int) ( $deck['wins'] ?? 0 ) + (int) ( $deck['losses'] ?? 0 );
	}

	/**
	 * Name of a deck for comparison: the two sources write apostrophes and capitals differently.
	 *
	 * @param string $label Title.
	 */
	private static function kind( string $label ): string {
		return mb_strtolower( trim( str_replace( array( '’', '‘', 'ʼ' ), "'", html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	}

	/**
	 * One deck of each archetype: the most played version of the month before its last game.
	 *
	 * @param list<array<string,mixed>> $decks Deck records.
	 * @return list<array<string,mixed>> Decks with the last game of the archetype and the number of the other versions.
	 */
	private static function main( array $decks ): array {
		$kinds = array();
		foreach ( $decks as $deck ) {
			// A deck without a name of its own is like no other.
			$identity         = (string) ( $deck['name'] ?? '' );
			$name             = self::kind( '' !== $identity && HS_Archetypes_Data::normalize_class( $identity ) !== $deck['class'] ? $identity : (string) $deck['label'] );
			$named            = '' !== $name && self::kind( HS_Archetypes_Data::CLASSES[ $deck['class'] ] ) !== $name;
			$kind             = $deck['format'] . '|' . $deck['class'] . '|' . ( $named ? $name : $deck['code'] );
			$kinds[ $kind ][] = $deck;
		}
		$main = array();
		foreach ( $kinds as $versions ) {
			$last   = max( 0, ...array_column( $versions, 'played' ) );
			$recent = array_values( array_filter( $versions, static fn( array $deck ): bool => $deck['played'] >= $last - 30 * DAY_IN_SECONDS ) );
			usort( $recent, static fn( array $a, array $b ): int => array( self::games( $b ), $b['played'] ) <=> array( self::games( $a ), $a['played'] ) );
			$main[] = array(
				'last'   => $last,
				'others' => count( $versions ) - 1,
			) + $recent[0];
		}
		return $main;
	}

	/**
	 * Rows in the shared deck feed.
	 *
	 * @param array<mixed> $rows Feed rows.
	 * @param string       $wrap Classes of the container.
	 */
	private static function feed( array $rows, string $wrap ): string {
		$args = array(
			'rows' => $rows,
			'wrap' => $wrap,
		);
		return $rows ? (string) apply_filters( 'hs_decks_embed', '', $args ) : '';
	}

	/**
	 * Main version of the newest deck of a player in one mode, or nothing.
	 *
	 * @param int[]  $ids   Feed decks, newest first.
	 * @param string $slug  Channel of the player, or an empty string.
	 * @param string $mode  Mode.
	 * @param int    $since Oldest acceptable game.
	 * @return array<string,mixed>
	 */
	public static function latest( array $ids, string $slug, string $mode, int $since ): array {
		$decks = self::unique( array_merge( self::from_feed( $ids, $since ), (array) apply_filters( 'hs_leaderboards_player_decks', array(), $slug ) ) );
		$main  = self::main( array_values( array_filter( $decks, static fn( array $deck ): bool => $mode === $deck['format'] && $deck['played'] >= $since ) ) );
		usort( $main, static fn( array $a, array $b ): int => $b['last'] <=> $a['last'] );
		return array_intersect_key( $main[0] ?? array(), array_flip( self::FIELDS ) );
	}

	/**
	 * Latest decks of the players who stand highest, each with its player.
	 *
	 * @param string $mode   Mode.
	 * @param string $region Region, or an empty string for all of them.
	 */
	public static function leaders( string $mode, string $region ): string {
		$players = array();
		$decks   = array();
		foreach ( HS_Leaderboards_Places::leaders( $mode, $region ) as $player ) {
			$deck = $player['deck'];
			if ( count( $decks ) < self::LEADERS && ( empty( $deck['id'] ) || self::shown( (int) $deck['id'] ) ) ) {
				$players[] = $player;
				// The place of the player stands on the card, not the one of the day when the deck was played.
				$decks[] = array(
					'peak'   => 0,
					'latest' => null,
				) + $deck;
			}
		}
		$rows = array_values( (array) apply_filters( 'hs_leaderboards_deck_rows', array(), $decks ) );
		foreach ( $rows as $index => $row ) {
			$player                        = $players[ $index ];
			$rows[ $index ]['played_html'] = '<a class="lb-who" href="' . esc_url( HS_Leaderboards_Places::url( $mode, $player['region'], $player['name'] ) ) . '"><b>№' . $player['rank'] . '</b> '
				. esc_html( $player['name'] ) . '</a><span class="lb-where">' . esc_html( HS_Leaderboards_Data::REGIONS[ $player['region'] ] ) . ' · ' . $row['played_html'] . '</span>';
		}
		$html = self::feed( $rows, 'lb-feed lb-leaders' );
		return '' === $html ? '<p role="status">Свежих колод игроков из этой таблицы пока нет.</p>'
			: HS_Tool_Controls::section( 'Колоды лидеров', 'последняя колода игрока за 30 дней' ) . hs_deck_view_switch() . $html;
	}

	/**
	 * Whether the feed shows a deck: it may have left since the last import.
	 *
	 * @param int $id Deck.
	 */
	private static function shown( int $id ): bool {
		$post = get_post( $id );
		return $post && 'publish' === $post->post_status && '' === $post->post_password
			&& '1' !== get_post_meta( $id, '_hide_from_feed', true ) && '1' !== get_post_meta( $id, '_hs_deck_archived', true );
	}

	/**
	 * Feed posts as deck records of the streamers' section.
	 *
	 * @param int[] $ids   Published decks, newest first.
	 * @param int   $since Skip the older ones.
	 * @return list<array<string,mixed>>
	 */
	private static function from_feed( array $ids, int $since = 0 ): array {
		$decks = array();
		if ( $ids ) {
			_prime_post_caches( $ids );
		}
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! self::shown( $id ) || (int) get_post_time( 'U', true, $post ) < $since ) {
				continue;
			}
			$code = trim( (string) get_post_meta( $id, '_deck_code', true ) );
			$data = HS_Archetypes_Data::decode( $code );
			$hero = self::hero( $id );
			if ( ! $data || '' === $hero ) {
				continue;
			}
			$decks[] = array(
				'id'     => $id,
				'code'   => $code,
				'class'  => $hero,
				'format' => 1 === $data['format'] ? 'wild' : 'standard',
				'name'   => class_exists( HS_Archetypes_Labels::class ) ? HS_Archetypes_Labels::source( $id, (string) ( $post->post_title ?? '' ) ) : '',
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
