<?php
/**
 * Battlegrounds games: the public /battleground/games/ page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual page without a WordPress post: the request is mapped to a private query var
 * before the main query, so no 404, guessed redirect or unrelated queried object leaks in.
 */
final class HS_BG_Games_Page {

	public const VERSION        = '1.0.0';
	public const PATH           = '/battleground/games/';
	public const DISABLE_OPTION = 'hs_bg_games_disabled';
	public const PER_PAGE       = 10;

	private const QUERY_VAR   = 'hs_bg_games';
	private const GAME_VAR    = 'hs_bg_game';
	private const TITLE       = 'Игры на Полях сражений — итоговые столы и хрономальные карты';
	private const DESCRIPTION = 'Лента свежих партий на Полях сражений Hearthstone: герой, хрономальные карты, итоговый стол и как он собирался на каждом уровне таверны.';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 10, 2 );
		add_action( 'template_redirect', array( self::class, 'render' ), 1 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'wp_resource_hints', array( self::class, 'resource_hints' ), 10, 2 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 1000 );
		add_filter( 'aioseo_title', array( self::class, 'title' ), 1000 );
		add_filter( 'aioseo_description', array( self::class, 'description' ), 1000 );
		// IndexPilot prints title (also through wp_title for Newspaper), description, canonical and social tags.
		add_filter( 'indexpilot_title', array( self::class, 'indexpilot_title' ), 20, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'indexpilot_description' ), 20, 2 );
		add_filter( 'indexpilot_canonical', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		// Before the mirror filter (1000), which maps the mirror host back to the primary one.
		add_filter( 'aioseo_canonical_url', array( self::class, 'canonical' ), 20 );
		add_filter( 'aioseo_facebook_tags', array( self::class, 'social' ), 20 );
		add_filter( 'aioseo_twitter_tags', array( self::class, 'social' ), 20 );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ), 1000 );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
		// Card previews must answer the first hover, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
	}

	/** Whether the page and its import are switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/**
	 * Feed page number and game slug of a path, or null for any other path.
	 *
	 * @param string $path Request path without the query string.
	 * @return array{page: int, game: string}|null
	 */
	public static function route( string $path ): ?array {
		if ( 1 !== preg_match( '#^/battleground/games(?:/page/([1-9][0-9]?)|/([0-9a-f]{8}))?/?$#D', $path, $match ) ) {
			return null;
		}
		return array(
			'page' => isset( $match[1] ) && '' !== $match[1] ? (int) $match[1] : 1,
			'game' => $match[2] ?? '',
		);
	}

	/**
	 * Public URL of a game page: the first eight characters of its review id.
	 *
	 * @param string $id Review id.
	 */
	public static function game_url( string $id ): string {
		return home_url( self::PATH . substr( $id, 0, 8 ) . '/' );
	}

	/**
	 * Public URL of a feed page.
	 *
	 * @param int $page Page number.
	 */
	public static function url( int $page = 1 ): string {
		return home_url( $page > 1 ? self::PATH . 'page/' . $page . '/' : self::PATH );
	}

	/**
	 * Replace whatever the rewrite rules matched for the feed path.
	 *
	 * @param mixed $query_vars Parsed request.
	 * @return mixed
	 */
	public static function request( $query_vars ) {
		$route = self::disabled() ? null : self::route( self::request_path() );
		if ( null === $route ) {
			if ( is_array( $query_vars ) ) {
				unset( $query_vars[ self::QUERY_VAR ], $query_vars[ self::GAME_VAR ] );
			}
			return $query_vars;
		}
		return '' === $route['game'] ? array( self::QUERY_VAR => $route['page'] ) : array(
			self::QUERY_VAR => 1,
			self::GAME_VAR  => $route['game'],
		);
	}

	/** Current feed page or 0 outside the feed. */
	public static function current(): int {
		global $wp_query;
		if ( ! $wp_query instanceof WP_Query || ! $wp_query->is_main_query() || $wp_query->is_404() || self::disabled() ) {
			return 0;
		}
		return (int) $wp_query->get( self::QUERY_VAR );
	}

	/**
	 * Stored game of the current game page, or null on the feed and elsewhere.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current_game(): ?array {
		global $wp_query;
		$slug = self::current() > 0 ? (string) $wp_query->get( self::GAME_VAR ) : '';
		if ( '' === $slug ) {
			return null;
		}
		foreach ( HS_BG_Games_Sync::feed()['games'] as $game ) {
			if ( str_starts_with( (string) $game['id'], $slug ) ) {
				return $game;
			}
		}
		return null;
	}

	/** Whether the current request is a game page (found or not). */
	private static function is_game_request(): bool {
		global $wp_query;
		return self::current() > 0 && '' !== (string) $wp_query->get( self::GAME_VAR );
	}

	/**
	 * The feed is neither home, archive nor 404.
	 *
	 * @param WP_Query $query Query being parsed.
	 */
	public static function parse_query( WP_Query $query ): void {
		if ( ! $query->is_main_query() || ! $query->get( self::QUERY_VAR ) ) {
			return;
		}
		$query->is_home     = false;
		$query->is_archive  = false;
		$query->is_404      = false;
		$query->is_singular = false;
		$query->is_page     = false;
	}

	/**
	 * No database query for the feed request.
	 *
	 * @param mixed    $posts Short-circuit value.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function posts_pre_query( $posts, WP_Query $query ) {
		return $query->is_main_query() && $query->get( self::QUERY_VAR ) ? array() : $posts;
	}

	/**
	 * The empty main query of the feed is not a 404.
	 *
	 * @param mixed    $handled Short-circuit value.
	 * @param WP_Query $query   Main query.
	 * @return mixed
	 */
	public static function pre_handle_404( $handled, WP_Query $query ) {
		return $query->get( self::QUERY_VAR ) ? true : $handled;
	}

	/** Print the feed inside the site theme and stop; pages past the end are a 404. */
	public static function render(): void {
		$page = self::current();
		if ( $page < 1 ) {
			return;
		}
		$feed  = HS_BG_Games_Sync::feed();
		$pages = max( 1, (int) ceil( count( $feed['games'] ) / self::PER_PAGE ) );
		$game  = self::current_game();
		if ( self::is_game_request() ? null === $game : $page > $pages ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			return;
		}
		$canonical = (string) wp_parse_url( null === $game ? self::url( $page ) : self::game_url( (string) $game['id'] ), PHP_URL_PATH );
		if ( self::request_path() !== $canonical ) {
			// Campaign tags (utm, yclid, gclid) survive the redirect.
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through unchanged to a same-site relative redirect.
			wp_safe_redirect( $canonical . ( '' === $query ? '' : '?' . $query ), 301 );
			exit;
		}
		$body = null === $game
			? HS_BG_Games_Render::page( array_slice( $feed['games'], ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ), $page, $pages, $feed['updated'] )
			: HS_BG_Games_Render::game( $game );
		status_header( 200 );
		get_header();
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		get_footer();
		exit;
	}

	/** Scoped styles on the feed only. */
	public static function enqueue(): void {
		if ( self::current() < 1 ) {
			return;
		}
		wp_enqueue_style( 'hs-bg-games', plugin_dir_url( __FILE__ ) . 'games.css', array(), self::version( 'games.css' ) );
		wp_enqueue_script(
			'hs-bg-games',
			plugin_dir_url( __FILE__ ) . 'games.js',
			array(),
			self::version( 'games.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Asset version that changes with the file.
	 *
	 * @param string $file File name in the plugin folder.
	 */
	private static function version( string $file ): string {
		$time = filemtime( __DIR__ . '/' . $file );
		return self::VERSION . '.' . ( false === $time ? '0' : (string) $time );
	}

	/**
	 * Public URL of a bundled image.
	 *
	 * @param string $file File name in the assets folder.
	 */
	public static function asset( string $file ): string {
		return plugin_dir_url( __FILE__ ) . 'assets/' . $file;
	}

	/**
	 * Keep the preview script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_script( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-bg-games/games.js';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Early connection to the card art host.
	 *
	 * @param mixed  $urls     Hint URLs.
	 * @param string $relation Hint type.
	 * @return mixed
	 */
	public static function resource_hints( $urls, string $relation ) {
		if ( 'preconnect' === $relation && is_array( $urls ) && self::current() > 0 ) {
			$urls[] = 'https://art.hearthstonejson.com';
		}
		return $urls;
	}

	/**
	 * Body class of the feed.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public static function body_class( $classes ) {
		if ( is_array( $classes ) && self::current() > 0 ) {
			$classes   = array_values( array_diff( $classes, array( 'home', 'blog', 'error404' ) ) );
			$classes[] = 'hs-bg-games-page';
		}
		return $classes;
	}

	/**
	 * Document title.
	 *
	 * @param mixed $title Title from WordPress or AIOSEO.
	 * @return mixed
	 */
	public static function title( $title ) {
		$page = self::current();
		if ( $page < 1 ) {
			return $title;
		}
		$game = self::current_game();
		if ( null !== $game ) {
			return HS_BG_Games_Render::hero_name( $game ) . ': путь к итоговому столу на Полях сражений | Манакост';
		}
		return self::TITLE . ( $page > 1 ? ' — страница ' . $page : '' ) . ' | Манакост';
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return self::current() > 0 ? esc_html( (string) self::title( $title ) ) : $title;
	}

	/**
	 * IndexPilot title; IndexPilot escapes it when printing.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 * @return mixed
	 */
	public static function indexpilot_title( $title, $context = null ) {
		unset( $context );
		return self::current() > 0 ? self::title( $title ) : $title;
	}

	/**
	 * IndexPilot description.
	 *
	 * @param mixed $description Resolved description.
	 * @param mixed $context     IndexPilot page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_description( $description, $context = null ) {
		unset( $context );
		return self::description( $description );
	}

	/**
	 * IndexPilot canonical.
	 *
	 * @param mixed $canonical Resolved canonical.
	 * @param mixed $context   IndexPilot page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_canonical( $canonical, $context = null ) {
		unset( $context );
		return self::canonical( $canonical );
	}

	/**
	 * Meta description.
	 *
	 * @param mixed $description AIOSEO description.
	 * @return mixed
	 */
	public static function description( $description ) {
		if ( self::current() < 1 ) {
			return $description;
		}
		$game = self::current_game();
		return null === $game ? self::DESCRIPTION : 'Партия на Полях сражений, герой ' . HS_BG_Games_Render::hero_name( $game ) . ': хрономальные карты, итоговый стол и доска на каждом уровне таверны.';
	}

	/**
	 * Self-referencing canonical of each feed page.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		$page = self::current();
		if ( $page < 1 ) {
			return $url;
		}
		$game = self::current_game();
		return null === $game ? self::url( $page ) : self::game_url( (string) $game['id'] );
	}

	/**
	 * Open Graph and Twitter fields of the feed.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		$page = self::current();
		if ( $page < 1 || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = (string) self::title( '' );
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = (string) self::description( '' );
		}
		$tags['og:url']  = (string) self::canonical( '' );
		$tags['og:type'] = 'website';
		return $tags;
	}

	/**
	 * Core robots: the first page is indexable, deeper pages are followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		$page = self::current();
		if ( $page < 1 || ! is_array( $robots ) ) {
			return $robots;
		}
		if ( self::indexable() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['nofollow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
		return $robots;
	}

	/**
	 * Same rule for All in One SEO.
	 *
	 * @param mixed $meta AIOSEO robots attributes.
	 * @return mixed
	 */
	public static function aioseo_robots( $meta ) {
		$page = self::current();
		if ( $page < 1 || ! is_array( $meta ) ) {
			return $meta;
		}
		if ( ! self::indexable() ) {
			$meta['noindex']  = 'noindex';
			$meta['nofollow'] = '';
		}
		return $meta;
	}

	/** Only the first feed page is indexed; deeper pages and short-lived game pages are followed only. */
	private static function indexable(): bool {
		return 1 === self::current() && ! self::is_game_request();
	}

	/**
	 * Keep the feed styles whole: closed tier panels use selectors absent from the first paint.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-bg-games/games.css';
		return array_values( array_unique( $exclusions ) );
	}

	/** Drop cached copies of the feed after an import, on the primary host and its mirror. */
	public static function purge(): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$urls = array( self::url() );
		if ( 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			$urls[] = 'https://hs-manacost.com' . self::PATH;
		}
		rocket_clean_files( $urls );
	}

	/** Normalized request path without the query string. */
	private static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only against the strict route pattern and the canonical path.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
