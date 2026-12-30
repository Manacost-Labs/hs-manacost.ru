<?php
/**
 * Virtual meta lists, shared import invalidation and scoped assets.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Routes owned by the meta section. */
final class HS_Meta_Page {

	public const PATHS = array(
		'standard' => '/meta/',
		'wild'     => '/meta/wild/',
	);

	private const DISABLE_OPTION = 'hs_meta_disabled';

	/**
	 * Escaped markup prepared once per request.
	 *
	 * @var string|null
	 */
	private static ?string $body = null;

	/** Register routing before Newspaper resolves a virtual list as an attachment. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		add_filter( 'hs_meta_table_paths', static fn(): array => self::disabled() ? array() : self::PATHS, 10, 0 );
		add_action( 'hs_archetypes_sync_result', array( self::class, 'synced' ) );
		add_filter( 'hs_archetypes_page_item', array( HS_Meta_Archetypes::class, 'page_item' ), 10, 3 );
		add_action( 'edited_deck_archetype', array( self::class, 'purge' ) );
		add_action( 'hs_archetypes_lookup_updated', array( self::class, 'purge' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'purge' ) );
			add_action( $prefix . HS_Archetypes_Page::DISABLE_OPTION, array( self::class, 'purge' ) );
		}
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
	}

	/** The list must never point to a disabled detail section. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION ) || HS_Archetypes_Page::disabled();
	}

	/**
	 * Refresh the clean pages with the hourly import. Invalidate public HTML when a catalogue or slice changed.
	 *
	 * @param array<string,mixed> $stats Import counters.
	 */
	public static function synced( array $stats ): void {
		if ( self::disabled() ) {
			return;
		}
		$changed = HS_Meta_Source::refresh();
		if ( $changed || ! empty( $stats['updated'] ) ) {
			self::purge();
		}
	}

	/** Purge only the two meta lists on the primary and mirror. */
	public static function purge(): void {
		HS_Archetypes_Page::purge( array_values( self::PATHS ) );
	}

	/**
	 * Build a site-relative link without default parameters.
	 *
	 * @param string               $format  Format from the route.
	 * @param array<string,string> $filters Validated filters.
	 */
	public static function url( string $format, array $filters = array() ): string {
		$args = array_diff_assoc( $filters, HS_Meta_Data::DEFAULTS );
		if ( 'name' === ( $args['sort'] ?? '' ) ) {
			$args['order'] = $filters['order']; // Names run from A by default, the other columns from the largest.
		}
		return $args ? add_query_arg( $args, self::PATHS[ $format ] ) : self::PATHS[ $format ];
	}

	/**
	 * Route format lists without touching unrelated requests.
	 *
	 * @param mixed $vars Parsed request variables.
	 * @return mixed
	 */
	public static function request( $vars ) {
		$path = strtolower( HS_Archetypes_Page::request_path() );
		if ( ! preg_match( '#^/(?:standard/)?meta(?:/(standard|wild))?/?$#D', $path, $match ) ) {
			return self::legacy_detail( $path, $vars );
		}
		if ( self::disabled() ) {
			return array( 'error' => '404' );
		}
		$query  = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- legacy read-only format.
		$format = $match[1] ?? ( 'wild' === ( $query['format'] ?? '' ) ? 'wild' : 'standard' );
		return array( 'hs_meta' => $format );
	}

	/**
	 * Map old detail links to their existing archetype pages.
	 *
	 * @param string $path Request path.
	 * @param mixed  $vars Parsed request variables.
	 * @return mixed
	 */
	private static function legacy_detail( string $path, $vars ) {
		if ( preg_match( '#^/standard/meta/(wild|standard)/([a-z0-9-]{1,90})/?$#D', $path, $match ) && HS_Archetypes_Data::valid_slug( $match[2] ) && ! self::disabled() ) {
			return array(
				'hs_meta'        => $match[1],
				'hs_meta_detail' => $match[2],
			);
		}
		return str_starts_with( $path, '/meta/' ) ? array( 'error' => '404' ) : $vars;
	}

	/**
	 * Clear archive flags on the virtual main query.
	 *
	 * @param WP_Query $query WordPress query.
	 */
	public static function parse_query( WP_Query $query ): void {
		if ( $query->is_main_query() && $query->get( 'hs_meta' ) ) {
			$query->is_home     = false;
			$query->is_archive  = false;
			$query->is_singular = false;
			$query->is_page     = false;
			$query->is_404      = false;
		}
	}

	/**
	 * Skip the posts query for this route.
	 *
	 * @param mixed    $posts Short circuit.
	 * @param WP_Query $query WordPress query.
	 * @return mixed
	 */
	public static function posts_pre_query( $posts, WP_Query $query ) {
		return $query->is_main_query() && $query->get( 'hs_meta' ) ? array() : $posts;
	}

	/**
	 * Override the theme attachment check for our two lists.
	 *
	 * @param mixed    $handled Previous decision.
	 * @param WP_Query $query   WordPress query.
	 * @return mixed
	 */
	public static function pre_handle_404( $handled, WP_Query $query ) {
		return $query->get( 'hs_meta' ) ? true : $handled;
	}

	/** Build once, before SEO plugins register the head. */
	public static function prepare(): void {
		global $wp_query;
		$format = (string) $wp_query->get( 'hs_meta' );
		if ( ! isset( self::PATHS[ $format ] ) ) {
			return;
		}
		$slug = (string) $wp_query->get( 'hs_meta_detail' );
		if ( '' !== $slug ) {
			$target = null === HS_Archetypes_Data::item( $format, $slug ) ? self::PATHS[ $format ] : HS_Archetypes_Page::detail_path( $format, $slug );
			wp_safe_redirect( $target, 301, 'Manacost' );
			exit;
		}
		$query   = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only filters.
		$filters = HS_Meta_Data::selection( $query );
		if ( HS_Archetypes_Page::request_path() !== self::PATHS[ $format ] || isset( $query['format'] ) ) {
			wp_safe_redirect( self::url( $format, $filters ), 301, 'Manacost' );
			exit;
		}
		$view = HS_Meta_Data::view( $format, $filters );
		if ( $view['failed'] && HS_Meta_Source::warm( $format, $filters ) ) {
			$view = HS_Meta_Data::view( $format, $filters );
			// The answer can be an empty slice, which is not stored and would clear the cache on every visit.
			if ( $view['fetched'] > 0 ) {
				self::purge();
			}
		}
		if ( $view['failed'] ) {
			// An outage is over in minutes: no page cache keeps the message, only an open tab for up to ten of them.
			nocache_headers();
			add_filter( 'do_rocket_generate_caching_files', '__return_false' );
		}
		self::$body = HS_Meta_Render::page( $view );
		HS_Meta_Seo::register( $view, array() !== $query );
		add_filter( 'template_include', static fn(): string => __DIR__ . '/template.php', 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'rocket_use_native_lazyload_images', '__return_true' );
		status_header( 200 );
	}

	/** Markup escaped at construction. */
	public static function body(): string {
		return self::$body ?? '';
	}

	/** Scoped assets. The common helper handles all links, history and row batching. */
	public static function enqueue(): void {
		if ( class_exists( 'HS_Category_Archive' ) ) {
			HS_Category_Archive::enqueue_style();
		}
		wp_enqueue_style( 'hs-meta', plugin_dir_url( __FILE__ ) . 'meta.css', array(), (string) filemtime( __DIR__ . '/meta.css' ) );
		if ( class_exists( 'HS_Soft_Nav' ) ) {
			wp_enqueue_script( HS_Soft_Nav::HANDLE );
		}
	}

	/**
	 * Keep styles for all filter states together.
	 *
	 * @param mixed $rules Stylesheet exclusions.
	 * @return mixed
	 */
	public static function exclude_style( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[] = '/wp-content/mu-plugins/hs-meta/meta.css';
		}
		return $rules;
	}
}
