<?php
/**
 * Decks streamers played in the last three days: a second source beside the 30-day directory.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** The dataset covers the top 1000 of the ladder. Decks are kept here, so a channel does not vanish after three days. */
final class HS_Streamers_Fresh {
	public const OPTION    = 'hs_streamers_fresh';
	private const PATH     = '/datasets/hsreplay_streamer_decks';
	private const DECKS    = 30;
	private const CHANNELS = 300;

	/**
	 * Saved channels by Twitch login.
	 *
	 * @return array{players:array<array-key,array<string,mixed>>,fetched:int}
	 */
	private static function stored(): array {
		$data = get_option( self::OPTION, array() );
		return array(
			'players' => is_array( $data['players'] ?? null ) ? $data['players'] : array(),
			'fetched' => (int) ( $data['fetched'] ?? 0 ),
		);
	}

	/**
	 * Add the decks of a newer dataset to the saved ones.
	 *
	 * @return list<string> Channels with new games.
	 */
	public static function sync(): array {
		$response = Manacost_Koloda_API::get( self::PATH, array() );
		$body     = is_wp_error( $response ) || ! empty( $response['stale'] ) ? array() : $response['data'];
		$rows     = $body['data']['structured']['rows'] ?? null;
		$fetched  = HS_Archetypes_Data::time( $body['fetched_at'] ?? null );
		$saved    = self::stored();
		if ( ! is_array( $rows ) || ! empty( $body['publication']['stale'] ) || $fetched <= $saved['fetched'] || $fetched > time() + HOUR_IN_SECONDS ) {
			return array();
		}
		$players = $saved['players'];
		$changed = array();
		foreach ( self::channels( $rows, $players ) as $login => $channel ) {
			$old              = $players[ $login ]['decks'] ?? array();
			$channel['decks'] = array_slice( HS_Streamers_Data::merge_decks( $old, $channel['decks'] ), 0, self::DECKS );
			if ( $channel['decks'] !== $old ) {
				$changed[] = (string) $login;
			}
			$players[ $login ] = $channel;
		}
		uasort( $players, static fn( array $a, array $b ): int => $b['decks'][0]['played'] <=> $a['decks'][0]['played'] );
		$players = array_slice( $players, 0, self::CHANNELS, true );
		update_option( self::OPTION, compact( 'players', 'fetched' ), false );
		return $changed;
	}

	/**
	 * Validated rows by channel, named after the deck codes like the rest of the section.
	 *
	 * @param array<mixed>                         $rows  Provider rows.
	 * @param array<array-key,array<string,mixed>> $saved Saved channels.
	 * @return array<array-key,array<string,mixed>>
	 */
	private static function channels( array $rows, array $saved ): array {
		$decks    = array();
		$owners   = array();
		$channels = array();
		foreach ( $rows as $row ) {
			$row   = is_array( $row ) ? $row : array();
			$login = HS_Streamers_Data::login( $row['streamer_login'] ?? '' );
			$name  = HS_Streamers_Data::text( $row['streamer'] ?? '' );
			$deck  = HS_Streamers_Data::decks( array( self::deck( $row ) ) )[0] ?? null;
			if ( '' === $login || null === $deck ) {
				continue;
			}
			$channels[ $login ] = array(
				'name'     => '' === $name ? $login : $name,
				'language' => 'ru' === ( $row['streamer_language'] ?? '' ) ? 'ru' : '',
				'decks'    => array(),
			);
			$decks[]            = $deck;
			$owners[]           = $login;
		}
		$old = array_merge( array(), ...array_column( array_intersect_key( $saved, $channels ), 'decks' ) );
		foreach ( HS_Streamers_Sync::name_by_code( $decks, $old, 0 ) as $index => $deck ) {
			$channels[ $owners[ $index ] ]['decks'][] = $deck;
		}
		return $channels;
	}

	/**
	 * The same deck in the fields of the directory. A brawl has no format there and is dropped.
	 *
	 * @param array<mixed> $row Provider row.
	 * @return array<string,mixed>
	 */
	private static function deck( array $row ): array {
		return array(
			'first_seen_at' => $row['first_played_at'] ?? null,
			'peak_rank'     => $row['peak_legend_rank'] ?? null,
			'latest_rank'   => $row['latest_legend_rank'] ?? null,
			'worst_rank'    => $row['worst_legend_rank'] ?? null,
			'vod'           => array( 'url' => $row['vod_url'] ?? '' ),
		) + $row;
	}

	/**
	 * Directory with the channels and decks known only from this source.
	 *
	 * @param array<string,mixed> $index Saved directory.
	 * @return array<string,mixed>
	 */
	public static function merge( array $index ): array {
		$fresh   = self::stored();
		$players = $index['players'] ?? array();
		$logins  = HS_Streamers_Data::logins_map( $players );
		foreach ( $fresh['players'] as $login => $channel ) {
			if ( $channel['decks'][0]['played'] < time() - 30 * DAY_IN_SECONDS ) {
				continue;
			}
			$slug   = $logins[ $login ] ?? (string) $login;
			$player = $players[ $slug ] ?? self::archived( $slug, self::record( (string) $login, $channel, $fresh['fetched'] ) );
			if ( ! $player ) {
				continue;
			}
			$decks            = HS_Streamers_Data::merge_decks( $player['decks'], $channel['decks'] );
			$leads            = $channel['decks'][0]['played'] >= (int) $player['last_played'];
			$ranks            = array_filter( array_merge( array( $player['best'] ), array_column( $decks, 'peak' ) ) );
			$players[ $slug ] = array(
				'decks'       => $decks,
				'best'        => $ranks ? min( $ranks ) : null,
				'total'       => max( (int) $player['total'], count( $decks ) ),
				'last_played' => max( (int) $player['last_played'], $channel['decks'][0]['played'] ),
				// This source vouches for the date only while no other one knows a later game.
				'fresh'       => $leads ? $fresh['fetched'] : 0,
			) + $player;
		}
		$fetched = max( (int) ( $index['fetched'] ?? 0 ), $fresh['fetched'] );
		return $players ? compact( 'players', 'fetched' ) + $index : $index;
	}

	/**
	 * Saved decks of a channel in the form of a deck history, or nothing.
	 *
	 * @param string $login Channel.
	 * @return array<string,mixed>
	 */
	public static function history( string $login ): array {
		$fresh   = self::stored();
		$channel = $fresh['players'][ $login ] ?? null;
		return $channel ? self::record( $login, $channel, $fresh['fetched'] ) : array();
	}

	/**
	 * Profile of a channel outside the directory: its own history first, then these decks.
	 *
	 * @param string              $slug   Channel.
	 * @param array<string,mixed> $record Saved decks as a history.
	 * @return array<string,mixed>
	 */
	private static function archived( string $slug, array $record ): array {
		$history = HS_Streamers_Data::history_record( $slug );
		return HS_Streamers_Data::archived_profile( $slug, $history ? $history : $record );
	}

	/**
	 * Saved channel as a deck history.
	 *
	 * @param string              $login   Channel.
	 * @param array<string,mixed> $channel Saved channel.
	 * @param int                 $fetched Time of the dataset.
	 * @return array<string,mixed>
	 */
	private static function record( string $login, array $channel, int $fetched ): array {
		return array(
			'decks'    => $channel['decks'],
			'fetched'  => $fetched,
			'total'    => count( $channel['decks'] ),
			'complete' => true,
			'profile'  => array_diff_key( $channel, array( 'decks' => true ) ) + array( 'login' => $login ),
		);
	}
}
