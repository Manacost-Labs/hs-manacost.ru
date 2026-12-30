<?php
/**
 * Streamer directory and profiles inside Newspaper.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/../common-virtual-page/query.php';

/** Virtual routes, request state and assets. */
final class HS_Streamers_Page {
	use HS_Virtual_Page_Query;

	private const QUERY_VAR     = 'hs_streamers';
	public const BASE           = '/streamers/';
	public const DISABLE_OPTION = 'hs_streamers_disabled';
	/**
	 * Escaped page markup.
	 *
	 * @var string
	 */
	public static string $body = '';
	/**
	 * Channel or empty directory.
	 *
	 * @var string
	 */
	public static string $slug = '';
	/**
	 * Selected view for the head and body.
	 *
	 * @var array<string,mixed>
	 */
	public static array $view = array();

	/** Register routing before the theme runs. */
	public static function register(): void {
		add_filter( 'hs_leaderboards_faces', array( self::class, 'faces' ) );
		add_filter( 'hs_leaderboards_player_decks', array( self::class, 'player_decks' ), 10, 2 );
		add_filter( 'hs_leaderboards_deck_rows', array( self::class, 'deck_rows' ), 10, 2 );
		add_action( 'hs_leaderboards_places_changed', array( self::class, 'purge_all' ) );
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		add_filter( 'template_include', static fn( $file ) => self::$body ? __DIR__ . '/template.php' : $file, 100 );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'switched' ) );
		}
	}

	/** Emergency switch shared with navigation. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/** Stop scheduled work immediately when disabled. */
	public static function switched(): void {
		if ( self::disabled() ) {
			wp_clear_scheduled_hook( HS_Streamers_Sync::HOOK );
		}
		self::purge_all();
	}

	/** Every profile of the directory shows the places of its streamer in the leaderboards. */
	public static function purge_all(): void {
		self::purge( array_keys( HS_Streamers_Data::index()['players'] ?? array() ) );
	}

	/**
	 * Pictures of streamers for the leaderboards, by nickname.
	 *
	 * @param array<string,array{avatar:string,best:int}> $faces Known players.
	 * @return array<string,array{avatar:string,best:int}>
	 */
	public static function faces( array $faces ): array {
		$players = self::disabled() ? array() : (array) ( HS_Streamers_Data::index()['players'] ?? array() );
		// The name of the channel goes first: another channel may have it as its login.
		foreach ( array( 'name', 'login' ) as $field ) {
			foreach ( $players as $player ) {
				$key = HS_Leaderboards_Decks::key( (string) $player[ $field ] );
				if ( '' !== $key ) {
					$faces[ $key ] ??= array(
						'avatar' => (string) $player['avatar'],
						'best'   => (int) $player['best'],
						'slug'   => (string) $player['slug'],
						'url'    => home_url( self::path( (string) $player['slug'] ) ),
					);
				}
			}
		}
		return $faces;
	}

	/**
	 * Saved decks of one streamer for the page of a ladder player.
	 *
	 * @param array<mixed> $decks Decks of other sections.
	 * @param string       $slug  Channel, or an empty string.
	 * @return array<mixed>
	 */
	public static function player_decks( array $decks, string $slug ): array {
		if ( '' === $slug || self::disabled() ) {
			return $decks;
		}
		$own = (array) ( HS_Streamers_Data::view( $slug, array() )['filtered'] ?? array() );
		return array_merge( $decks, array_map( static fn( array $deck ): array => array( 'label' => HS_Streamers_Parts::label( $deck ) ) + $deck, $own ) );
	}

	/**
	 * Deck records as rows of the shared feed.
	 *
	 * @param array<mixed>              $rows  Rows of other sections.
	 * @param list<array<string,mixed>> $decks Deck records.
	 * @return array<mixed>
	 */
	public static function deck_rows( array $rows, array $decks ): array {
		return array_merge( $rows, array_map( array( HS_Streamers_Render::class, 'feed_item' ), $decks ) );
	}

	/**
	 * Expire only the affected routes on both domains.
	 *
	 * @param array<array-key,string|int> $slugs Changed channels.
	 */
	public static function purge( array $slugs ): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$urls = array();
		foreach ( array_merge( array( '' ), $slugs ) as $slug ) {
			$path   = self::path( (string) $slug );
			$urls[] = home_url( $path );
			if ( 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
				$urls[] = 'https://hs-manacost.com' . $path;
			}
		}
		rocket_clean_files( $urls );
	}

	/**
	 * Canonical path for a profile or the directory.
	 *
	 * @param string $slug Channel or empty directory.
	 */
	public static function path( string $slug ): string {
		return self::BASE . ( '' === $slug ? '' : $slug . '/' );
	}

	/**
	 * Resolve active directory channels, distinct Twitch logins and archived saved profiles.
	 *
	 * @param mixed $vars Parsed request.
	 * @return mixed
	 */
	public static function request( $vars ) {
		$path = strtolower( self::request_path() );
		if ( '/streamers' !== $path && ! str_starts_with( $path, self::BASE ) ) {
			return $vars;
		}
		if ( ! preg_match( '#^/streamers(?:/([a-z0-9_]{1,64}))?/?$#D', $path, $match ) || self::disabled() ) {
			return array( 'error' => '404' );
		}
		if ( isset( $match[1] ) ) {
			$resolved = HS_Streamers_Data::resolve_slug( $match[1] );
			return '' === $resolved ? array( 'error' => '404' ) : array( self::QUERY_VAR => $resolved );
		}
		return array( self::QUERY_VAR => '-' );
	}

	/**
	 * Accept only public filters and a bounded search string.
	 *
	 * @param array<mixed> $input Public URL filters.
	 * @return array<string,string>
	 */
	public static function selection( array $input ): array {
		$args    = array();
		$choices = array(
			'format' => HS_Streamers_Data::FORMATS,
			'class'  => HS_Archetypes_Data::CLASSES,
		);
		if ( '' === self::$slug ) {
			$choices += array(
				'language' => array( 'ru' => true ),
				'live'     => array( '1' => true ),
				'sort'     => array( 'rank' => true ),
			);
			$query    = HS_Streamers_Data::text( $input['q'] ?? '', 64 );
			if ( '' !== $query ) {
				$args['q'] = $query;
			}
		}
		foreach ( $choices as $key => $allowed ) {
			if ( is_string( $input[ $key ] ?? null ) && isset( $allowed[ $input[ $key ] ] ) ) {
				$args[ $key ] = $input[ $key ];
			}
		}
		if ( is_string( $input['pg'] ?? null ) && preg_match( '/^[1-9][0-9]{0,3}$/D', $input['pg'] ) ) {
			$args['pg'] = $input['pg'];
		}
		return $args;
	}

	/**
	 * Encode selection values in a local URL.
	 *
	 * @param array<string,string> $args Selection.
	 */
	public static function url( array $args ): string {
		return add_query_arg( array_map( 'rawurlencode', array_filter( $args, static fn( string $value ): bool => '' !== $value ) ), home_url( self::path( self::$slug ) ) );
	}

	/** Build before wp_head so the embedded decks can enqueue assets. */
	public static function prepare(): void {
		global $wp_query;
		$key = $wp_query->get( self::QUERY_VAR );
		if ( ! is_string( $key ) || '' === $key || $wp_query->is_404() ) {
			return;
		}
		self::$slug = '-' === $key ? '' : $key;
		$args       = self::selection( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted filters.
		if ( self::request_path() !== self::path( self::$slug ) ) {
			wp_safe_redirect( wp_make_link_relative( self::url( $args ) ), 301, 'Manacost' );
			exit;
		}
		self::$view = HS_Streamers_Data::view( self::$slug, $args );
		self::$body = HS_Streamers_Render::page( self::$view, $args );
		HS_Streamers_Seo::register( (bool) self::$view['fetched'] && empty( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Query presence only.
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'rocket_use_native_lazyload_images', '__return_true' );
		status_header( 200 );
	}

	/** Only load assets on routed pages. */
	public static function enqueue(): void {
		do_action( 'hs_enqueue_section_style' );
		HS_Card_Tile::enqueue();
		wp_enqueue_style( 'hs-streamers', plugin_dir_url( __FILE__ ) . 'streamers.css', array(), (string) filemtime( __DIR__ . '/streamers.css' ) );
		HS_Soft_Nav::enqueue_controls( 'hs-streamers' );
		// A direct visit to an empty detail filter has no deck assets. Use normal links to load them.
		$dependencies = self::$slug && ! self::$view['rows'] ? array() : HS_Soft_Nav::dependency();
		wp_enqueue_script( 'hs-streamers', plugin_dir_url( __FILE__ ) . 'streamers.js', $dependencies, (string) filemtime( __DIR__ . '/streamers.js' ), true );
	}
}
