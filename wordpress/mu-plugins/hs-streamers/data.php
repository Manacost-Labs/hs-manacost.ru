<?php
/**
 * Public streamer records and local filter projections.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only public profile fields, local deck codes and vetted external links. */
final class HS_Streamers_Data {
	public const FORMATS  = array(
		'standard' => 'Стандарт',
		'wild'     => 'Вольный',
	);
	public const LIVE_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Ordered allowlist of public social and streaming platforms.
	 *
	 * @var array<string,string>
	 */
	public const PLATFORMS = array(
		'twitch'     => 'Twitch',
		'youtube'    => 'YouTube',
		'x'          => 'X',
		'telegram'   => 'Telegram',
		'vk'         => 'VK',
		'boosty'     => 'Boosty',
		'discord'    => 'Discord',
		'kick'       => 'Kick',
		'instagram'  => 'Instagram',
		'tiktok'     => 'TikTok',
		'facebook'   => 'Facebook',
		'threads'    => 'Threads',
		'liquipedia' => 'Liquipedia',
	);

	/**
	 * Allow only channel identifiers.
	 *
	 * @param mixed $value Untrusted channel name.
	 */
	public static function login( $value ): string {
		return is_string( $value ) && preg_match( '/^[a-z0-9_]{1,64}$/D', $value ) ? $value : '';
	}

	/**
	 * Bound untrusted public text.
	 *
	 * @param mixed $value Provider text.
	 * @param int   $limit Display limit.
	 */
	public static function text( $value, int $limit = 80 ): string {
		return is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, $limit ) : '';
	}

	/**
	 * Parse a strict HTTPS URL without credentials, ports or control characters.
	 *
	 * @param mixed $value Untrusted URL candidate.
	 * @return array{url:string,host:string,path:string}|null
	 */
	private static function parse_https( $value ): ?array {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$url = trim( $value );
		if ( '' === $url || strlen( $url ) > 300 || preg_match( '/[\x00-\x1f\x7f\s<>"\'\\\\]/', $url ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return null;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path = (string) ( $parts['path'] ?? '' );
		if ( '' === $host || '' === $path || '/' === $path ) {
			return null;
		}
		return array(
			'url'  => $url,
			'host' => $host,
			'path' => $path,
		);
	}

	/**
	 * Map a vetted host and path to a canonical platform key.
	 *
	 * @param string $host Normalized lowercase hostname.
	 * @param string $path URL path.
	 */
	private static function platform_for( string $host, string $path ): string {
		$bare = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		if ( 'discord.com' === $bare ) {
			return str_starts_with( $path, '/invite/' ) && strlen( $path ) > 8 ? 'discord' : '';
		}
		if ( 'liquipedia.net' === $bare ) {
			return str_starts_with( $path, '/hearthstone/' ) && strlen( $path ) > 13 ? 'liquipedia' : '';
		}
		$hosts = array(
			'youtube.com'   => 'youtube',
			'm.youtube.com' => 'youtube',
			'youtu.be'      => 'youtube',
			'x.com'         => 'x',
			'twitter.com'   => 'x',
			't.me'          => 'telegram',
			'vk.com'        => 'vk',
			'boosty.to'     => 'boosty',
			'discord.gg'    => 'discord',
			'kick.com'      => 'kick',
			'instagram.com' => 'instagram',
			'tiktok.com'    => 'tiktok',
			'facebook.com'  => 'facebook',
			'threads.net'   => 'threads',
		);
		return $hosts[ $bare ] ?? '';
	}

	/**
	 * Accept only vetted social platform links, deduplicated by canonical platform key.
	 *
	 * @param array<mixed> $row Channel payload.
	 * @return array<string,string>
	 */
	public static function links( array $row ): array {
		$candidates = array(
			$row['youtube_url'] ?? '',
			$row['x_url'] ?? '',
		);
		foreach ( is_array( $row['links'] ?? null ) ? $row['links'] : array() as $item ) {
			$candidates[] = is_array( $item ) ? ( $item['url'] ?? '' ) : $item;
		}
		$found = array();
		foreach ( $candidates as $candidate ) {
			$parsed = self::parse_https( $candidate );
			if ( null === $parsed ) {
				continue;
			}
			$platform = self::platform_for( $parsed['host'], $parsed['path'] );
			if ( '' !== $platform && ! isset( $found[ $platform ] ) ) {
				$found[ $platform ] = $parsed['url'];
			}
		}
		$ordered = array();
		foreach ( array_keys( self::PLATFORMS ) as $platform ) {
			if ( 'twitch' !== $platform && isset( $found[ $platform ] ) ) {
				$ordered[ $platform ] = $found[ $platform ];
			}
		}
		return $ordered;
	}

	/**
	 * Build the full ordered map of verified social links for a profile, including Twitch.
	 * Handles legacy hostname-keyed snapshots gracefully during rollout.
	 *
	 * @param array<string,mixed> $player Stored player record.
	 * @return array<string,string>
	 */
	public static function social_links( array $player ): array {
		$login  = self::login( $player['login'] ?? '' );
		$slug   = self::login( $player['slug'] ?? '' );
		$handle = '' !== $login ? $login : $slug;
		$result = array();
		if ( '' !== $handle ) {
			$result['twitch'] = 'https://www.twitch.tv/' . $handle;
		}
		$stored = is_array( $player['links'] ?? null ) ? $player['links'] : array();
		$extra  = self::links( array( 'links' => array_values( $stored ) ) );
		return $result + $extra;
	}

	/**
	 * Validate a Twitch CDN avatar URL.
	 *
	 * @param mixed $value Raw avatar URL.
	 */
	private static function avatar( $value ): string {
		$parsed = self::parse_https( $value );
		if ( null === $parsed || 'static-cdn.jtvnw.net' !== $parsed['host'] || ! str_starts_with( $parsed['path'], '/jtv_user_pictures/' ) ) {
			return '';
		}
		return $parsed['url'];
	}

	/**
	 * Positive Legend rank (>= 1) or null.
	 *
	 * @param mixed $value Raw rank.
	 */
	private static function rank( $value ): ?int {
		$rank = HS_Archetypes_Data::count( $value );
		return null !== $rank && $rank >= 1 ? $rank : null;
	}

	/**
	 * Project public channel details and recent decks.
	 *
	 * @param array<mixed> $row Channel.
	 * @return array<string,mixed>
	 */
	public static function player( array $row ): array {
		$row   = self::player_defaults( $row );
		$slug  = self::login( $row['slug'] );
		$name  = self::text( $row['display_name'] );
		$decks = self::decks( $row['recent_decks'] );
		if ( '' === $slug || '' === $name || array() === $decks ) {
			return array();
		}
		$login       = self::login( $row['login'] );
		$last_played = HS_Archetypes_Data::time( $row['last_played_at'] );
		$window      = is_array( $row['window'] ) ? $row['window'] : array();
		return array(
			'slug'        => $slug,
			'login'       => '' !== $login ? $login : $slug,
			'name'        => $name,
			'avatar'      => self::avatar( $row['avatar_url'] ),
			'description' => self::text( $row['description'], 220 ),
			'followers'   => HS_Archetypes_Data::count( $row['followers'] ),
			'language'    => 'ru' === $row['language'] ? 'ru' : '',
			'links'       => self::links( $row ),
			'total'       => HS_Archetypes_Data::count( $row['decks_total'] ) ?? count( $decks ),
			'best'        => self::rank( $window['best_rank'] ?? null ),
			'last_played' => $last_played > 0 ? $last_played : (int) $decks[0]['played'],
			'decks'       => $decks,
		);
	}

	/**
	 * Ensure expected keys exist on a raw player row before normalization.
	 *
	 * @param array<mixed> $row Raw provider row.
	 * @return array<string,mixed>
	 */
	private static function player_defaults( array $row ): array {
		return $row + array(
			'slug'           => null,
			'login'          => '',
			'display_name'   => '',
			'recent_decks'   => null,
			'last_played_at' => null,
			'window'         => null,
			'avatar_url'     => '',
			'description'    => '',
			'followers'      => null,
			'language'       => '',
			'decks_total'    => null,
		);
	}

	/**
	 * Preserve missing statistics separately from zero.
	 *
	 * @param array<mixed> $row Deck.
	 * @param string       $key Field.
	 */
	private static function count_field( array $row, string $key ): ?int {
		return HS_Archetypes_Data::count( $row[ $key ] ?? null );
	}

	/**
	 * Normalize playable decks and optional recording links.
	 *
	 * @param mixed $rows Provider deck list.
	 * @return list<array<string,mixed>>
	 */
	public static function decks( $rows ): array {
		$result = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$deck = is_array( $row ) ? self::deck_row( $row ) : null;
			if ( null !== $deck ) {
				$result[] = $deck;
			}
		}
		return $result;
	}

	/**
	 * Normalize a single deck row or return null when unplayable.
	 *
	 * @param array<mixed> $row Raw provider deck row.
	 * @return array<string,mixed>|null
	 */
	private static function deck_row( array $row ): ?array {
		$row   += array(
			'player_class'   => '',
			'deck_code'      => '',
			'format'         => '',
			'last_played_at' => null,
			'first_seen_at'  => null,
			'archetype'      => '',
			'peak_rank'      => null,
			'latest_rank'    => null,
			'worst_rank'     => null,
			'vod'            => null,
		);
		$class  = HS_Archetypes_Data::normalize_class( $row['player_class'] );
		$code   = $row['deck_code'];
		$format = self::text( $row['format'] );
		$played = HS_Archetypes_Data::time( $row['last_played_at'] );
		if ( ! isset( self::FORMATS[ $format ] ) || '' === $class || 0 === $played || ! is_string( $code ) || null === HS_Archetypes_Data::decode( $code ) ) {
			return null;
		}
		$vod_row = is_array( $row['vod'] ) ? $row['vod'] : array();
		$vod_raw = $vod_row['url'] ?? '';
		$vod     = is_string( $vod_raw ) && preg_match( '~^https://(?:www\.)?twitch\.tv/videos/[0-9]+(?:\?t=[0-9hms]+)?$~D', $vod_raw ) ? $vod_raw : '';
		return array(
			'code'       => $code,
			'class'      => $class,
			'format'     => $format,
			'played'     => $played,
			'first_seen' => HS_Archetypes_Data::time( $row['first_seen_at'] ),
			'name'       => self::text( $row['archetype'] ),
			'peak'       => self::rank( $row['peak_rank'] ),
			'latest'     => self::rank( $row['latest_rank'] ),
			'worst'      => self::rank( $row['worst_rank'] ),
			'wins'       => self::count_field( $row, 'wins' ),
			'losses'     => self::count_field( $row, 'losses' ),
			'vod'        => $vod,
			'vod_title'  => '' !== $vod ? self::text( $vod_row['title'] ?? '', 100 ) : '',
		);
	}

	/**
	 * Read the last successful directory.
	 *
	 * @return array<string,mixed>
	 */
	public static function index(): array {
		$data = get_option( 'hs_streamers_index', array() );
		return is_array( $data ) && is_array( $data['players'] ?? null ) ? $data : array();
	}

	/**
	 * Merge history and recent decks by code, keeping the fresher record.
	 *
	 * @param array<mixed> $history Stored history decks.
	 * @param array<mixed> $recent  Directory recent preview decks.
	 * @return list<array<string,mixed>>
	 */
	private static function merge_decks( array $history, array $recent ): array {
		$by_code = array();
		foreach ( array_merge( $history, $recent ) as $deck ) {
			if ( ! is_array( $deck ) || ! is_string( $deck['code'] ?? null ) ) {
				continue;
			}
			$code = $deck['code'];
			if ( ! isset( $by_code[ $code ] ) || self::is_fresher_deck( $deck, $by_code[ $code ] ) ) {
				$by_code[ $code ] = $deck;
			}
		}
		$decks = array_values( $by_code );
		usort( $decks, static fn( array $a, array $b ): int => (int) $b['played'] <=> (int) $a['played'] );
		return $decks;
	}

	/**
	 * Decide whether a candidate deck record should replace an already-seen one with the same code.
	 *
	 * @param array<string,mixed> $candidate New deck record.
	 * @param array<string,mixed> $current   Existing deck record.
	 */
	private static function is_fresher_deck( array $candidate, array $current ): bool {
		$cand_played = (int) ( $candidate['played'] ?? 0 );
		$curr_played = (int) ( $current['played'] ?? 0 );
		if ( $cand_played !== $curr_played ) {
			return $cand_played > $curr_played;
		}
		$cand_games = null !== ( $candidate['wins'] ?? null ) && null !== ( $candidate['losses'] ?? null )
			? (int) $candidate['wins'] + (int) $candidate['losses']
			: -1;
		$curr_games = null !== ( $current['wins'] ?? null ) && null !== ( $current['losses'] ?? null )
			? (int) $current['wins'] + (int) $current['losses']
			: -1;
		if ( $cand_games !== $curr_games ) {
			return $cand_games > $curr_games;
		}
		return '' !== (string) ( $candidate['vod'] ?? '' ) && '' === (string) ( $current['vod'] ?? '' );
	}

	/**
	 * Group decks from the 7-day window ending at the snapshot timestamp.
	 *
	 * @param list<array<string,mixed>> $decks   Decks in reverse chronological order.
	 * @param int                       $fetched Snapshot timestamp.
	 * @return array<string,mixed>
	 */
	private static function week( array $decks, int $fetched ): array {
		$anchor = $fetched > 0 ? $fetched : time();
		$cutoff = $anchor - 7 * DAY_IN_SECONDS;
		$week   = array(
			'wins'       => 0,
			'losses'     => 0,
			'has_record' => false,
			'decks'      => 0,
			'from'       => $cutoff,
			'to'         => $anchor,
			'groups'     => array(),
		);
		foreach ( $decks as $deck ) {
			if ( (int) $deck['played'] < $cutoff ) {
				continue;
			}
			++$week['decks'];
			$has_wl = null !== ( $deck['wins'] ?? null ) && null !== ( $deck['losses'] ?? null );
			$wins   = $has_wl ? (int) $deck['wins'] : 0;
			$losses = $has_wl ? (int) $deck['losses'] : 0;
			if ( $has_wl ) {
				$week['has_record'] = true;
				$week['wins']      += $wins;
				$week['losses']    += $losses;
			}
			$key                      = $deck['format'] . ':' . $deck['class'] . ':' . $deck['name'];
			$week['groups'][ $key ] ??= array(
				'deck'       => $deck,
				'wins'       => 0,
				'losses'     => 0,
				'has_record' => false,
				'count'      => 0,
			);
			++$week['groups'][ $key ]['count'];
			if ( $has_wl ) {
				$week['groups'][ $key ]['has_record'] = true;
				$week['groups'][ $key ]['wins']      += $wins;
				$week['groups'][ $key ]['losses']    += $losses;
			}
		}
		return $week;
	}

	/**
	 * Derive confirmed summary metrics from stored streamer decks.
	 *
	 * @param list<array<string,mixed>> $decks   Streamer decks.
	 * @param array<string,mixed>       $profile Streamer profile record.
	 * @return array<string,mixed>
	 */
	private static function summary( array $decks, array $profile ): array {
		$wins        = 0;
		$losses      = 0;
		$best        = self::rank( $profile['best'] ?? null );
		$last_played = (int) ( $profile['last_played'] ?? 0 );
		$vods        = 0;
		$formats     = array();
		foreach ( $decks as $deck ) {
			$last_played = max( $last_played, (int) $deck['played'] );
			if ( null !== ( $deck['wins'] ?? null ) && null !== ( $deck['losses'] ?? null ) ) {
				$wins   += (int) $deck['wins'];
				$losses += (int) $deck['losses'];
			}
			foreach ( array( 'peak', 'latest' ) as $rk ) {
				$rank = self::rank( $deck[ $rk ] ?? null );
				if ( null !== $rank && ( null === $best || $rank < $best ) ) {
					$best = $rank;
				}
			}
			if ( '' !== (string) ( $deck['vod'] ?? '' ) ) {
				++$vods;
			}
			$formats[ (string) $deck['format'] ] = true;
		}
		$games = $wins + $losses;
		return array(
			'stored'      => count( $decks ),
			'wins'        => $wins,
			'losses'      => $losses,
			'games'       => $games,
			'winrate'     => $games > 0 ? round( 100 * $wins / $games, 1 ) : null,
			'best'        => $best,
			'last_played' => $last_played,
			'vods'        => $vods,
			'formats'     => array_keys( $formats ),
		);
	}

	/**
	 * Apply both filters to the same deck.
	 *
	 * @param array<mixed>         $decks Saved decks.
	 * @param array<string,string> $args Selection.
	 * @return list<array<string,mixed>>
	 */
	private static function matching( array $decks, array $args ): array {
		return array_values(
			array_filter(
				$decks,
				static fn( $deck ) =>
				( empty( $args['format'] ) || $deck['format'] === $args['format'] ) &&
				( empty( $args['class'] ) || $deck['class'] === $args['class'] )
			)
		);
	}

	/**
	 * Check top-level directory filters on a player row.
	 *
	 * @param array<string,mixed>  $player Player with live state attached.
	 * @param array<string,string> $args   Filters.
	 */
	private static function matches_player( array $player, array $args ): bool {
		if ( ! empty( $args['live'] ) && empty( $player['live'] ) ) {
			return false;
		}
		if ( ! empty( $args['language'] ) && 'ru' !== $player['language'] ) {
			return false;
		}
		$query = $args['q'] ?? '';
		return '' === $query || false !== mb_stripos( $player['name'] . ' ' . $player['slug'], $query );
	}

	/**
	 * Filter channels and rank the remaining results.
	 *
	 * @param array<mixed>         $players Active channels.
	 * @param array<mixed>         $live    Live channels keyed by login.
	 * @param array<string,string> $args    Filters.
	 * @return list<array<string,mixed>>
	 */
	private static function catalogue( array $players, array $live, array $args ): array {
		$rows     = array();
		$filtered = ! empty( $args['class'] ) || ! empty( $args['format'] );
		$facets   = $filtered ? get_option( 'hs_streamers_facets', array() ) : array();
		foreach ( $players as $player ) {
			$login          = self::player_login( $player );
			$player['live'] = $live[ $login ] ?? null;
			if ( ! self::matches_player( $player, $args ) ) {
				continue;
			}
			$player['decks'] = self::matching( $player['decks'], $args );
			if ( $filtered ) {
				$examples        = self::matching( $facets[ $player['slug'] ] ?? array(), $args );
				$ranks           = array_filter( array_column( array_merge( $player['decks'], $examples ), 'peak' ) );
				$player['decks'] = $player['decks'] ? $player['decks'] : $examples;
				$player['best']  = $ranks ? min( $ranks ) : null;
			}
			if ( $player['decks'] ) {
				$rows[] = $player;
			}
		}
		if ( 'rank' === ( $args['sort'] ?? '' ) ) {
			usort( $rows, static fn( $a, $b ) => ( $a['best'] ?? PHP_INT_MAX ) <=> ( $b['best'] ?? PHP_INT_MAX ) );
		} else {
			usort( $rows, static fn( $a, $b ) => array( (bool) $b['live'], $b['decks'][0]['played'] ) <=> array( (bool) $a['live'], $a['decks'][0]['played'] ) );
		}
		return $rows;
	}

	/**
	 * Effective Twitch login for a stored player record.
	 *
	 * @param array<string,mixed> $player Stored player.
	 */
	private static function player_login( array $player ): string {
		$login = (string) ( $player['login'] ?? '' );
		return '' !== $login ? $login : (string) ( $player['slug'] ?? '' );
	}

	/**
	 * Map Twitch logins to directory profile slugs.
	 *
	 * @param array<string,array<string,mixed>> $players Stored directory players.
	 * @return array<string,string>
	 */
	private static function logins_map( array $players ): array {
		$by_login = array();
		foreach ( $players as $slug => $player ) {
			$login = self::player_login( $player );
			if ( '' !== $login ) {
				$by_login[ $login ] = (string) $slug;
			}
		}
		return $by_login;
	}

	/**
	 * Read a single local page without HTTP calls.
	 *
	 * @param string               $slug Empty for directory.
	 * @param array<string,string> $args Selection.
	 * @return array<string,mixed>
	 */
	public static function view( string $slug, array $args ): array {
		$index          = self::index();
		$players        = $index['players'] ?? array();
		$fetched        = (int) ( $index['fetched'] ?? 0 );
		$stream         = get_option( 'hs_streamers_live', array() );
		$expires        = (int) ( $stream['observed'] ?? 0 ) + self::LIVE_TTL;
		$live           = $expires > time() && is_array( $stream['channels'] ?? null ) ? $stream['channels'] : array();
		$profile        = $players[ $slug ] ?? array();
		$by_login       = self::logins_map( $players );
		$week           = array();
		$filtered       = array();
		$summary        = array();
		$history_loaded = false;
		if ( $profile ) {
			$profile['live'] = $live[ self::player_login( $profile ) ] ?? null;
			$history         = get_option( 'hs_streamers_decks_' . $slug, array() );
			$history_decks   = is_array( $history['decks'] ?? null ) ? $history['decks'] : array();
			$history_loaded  = array() !== $history_decks;
			$decks           = self::merge_decks( $history_decks, $profile['decks'] );
			$summary         = self::summary( $decks, $profile );
			$week            = self::week( $decks, $fetched );
			$filtered        = self::matching( $decks, $args );
			$rows            = $filtered;
		} else {
			$rows = self::catalogue( $players, $live, $args );
		}
		$total = count( $rows );
		$size  = $profile ? 6 : 24;
		$page  = min( max( 1, (int) ( $args['pg'] ?? 1 ) ), max( 1, (int) ceil( $total / $size ) ) );
		$rows  = array_slice( $rows, ( $page - 1 ) * $size, $size );
		return compact( 'profile', 'summary', 'week', 'filtered', 'history_loaded', 'by_login', 'rows', 'total', 'page', 'size', 'live', 'expires', 'fetched' );
	}
}
