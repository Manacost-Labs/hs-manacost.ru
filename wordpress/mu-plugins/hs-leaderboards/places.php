<?php
/**
 * Players of the first thousand whose decks the site knows: where they stand and what they played last.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Built by the hourly import; the tables, the decks of the leaders, streamers and deck cards only read it. */
final class HS_Leaderboards_Places {
	public const OPTION = 'hs_leaderboards_players';
	/** Nicknames of the first thousand by board, read by the import only. */
	public const NAMES = 'hs_leaderboards_names';
	/** The rest of a table is of no use here: authors of saved decks stand high. */
	public const DEPTH = 1000;
	/** An older deck says little about the present place. */
	private const RECENT = 30 * DAY_IN_SECONDS;

	/** Answer the questions of the streamers' section and the deck cards. */
	public static function register(): void {
		add_filter( 'hs_leaderboards_player_places', array( self::class, 'of_streamer' ), 10, 2 );
		add_filter( 'hs_deck_player_url', array( self::class, 'player_url' ), 10, 2 );
	}

	/**
	 * Known players by mode and nickname key.
	 *
	 * @return array<string,array<array-key,array<string,mixed>>>
	 */
	private static function players(): array {
		$players = HS_Leaderboards_Page::disabled() ? array() : get_option( self::OPTION, array() );
		return is_array( $players ) ? $players : array();
	}

	/**
	 * Rebuild the index from the saved nicknames. True when anything has changed.
	 *
	 * @param array<string,array<string,array<string,mixed>>> $names Nicknames by mode and region.
	 */
	public static function refresh( array $names ): bool {
		$faces   = HS_Leaderboards_Board::faces();
		$feed    = HS_Leaderboards_Decks::index();
		$players = array();
		foreach ( HS_Leaderboards_Decks::MODES as $mode ) {
			$found = array();
			foreach ( $names[ $mode ] ?? array() as $region => $board ) {
				foreach ( array_intersect_key( $board['top'], $feed + $faces ) as $key => $place ) {
					$found[ $key ][ $region ] = $place;
				}
			}
			foreach ( $found as $key => $places ) {
				$player = self::player( $places, $feed[ $key ] ?? array(), $faces[ $key ] ?? array(), $mode );
				if ( $player ) {
					$players[ $mode ][ $key ] = $player;
				}
			}
		}
		$saved = get_option( self::OPTION, array() );
		if ( $players === $saved || ! update_option( self::OPTION, $players, false ) ) {
			return false;
		}
		if ( self::ranks( $players ) !== self::ranks( is_array( $saved ) ? $saved : array() ) ) {
			do_action( 'hs_leaderboards_places_changed' );
		}
		return true;
	}

	/**
	 * Places without the decks.
	 *
	 * @param array<string,array<array-key,array<string,mixed>>> $players Known players.
	 * @return array<string,array<array-key,mixed>>
	 */
	private static function ranks( array $players ): array {
		return array_map( static fn( array $mode ): array => array_map( static fn( array $player ) => $player['places'], $mode ), $players );
	}

	/**
	 * One known player. Places above the best one of a streamer belong to a namesake, whose decks are unknown.
	 *
	 * @param array<string,array{0:int,1:string}> $places Rank and spelling by region.
	 * @param int[]                               $ids    Feed decks with the nickname.
	 * @param array<string,mixed>                 $face   Channel with the nickname.
	 * @param string                              $mode   Mode.
	 * @return array<string,mixed>
	 */
	private static function player( array $places, array $ids, array $face, string $mode ): array {
		$best   = (int) ( $face['best'] ?? 0 );
		$played = $best ? array_filter( $places, static fn( array $place ): bool => $place[0] >= $best ) : array();
		if ( ! $ids || $played ) {
			$places = $played;
		}
		uasort( $places, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$slug = $played ? (string) ( $face['slug'] ?? '' ) : '';
		return $places ? array(
			'places' => $places,
			'deck'   => HS_Leaderboards_Decks::latest( $ids, $slug, $mode, time() - self::RECENT ),
		) : array();
	}

	/**
	 * Latest deck of a player, or nothing for a namesake from another region.
	 *
	 * @param string $mode   Mode.
	 * @param string $region Region of the table.
	 * @param string $name   Player.
	 * @return array<string,mixed>
	 */
	public static function deck( string $mode, string $region, string $name ): array {
		$player = self::players()[ $mode ][ HS_Leaderboards_Decks::key( $name ) ] ?? array();
		return isset( $player['places'][ $region ] ) ? $player['deck'] : array();
	}

	/**
	 * Players with a recent deck by place.
	 *
	 * @param string $mode   Mode.
	 * @param string $region Region, or an empty string for all of them.
	 * @return list<array{rank:int,name:string,region:string,deck:array<string,mixed>}>
	 */
	public static function leaders( string $mode, string $region ): array {
		$rows = array();
		foreach ( self::players()[ $mode ] ?? array() as $player ) {
			$places = '' === $region ? $player['places'] : array_intersect_key( $player['places'], array( $region => true ) );
			if ( $places && $player['deck'] ) {
				$where  = (string) array_key_first( $places );
				$rows[] = array(
					'rank'   => (int) $places[ $where ][0],
					'name'   => (string) $places[ $where ][1],
					'region' => $where,
					'deck'   => $player['deck'],
				);
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => $a['rank'] <=> $b['rank'] );
		return $rows;
	}

	/**
	 * Places of a streamer with links to the pages of the ladder player.
	 *
	 * @param array<mixed>        $places Places of other sections.
	 * @param array<string,mixed> $player Channel.
	 * @return array<mixed>
	 */
	public static function of_streamer( array $places, array $player ): array {
		$best = (int) ( $player['best'] ?? 0 );
		foreach ( $best ? self::players() : array() as $mode => $players ) {
			$found = $players[ HS_Leaderboards_Decks::key( (string) $player['name'] ) ] ?? $players[ HS_Leaderboards_Decks::key( (string) $player['login'] ) ] ?? array();
			foreach ( $found['places'] ?? array() as $region => list( $rank, $name ) ) {
				if ( $rank >= $best ) {
					$places[] = array(
						'label' => ( 'standard' === $mode ? '' : HS_Leaderboards_Data::MODES[ $mode ] . ', ' ) . HS_Leaderboards_Data::REGIONS[ $region ] . ' №' . $rank,
						'url'   => self::url( $mode, $region, $name ),
					);
				}
			}
		}
		return $places;
	}

	/**
	 * Page of the ladder player who shares the nickname of a deck author.
	 *
	 * @param mixed $url  Address found by another section.
	 * @param mixed $name Author of a deck.
	 * @return mixed
	 */
	public static function player_url( $url, $name ) {
		$key = is_string( $name ) ? HS_Leaderboards_Decks::key( $name ) : '';
		foreach ( '' === $url && '' !== $key ? self::players() : array() as $mode => $players ) {
			foreach ( $players[ $key ]['places'] ?? array() as $region => $place ) {
				return self::url( $mode, $region, $place[1] );
			}
		}
		return $url;
	}

	/**
	 * Address of a player page.
	 *
	 * @param string $mode   Mode.
	 * @param string $region Region.
	 * @param string $name   Player.
	 */
	public static function url( string $mode, string $region, string $name ): string {
		return home_url(
			HS_Leaderboards_Board::url(
				array(
					'player' => $name,
					'region' => $region,
					'mode'   => $mode,
				)
			)
		);
	}
}
