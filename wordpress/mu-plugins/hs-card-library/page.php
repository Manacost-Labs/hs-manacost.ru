<?php
/**
 * Card library: routes under /library/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual pages without WordPress posts, routed like /battleground/heroes/:
 *
 * - /library/ — Standard cards; /library/wild/ — Wild cards; /library/standard/ redirects to /library/;
 * - /library/<name>-<dbf>/ — one page per constructed card for both formats (the address survives a
 *   rotation to Wild); /library/<CARD_ID>/ and /library/wild/<name>-<dbf>/ redirect to it;
 * - /library/battlegrounds/ — Battlegrounds overview; /library/battlegrounds/<kind>/ — one kind;
 *   /library/battlegrounds/<kind>/<name>-<dbf>/ — one Battlegrounds card.
 *
 * Card slugs always end with digits, so they never collide with the reserved segments.
 */
final class HS_Card_Library_Page {

	public const VERSION        = '1.0.0';
	public const PATH           = '/library/';
	public const WILD_PATH      = '/library/wild/';
	public const BG_PATH        = '/library/battlegrounds/';
	public const DISABLE_OPTION = 'hs_card_library_disabled';

	private const QUERY_VAR = 'hs_card_library';

	/** Cards on one list page. */
	public const PER_PAGE = 48;

	/**
	 * Route of the current request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $route = null;

	/**
	 * Markup built in prepare().
	 *
	 * @var string|null
	 */
	private static $body = null;

	/**
	 * Link only portraits present in the published catalog.
	 *
	 * @param string $path Existing fallback.
	 * @param int    $dbf  Game database ID.
	 */
	public static function deck_card_path( string $path, int $dbf ): string {
		$row = HS_Card_Library_Snapshot::card( $dbf );
		return empty( $row['slug'] ) ? $path : self::card_path( $row );
	}

	/**
	 * Fill a missing deck cost only for the same printing in the local catalog.
	 *
	 * @param int|null $cost Existing cost, including zero.
	 * @param int      $dbf  Game database ID.
	 * @param string   $id   Card art ID.
	 */
	public static function deck_card_cost( ?int $cost, int $dbf, string $id ): ?int {
		if ( null !== $cost || '' === $id ) {
			return $cost;
		}
		$row = HS_Card_Library_Snapshot::card( $dbf );
		return ( $row['id'] ?? null ) === $id ? $row['cost'] : null;
	}

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'hs_deck_card_path', array( self::class, 'deck_card_path' ), 10, 2 );
		add_filter( 'hs_deck_card_cost', array( self::class, 'deck_card_cost' ), 10, 3 );
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		// After Newspaper's tagdiv_pre_handle_404 (10): on production url_to_postid() resolves
		// /library/standard/, /library/wild/ and /library/battlegrounds/ to old attachments.
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_head', array( self::class, 'density' ), 2 );
		add_filter( 'wp_resource_hints', array( self::class, 'resource_hints' ), 10, 2 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'wp_speculation_rules_href_exclude_paths', array( self::class, 'speculation' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_asset' ) );
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		// Card pictures open full size in the site lightbox, which loads on posts only by default.
		add_filter( 'hs_manacost_lightbox_should_enqueue', array( self::class, 'lightbox' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'purge' ) );
		}
		HS_Card_Library_Seo::register();
	}

	/** Whether the library and its import are switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/**
	 * Native lazy loading on the library, whatever the site-wide WP Rocket mode.
	 *
	 * @param mixed $native Site-wide choice.
	 */
	public static function native_lazyload( $native ): bool {
		return self::current() || (bool) $native;
	}

	/**
	 * Parse a request path into a route; null when the path is not the library's.
	 *
	 * Route keys: view (list, card, bg, kind, bgcard, alias), format, kind, dbf, id, path (canonical).
	 *
	 * @param string $path Request path without the query string.
	 * @return array<string, mixed>|null
	 */
	public static function parse( string $path ): ?array {
		if ( 1 !== preg_match( '#^/library(?:/(.*))?$#D', $path, $match ) ) {
			return null;
		}
		$rest  = trim( $match[1] ?? '', '/' );
		$parts = '' === $rest ? array() : explode( '/', $rest );
		if ( count( $parts ) > 3 || in_array( '', $parts, true ) ) {
			return null;
		}
		$first = $parts[0] ?? '';
		if ( 'battlegrounds' === $first ) {
			return self::bg_route( array_slice( $parts, 1 ) );
		}
		if ( 'standard' === $first || 'wild' === $first ) {
			return self::format_route( $first, array_slice( $parts, 1 ) );
		}
		if ( array() === $parts ) {
			return array(
				'view'   => 'list',
				'format' => 'standard',
				'path'   => self::PATH,
			);
		}
		return 1 === count( $parts ) ? self::card_route( $first, false ) : null;
	}

	/**
	 * Route under /library/standard/ or /library/wild/: the Wild list, or an alias of /library/ or a card.
	 *
	 * @param string   $format Format segment.
	 * @param string[] $parts  Segments after it.
	 * @return array<string, mixed>|null
	 */
	private static function format_route( string $format, array $parts ): ?array {
		if ( array() !== $parts ) {
			return 1 === count( $parts ) ? self::card_route( $parts[0], true ) : null;
		}
		if ( 'wild' === $format ) {
			return array(
				'view'   => 'list',
				'format' => 'wild',
				'path'   => self::WILD_PATH,
			);
		}
		return array(
			'view' => 'alias',
			'path' => self::PATH,
		);
	}

	/**
	 * Route under /library/battlegrounds/: the overview, a kind or a card of a kind.
	 *
	 * @param string[] $parts Segments after battlegrounds.
	 * @return array<string, mixed>|null
	 */
	private static function bg_route( array $parts ): ?array {
		if ( array() === $parts ) {
			return array(
				'view' => 'bg',
				'path' => self::BG_PATH,
			);
		}
		$info = HS_Card_Library_Data::BG_KINDS[ $parts[0] ] ?? null;
		if ( null === $info ) {
			return null;
		}
		if ( 1 === count( $parts ) ) {
			return array(
				'view' => 'kind',
				'kind' => $parts[0],
				'path' => self::BG_PATH . $parts[0] . '/',
			);
		}
		$found = 1 === preg_match( '/^(?:[a-z0-9-]*-)?([1-9][0-9]{0,8})$/D', $parts[1], $card ) ? HS_Card_Library_Snapshot::bg_card( $info[0], (int) $card[1] ) : null;
		if ( null === $found ) {
			return null;
		}
		return array(
			'view' => 'bgcard',
			'kind' => $parts[0],
			'dbf'  => (int) $found['dbf'],
			'id'   => (string) $found['id'],
			'path' => self::bg_card_path( $found ),
		);
	}

	/**
	 * Route of a constructed card address: the canonical slug, a slug with another name, or a game id.
	 *
	 * @param string $segment Address segment.
	 * @param bool   $alias   Whether the segment came under a format prefix (always redirected).
	 * @return array<string, mixed>|null
	 */
	private static function card_route( string $segment, bool $alias ): ?array {
		$card = null;
		if ( 1 === preg_match( '/^(?:[a-z0-9-]*-)?([1-9][0-9]{0,8})$/D', $segment, $match ) ) {
			$card = HS_Card_Library_Snapshot::card( (int) $match[1] );
		} elseif ( 1 === preg_match( HS_Card_Library_Data::CARD_ID, $segment ) && 1 === preg_match( '/[A-Z_0-9]/', $segment ) ) {
			$card  = HS_Card_Library_Snapshot::card_by_id( $segment );
			$alias = true;
		}
		if ( null === $card ) {
			return null;
		}
		return array(
			'view' => $alias ? 'alias' : 'card',
			'dbf'  => (int) $card['dbf'],
			'id'   => (string) $card['id'],
			'path' => self::card_path( $card ),
		);
	}

	/**
	 * Canonical path of a constructed card.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	public static function card_path( array $card ): string {
		return self::PATH . $card['slug'] . '/';
	}

	/**
	 * Canonical path of a Battlegrounds card.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	public static function bg_card_path( array $card ): string {
		return self::BG_PATH . HS_Card_Library_Data::bg_kind_slug( (string) $card['kind'] ) . '/' . $card['slug'] . '/';
	}

	/**
	 * Replace whatever the rewrite rules matched for a library path.
	 *
	 * @param mixed $query_vars Parsed request.
	 * @return mixed
	 */
	public static function request( $query_vars ) {
		$path        = self::request_path();
		self::$route = null;
		if ( ! str_starts_with( $path, '/library' ) || self::disabled() ) {
			if ( is_array( $query_vars ) ) {
				unset( $query_vars[ self::QUERY_VAR ] );
			}
			return $query_vars;
		}
		$route = self::parse( $path );
		if ( null === $route ) {
			return $query_vars;
		}
		self::$route = $route;
		return array( self::QUERY_VAR => 1 );
	}

	/**
	 * Route of the current request, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function route(): ?array {
		return self::current() ? self::$route : null;
	}

	/** Whether the main query is a library page. */
	public static function current(): bool {
		global $wp_query;
		return null !== self::$route && $wp_query instanceof WP_Query && $wp_query->is_main_query() && ! $wp_query->is_404() && (bool) $wp_query->get( self::QUERY_VAR );
	}

	/**
	 * The page is neither home, archive nor 404.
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
	 * No database query for the page.
	 *
	 * @param mixed    $posts Short-circuit value.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function posts_pre_query( $posts, WP_Query $query ) {
		return $query->is_main_query() && $query->get( self::QUERY_VAR ) ? array() : $posts;
	}

	/**
	 * The empty main query of the page is not a 404.
	 *
	 * @param mixed    $handled Short-circuit value.
	 * @param WP_Query $query   Main query.
	 * @return mixed
	 */
	public static function pre_handle_404( $handled, WP_Query $query ) {
		return $query->get( self::QUERY_VAR ) ? true : $handled;
	}

	/**
	 * Redirect variants to the canonical path, then build the page once.
	 */
	public static function prepare(): void {
		$route = self::route();
		if ( null === $route ) {
			return;
		}
		$raw   = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare original bytes before a same-site safe redirect.
		$query = $raw;
		if ( '' !== $raw && self::public_list( $route ) ) {
			$route['view'] = self::PATH === $route['path'] ? 'list' : $route['view'];
			$selection     = HS_Card_Library_Filters::selection( $route, wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only listing filters.
			$query         = HS_Card_Library_Filters::normalize_query( $selection, $raw );
		}
		if ( self::request_path() !== $route['path'] || $raw !== $query ) {
			wp_safe_redirect( $route['path'] . ( '' === $query ? '' : '?' . $query ), 301 );
			exit;
		}
		self::$body = HS_Card_Library_Render::page( $route, $selection ?? self::selection() );
		status_header( 200 );
		if ( ! self::is_clean() ) {
			header( 'X-Robots-Tag: noindex, follow' );
		}
	}

	/**
	 * Only anonymous reads of lists and their standard-format alias can change query strings.
	 *
	 * @param array<string, mixed> $route Library route.
	 */
	private static function public_list( array $route ): bool {
		return ( self::PATH === $route['path'] || in_array( $route['view'], array( 'list', 'kind' ), true ) )
			&& in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true )
			&& ! isset( $_SERVER['HTTP_AUTHORIZATION'] )
			&& ! is_user_logged_in() && ! is_preview();
	}

	/**
	 * Filters of the current list from the query string, validated against the dictionaries.
	 *
	 * @return array<string, mixed>
	 */
	public static function selection(): array {
		$route = self::$route ?? array();
		return HS_Card_Library_Filters::selection( $route, self::current() ? wp_unslash( $_GET ) : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing filters, validated against allowlists.
	}

	/** Whether the current request is a clean, indexable state of its page: no filters, an existing list page. */
	public static function is_clean(): bool {
		return self::list_page() > 0;
	}

	/**
	 * Number of the list page when nothing but the page is chosen; 0 when filters are on or the list ends earlier.
	 * Pages without a list are always the first one.
	 */
	public static function list_page(): int {
		$active = HS_Card_Library_Filters::active( self::selection() );
		$query  = array_diff_key( (array) wp_unslash( $_GET ), array_flip( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$page   = (int) ( $active['page'] ?? 1 );
		if ( $page > 1 ) {
			unset( $active['page'], $query['page'] );
		}
		if ( array() !== $active || array() !== $query ) {
			return 0;
		}
		return $page > 1 && $page > self::list_pages() ? 0 : $page;
	}

	/** How many pages the current list has without filters. */
	public static function list_pages(): int {
		$route = self::$route ?? array();
		$cards = 'kind' === ( $route['view'] ?? '' )
			? count( array_filter( HS_Card_Library_Snapshot::bg_cards( HS_Card_Library_Data::BG_KINDS[ $route['kind'] ][0] ), static fn( array $card ): bool => $card['pool'] ) )
			: HS_Card_Library_Snapshot::card_count( (string) ( $route['format'] ?? 'standard' ) );
		return max( 1, (int) ceil( $cards / self::PER_PAGE ) );
	}

	/**
	 * Theme template of the page.
	 *
	 * @param string $template Template chosen by WordPress and the theme.
	 */
	public static function template( string $template ): string {
		return null !== self::$body && self::current() ? __DIR__ . '/template.php' : $template;
	}

	/**
	 * Markup built in prepare(), escaped while building. The root and its end marker let the script
	 * cut the library out of a fetched page without parsing the whole document.
	 */
	public static function body(): string {
		if ( null === self::$body ) {
			return '';
		}
		$files = self::files();
		$files = array() === $files ? '' : ' data-hscl-files="' . esc_attr( (string) wp_json_encode( $files ) ) . '"';
		return '<div id="hscl-root" class="hscl-root"' . $files . '>' . self::$body . '<i id="hscl-root-end" hidden></i></div>';
	}

	/**
	 * Files a card page loads on top of a list page. The script adds them when it opens the card in place.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	private static function files(): array {
		if ( ! in_array( self::$route['view'] ?? '', array( 'card', 'bgcard' ), true ) ) {
			return array();
		}
		$files = array(
			'styles'  => array(),
			'scripts' => array(),
		);
		if ( wp_style_is( 'hs-decks-front' ) ) {
			$files['styles'][] = self::file( wp_styles(), 'hs-decks-front', 'css' );
		}
		foreach ( array( 'hs-decks-front', 'hs-card-versions' ) as $handle ) {
			if ( wp_script_is( $handle ) ) {
				$files['scripts'][] = self::file( wp_scripts(), $handle, 'js' );
			}
		}
		return $files;
	}

	/**
	 * Address of one enqueued file and the variable wp_localize_script() gives it.
	 *
	 * @param WP_Dependencies $registry Styles or scripts.
	 * @param string          $handle   Registered handle.
	 * @param string          $type     Suffix WordPress adds to the element ID.
	 * @return array<string, mixed>
	 */
	private static function file( WP_Dependencies $registry, string $handle, string $type ): array {
		$item = $registry->registered[ $handle ];
		$file = array(
			'id'  => $handle . '-' . $type,
			'url' => is_string( $item->ver ) ? add_query_arg( 'ver', $item->ver, (string) $item->src ) : (string) $item->src,
		);
		if ( 'js' === $type && preg_match( '/^var (\w+) = (\{.*\});$/s', (string) $registry->get_data( $handle, 'data' ), $config ) ) {
			$value = json_decode( $config[2], true );
			if ( is_array( $value ) ) {
				$file['config'] = array( $config[1], $value );
			}
		}
		return $file;
	}

	/**
	 * Library links on a library page open in place; a page the browser prerenders for them would be thrown away.
	 *
	 * @param mixed $paths Paths never loaded ahead.
	 * @return mixed
	 */
	public static function speculation( $paths ) {
		if ( is_array( $paths ) && self::current() ) {
			$paths[] = self::PATH . '*';
		}
		return $paths;
	}

	/** Forget the built page and route (tests and long CLI runs). */
	public static function forget(): void {
		self::$body  = null;
		self::$route = null;
		HS_Card_Library_Render_List::forget();
	}

	/** Set the grid before the first paint, even if the footer script is deferred. */
	public static function density(): void {
		if ( self::current() ) {
			$id = (string) ( self::$route['id'] ?? '' );
			if ( $id && class_exists( 'HS_Card_Renders' ) ) {
				$small = HS_Card_Renders::url( $id );
				if ( $small ) {
					echo '<link rel="preload" as="image" fetchpriority="high" referrerpolicy="no-referrer" href="' . esc_url( $small ) . '" imagesrcset="' . esc_url( $small ) . ' 1x, ' . esc_url( HS_Card_Renders::url( $id, 512 ) ) . ' 2x">';
				}
			}
			wp_print_inline_script_tag( "if(window.fetch&&window.AbortController&&window.DOMParser&&history.pushState){const c=document.documentElement.classList;c.add('hscl-js');document.addEventListener('DOMContentLoaded',()=>{if(!window.hsSoftNav||!c.contains('hscl-decks-ready'))c.remove('hscl-js')},{once:true})}try{const hsclSize=localStorage.getItem('hscl-columns');if(/^[3-6]$/.test(hsclSize))for(let n=4;n<=6;n++)document.documentElement.style.setProperty('--hscl-initial-'+n,Math.min(n,hsclSize))}catch(e){}" );
		}
	}

	/** Scoped styles and the enhancement script on library pages only. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		HS_Category_Archive::enqueue_style();
		$deps = array();
		if ( class_exists( 'HS_Card_Tile' ) ) {
			HS_Card_Tile::enqueue();
			$deps[] = HS_Card_Tile::HANDLE;
		}
		wp_enqueue_style( 'hs-card-library', plugin_dir_url( __FILE__ ) . 'library.css', $deps, self::version( 'library.css' ) );
		if ( in_array( self::$route['view'] ?? '', array( 'card', 'bgcard' ), true ) ) {
			wp_enqueue_script( 'hs-card-versions', plugin_dir_url( __FILE__ ) . 'versions.js', array(), self::version( 'versions.js' ), true );
		}
		$scripts = class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::dependency() : array();
		// The article plugin normally loads only for singular posts.
		if ( defined( 'HS_SMART_TOOLTIP_FRONTEND_SCRIPT' ) && defined( 'HS_SMART_TOOLTIP_VERSION' ) ) {
			$assets = plugins_url( 'hs-tooltip/assets/' );
			wp_enqueue_style( 'hs-smart-tooltip', $assets . 'hs-tooltip.css', array(), HS_SMART_TOOLTIP_VERSION );
			wp_enqueue_script( 'hs-smart-tooltip', $assets . HS_SMART_TOOLTIP_FRONTEND_SCRIPT, array(), HS_SMART_TOOLTIP_VERSION, true );
			$scripts[] = 'hs-smart-tooltip';
		}
		wp_enqueue_script(
			'hs-card-library',
			plugin_dir_url( __FILE__ ) . 'library.js',
			$scripts,
			self::version( 'library.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Load the site lightbox on library pages.
	 *
	 * @param mixed $enqueue Default decision.
	 */
	public static function lightbox( $enqueue ): bool {
		return (bool) $enqueue || self::current();
	}

	/**
	 * Asset version that changes with the file.
	 *
	 * @param string $file File name in the plugin folder.
	 */
	private static function version( string $file ): string {
		$path = __DIR__ . '/' . $file;
		$hash = is_readable( $path ) ? hash_file( 'sha256', $path ) : false;
		return false === $hash ? self::VERSION : substr( $hash, 0, 16 );
	}

	/**
	 * Keep the library styles whole and the filter script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_asset( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-card-library/';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Early connections to the card art hosts.
	 *
	 * @param mixed  $urls     Hint URLs.
	 * @param string $relation Hint type.
	 * @return mixed
	 */
	public static function resource_hints( $urls, string $relation ) {
		if ( 'preconnect' === $relation && is_array( $urls ) && self::current() ) {
			$urls[] = 'https://api.hs-manacost.ru';
		}
		return $urls;
	}

	/**
	 * Body class of the page.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public static function body_class( $classes ) {
		if ( is_array( $classes ) && self::current() ) {
			$classes   = array_values( array_diff( $classes, array( 'home', 'blog', 'error404' ) ) );
			$classes[] = 'hs-card-library-page';
		}
		return $classes;
	}

	/** Drop cached copies of the whole library (the cache folder of /library/ holds every page). */
	public static function purge(): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$urls = array( home_url( self::PATH ) );
		if ( 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			$urls[] = 'https://hs-manacost.com' . self::PATH;
		}
		rocket_clean_files( $urls );
	}

	/** Normalized request path without the query string. */
	private static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only against strict route patterns.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
