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
	 * Allow only channel identifiers, normalizing case and surrounding whitespace.
	 *
	 * @param mixed $value Untrusted channel name.
	 */
	public static function login( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$slug = strtolower( trim( $value ) );
		return preg_match( '/^[a-z0-9_]{1,64}$/D', $slug ) ? $slug : '';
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
	 * Read one stored streamer history snapshot.
	 *
	 * @param string $slug Validated channel slug.
	 * @return array<string,mixed>
	 */
	private static function history_record( string $slug ): array {
		$history = get_option( 'hs_streamers_decks_' . $slug, array() );
		return is_array( $history ) ? $history : array();
	}

	/**
	 * Resolve a slug or distinct Twitch login to its canonical profile slug, including archived histories.
	 *
	 * @param string $candidate Raw route segment.
	 */
	public static function resolve_slug( string $candidate ): string {
		$slug = self::login( $candidate );
		if ( '' === $slug ) {
			return '';
		}
		$players = self::index()['players'] ?? array();
		if ( isset( $players[ $slug ] ) ) {
			return $slug;
		}
		$by_login = self::logins_map( $players );
		if ( isset( $by_login[ $slug ] ) ) {
			return $by_login[ $slug ];
		}
		return self::archived_profile( $slug ) ? $slug : '';
	}

	/**
	 * Reconstruct a stable profile from saved deck history when a channel leaves the 30-day directory.
	 *
	 * @param string                   $slug    Validated profile slug.
	 * @param array<string,mixed>|null $history Optional pre-loaded history option.
	 * @return array<string,mixed>
	 */
	private static function archived_profile( string $slug, ?array $history = null ): array {
		$history = null === $history ? self::history_record( $slug ) : $history;
		$decks   = is_array( $history['decks'] ?? null ) ? $history['decks'] : array();
		$meta    = is_array( $history['profile'] ?? null ) ? $history['profile'] : array();
		$meta   += array(
			'name'        => '',
			'login'       => '',
			'avatar'      => '',
			'description' => '',
			'followers'   => null,
			'language'    => '',
			'links'       => array(),
			'total'       => null,
		);
		$name    = self::text( $meta['name'] );
		if ( array() === $decks || '' === $name ) {
			return array();
		}
		$login = self::login( $meta['login'] );
		$total = HS_Archetypes_Data::count( $history['total'] ?? $meta['total'] );
		return array(
			'slug'        => $slug,
			'login'       => '' !== $login ? $login : $slug,
			'name'        => $name,
			'avatar'      => self::avatar( $meta['avatar'] ),
			'description' => self::text( $meta['description'], 220 ),
			'followers'   => HS_Archetypes_Data::count( $meta['followers'] ),
			'language'    => 'ru' === $meta['language'] ? 'ru' : '',
			'links'       => is_array( $meta['links'] ) ? $meta['links'] : array(),
			'total'       => max( count( $decks ), $total ?? 0 ),
			'best'        => null,
			'last_played' => (int) ( $decks[0]['played'] ?? 0 ),
			'decks'       => array(),
		);
	}

	/**
	 * Merge history and recent decks by format and code, keeping the fresher record.
	 *
	 * @param array<mixed> $history Stored history decks.
	 * @param array<mixed> $recent  Directory recent preview decks.
	 * @return list<array<string,mixed>>
	 */
	private static function merge_decks( array $history, array $recent ): array {
		$by_key = array();
		foreach ( array_merge( $history, $recent ) as $deck ) {
			if ( ! is_array( $deck ) || ! is_string( $deck['code'] ?? null ) ) {
				continue;
			}
			$key = (string) ( $deck['format'] ?? '' ) . ':' . $deck['code'];
			if ( ! isset( $by_key[ $key ] ) || self::is_fresher_deck( $deck, $by_key[ $key ] ) ) {
				$by_key[ $key ] = $deck;
			}
		}
		$decks = array_values( $by_key );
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
	 * Derive strictly scoped summary metrics from a concrete deck list without leaking external state.
	 *
	 * @param list<array<string,mixed>> $decks Target deck slice.
	 * @return array<string,mixed>
	 */
	private static function summary_for( array $decks ): array {
		$acc = array(
			'wins'              => 0,
			'losses'            => 0,
			'decks_with_record' => 0,
			'decks_with_rank'   => 0,
			'best'              => null,
			'latest_rank'       => null,
			'first_played'      => 0,
			'last_played'       => 0,
			'vods'              => 0,
			'formats'           => array(),
		);
		foreach ( $decks as $deck ) {
			self::accumulate_deck( $acc, $deck );
		}
		$games = $acc['wins'] + $acc['losses'];
		return array(
			'stored'            => count( $decks ),
			'wins'              => $acc['wins'],
			'losses'            => $acc['losses'],
			'games'             => $games,
			'winrate'           => $games > 0 ? round( 100 * $acc['wins'] / $games, 1 ) : null,
			'decks_with_record' => $acc['decks_with_record'],
			'decks_with_rank'   => $acc['decks_with_rank'],
			'best'              => $acc['best'],
			'latest_rank'       => $acc['latest_rank'],
			'first_played'      => $acc['first_played'],
			'last_played'       => $acc['last_played'],
			'vods'              => $acc['vods'],
			'formats'           => array_keys( $acc['formats'] ),
		);
	}

	/**
	 * Fold one deck into a summary accumulator.
	 *
	 * @param array<string,mixed> $acc  Mutable summary accumulator.
	 * @param array<string,mixed> $deck Deck record.
	 */
	private static function accumulate_deck( array &$acc, array $deck ): void {
		$played = (int) ( $deck['played'] ?? 0 );
		if ( $played > 0 ) {
			$acc['first_played'] = 0 === $acc['first_played'] ? $played : min( $acc['first_played'], $played );
			$acc['last_played']  = max( $acc['last_played'], $played );
		}
		if ( is_int( $deck['wins'] ?? null ) && is_int( $deck['losses'] ?? null ) ) {
			$acc['wins']   += $deck['wins'];
			$acc['losses'] += $deck['losses'];
			if ( $deck['wins'] + $deck['losses'] > 0 ) {
				++$acc['decks_with_record'];
			}
		}
		$rank = self::deck_best_rank( $deck );
		if ( null !== $rank ) {
			++$acc['decks_with_rank'];
			$acc['best'] = null === $acc['best'] ? $rank : min( $acc['best'], $rank );
			if ( null === $acc['latest_rank'] ) {
				$acc['latest_rank'] = self::rank( $deck['latest'] ?? null ) ?? $rank;
			}
		}
		if ( '' !== (string) ( $deck['vod'] ?? '' ) ) {
			++$acc['vods'];
		}
		$acc['formats'][ (string) $deck['format'] ] = true;
	}

	/**
	 * Best confirmed Legend rank recorded on a single deck.
	 *
	 * @param array<string,mixed> $deck Deck record.
	 */
	private static function deck_best_rank( array $deck ): ?int {
		$peak   = self::rank( $deck['peak'] ?? null );
		$latest = self::rank( $deck['latest'] ?? null );
		if ( null === $peak ) {
			return $latest;
		}
		return null === $latest ? $peak : min( $peak, $latest );
	}

	/**
	 * Detect whether a loaded history snapshot is incomplete or lags behind the current directory.
	 *
	 * @param array<string,mixed> $profile       Streamer profile.
	 * @param array<string,mixed> $history       Stored history option.
	 * @param array<mixed>        $history_decks Stored history deck list.
	 * @param bool                $archived      True when streamer left the 30-day directory.
	 */
	private static function history_is_stale( array $profile, array $history, array $history_decks, bool $archived ): bool {
		if ( array() === $history_decks ) {
			return false;
		}
		if ( false === ( $history['complete'] ?? true ) ) {
			return true;
		}
		if ( $archived ) {
			return false;
		}
		$history_played = 0;
		foreach ( $history_decks as $deck ) {
			if ( is_array( $deck ) ) {
				$history_played = max( $history_played, (int) ( $deck['played'] ?? 0 ) );
			}
		}
		if ( (int) ( $profile['last_played'] ?? 0 ) > $history_played ) {
			return true;
		}
		$history_total = HS_Archetypes_Data::count( $history['total'] ?? null );
		return null !== $history_total && (int) ( $profile['total'] ?? 0 ) > $history_total;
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
	 * Normalize search tokens so spaces, underscores, hyphens and dots match uniformly.
	 *
	 * @param string $value Raw name, login or query.
	 */
	private static function compact_token( string $value ): string {
		$lower = mb_strtolower( trim( $value ) );
		return (string) preg_replace( '/[\s_.-]+/u', '', $lower );
	}

	/**
	 * Score how closely a streamer matches the search query (-1 = no match, 0 = exact, 1 = prefix, 2 = substring).
	 *
	 * @param array<string,mixed> $player Stored player.
	 * @param string              $query  Search string.
	 */
	private static function match_rank( array $player, string $query ): int {
		if ( '' === $query ) {
			return 0;
		}
		$needle  = mb_strtolower( trim( $query ) );
		$compact = self::compact_token( $query );
		$fields  = array(
			(string) ( $player['name'] ?? '' ),
			(string) ( $player['slug'] ?? '' ),
			self::player_login( $player ),
		);
		$best    = 99;
		foreach ( $fields as $raw ) {
			$lower = mb_strtolower( $raw );
			$short = self::compact_token( $raw );
			if ( $lower === $needle || ( '' !== $compact && $short === $compact ) ) {
				return 0;
			}
			if ( str_starts_with( $lower, $needle ) || ( '' !== $compact && str_starts_with( $short, $compact ) ) ) {
				$best = min( $best, 1 );
			} elseif ( str_contains( $lower, $needle ) || ( '' !== $compact && str_contains( $short, $compact ) ) ) {
				$best = min( $best, 2 );
			}
		}
		return 99 === $best ? -1 : $best;
	}

	/**
	 * Check top-level directory filters on a player row and return relevance score (-1 if excluded).
	 *
	 * @param array<string,mixed>  $player Player with live state attached.
	 * @param array<string,string> $args   Filters.
	 */
	private static function matches_player( array $player, array $args ): int {
		if ( ! empty( $args['live'] ) && empty( $player['live'] ) ) {
			return -1;
		}
		if ( ! empty( $args['language'] ) && 'ru' !== $player['language'] ) {
			return -1;
		}
		return self::match_rank( $player, $args['q'] ?? '' );
	}

	/**
	 * Merge matching recent and facet preview decks for filtered directory cards.
	 *
	 * @param list<array<string,mixed>> $recent   Matching recent decks.
	 * @param list<array<string,mixed>> $examples Matching facet decks.
	 * @return list<array<string,mixed>>
	 */
	private static function filtered_preview( array $recent, array $examples ): array {
		$decks = $recent ? $recent : $examples;
		usort( $decks, static fn( array $a, array $b ): int => (int) ( $b['played'] ?? 0 ) <=> (int) ( $a['played'] ?? 0 ) );
		return $decks;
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
			$score          = self::matches_player( $player, $args );
			if ( $score < 0 ) {
				continue;
			}
			$player['decks'] = self::matching( $player['decks'], $args );
			if ( $filtered ) {
				$examples        = self::matching( $facets[ $player['slug'] ] ?? array(), $args );
				$ranks           = array_values( array_filter( array_map( array( self::class, 'deck_best_rank' ), array_merge( $player['decks'], $examples ) ) ) );
				$player['decks'] = self::filtered_preview( $player['decks'], $examples );
				$player['best']  = $ranks ? min( $ranks ) : null;
			}
			if ( $player['decks'] ) {
				$player['_match'] = $score;
				$rows[]           = $player;
			}
		}
		$query = $args['q'] ?? '';
		$sort  = $args['sort'] ?? '';
		self::sort_catalogue( $rows, '' !== $query, 'rank' === $sort );
		return $rows;
	}

	/**
	 * Order filtered catalogue rows by search relevance first, then active sort.
	 *
	 * @param list<array<string,mixed>> $rows      Matched rows carrying temporary _match score.
	 * @param bool                      $has_query Active text search flag.
	 * @param bool                      $by_rank   Rank sort flag.
	 */
	private static function sort_catalogue( array &$rows, bool $has_query, bool $by_rank ): void {
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $has_query, $by_rank ): int {
				if ( $has_query && $a['_match'] !== $b['_match'] ) {
					return $a['_match'] <=> $b['_match'];
				}
				if ( $by_rank ) {
					return ( $a['best'] ?? PHP_INT_MAX ) <=> ( $b['best'] ?? PHP_INT_MAX );
				}
				return array( (bool) $b['live'], $b['decks'][0]['played'] ) <=> array( (bool) $a['live'], $a['decks'][0]['played'] );
			}
		);
		foreach ( $rows as &$row ) {
			unset( $row['_match'] );
		}
	}

	/**
	 * Compact local search index across the entire active directory (no external requests).
	 *
	 * @param array<string,array<string,mixed>> $players Active channels.
	 * @param array<string,array<string,mixed>> $live    Live channels keyed by login.
	 * @return list<array<string,mixed>>
	 */
	private static function directory_index( array $players, array $live ): array {
		$items = array();
		foreach ( $players as $player ) {
			$entry = self::directory_index_entry( $player, $live );
			if ( null !== $entry ) {
				$items[] = $entry;
			}
		}
		usort(
			$items,
			static fn( array $a, array $b ): int => array( (int) ( $b['v'] ?? 0 ), (int) $b['t'], $a['n'] ) <=> array( (int) ( $a['v'] ?? 0 ), (int) $a['t'], $b['n'] )
		);
		return $items;
	}

	/**
	 * Project one player into a compact search-index record.
	 *
	 * @param array<string,mixed>               $player Channel record.
	 * @param array<string,array<string,mixed>> $live   Live channels keyed by login.
	 * @return array<string,mixed>|null
	 */
	private static function directory_index_entry( array $player, array $live ): ?array {
		$slug = (string) ( $player['slug'] ?? '' );
		$name = (string) ( $player['name'] ?? '' );
		if ( '' === $slug || '' === $name ) {
			return null;
		}
		$login = self::player_login( $player );
		$entry = array(
			's' => $slug,
			'n' => $name,
			't' => (int) ( $player['total'] ?? 0 ),
		);
		if ( $login !== $slug ) {
			$entry['l'] = $login;
		}
		if ( ! empty( $player['best'] ) ) {
			$entry['r'] = (int) $player['best'];
		}
		if ( ! empty( $live[ $login ] ) ) {
			$entry['v'] = 1;
		}
		if ( 'ru' === ( $player['language'] ?? '' ) ) {
			$entry['ru'] = 1;
		}
		$played = (int) ( $player['last_played'] ?? 0 );
		if ( $played > 0 ) {
			$entry['d'] = (string) wp_date( 'd.m.Y', $played );
		}
		return $entry;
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
	 * Build profile-specific projection fields without bloating view().
	 *
	 * @param array<string,mixed>               $profile  Resolved channel profile.
	 * @param array<string,mixed>               $history  Stored history option.
	 * @param array<string,array<string,mixed>> $live     Live channels keyed by login.
	 * @param array<string,string>              $args     Selection filters.
	 * @param int                               $fetched  Directory snapshot timestamp.
	 * @param bool                              $archived True when outside the 30-day directory.
	 * @return array<string,mixed>
	 */
	private static function profile_view( array $profile, array $history, array $live, array $args, int $fetched, bool $archived ): array {
		$profile['live']  = $live[ self::player_login( $profile ) ] ?? null;
		$history_decks    = is_array( $history['decks'] ?? null ) ? $history['decks'] : array();
		$history_loaded   = array() !== $history_decks;
		$history_fetched  = $history_loaded ? (int) ( $history['fetched'] ?? 0 ) : 0;
		$history_complete = $history_loaded && (bool) ( $history['complete'] ?? true );
		$history_stale    = self::history_is_stale( $profile, $history, $history_decks, $archived );
		$decks            = self::merge_decks( $history_decks, $profile['decks'] );
		$summary          = self::summary_for( $decks );
		$is_filtered      = ! empty( $args['format'] ) || ! empty( $args['class'] );
		$filtered         = self::matching( $decks, $args );
		$filtered_summary = $is_filtered ? self::summary_for( $filtered ) : $summary;
		$week             = self::week( $filtered, $fetched > 0 ? $fetched : $history_fetched );
		return array(
			'profile'          => $profile,
			'archived'         => $archived,
			'summary'          => $summary,
			'filtered_summary' => $filtered_summary,
			'is_filtered'      => $is_filtered,
			'week'             => $week,
			'filtered'         => $filtered,
			'history_loaded'   => $history_loaded,
			'history_fetched'  => $history_fetched,
			'history_complete' => $history_complete,
			'history_stale'    => $history_stale,
			'directory_index'  => array(),
			'rows'             => $filtered,
		);
	}

	/**
	 * Read a single local page without HTTP calls.
	 *
	 * @param string               $slug Empty for directory.
	 * @param array<string,string> $args Selection.
	 * @return array<string,mixed>
	 */
	public static function view( string $slug, array $args ): array {
		$index           = self::index();
		$players         = $index['players'] ?? array();
		$fetched         = (int) ( $index['fetched'] ?? 0 );
		$stream          = get_option( 'hs_streamers_live', array() );
		$expires         = (int) ( $stream['observed'] ?? 0 ) + self::LIVE_TTL;
		$live            = $expires > time() && is_array( $stream['channels'] ?? null ) ? $stream['channels'] : array();
		$history         = '' !== $slug ? self::history_record( $slug ) : array();
		$archived        = '' !== $slug && ! isset( $players[ $slug ] );
		$profile         = $archived ? self::archived_profile( $slug, $history ) : ( $players[ $slug ] ?? array() );
		$by_login        = self::logins_map( $players );
		$directory_count = count( $players );
		if ( $profile ) {
			$state = self::profile_view( $profile, $history, $live, $args, $fetched, $archived );
		} else {
			$state = array(
				'profile'          => array(),
				'archived'         => false,
				'summary'          => array(),
				'filtered_summary' => array(),
				'is_filtered'      => false,
				'week'             => array(),
				'filtered'         => array(),
				'history_loaded'   => false,
				'history_fetched'  => 0,
				'history_complete' => false,
				'history_stale'    => false,
				'directory_index'  => self::directory_index( $players, $live ),
				'rows'             => self::catalogue( $players, $live, $args ),
			);
		}
		$total         = count( $state['rows'] );
		$size          = $profile ? 6 : 24;
		$page          = min( max( 1, (int) ( $args['pg'] ?? 1 ) ), max( 1, (int) ceil( $total / $size ) ) );
		$state['rows'] = array_slice( $state['rows'], ( $page - 1 ) * $size, $size );
		return $state + compact( 'directory_count', 'by_login', 'total', 'page', 'size', 'live', 'expires', 'fetched' );
	}
}
