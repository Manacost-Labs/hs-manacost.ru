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
	 * Accept only known channel platforms.
	 *
	 * @param array<mixed> $row Channel.
	 * @return array<string,string>
	 */
	private static function links( array $row ): array {
		$links  = array();
		$list   = is_array( $row['links'] ?? null ) ? $row['links'] : array();
		$list[] = array( 'url' => $row['youtube_url'] ?? '' );
		$list[] = array( 'url' => $row['x_url'] ?? '' );
		foreach ( $list as $item ) {
			$url = $item['url'] ?? '';
			if ( is_string( $url ) && preg_match( '~^https://(?:www\.)?(youtube\.com|x\.com|twitter\.com|discord\.gg|discord\.com|t\.me|vk\.com|boosty\.to|instagram\.com|tiktok\.com)/[^\s]+$~iD', $url, $parts ) ) {
				$links[ $parts[1] ] = $url;
			}
		}
		return $links;
	}

	/**
	 * Project public channel details and recent decks.
	 *
	 * @param array<mixed> $row Channel.
	 * @return array<string,mixed>
	 */
	public static function player( array $row ): array {
		$slug   = self::login( $row['slug'] ?? null );
		$name   = self::text( $row['display_name'] ?? '' );
		$avatar = $row['avatar_url'] ?? '';
		$decks  = self::decks( $row['recent_decks'] ?? null );
		if ( ! $slug || ! $name || ! $decks ) {
			return array();
		}
		return array(
			'slug'      => $slug,
			'login'     => self::login( $row['login'] ?? $slug ),
			'name'      => $name,
			'avatar'    => is_string( $avatar ) && str_starts_with( $avatar, 'https://static-cdn.jtvnw.net/jtv_user_pictures/' ) ? $avatar : '',
			'followers' => HS_Archetypes_Data::count( $row['followers'] ?? null ),
			'language'  => 'ru' === ( $row['language'] ?? '' ) ? 'ru' : '',
			'links'     => self::links( $row ),
			'total'     => HS_Archetypes_Data::count( $row['decks_total'] ?? null ) ?? count( $decks ),
			'best'      => HS_Archetypes_Data::count( $row['window']['best_rank'] ?? null ),
			'decks'     => $decks,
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
			if ( ! is_array( $row ) ) {
				continue;
			}
			$class  = HS_Archetypes_Data::normalize_class( $row['player_class'] ?? '' );
			$code   = $row['deck_code'] ?? '';
			$format = self::text( $row['format'] ?? '' );
			$played = HS_Archetypes_Data::time( $row['last_played_at'] ?? null );
			if ( ! isset( self::FORMATS[ $format ] ) || ! $class || ! $played || ! is_string( $code ) || null === HS_Archetypes_Data::decode( $code ) ) {
				continue;
			}
			$vod      = $row['vod']['url'] ?? '';
			$result[] = array(
				'code'   => $code,
				'class'  => $class,
				'format' => $format,
				'played' => $played,
				'name'   => self::text( $row['archetype'] ?? '' ),
				'peak'   => self::count_field( $row, 'peak_rank' ),
				'latest' => self::count_field( $row, 'latest_rank' ),
				'wins'   => self::count_field( $row, 'wins' ),
				'losses' => self::count_field( $row, 'losses' ),
				'vod'    => is_string( $vod ) && preg_match( '~^https://(?:www\.)?twitch\.tv/videos/[0-9]+(?:\?t=[0-9hms]+)?$~D', $vod ) ? $vod : '',
			);
		}
		return $result;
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
	 * Group recent decks by format and archetype.
	 *
	 * @param array<mixed> $decks Decks in reverse chronological order.
	 * @return array<string,mixed>
	 */
	private static function week( array $decks ): array {
		$week = array(
			'wins'   => 0,
			'losses' => 0,
			'decks'  => 0,
			'groups' => array(),
		);
		foreach ( $decks as $deck ) {
			if ( $deck['played'] < time() - 7 * DAY_IN_SECONDS ) {
				continue;
			}
			++$week['decks'];
			$week['wins']            += $deck['wins'];
			$week['losses']          += $deck['losses'];
			$key                      = $deck['format'] . ':' . $deck['class'] . ':' . $deck['name'];
			$week['groups'][ $key ] ??= array(
				'deck'   => $deck,
				'wins'   => 0,
				'losses' => 0,
				'count'  => 0,
			);
			++$week['groups'][ $key ]['count'];
			$week['groups'][ $key ]['wins']   += $deck['wins'];
			$week['groups'][ $key ]['losses'] += $deck['losses'];
		}
		return $week;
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
	 * Filter channels and rank the remaining results.
	 *
	 * @param array<mixed>         $players Active channels.
	 * @param array<mixed>         $live Live channels keyed by login.
	 * @param array<string,string> $args Filters.
	 * @return list<array<string,mixed>>
	 */
	private static function catalogue( array $players, array $live, array $args ): array {
		$rows     = array();
		$filtered = ! empty( $args['class'] ) || ! empty( $args['format'] );
		$facets   = $filtered ? get_option( 'hs_streamers_facets', array() ) : array();
		foreach ( $players as $player ) {
			$player['live'] = $live[ $player['login'] ] ?? null;
			if ( ( ! empty( $args['live'] ) && ! $player['live'] ) ||
				( ! empty( $args['language'] ) && 'ru' !== $player['language'] ) ||
				false === mb_stripos( $player['name'] . ' ' . $player['slug'], $args['q'] ?? '' ) ) {
				continue;
			}
			$player['decks'] = self::matching( $player['decks'], $args );
			if ( $filtered ) {
				$examples = self::matching( $facets[ $player['slug'] ] ?? array(), $args );
				$ranks    = array_filter( array_column( array_merge( $player['decks'], $examples ), 'peak' ) );
				if ( ! $player['decks'] ) {
					$player['decks'] = $examples;
				}
				$player['best'] = $ranks ? min( $ranks ) : null;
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
	 * Read a single local page without HTTP calls.
	 *
	 * @param string               $slug Empty for directory.
	 * @param array<string,string> $args Selection.
	 * @return array<string,mixed>
	 */
	public static function view( string $slug, array $args ): array {
		$index   = self::index();
		$players = $index['players'] ?? array();
		$stream  = get_option( 'hs_streamers_live', array() );
		$expires = (int) ( $stream['observed'] ?? 0 ) + self::LIVE_TTL;
		$live    = $expires > time() ? $stream['channels'] : array();
		$profile = $players[ $slug ] ?? array();
		$week    = array();
		if ( $profile ) {
			$profile['live']   = $live[ $profile['login'] ] ?? null;
			$history           = get_option( 'hs_streamers_decks_' . $slug, array() );
			$profile['ladder'] = $history['ladder'] ?? '';
			$decks             = array_column( array_merge( $history['decks'] ?? array(), $profile['decks'] ), null, 'code' );
			usort( $decks, static fn( $a, $b ) => $b['played'] <=> $a['played'] );
			$week = self::week( $decks );
			$rows = self::matching( $decks, $args );
		} else {
			$rows = self::catalogue( $players, $live, $args );
		}
		$total   = count( $rows );
		$size    = $profile ? 6 : 24;
		$page    = min( max( 1, (int) ( $args['pg'] ?? 1 ) ), max( 1, (int) ceil( $total / $size ) ) );
		$rows    = array_slice( $rows, ( $page - 1 ) * $size, $size );
		$fetched = $index['fetched'] ?? 0;
		return compact( 'profile', 'week', 'rows', 'total', 'page', 'size', 'live', 'expires', 'fetched' );
	}
}
