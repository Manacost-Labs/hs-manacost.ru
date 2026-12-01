<?php
/**
 * Plugin Name: HS Manacost Nav Menu
 * Description: Icons, short descriptions and the home/search bookends for the header menu.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decorates the «Шапка» menu without a custom walker.
 *
 * Data lives in the menu itself: the «CSS-классы» field holds `hs-ico-<name>`
 * (icon) and `hs-nav-heading` (column title), the «Описание» field holds the
 * one-line hint shown in desktop dropdowns. Unknown items render unchanged.
 */
final class HS_Manacost_Nav_Menu {

	public const VERSION      = '1.0.0';
	private const HANDLE      = 'hs-manacost-nav-menu';
	private const LOCATION    = 'header-menu';
	private const DESKTOP     = 'sf-menu';
	private const MOBILE      = 'td-mobile-main-menu';
	private const ICON_CLASS  = '/^hs-ico-([a-z0-9-]{2,32})$/';
	private const HEADING     = 'hs-nav-heading';
	private const DESC_LENGTH = 90;

	/** Icons drawn by nav-menu.css; an unknown name renders no icon rather than an empty square. */
	public const ICONS = array(
		'home',
		'news',
		'feed',
		'crown',
		'route',
		'book',
		'cards',
		'chart',
		'mug',
		'sprout',
		'grid',
		'hourglass',
		'dice',
		'ban',
		'sword',
		'team',
		'star',
		'shield',
		'infinity',
		'pen',
		'megaphone',
		'user',
		'search',
		'cls-deathknight',
		'cls-demonhunter',
		'cls-druid',
		'cls-hunter',
		'cls-mage',
		'cls-paladin',
		'cls-priest',
		'cls-rogue',
		'cls-shaman',
		'cls-warlock',
		'cls-warrior',
	);

	/** Hook registration; front end only. */
	public static function register(): void {
		if ( is_admin() ) {
			return;
		}
		add_filter( 'walker_nav_menu_start_el', array( self::class, 'decorate' ), 10, 4 );
		add_filter( 'wp_nav_menu_args', array( self::class, 'mobile_search' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_head', array( self::class, 'head_script' ), 1 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'theme_snap' ), 1001 );
		add_filter( 'style_loader_tag', array( self::class, 'skip_minify' ), 10, 2 );
		add_filter( 'perfmatters_minify_css_exclusions', array( self::class, 'perfmatters_exclusions' ) );
	}

	/** Header stylesheet; dropdown rules must survive unused-CSS removal, so it stays a separate file. */
	public static function assets(): void {
		wp_enqueue_style( self::HANDLE, plugin_dir_url( __FILE__ ) . 'hs-manacost-nav-menu/nav-menu.css', array(), self::asset_version() );
	}

	/**
	 * Mobile header behaviour (menu toggle, sticky logo bar), see header.js. Inlined first in <head>: a tap must work
	 * before the theme's scripts load, and the script is smaller than a request.
	 */
	public static function head_script(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a bundled local script.
		$js = (string) file_get_contents( __DIR__ . '/hs-manacost-nav-menu/header.js' );
		echo '<script id="hs-nav-header">' . trim( (string) preg_replace( '#^/\*.*?\*/#s', '', $js ) ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static file from this plugin.
	}

	/**
	 * Runs right before the theme's script reads its sticky-menu setting (the theme enqueues it at priority 10). In
	 * "smart snap on phones" the theme slid the logo bar by the scrolled distance; it now only pins the bar and
	 * header.js shows or tucks the whole bar. On wider screens the theme treats both modes alike.
	 */
	public static function theme_snap(): void {
		wp_add_inline_script( 'td-site-min', "if('smart_snap_mobile'===window.tds_snap_menu){window.tds_snap_menu='snap';window.hsSmartSnap=1;}", 'before' );
	}

	/**
	 * Static files are served immutable for a year, so the version follows the file content: every CSS edit gets
	 * a new URL without anyone having to remember a version bump.
	 */
	public static function asset_version(): string {
		$hash = hash_file( 'crc32b', __DIR__ . '/hs-manacost-nav-menu/nav-menu.css' );
		return self::VERSION . ( false === $hash ? '' : '-' . $hash );
	}

	/**
	 * Keeps the versioned file out of combined CSS caches.
	 *
	 * @param string $html   Stylesheet tag.
	 * @param string $handle Stylesheet handle.
	 */
	public static function skip_minify( string $html, string $handle ): string {
		return self::HANDLE === $handle ? str_replace( '<link ', '<link data-no-minify="1" ', $html ) : $html;
	}

	/**
	 * Perfmatters must not rewrite the dropdown styles: they match only on hover.
	 *
	 * @param array<int, string> $exclusions Existing exclusions.
	 * @return array<int, string>
	 */
	public static function perfmatters_exclusions( array $exclusions ): array {
		$exclusions[] = 'hs-manacost-nav-menu/nav-menu.css';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Adds the icon and, in desktop dropdowns, the description to one item; a heading item becomes a plain label.
	 *
	 * @param mixed $output Item markup from the walker.
	 * @param mixed $item   Menu item.
	 * @param mixed $depth  Nesting level.
	 * @param mixed $args   wp_nav_menu() arguments.
	 */
	public static function decorate( $output, $item, $depth, $args ): string {
		$output = (string) $output;
		if ( ! is_object( $item ) || ! is_object( $args ) || self::LOCATION !== ( $args->theme_location ?? '' ) ) {
			return $output;
		}
		$classes = isset( $item->classes ) && is_array( $item->classes ) ? $item->classes : array();
		$icon    = self::icon( $classes );
		$desktop = self::DESKTOP === ( $args->menu_class ?? '' );
		if ( in_array( self::HEADING, $classes, true ) ) {
			return '<span class="hs-nav-heading-label">' . esc_html( wp_strip_all_tags( (string) ( $item->title ?? '' ) ) ) . '</span>';
		}
		$desc = $desktop && (int) $depth > 0 ? self::description( $item ) : '';
		if ( '' === $icon && '' === $desc ) {
			return $output;
		}
		$open = self::anchor_end( $output );
		if ( null === $open ) {
			return $output;
		}
		$icon_html = '' === $icon ? '' : '<span class="hs-nav-ico hs-nav-ico--' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		$output    = substr( $output, 0, $open ) . $icon_html . '<span class="hs-nav-text">' . substr( $output, $open );
		$close     = strrpos( $output, '</a>' );
		if ( false === $close ) {
			return $output;
		}
		$desc_html = '' === $desc ? '' : '<span class="hs-nav-desc">' . esc_html( $desc ) . '</span>';
		return substr( $output, 0, $close ) . $desc_html . '</span>' . substr( $output, $close );
	}

	/**
	 * Puts a site search field above the mobile menu list (outside it, so menu item styles never reach the results).
	 *
	 * @param array<string, mixed> $args wp_nav_menu() arguments.
	 * @return array<string, mixed>
	 */
	public static function mobile_search( array $args ): array {
		if ( self::LOCATION !== ( $args['theme_location'] ?? '' ) || self::MOBILE !== ( $args['menu_class'] ?? '' ) ) {
			return $args;
		}
		$form               = '<div class="hs-nav-search"><form role="search" method="get" action="' . esc_url( home_url( '/' ) ) . '">'
			. '<label class="screen-reader-text" for="hs-nav-search-field">Поиск по сайту</label>'
			. '<input id="hs-nav-search-field" type="search" name="s" placeholder="Поиск по сайту" enterkeyhint="search" autocomplete="off">'
			. '<button type="submit" aria-label="Найти"><span class="hs-nav-ico hs-nav-ico--search" aria-hidden="true"></span></button>'
			. '</form></div>';
		$wrap               = is_string( $args['items_wrap'] ?? null ) ? $args['items_wrap'] : '<ul id="%1$s" class="%2$s">%3$s</ul>';
		$args['items_wrap'] = str_replace( '%', '%%', $form ) . $wrap;
		return $args;
	}

	/**
	 * Icon name from the item's CSS classes.
	 *
	 * @param array<int|string, mixed> $classes Item classes.
	 */
	public static function icon( array $classes ): string {
		foreach ( $classes as $class ) {
			if ( is_string( $class ) && 1 === preg_match( self::ICON_CLASS, $class, $match ) && in_array( $match[1], self::ICONS, true ) ) {
				return $match[1];
			}
		}
		return '';
	}

	/**
	 * Plain one-line description, trimmed.
	 *
	 * @param object $item Menu item.
	 */
	private static function description( object $item ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $item->description ?? '' ) ) ) ?? '' );
		return '' === $text ? '' : wp_html_excerpt( $text, self::DESC_LENGTH, '…' );
	}

	/**
	 * Offset right after the opening `<a …>` tag, or null when there is no link.
	 *
	 * @param string $html Item markup.
	 */
	private static function anchor_end( string $html ): ?int {
		if ( 1 !== preg_match( '/<a[\s>]/', $html, $match, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$end = strpos( $html, '>', (int) $match[0][1] );
		return false === $end ? null : $end + 1;
	}
}

HS_Manacost_Nav_Menu::register();
