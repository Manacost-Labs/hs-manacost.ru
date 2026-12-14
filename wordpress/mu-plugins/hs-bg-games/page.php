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

	private const QUERY_VAR = 'hs_bg_games';

	/**
	 * Filter of the current request, parsed once.
	 *
	 * @var array{hero: string, type: string, rating: int}|null
	 */
	private static $filter = null;

	/**
	 * A rejected facet must not silently become the indexable feed.
	 *
	 * @var bool
	 */
	private static bool $invalid_filter = false;

	/**
	 * Markup of the current feed or game page, built in prepare() and printed by template.php.
	 *
	 * @var string|null
	 */
	private static $body = null;

	private const GAME_VAR = 'hs_bg_game';

	private const SHARE_VAR = 'hs_bg_share';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 10, 2 );
		// 404 and canonical redirect before anything else runs; the page itself is printed from a template, so SEO
		// plugins that hook their head output on template_redirect (IndexPilot, priority 10) are in place by then.
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the category pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		// The band art is the largest paint: fetched before the theme's stylesheets are parsed.
		add_action( 'wp_head', array( self::class, 'preload' ), 2 );
		HS_BG_Games_Seo::register();
		// The site lightbox opens full cards on the feed and game pages too, not only on posts.
		add_filter( 'hs_manacost_lightbox_should_enqueue', static fn( $enqueue ): bool => (bool) $enqueue || self::current() > 0 );
		add_filter( 'wp_resource_hints', array( self::class, 'resource_hints' ), 10, 2 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
		// Card previews must answer the first hover, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		// Card art keeps native lazy loading instead of WP Rocket's data-lazy-src placeholders.
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		// Separate cache keys for qualifying ?hero= and ?type= landing pages.
		add_filter( 'rocket_cache_query_strings', array( self::class, 'cache_query_strings' ) );
		add_filter( 'rocket_buffer', array( self::class, 'drop_band_hints' ), 18 );
		add_filter( 'rocket_performance_hints_buffer', array( self::class, 'drop_band_hints' ), 18 );
	}

	/**
	 * Ensure WP Rocket caches ?hero= and ?type= landing pages under distinct cache keys.
	 *
	 * @param mixed $strings Cached query parameter names.
	 * @return mixed
	 */
	public static function cache_query_strings( $strings ) {
		if ( ! is_array( $strings ) ) {
			return $strings;
		}
		foreach ( array( 'hero', 'type' ) as $key ) {
			if ( ! in_array( $key, $strings, true ) ) {
				$strings[] = $key;
			}
		}
		return array_values( $strings );
	}

	/**
	 * Native lazy loading for images on the feed and game pages, whatever the site-wide WP Rocket mode.
	 *
	 * @param mixed $native Site-wide choice.
	 */
	public static function native_lazyload( $native ): bool {
		return self::current() > 0 || (bool) $native;
	}

	/** Whether the page and its import are switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/**
	 * Feed page number and game slug of a path, or null for any other path.
	 *
	 * @param string $path Request path without the query string.
	 * @return array{page: int, game: string, share: bool}|null
	 */
	public static function route( string $path ): ?array {
		if ( 1 === preg_match( '#^/battleground/games/([0-9a-f]{8})/share/?$#D', $path, $match ) ) {
			return array(
				'page'  => 1,
				'game'  => $match[1],
				'share' => true,
			);
		}
		if ( 1 !== preg_match( '#^/battleground/games(?:/page/([1-9][0-9]?)|/([0-9a-f]{8}))?/?$#D', $path, $match ) ) {
			return null;
		}
		return array(
			'page'  => isset( $match[1] ) && '' !== $match[1] ? (int) $match[1] : 1,
			'game'  => $match[2] ?? '',
			'share' => false,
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
				unset( $query_vars[ self::QUERY_VAR ], $query_vars[ self::GAME_VAR ], $query_vars[ self::SHARE_VAR ] );
			}
			return $query_vars;
		}
		return '' === $route['game'] ? array( self::QUERY_VAR => $route['page'] ) : array_filter(
			array(
				self::QUERY_VAR => 1,
				self::GAME_VAR  => $route['game'],
				self::SHARE_VAR => $route['share'] ? 1 : 0,
			)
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
	 * Feed filter of the request; empty on game pages and elsewhere.
	 *
	 * @return array{hero: string, type: string, rating: int}
	 */
	public static function filter(): array {
		if ( null === self::$filter ) {
			$query        = self::current() > 0 && ! self::is_game_request() ? wp_unslash( $_GET ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing arguments, validated against allowlists.
			self::$filter = HS_BG_Games_Filters::parse( $query, HS_BG_Games_Sync::feed()['games'] );
			foreach ( self::$filter as $key => $value ) {
				if ( isset( $query[ $key ] ) && '' !== $query[ $key ] && ( '' === $value || 0 === $value ) ) {
					self::$invalid_filter = true;
				}
			}
		}
		return self::$filter;
	}

	/** Forget the request filter and page (tests and long CLI runs). */
	public static function forget(): void {
		self::$filter         = null;
		self::$invalid_filter = false;
		self::$body           = null;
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
		$archived = HS_BG_Games_Sync::archived_game( $slug );
		if ( null !== $archived ) {
			return $archived;
		}
		// Games embedded in articles stay reachable after they leave the feed.
		return HS_BG_Games_Embed::pinned( $slug );
	}

	/** Whether the current request is the share picture of a game. */
	public static function is_share_request(): bool {
		global $wp_query;
		return self::current() > 0 && 1 === (int) $wp_query->get( self::SHARE_VAR );
	}

	/** Whether the current request is a game page (found or not). */
	public static function is_game_request(): bool {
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

	/** Build the feed or game page; pages past the end and unknown games are a 404. */
	public static function prepare(): void {
		$page = self::current();
		if ( $page < 1 ) {
			return;
		}
		$feed   = HS_BG_Games_Sync::feed();
		$filter = self::filter();
		$games  = '' !== $filter['hero'] && '' === $filter['type'] && 0 === $filter['rating']
			? HS_BG_Games_Sync::games_for_hero( $filter['hero'], $feed['games'] )
			: HS_BG_Games_Filters::apply( $feed['games'], $filter );
		$pages  = max( 1, (int) ceil( count( $games ) / self::PER_PAGE ) );
		$game   = self::current_game();
		$share  = self::is_share_request();
		if ( $share && null !== $game && HS_BG_Games_Share::enabled() ) {
			HS_BG_Games_Share::serve( $game );
		}
		if ( self::$invalid_filter || $share || ( self::is_game_request() ? null === $game : $page > $pages ) ) {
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
		self::$body = null === $game
			? HS_BG_Games_Render::page( array_slice( $games, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ), $page, $pages, $feed['updated'], $feed['games'], self::filter(), count( $games ) )
			: HS_BG_Games_Render::game( $game, HS_BG_Games_Meta::landing_links( $feed['games'] ) );
		status_header( 200 );
	}

	/**
	 * Theme template of the feed and game pages.
	 *
	 * @param string $template Template chosen by WordPress and the theme.
	 */
	public static function template( string $template ): string {
		return null !== self::$body && self::current() > 0 ? __DIR__ . '/template.php' : $template;
	}

	/** Markup built in prepare(), escaped while building. */
	public static function body(): string {
		return self::$body ?? '';
	}

	/** Desktop candidates shared by the preload and the responsive image. */
	public static function band_set(): string {
		return self::asset( 'masthead-820.webp' ) . ' 820w, ' . self::asset( 'masthead-1640.webp' ) . ' 1640w';
	}

	/**
	 * Discard only automatic hints for this cover. Previously learned srcsets
	 * can otherwise cause both sizes to be downloaded on the same visit.
	 *
	 * @param mixed $html WP Rocket response buffer.
	 * @return mixed
	 */
	public static function drop_band_hints( $html ) {
		if ( ! is_string( $html ) || self::current() < 1 ) {
			return $html;
		}

		return preg_replace( '~<link\b(?=[^>]*\bdata-rocket-preload\b)(?=[^>]*\bas=["\']image["\'])[^>]*/hs-bg-games/assets/masthead-(?:820|1640)\.webp[^>]*>~i', '', $html ) ?? $html;
	}

	/** Preload the appropriate heading art for the current page. */
	public static function preload(): void {
		if ( self::current() < 1 ) {
			return;
		}
		$game = self::current_game();
		if ( null !== $game ) {
			printf( '<link rel="preload" as="image" href="%s" fetchpriority="high">' . "\n", esc_url( HS_BG_Games_Render::hero_art( $game ) ) );
			return;
		}
		$landing = HS_BG_Games_Seo::landing();
		if ( null !== $landing && 'hero' === $landing['kind'] ) {
			printf( '<link rel="preload" as="image" href="%s" fetchpriority="high">' . "\n", esc_url( HS_BG_Games_Render::hero_art( array( 'hero' => $landing['key'] ) ) ) );
			return;
		}

		// Match the mobile picture source even before WP Rocket has learned the new LCP.
		printf( '<link rel="preload" as="image" media="(max-width: 767px)" href="%s" fetchpriority="high">' . "\n", esc_url( self::asset( 'masthead-820.webp' ) ) );
		printf( '<link rel="preload" as="image" media="(min-width: 768px)" imagesrcset="%s" imagesizes="900px" fetchpriority="high">' . "\n", esc_attr( self::band_set() ) );
	}

	/** Scoped styles and scripts on the feed, game pages and articles with an embedded game. */
	public static function enqueue(): void {
		if ( self::current() > 0 || HS_BG_Games_Embed::on_page() ) {
			self::assets();
		}
		if ( self::current() > 0 && ! self::is_game_request() ) {
			// Filters and pages of the feed swap the list without a page reload.
			wp_enqueue_script(
				'hs-bg-games-filters',
				plugin_dir_url( __FILE__ ) . 'filters.js',
				array(),
				self::version( 'filters.js' ),
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}
	}

	/** Styles, card previews and the editor tools. */
	public static function assets(): void {
		wp_enqueue_script(
			'hs-bg-games-editor',
			plugin_dir_url( __FILE__ ) . 'editor.js',
			array(),
			self::version( 'editor.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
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
		$exclusions[] = '/wp-content/mu-plugins/hs-bg-games/editor.js';
		$exclusions[] = '/wp-content/mu-plugins/hs-bg-games/filters.js';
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

	/** Drop cached copies of the feed, qualifying hero/type landings and sitemap after an import. */
	public static function purge(): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$urls       = array( self::url() );
		$is_primary = 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $is_primary ) {
			$urls[] = 'https://hs-manacost.com' . self::PATH;
		}
		foreach ( HS_BG_Games_Meta::landings( HS_BG_Games_Sync::feed()['games'] ) as $entry ) {
			$url = $entry['url'];
			if ( '' === $url || in_array( $url, $urls, true ) ) {
				continue;
			}
			$urls[] = $url;
			if ( $is_primary && str_starts_with( $url, 'https://hs-manacost.ru/' ) ) {
				$urls[] = 'https://hs-manacost.com/' . substr( $url, strlen( 'https://hs-manacost.ru/' ) );
			}
		}
		if ( class_exists( 'HS_BG_Games_Sitemap' ) ) {
			$urls[] = HS_BG_Games_Sitemap::url();
		}
		rocket_clean_files( array_values( array_unique( $urls ) ) );
	}

	/** Normalized request path without the query string. */
	private static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only against the strict route pattern and the canonical path.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
