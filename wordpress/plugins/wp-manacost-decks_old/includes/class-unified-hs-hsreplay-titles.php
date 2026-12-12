<?php
/**
 * Match HSReplay imports against public HSGuru builds before the title, slug and
 * archetype are saved. The existing translation hook owns the Russian spelling.
 *
 * @package Unified_HS_Plugins
 */

defined( 'ABSPATH' ) || exit;

/** Local archetype matching for newly imported decks. */
final class Unified_HS_HSReplay_Titles {
	const OPTION   = 'unified_hs_hsreplay_builds';
	const COOLDOWN = 'unified_hs_hsreplay_next_refresh';
	const FORMATS  = array(
		1 => 'wild',
		2 => 'standard',
	);

	/** Register creation and background refresh hooks. */
	public static function init(): void {
		add_filter( 'rest_pre_insert_hs_deck', array( __CLASS__, 'prepare_title' ), 10, 2 );
		add_action( Unified_HS_Archetype_Translations::CRON_HOOK, array( __CLASS__, 'refresh' ), 20 );
	}

	/** Whether both the shared client and this importer are enabled. */
	private static function enabled(): bool {
		return ( ! defined( 'MANACOST_KOLODA_API_ENABLED' ) || MANACOST_KOLODA_API_ENABLED )
			&& apply_filters( 'unified_hs_hsreplay_titles_enabled', true );
	}

	/**
	 * Deckview creates via core REST, then sends stats in a separate request.
	 *
	 * @param stdClass        $post    Prepared post fields.
	 * @param WP_REST_Request $request Incoming request with source and deck code.
	 * @return stdClass
	 */
	public static function prepare_title( $post, WP_REST_Request $request ) {
		$meta = $request->get_param( 'meta' );
		if ( isset( $post->post_title ) && empty( $post->ID ) && ! isset( $request['id'] ) && is_array( $meta ) ) {
			$post->post_title = self::resolve( $post->post_title, $meta['_deck_source_url'] ?? '', $meta['_deck_code'] ?? '' );
		}
		return $post;
	}

	/**
	 * Pass the English identifier to the existing translation and attribution hooks.
	 *
	 * @param string $title Incoming title.
	 * @param mixed  $url   Untrusted source URL.
	 * @param mixed  $code  Untrusted deck code.
	 * @return string Recognized archetype or the original title.
	 */
	public static function resolve( $title, $url, $code ) {
		if ( ! is_string( $url ) || ! preg_match( '~^https?://(?:www\.)?hsreplay\.net/decks/[A-Za-z0-9_-]+(?:[/?#]|$)~i', $url )
			|| ! self::enabled() ) {
			return $title;
		}
		$deck = self::composition( $code );
		if ( ! $deck ) {
			return $title;
		}
		$catalog = get_option( self::OPTION, array() );
		$group   = $catalog[ $deck['format'] ] ?? array();
		if ( ( $group['time'] ?? 0 ) < time() - 2 * DAY_IN_SECONDS ) {
			return $title;
		}
		$matches = array();
		foreach ( $group['builds'][ $deck['bucket'] ] ?? array() as $name => $builds ) {
			foreach ( $builds as $cards ) {
				$shared = 0;
				foreach ( $deck['cards'] as $card => $copies ) {
					$shared += min( $copies, $cards[ $card ] ?? 0 );
				}
				$matches[ $name ] = max( $shared, $matches[ $name ] ?? 0 );
			}
		}
		if ( ! $matches ) {
			return $title;
		}
		arsort( $matches );
		$name   = array_key_first( $matches );
		$size   = array_sum( $deck['cards'] );
		$scores = array_values( $matches );
		// An exact match wins unless ambiguous. A variant needs at least 90%
		// overlap and a lead of two cards over any other archetype.
		if ( $scores[0] * 10 < $size * 9 || $scores[0] - ( $scores[1] ?? 0 ) < ( $scores[0] === $size ? 1 : 2 ) ) {
			return $title;
		}
		// A single defining card can distinguish two otherwise similar decks.
		// Only an exact match may displace a known competing archetype.
		if ( $scores[0] < $size ) {
			$incoming = self::translated_key( $title );
			foreach ( array_keys( $matches ) as $candidate ) {
				if ( $candidate !== $name && self::translated_key( $candidate ) === $incoming ) {
					return $title;
				}
			}
		}
		$label = Unified_HS_Archetype_Translations::lookup( $name );
		return Unified_HS_Archetype_Translations::has_cyrillic( $label ) ? $name : $title;
	}

	/**
	 * Compare dictionary aliases, including DK/DH, with the same Russian label.
	 *
	 * @param string $name Incoming title or reference archetype.
	 */
	private static function translated_key( string $name ): string {
		$translated = Unified_HS_Archetype_Translations::lookup( $name );
		return Unified_HS_Archetype_Translations::label_key( '' === $translated ? $name : $translated );
	}

	/**
	 * Ignore hero skins and card order while retaining sideboard owners and quantities.
	 *
	 * @param mixed $code Raw deck code.
	 * @return array{format: string, bucket: string, cards: array<int,int>}|null
	 */
	private static function composition( $code ) {
		if ( ! is_string( $code ) || strlen( $code ) > 1024 ) {
			return null;
		}
		$code = trim( $code );
		if ( ! preg_match( '~^[A-Za-z0-9+/]+={0,2}$~D', $code ) ) {
			return null;
		}
		$deck = Unified_HS_Deckstring_Helper::decode( $code );
		if ( is_wp_error( $deck ) || ! $deck['complete'] || ! $deck['hero_class'] || count( $deck['heroes'] ) !== 1
			|| ! is_int( $deck['format'] ) || ! isset( self::FORMATS[ $deck['format'] ] ) ) {
			return null;
		}
		$size = array_sum( $deck['cards'] );
		if ( ! in_array( $size, array( 20, 30, 40 ), true ) ) {
			return null;
		}
		$boards = $deck['sideboards'];
		ksort( $boards );
		foreach ( $boards as $owner => $cards ) {
			ksort( $boards[ $owner ] );
		}
		return array(
			'format' => self::FORMATS[ $deck['format'] ],
			'bucket' => $deck['hero_class'] . ':' . $size . ':' . wp_json_encode( $boards ),
			'cards'  => $deck['cards'],
		);
	}

	/** Called by the dictionary cron. Never fetch during requests to create or display a deck. */
	public static function refresh(): void {
		if ( ! self::enabled() || ! class_exists( 'Manacost_Koloda_API' ) || get_transient( self::COOLDOWN ) ) {
			return;
		}
		set_transient( self::COOLDOWN, 1, HOUR_IN_SECONDS );
		$catalog = get_option( self::OPTION, array() );
		foreach ( self::FORMATS as $format ) {
			$builds = self::fetch_builds( $format );
			if ( $builds ) {
				$catalog[ $format ] = array(
					'time'   => time(),
					'builds' => $builds,
				);
			}
			do_action( 'unified_hs_hsreplay_catalog_result', $format, count( $builds ) );
		}
		update_option( self::OPTION, $catalog, false );
	}

	/**
	 * Load complete pages from one catalog snapshot or keep the last good copy.
	 *
	 * @param string $format Standard or Wild.
	 * @return array<string,array<string,list<array<int,int>>>> Builds by composition and name.
	 */
	private static function fetch_builds( $format ) {
		$builds  = array();
		$total   = 0;
		$version = null;
		for ( $offset = 0; $offset < 500; $offset += 100 ) {
			$result = Manacost_Koloda_API::get(
				'/v1/hsguru/archetypes',
				array(
					'format'    => $format,
					'has_decks' => 'true',
					'limit'     => 100,
					'offset'    => $offset,
				),
				300
			);
			if ( is_wp_error( $result ) || $result['stale'] ) {
				return array();
			}
			$meta    = $result['data']['meta'] ?? array();
			$rows    = $result['data']['data'] ?? null;
			$count   = $meta['count'] ?? 0;
			$current = array( $count, $meta['fetched_at'] ?? '', $meta['current_period'] ?? '' );
			if ( ( $meta['source_id'] ?? '' ) !== 'hsguru_meta_matrix' || ( $meta['stale'] ?? true ) !== false
				|| ! is_int( $count ) || $count < 1 || $count > 500 || ( $meta['offset'] ?? 0 ) !== $offset
				|| ! is_array( $rows ) || count( $rows ) !== min( 100, $count - $offset )
				|| ( null !== $version && $current !== $version ) ) {
				return array();
			}
			$version = $current;
			foreach ( $rows as $row ) {
				$name = $row['archetype'] ?? '';
				if ( ! is_string( $name ) || strlen( $name ) > 120 || sanitize_text_field( $name ) !== $name
					|| ! Unified_HS_Archetype_Translations::looks_english( $name ) || ( $row['format'] ?? '' ) !== $format
					|| empty( $row['decks'] ) || ! is_array( $row['decks'] )
					|| ( array_key_exists( 'deck_count', $row ) && count( $row['decks'] ) !== $row['deck_count'] ) ) {
					return array();
				}
				foreach ( $row['decks'] as $example ) {
					if ( ++$total > 10000 ) {
						return array();
					}
					$deck = self::composition( $example['deck_code'] ?? '' );
					if ( ! $deck || $deck['format'] !== $format ) {
						// Dropping one competitor could turn a tie into a false match.
						return array();
					}
					$builds[ $deck['bucket'] ][ $name ][] = $deck['cards'];
				}
			}
			if ( $offset + count( $rows ) === $count ) {
				return $builds;
			}
		}
		return array();
	}
}
