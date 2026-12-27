<?php
/**
 * Front-end live search: replaces the theme's tdAjaxSearch in the header, the mobile overlay and the mobile menu.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Live search assets and the public result lists.
 */
final class HS_Search_Ui {

	private const HANDLE       = 'hs-manacost-search';
	private const VERSION      = '1.0.0';
	private const THEME_SEARCH = 'tdAjaxSearch-js';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ), 100 );
		add_filter( 'style_loader_tag', array( self::class, 'skip_minify' ), 10, 2 );
		add_filter( 'perfmatters_minify_css_exclusions', array( self::class, 'perfmatters_exclusions' ) );
		add_filter( 'hs_manacost_newspaper_trim_script_ids', array( self::class, 'retire_theme_search' ) );
	}

	/**
	 * Replace only the stock lists after Newspaper has chosen its templates at priority 99.
	 *
	 * @param string $template Theme template path.
	 */
	public static function template( string $template ): string {
		$file = basename( $template );
		$list = ( 'search.php' === $file && is_search() )
			|| ( '404.php' === $file && is_404() )
			|| ( 'author.php' === $file && is_author() && get_queried_object() instanceof WP_User );
		if ( ! $list || is_feed() || ! defined( HS_Category_Archive_Data::class . '::PUBLIC_INTRO' ) ) {
			return $template;
		}
		add_action( 'wp_enqueue_scripts', array( self::class, 'page_assets' ) );
		return __DIR__ . '/template.php';
	}

	/** Share section artwork, article rows and the site's primary action. */
	public static function page_assets(): void {
		HS_Category_Archive::enqueue_style();
		$deps = array( 'hs-category-archive' );
		if ( is_search() || is_404() ) {
			HS_Article_Cards_Render::component_assets();
			$deps[] = 'hs-article-components';
		}
		wp_enqueue_style( 'hs-search-pages', plugin_dir_url( __FILE__ ) . 'pages.css', $deps, self::version( 'pages.css' ) );
	}

	/**
	 * The theme's live search binds the same inputs; its script tag is removed from the page.
	 *
	 * @param array<int, string> $script_ids Script element IDs to drop.
	 * @return array<int, string>
	 */
	public static function retire_theme_search( array $script_ids ): array {
		$script_ids[] = self::THEME_SEARCH;
		return array_values( array_unique( $script_ids ) );
	}

	/** Our script replaces the theme's live search; both bind the same inputs. */
	public static function assets(): void {
		if ( is_feed() ) {
			return;
		}
		$base = plugin_dir_url( __FILE__ );
		wp_enqueue_style( self::HANDLE, $base . 'search.css', array(), self::version( 'search.css' ) );
		wp_enqueue_script(
			self::HANDLE,
			$base . 'search.js',
			array(),
			self::version( 'search.js' ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_add_inline_script( self::HANDLE, 'window.hsSearch=' . wp_json_encode( array( 'endpoint' => HS_Search_Api::PATH ) ) . ';', 'before' );
	}

	/**
	 * Static files are served immutable for a year: the version follows the file content.
	 *
	 * @param string $file File name next to this class.
	 */
	private static function version( string $file ): string {
		$hash = hash_file( 'crc32b', __DIR__ . '/' . $file );
		return self::VERSION . ( false === $hash ? '' : '-' . $hash );
	}

	/**
	 * Keeps the versioned stylesheet out of combined CSS caches.
	 *
	 * @param string $html   Tag.
	 * @param string $handle Handle.
	 */
	public static function skip_minify( string $html, string $handle ): string {
		return self::HANDLE === $handle ? str_replace( '<link ', '<link data-no-minify="1" ', $html ) : $html;
	}

	/**
	 * Panel rules only match after typing; unused-CSS removal must not drop them.
	 *
	 * @param array<int, string> $exclusions Existing exclusions.
	 * @return array<int, string>
	 */
	public static function perfmatters_exclusions( array $exclusions ): array {
		$exclusions[] = 'hs-manacost-search/search.css';
		return array_values( array_unique( $exclusions ) );
	}
}
