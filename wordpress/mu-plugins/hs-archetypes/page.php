<?php
/**
 * Archetypes: routes of /archetypes/, /archetypes/wild/ and the archetype pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual pages without WordPress posts, routed like /battleground/heroes/: the request is mapped to
 * private query vars before the main query, so no guessed redirect, attachment or queried object leaks in.
 *
 * - /archetypes/                 Standard list
 * - /archetypes/wild/            Wild list
 * - /archetypes/<slug>/          Standard archetype
 * - /archetypes/wild/<slug>/     Wild archetype
 * - /standard/archetypes[/<format>[/<slug>]]/ (old addresses) 301 to the above.
 *
 * An unknown archetype answers a plain 404. «wild» is never an archetype slug.
 */
final class HS_Archetypes_Page {

	public const VERSION        = '1.0.0';
	public const BASE           = '/archetypes/';
	public const DISABLE_OPTION = 'hs_archetypes_disabled';

	private const QUERY_VAR  = 'hs_archetypes';
	private const FORMAT_VAR = 'hs_archetypes_format';
	private const SLUG_VAR   = 'hs_archetypes_slug';
	private const TARGET_VAR = 'hs_archetypes_target';

	/** List filters and their allowed values. */
	public const SORTS = array(
		'popularity' => 'Популярность',
		'winrate'    => 'Винрейт',
		'games'      => 'Игры',
		'name'       => 'Название',
	);

	/**
	 * Markup built in prepare() and printed by template.php.
	 *
	 * @var string|null
	 */
	private static $body = null;

	/**
	 * Visible sections of the prepared detail page and the number of builds.
	 *
	 * @var array<string, int>
	 */
	private static array $sections = array();

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		// After Newspaper's tagdiv_pre_handle_404 (10): it answers false for any URL url_to_postid() resolves,
		// and /archetypes/wild/ (and some archetype paths) resolve to old attachments on production.
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		// Before SEO plugins print their head (IndexPilot hooks template_redirect at 10).
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the other virtual pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		HS_Archetypes_Seo::register();
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_asset' ) );
		// Table sorting and the copy button must answer the first tap.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		add_filter( 'do_rocket_generate_caching_files', array( self::class, 'cacheable' ) );
		// Card tiles open the full card in the site lightbox, which loads on posts only by default.
		add_filter( 'hs_manacost_lightbox_should_enqueue', static fn( $enqueue ): bool => (bool) $enqueue || ( self::current() && ! self::disabled() ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'switched' ) );
		}
	}

	/** Whether the section and its import are switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/** Drop cached copies after the switch changes, also the feed's deck cards with their archetype links. */
	public static function switched(): void {
		self::purge( self::paths() );
		HS_Archetypes_Links::invalidate_archives();
		do_action( 'hs_archetypes_lookup_updated' );
	}

	/**
	 * Paths in the currently published index, including its sitemap.
	 *
	 * @return list<string>
	 */
	public static function paths(): array {
		$paths = array( HS_Archetypes_Seo::SITEMAP_PATH );
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			$paths[] = self::list_path( $format );
			foreach ( array_keys( HS_Archetypes_Data::items( $format ) ) as $slug ) {
				$paths[] = self::detail_path( $format, (string) $slug );
			}
		}
		return $paths;
	}

	/**
	 * A small sample may cross the indexing threshold before a cached noindex page expires.
	 * An optional feed example expires even when the next import fails.
	 *
	 * @param mixed $cache Existing WP Rocket decision.
	 */
	public static function cacheable( $cache ): bool {
		return $cache && ( ! self::is_detail() || ( ! isset( self::$sections['example'] ) && HS_Archetypes_Seo::indexable() ) );
	}

	/**
	 * Native lazy loading for images on the pages, whatever the site-wide WP Rocket mode.
	 *
	 * @param mixed $native Site-wide choice.
	 */
	public static function native_lazyload( $native ): bool {
		return self::current() || (bool) $native;
	}

	// --- Addresses --------------------------------------------------------------

	/**
	 * Path of a format list.
	 *
	 * @param string $format Public format value.
	 */
	public static function list_path( string $format ): string {
		return 'wild' === $format ? self::BASE . 'wild/' : self::BASE;
	}

	/**
	 * Path of an archetype page.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	public static function detail_path( string $format, string $slug ): string {
		return self::list_path( $format ) . $slug . '/';
	}

	/**
	 * Absolute URL of a list with filters; defaults are left out of the query string. A search (q) goes
	 * with the filters, so a filter link never drops it.
	 *
	 * @param string                $format Public format value.
	 * @param array<string, string> $args   rank, period, class, sort, order, q.
	 */
	public static function list_url( string $format, array $args = array() ): string {
		$defaults = array(
			'rank'   => HS_Archetypes_Data::DEFAULT_RANK,
			'period' => HS_Archetypes_Data::DEFAULT_PERIOD,
			'class'  => '',
			'sort'   => 'popularity',
			'order'  => 'name' === ( $args['sort'] ?? '' ) ? 'asc' : 'desc',
		);
		$query    = array();
		foreach ( $defaults as $name => $default ) {
			if ( isset( $args[ $name ] ) && '' !== $args[ $name ] && $default !== $args[ $name ] ) {
				$query[ $name ] = $args[ $name ];
			}
		}
		if ( isset( $args['q'] ) && '' !== $args['q'] ) {
			// add_query_arg() takes values as given: the search is the only free text here.
			$query['q'] = rawurlencode( $args['q'] );
		}
		$url = home_url( self::list_path( $format ) );
		return array() === $query ? $url : add_query_arg( $query, $url );
	}

	/**
	 * Absolute URL of an archetype page.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	public static function detail_url( string $format, string $slug ): string {
		return home_url( self::detail_path( $format, $slug ) );
	}

	/**
	 * Route of a path: list or detail with format and slug; null for other paths.
	 *
	 * @param string $path Request path.
	 * @return array{type: string, format: string, slug: string, canonical: string}|null
	 */
	public static function route( string $path ): ?array {
		// Any letter case reaches the section; prepare() then 301s to the lowercase canonical address.
		$path = strtolower( $path );
		if ( 1 === preg_match( '#^/archetypes(?:/(wild))?/?$#D', $path, $found ) ) {
			$format = isset( $found[1] ) ? 'wild' : 'standard';
			return array(
				'type'      => 'list',
				'format'    => $format,
				'slug'      => '',
				'canonical' => self::list_path( $format ),
			);
		}
		if ( 1 === preg_match( '#^/archetypes/(?:(wild)/)?([a-z0-9-]{1,90})/?$#D', $path, $found ) && HS_Archetypes_Data::valid_slug( $found[2] ) ) {
			$format = 'wild' === $found[1] ? 'wild' : 'standard';
			return array(
				'type'      => 'detail',
				'format'    => $format,
				'slug'      => $found[2],
				'canonical' => self::detail_path( $format, $found[2] ),
			);
		}
		return null;
	}

	/**
	 * New address of an old /standard/archetypes… path, with its query string mapped; '' for other paths.
	 *
	 * @param string               $path  Request path.
	 * @param array<string, mixed> $query Query arguments.
	 */
	public static function legacy_target( string $path, array $query ): string {
		if ( 1 === preg_match( '#^/standard/archetypes(?:/(standard|wild)(?:/([a-z0-9-]{1,90}))?)?/?$#D', $path, $found ) ) {
			$format = $found[1] ?? '';
			if ( '' === $format ) {
				$format = 'wild' === ( $query['format'] ?? '' ) ? 'wild' : 'standard';
			}
			$slug = $found[2] ?? '';
			if ( '' !== $slug ) {
				return HS_Archetypes_Data::valid_slug( $slug ) ? self::detail_path( $format, $slug ) : self::list_path( $format );
			}
			$class = is_string( $query['class'] ?? null ) && isset( HS_Archetypes_Data::CLASSES[ $query['class'] ] ) ? $query['class'] : '';
			return wp_make_link_relative( self::list_url( $format, array( 'class' => $class ) ) );
		}
		return '';
	}

	// --- Request ------------------------------------------------------------------

	/**
	 * Replace whatever the rewrite rules matched for the section paths.
	 *
	 * @param mixed $query_vars Parsed request.
	 * @return mixed
	 */
	public static function request( $query_vars ) {
		$path = strtolower( self::request_path() );
		// The path first: other pages never read the switch or the snapshot.
		if ( ! str_starts_with( $path, '/archetypes' ) && ! str_starts_with( $path, '/standard/archetypes' ) ) {
			return $query_vars;
		}
		$route  = self::route( $path );
		$target = null === $route ? self::legacy_target( $path, wp_unslash( $_GET ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect mapping against allowlists.
		if ( null === $route && '' === $target && ! str_starts_with( $path, '/archetypes/' ) ) {
			return $query_vars;
		}
		if ( ( null === $route && '' === $target ) || ( null !== $route && self::disabled() ) ) {
			// Any other path under the section (a reserved or malformed slug), or the switched-off section:
			// a plain 404 without guessed redirects to old attachments with the same slug.
			return array( 'error' => '404' );
		}
		if ( self::disabled() ) {
			return $query_vars;
		}
		if ( '' !== $target ) {
			$alias = self::route( $target );
			$item  = 'detail' === ( $alias['type'] ?? '' ) ? HS_Archetypes_Data::item( $alias['format'], $alias['slug'] ) : null;
			if ( null === $item && 'detail' === ( $alias['type'] ?? '' ) ) {
				return array( 'error' => '404' );
			}
			if ( null === $item || HS_Archetypes_Data::indexable( $item ) ) {
				return array(
					self::QUERY_VAR  => 'redirect',
					self::TARGET_VAR => $target,
				);
			}
			// A temporary small sample still has a useful page. Serve it with the clean canonical
			// and the same noindex instead of committing the old address to a permanent redirect.
			$route = $alias;
		}
		if ( 'detail' === $route['type'] && null === HS_Archetypes_Data::item( $route['format'], $route['slug'] ) ) {
			// Unknown archetype: a plain 404 without guessed redirects to old attachments.
			return array( 'error' => '404' );
		}
		return array(
			self::QUERY_VAR  => $route['type'],
			self::FORMAT_VAR => $route['format'],
			self::SLUG_VAR   => $route['slug'],
		);
	}

	/** Whether the main query is a page of the section. */
	public static function current(): bool {
		global $wp_query;
		return $wp_query instanceof WP_Query && $wp_query->is_main_query() && ! $wp_query->is_404()
			&& in_array( $wp_query->get( self::QUERY_VAR ), array( 'list', 'detail', 'redirect' ), true ) && ! self::disabled();
	}

	/** Whether the current page is an archetype page. */
	public static function is_detail(): bool {
		global $wp_query;
		return self::current() && 'detail' === $wp_query->get( self::QUERY_VAR );
	}

	/** Whether the current page is a list. */
	public static function is_list(): bool {
		global $wp_query;
		return self::current() && 'list' === $wp_query->get( self::QUERY_VAR );
	}

	/** Format of the current page. */
	public static function format(): string {
		global $wp_query;
		$format = $wp_query instanceof WP_Query ? (string) $wp_query->get( self::FORMAT_VAR ) : '';
		return isset( HS_Archetypes_Data::FORMATS[ $format ] ) ? $format : HS_Archetypes_Data::DEFAULT_FORMAT;
	}

	/** Slug of the current archetype page. */
	public static function slug(): string {
		global $wp_query;
		return $wp_query instanceof WP_Query ? (string) $wp_query->get( self::SLUG_VAR ) : '';
	}

	/**
	 * List filters chosen by the query string; unknown values fall back to the defaults.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 * @return array{rank: string, period: string, class: string, sort: string, order: string}
	 */
	public static function selection( array $query ): array {
		$pick = static fn( string $name ): string => is_string( $query[ $name ] ?? null ) ? $query[ $name ] : '';
		return array(
			'rank'   => isset( HS_Archetypes_Data::RANKS[ $pick( 'rank' ) ] ) ? $pick( 'rank' ) : HS_Archetypes_Data::DEFAULT_RANK,
			'period' => isset( HS_Archetypes_Data::PERIODS[ $pick( 'period' ) ] ) ? $pick( 'period' ) : HS_Archetypes_Data::DEFAULT_PERIOD,
			'class'  => isset( HS_Archetypes_Data::CLASSES[ $pick( 'class' ) ] ) ? $pick( 'class' ) : '',
			'order'  => in_array( $pick( 'order' ), array( 'asc', 'desc' ), true ) ? $pick( 'order' ) : ( 'name' === $pick( 'sort' ) ? 'asc' : 'desc' ),
			'sort'   => isset( self::SORTS[ $pick( 'sort' ) ] ) ? $pick( 'sort' ) : 'popularity',
		);
	}

	/**
	 * Filters of the current request.
	 *
	 * @return array{rank: string, period: string, class: string, sort: string, order: string}
	 */
	public static function current_selection(): array {
		return self::selection( self::current() ? wp_unslash( $_GET ) : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing arguments, validated against allowlists.
	}

	/** Whether the current request shows a list without filters. */
	public static function is_default(): bool {
		$selection = self::current_selection();
		return HS_Archetypes_Data::DEFAULT_RANK === $selection['rank'] && HS_Archetypes_Data::DEFAULT_PERIOD === $selection['period']
			&& '' === $selection['class'] && 'popularity' === $selection['sort'] && 'desc' === $selection['order']
			&& ! ( isset( $_GET['q'] ) && is_string( $_GET['q'] ) && '' !== trim( wp_unslash( $_GET['q'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only tested for being blank: a search address is not the default list.
	}

	/**
	 * The pages are neither home, archive nor 404.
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
	 * No database query for the pages.
	 *
	 * @param mixed    $posts Short-circuit value.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function posts_pre_query( $posts, WP_Query $query ) {
		return $query->is_main_query() && $query->get( self::QUERY_VAR ) ? array() : $posts;
	}

	/**
	 * The empty main query of the pages is not a 404.
	 *
	 * @param mixed    $handled Short-circuit value.
	 * @param WP_Query $query   Main query.
	 * @return mixed
	 */
	public static function pre_handle_404( $handled, WP_Query $query ) {
		return $query->get( self::QUERY_VAR ) ? true : $handled;
	}

	/** Redirect old and non-canonical paths, then build the page. */
	public static function prepare(): void {
		global $wp_query;
		if ( ! self::current() ) {
			return;
		}
		$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through unchanged to a same-site relative redirect.
		if ( 'redirect' === $wp_query->get( self::QUERY_VAR ) ) {
			wp_safe_redirect( (string) $wp_query->get( self::TARGET_VAR ), 301, 'Manacost' );
			exit;
		}
		$route = self::route( self::request_path() );
		if ( null !== $route && self::request_path() !== $route['canonical'] ) {
			wp_safe_redirect( $route['canonical'] . ( '' === $query ? '' : '?' . $query ), 301, 'Manacost' );
			exit;
		}
		self::$sections = array();
		self::$body     = self::is_detail()
			? HS_Archetypes_Render::detail( self::format(), self::slug(), self::$sections )
			: HS_Archetypes_Render::listing( self::format(), self::current_selection() );
		if ( ! self::cacheable( true ) ) {
			nocache_headers();
		}
		status_header( 200 );
	}

	/**
	 * Theme template of the pages.
	 *
	 * @param string $template Template chosen by WordPress and the theme.
	 */
	public static function template( string $template ): string {
		return null !== self::$body && self::current() ? __DIR__ . '/template.php' : $template;
	}

	/** Markup built in prepare(), escaped while building. */
	public static function body(): string {
		return self::$body ?? '';
	}

	/**
	 * Only advertise sections the renderer actually produced, even on a partial import.
	 *
	 * @return array<string, int>
	 */
	public static function sections(): array {
		return self::$sections;
	}

	/** Forget the built page (tests and long CLI runs). */
	public static function forget(): void {
		self::$body     = null;
		self::$sections = array();
	}

	/** Scoped styles and the small table script on the pages only. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		if ( class_exists( 'HS_Category_Archive' ) ) {
			HS_Category_Archive::enqueue_style();
		}
		wp_enqueue_style( 'hs-archetypes', plugin_dir_url( __FILE__ ) . 'archetypes.css', array(), self::version( 'archetypes.css' ) );
		HS_Card_Tile::enqueue();
		wp_enqueue_script(
			'hs-archetypes',
			plugin_dir_url( __FILE__ ) . 'archetypes.js',
			array(),
			self::version( 'archetypes.js' ),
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
	 * Keep the page styles whole and the table script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_asset( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-archetypes/';
		$exclusions[] = '/wp-content/mu-plugins/hs-card-tile/';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Body class of the pages.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public static function body_class( $classes ) {
		if ( is_array( $classes ) && self::current() ) {
			$classes   = array_values( array_diff( $classes, array( 'home', 'blog', 'error404' ) ) );
			$classes[] = 'hs-archetypes-page';
		}
		return $classes;
	}

	/**
	 * Drop cached copies of the given paths on the primary host and its mirror.
	 *
	 * @param string[] $paths Site paths.
	 */
	public static function purge( array $paths ): void {
		if ( ! function_exists( 'rocket_clean_files' ) || array() === $paths ) {
			return;
		}
		$urls  = array();
		$other = array(
			'hs-manacost.ru'  => 'https://hs-manacost.com',
			'hs-manacost.com' => 'https://hs-manacost.ru',
		)[ (string) wp_parse_url( home_url(), PHP_URL_HOST ) ] ?? '';
		foreach ( $paths as $path ) {
			$urls[] = home_url( $path );
			if ( '' !== $other ) {
				$urls[] = $other . $path;
			}
		}
		rocket_clean_files( $urls );
	}

	/** Normalized request path without the query string. */
	public static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only against strict route patterns.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
