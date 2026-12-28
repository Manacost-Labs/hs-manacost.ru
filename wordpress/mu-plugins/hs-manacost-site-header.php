<?php
/**
 * Plugin Name: HS Manacost Site Header
 * Description: The new header bar (sections with dropdowns, second row, phone panel) drawn from one navigation tree; off until the option is set.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-site-header/class-posts.php';
require_once __DIR__ . '/hs-manacost-site-header/class-render.php';

/**
 * Replaces the theme's menu bar with the new header when `hs_manacost_site_header` is on.
 *
 * The theme still draws its top strip, logo row and banner; only the «Шапка» menu inside its bar is swapped through
 * `pre_wp_nav_menu`, so turning the option off brings the old menu back unchanged (the menu itself is never edited).
 * The bar keeps the theme's sticky behaviour on phones; hs-manacost-nav-menu/header.js tucks it away on scroll.
 */
final class HS_Manacost_Site_Header {

	public const VERSION  = '0.2.0';
	public const OPTION   = 'hs_manacost_site_header';
	private const HANDLE  = 'hs-manacost-site-header';
	private const MENU    = 'header-menu';
	private const DESKTOP = 'sf-menu';
	private const MOBILE  = 'td-mobile-main-menu';

	/** Hook registration; public pages only and only while the option is on. */
	public static function register(): void {
		if ( is_admin() || ! self::enabled() ) {
			return;
		}
		add_filter( 'pre_wp_nav_menu', array( self::class, 'replace_menu' ), 10, 2 );
		add_filter( 'hs_manacost_nav_legacy_styles', '__return_false' );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_head', array( self::class, 'head_script' ), 2 );
		add_filter( 'style_loader_tag', array( self::class, 'skip_minify' ), 10, 2 );
		add_filter( 'perfmatters_minify_css_exclusions', array( self::class, 'perfmatters_exclusions' ) );
		foreach ( array( 'rocket_delay_js_exclusions', 'rocket_excluded_inline_js_content', 'rocket_exclude_defer_js', 'perfmatters_delay_js_exclusions', 'perfmatters_defer_js_exclusions', 'perfmatters_minify_js_exclusions' ) as $hook ) {
			add_filter( $hook, array( self::class, 'keep_script' ) );
		}
	}

	/**
	 * Keeps the inline header script as it is: not delayed, deferred, combined or minified (a tap must work at once,
	 * and the script reads its own data-hs-new). The marker is a string of the script itself.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return array<int, mixed>
	 */
	public static function keep_script( $exclusions ): array {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		return array_values( array_unique( array_merge( $exclusions, array( 'hs-hdr-new-seen' ) ) ) );
	}

	/** Whether the new header is switched on (constant first, so a server can force it either way). */
	public static function enabled(): bool {
		if ( defined( 'HS_MANACOST_SITE_HEADER' ) ) {
			return (bool) constant( 'HS_MANACOST_SITE_HEADER' );
		}
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * The theme's bar menu becomes the new header; its phone sheet menu is not needed any more.
	 *
	 * @param mixed $output Null, or markup from an earlier filter.
	 * @param mixed $args   wp_nav_menu() arguments.
	 * @return mixed
	 */
	public static function replace_menu( $output, $args ) {
		if ( null !== $output || ! is_object( $args ) || self::MENU !== ( $args->theme_location ?? '' ) ) {
			return $output;
		}
		$classes = preg_split( '/\s+/', trim( (string) ( $args->menu_class ?? '' ) ) );
		$classes = is_array( $classes ) ? $classes : array();
		if ( in_array( self::DESKTOP, $classes, true ) ) {
			return HS_Manacost_Site_Header_Render::header( self::tree(), self::current_paths() );
		}
		return in_array( self::MOBILE, $classes, true ) ? '' : $output;
	}

	/**
	 * The navigation tree (tree.php).
	 *
	 * @return array<string, mixed>
	 */
	public static function tree(): array {
		static $tree = null;
		if ( null === $tree ) {
			$tree = require __DIR__ . '/hs-manacost-site-header/tree.php';
			$tree = is_array( $tree ) ? $tree : array();
		}
		return $tree;
	}

	/**
	 * Paths that mark the current section: the request path and, on an article, its categories with their parents.
	 *
	 * @return array<int, string>
	 */
	public static function current_paths(): array {
		// esc_url_raw keeps the %XX of Cyrillic slugs (sanitize_text_field would strip them); the path is only compared.
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$paths = array( '' === $path ? '/' : rawurldecode( $path ) );
		if ( function_exists( 'is_singular' ) && is_singular( 'post' ) ) {
			foreach ( get_the_category( (int) get_queried_object_id() ) as $term ) {
				foreach ( array_merge( array( (int) $term->term_id ), get_ancestors( (int) $term->term_id, 'category', 'taxonomy' ) ) as $id ) {
					$link = get_term_link( (int) $id, 'category' );
					if ( is_string( $link ) ) {
						$paths[] = rawurldecode( (string) wp_parse_url( $link, PHP_URL_PATH ) );
					}
				}
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * Marks pages that carry the new header, so the stylesheet can neutralise the theme's bar furniture.
	 *
	 * @param array<int, string> $classes Body classes.
	 * @return array<int, string>
	 */
	public static function body_class( array $classes ): array {
		$classes[] = 'hs-hdr2';
		return $classes;
	}

	/** Header stylesheet, kept as its own file (its dropdown rules only match on interaction). */
	public static function assets(): void {
		wp_enqueue_style( self::HANDLE, plugin_dir_url( __FILE__ ) . 'hs-manacost-site-header/site-header.css', array( 'hs-manacost-nav-menu' ), self::asset_version( 'site-header.css' ) );
	}

	/**
	 * Header behaviour (site-header.js), inlined in <head> like the old header's script: the menu must answer a tap
	 * before any deferred script has run. It listens on the document, so it needs no markup to exist yet.
	 */
	public static function head_script(): void {
		echo self::script_tag( time(), self::tree() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static file from this plugin; its data attribute is escaped in script_tag().
	}

	/**
	 * The inline script tag, with the «НОВОЕ» marks due at $now: the script hides those the reader has seen, and those
	 * a cached page outlived.
	 *
	 * @param int                  $now  Unix time.
	 * @param array<string, mixed> $tree Navigation tree.
	 */
	public static function script_tag( int $now, array $tree ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a bundled local script.
		$js   = (string) file_get_contents( __DIR__ . '/hs-manacost-site-header/site-header.js' );
		$news = HS_Manacost_Site_Header_Render::news( $tree, $now );
		$data = $news ? ' data-hs-new="' . esc_attr( (string) wp_json_encode( $news ) ) . '"' : '';
		return '<script id="hs-site-header"' . $data . '>' . trim( (string) preg_replace( '#^/\*.*?\*/#s', '', $js ) ) . "</script>\n";
	}

	/**
	 * Version that follows the file content (static files are cached for a year).
	 *
	 * @param string $file File name in hs-manacost-site-header/.
	 */
	public static function asset_version( string $file ): string {
		$hash = hash_file( 'crc32b', __DIR__ . '/hs-manacost-site-header/' . $file );
		return self::VERSION . ( false === $hash ? '' : '-' . $hash );
	}

	/**
	 * Keeps the versioned stylesheet out of combined CSS.
	 *
	 * @param string $html   Stylesheet tag.
	 * @param string $handle Stylesheet handle.
	 */
	public static function skip_minify( string $html, string $handle ): string {
		return self::HANDLE === $handle ? str_replace( '<link ', '<link data-no-minify="1" ', $html ) : $html;
	}

	/**
	 * Perfmatters must not strip the dropdown rules as unused.
	 *
	 * @param array<int, string> $exclusions Existing exclusions.
	 * @return array<int, string>
	 */
	public static function perfmatters_exclusions( array $exclusions ): array {
		$exclusions[] = 'hs-manacost-site-header/site-header.css';
		return array_values( array_unique( $exclusions ) );
	}
}

HS_Manacost_Site_Header::register();
