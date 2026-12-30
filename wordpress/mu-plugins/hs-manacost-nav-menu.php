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
 * (icon), `hs-nav-heading` (column title) and, on a top-level item,
 * `hs-nav-latest` (desktop dropdown shows the newest article of its sections) or `hs-nav-pics` (desktop dropdown:
 * links on the left, picture tiles on the right); a link of such a dropdown marked `hs-nav-pic hs-nav-art-<name>`
 * becomes a picture tile with the bundled tiles/<name>.webp (`hs-nav-tile` on a top item is a different thing: a
 * quick tile of the mobile sheet);
 * the «Описание» field holds the one-line hint shown in desktop dropdowns.
 * Unknown items render unchanged.
 */
final class HS_Manacost_Nav_Menu {

	public const VERSION      = '1.0.0';
	private const HANDLE      = 'hs-manacost-nav-menu';
	private const LEGACY      = 'hs-manacost-nav-legacy';
	private const LOCATION    = 'header-menu';
	private const DESKTOP     = 'sf-menu';
	private const MOBILE      = 'td-mobile-main-menu';
	private const ICON_CLASS  = '/^hs-ico-([a-z0-9-]{2,32})$/';
	private const HEADING     = 'hs-nav-heading';
	private const DESC_LENGTH = 90;
	private const LATEST      = 'hs-nav-latest';
	private const LATEST_CARD = 'hs-nav-latest-card';
	private const PICS        = 'hs-nav-pics';
	private const PIC         = 'hs-nav-pic';
	private const ART_CLASS   = '/^hs-nav-art-([a-z0-9-]{2,32})$/';

	/**
	 * File hashes of tile pictures already hashed in this request.
	 *
	 * @var array<string, string|false>
	 */
	private static array $hashes = array();

	/** Pictures in hs-manacost-nav-menu/tiles/: name => width, height (shown at about half size, sharp on 2x screens). */
	public const TILE_ARTS = array(
		'heroes'      => array( 480, 210 ),
		'timewarp'    => array( 480, 210 ),
		'games'       => array( 480, 210 ),
		'seasons'     => array( 480, 210 ),
		'strategies'  => array( 480, 210 ),
		'wild'        => array( 480, 210 ),
		'collections' => array( 480, 210 ),
		'fun-decks'   => array( 480, 210 ),
		'streamers'   => array( 480, 210 ),
		'meta'        => array( 480, 210 ),
		'archetypes'  => array( 480, 210 ),
		'library'     => array( 480, 210 ),
		'expansions'  => array( 480, 210 ),
		'newbies'     => array( 480, 210 ),
		'brawls'      => array( 480, 210 ),
		'authors'     => array( 480, 210 ),
		'guides'      => array( 480, 210 ),
	);

	/** Icons drawn by the menu stylesheets; an unknown name renders no icon rather than an empty square. */
	public const ICONS = array(
		'home',
		'news',
		'feed',
		'crown',
		'route',
		'book',
		'video',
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
		// After the theme's own pass (99999), which rebuilds the item list.
		add_filter( 'wp_nav_menu_objects', array( self::class, 'latest_cards' ), 100000, 2 );
		add_filter( 'nav_menu_item_id', array( self::class, 'card_id' ), 10, 2 );
		add_filter( 'wp_nav_menu_args', array( self::class, 'mobile_search' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_head', array( self::class, 'head_script' ), 1 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'theme_snap' ), 1001 );
		add_filter( 'style_loader_tag', array( self::class, 'skip_minify' ), 10, 2 );
		add_filter( 'perfmatters_minify_css_exclusions', array( self::class, 'perfmatters_exclusions' ) );
	}

	/** Header stylesheet; dropdown rules must survive unused-CSS removal, so it stays a separate file. */
	public static function assets(): void {
		$base = plugin_dir_url( __FILE__ ) . 'hs-manacost-nav-menu/';
		wp_enqueue_style( self::HANDLE, $base . 'shared.css', array(), self::asset_version( 'shared.css' ) );
		/** A replacement header can opt out of the original dropdowns while keeping the shared icons. */
		if ( apply_filters( 'hs_manacost_nav_legacy_styles', true ) ) {
			wp_enqueue_style( self::LEGACY, $base . 'legacy.css', array( self::HANDLE ), self::asset_version( 'legacy.css' ) );
		}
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
	 *
	 * @param string $file Bundled stylesheet name.
	 */
	private static function asset_version( string $file ): string {
		$hash = hash_file( 'crc32b', __DIR__ . '/hs-manacost-nav-menu/' . $file );
		return self::VERSION . ( false === $hash ? '' : '-' . $hash );
	}

	/**
	 * Keeps the versioned file out of combined CSS caches.
	 *
	 * @param string $html   Stylesheet tag.
	 * @param string $handle Stylesheet handle.
	 */
	public static function skip_minify( string $html, string $handle ): string {
		return in_array( $handle, array( self::HANDLE, self::LEGACY ), true ) ? str_replace( '<link ', '<link data-no-minify="1" ', $html ) : $html;
	}

	/**
	 * Perfmatters must not rewrite the dropdown styles: they match only on hover.
	 *
	 * @param array<int, string> $exclusions Existing exclusions.
	 * @return array<int, string>
	 */
	public static function perfmatters_exclusions( array $exclusions ): array {
		$exclusions[] = 'hs-manacost-nav-menu/legacy.css';
		$exclusions[] = 'hs-manacost-nav-menu/shared.css';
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
		if ( in_array( self::LATEST_CARD, $classes, true ) ) {
			return self::card( (int) ( $item->object_id ?? 0 ) );
		}
		$icon    = self::icon( $classes );
		$desktop = self::is_desktop( $args );
		if ( in_array( self::HEADING, $classes, true ) ) {
			return '<span class="hs-nav-heading-label">' . esc_html( wp_strip_all_tags( (string) ( $item->title ?? '' ) ) ) . '</span>';
		}
		$desc = $desktop && (int) $depth > 0 ? self::description( $item ) : '';
		$art  = $desktop && 1 === (int) $depth ? self::tile_art( $classes ) : '';
		return self::wrap( $output, $icon, $desc, $art );
	}

	/**
	 * Puts the tile picture and icon before the link text and the description after it, inside the link.
	 *
	 * @param string $output Item markup from the walker.
	 * @param string $icon   Icon name, or ''.
	 * @param string $desc   Plain description, or ''.
	 * @param string $art    Tile picture markup, or ''.
	 */
	private static function wrap( string $output, string $icon, string $desc, string $art ): string {
		if ( '' === $icon && '' === $desc && '' === $art ) {
			return $output;
		}
		$open = self::anchor_end( $output );
		if ( null === $open ) {
			return $output;
		}
		$icon_html = '' === $icon ? '' : '<span class="hs-nav-ico hs-nav-ico--' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		$output    = substr( $output, 0, $open ) . $art . $icon_html . '<span class="hs-nav-text">' . substr( $output, $open );
		$close     = strrpos( $output, '</a>' );
		if ( false === $close ) {
			return $output;
		}
		$desc_html = '' === $desc ? '' : '<span class="hs-nav-desc">' . esc_html( $desc ) . '</span>';
		return substr( $output, 0, $close ) . $desc_html . '</span>' . substr( $output, $close );
	}

	/**
	 * Desktop dropdowns of items marked `hs-nav-latest` get one more entry: the newest article from the categories
	 * the item and its links point to (with their subcategories). Publishing purges the page cache, so it stays fresh.
	 *
	 * @param mixed $items Menu items, sorted.
	 * @param mixed $args  wp_nav_menu() arguments.
	 * @return mixed
	 */
	public static function latest_cards( $items, $args ) {
		if ( ! is_array( $items ) || ! is_object( $args ) || self::LOCATION !== ( $args->theme_location ?? '' ) || ! self::is_desktop( $args ) ) {
			return $items;
		}
		$cards = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$classes = (array) ( $item->classes ?? array() );
			// A picture panel (hs-nav-pics) has no room for the card, even if the old class was left on the item.
			if ( ! empty( $item->menu_item_parent ) || ! in_array( self::LATEST, $classes, true ) || in_array( self::PICS, $classes, true ) ) {
				continue;
			}
			$post = self::latest_post( self::section_categories( $item, $items ) );
			if ( $post ) {
				$cards[] = self::card_item( (int) ( $item->ID ?? 0 ), $post );
			}
		}
		return array_merge( $items, $cards );
	}

	/**
	 * Categories the item and its direct links point to; none when the item has no links, as then there is no
	 * dropdown (no arrow, no tap-to-open on touch screens) to put the card in.
	 *
	 * @param object             $item  Top-level menu item.
	 * @param array<int, object> $items All menu items.
	 * @return array<int, int>
	 */
	private static function section_categories( object $item, array $items ): array {
		$categories = array();
		$links      = 0;
		foreach ( $items as $link ) {
			$child  = (int) ( $link->menu_item_parent ?? 0 ) === (int) ( $item->ID ?? 0 );
			$links += $child ? 1 : 0;
			if ( ( $child || $link === $item ) && 'taxonomy' === ( $link->type ?? '' ) && 'category' === ( $link->object ?? '' ) ) {
				$categories[] = (int) ( $link->object_id ?? 0 );
			}
		}
		return $links ? array_values( array_unique( array_filter( $categories ) ) ) : array();
	}

	/**
	 * Cards are not real menu items: no `menu-item-0` id, which would repeat.
	 *
	 * @param mixed $id   Element id.
	 * @param mixed $item Menu item.
	 * @return mixed
	 */
	public static function card_id( $id, $item ) {
		return is_object( $item ) && in_array( self::LATEST_CARD, (array) ( $item->classes ?? array() ), true ) ? '' : $id;
	}

	/**
	 * Newest public article in the categories (WordPress caches the query in the object cache).
	 *
	 * @param array<int, int> $categories Category ids.
	 */
	private static function latest_post( array $categories ): ?WP_Post {
		if ( ! $categories ) {
			return null;
		}
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one row by date, cached by core.
				'tax_query'      => array(
					array(
						'taxonomy'         => 'category',
						'field'            => 'term_id',
						'terms'            => $categories,
						'include_children' => true,
					),
				),
			)
		);
		return $posts[0] ?? null;
	}

	/**
	 * Menu entry the walker places last in the parent's dropdown; decorate() renders it as the card.
	 *
	 * @param int     $owner Parent menu item id.
	 * @param WP_Post $post   Article.
	 */
	private static function card_item( int $owner, WP_Post $post ): WP_Post {
		// The fields the menu walkers read (as wp_setup_nav_menu_item() sets them), passed in so no property is dynamic.
		return new WP_Post(
			(object) array(
				'ID'                    => 0,
				'post_type'             => 'nav_menu_item',
				'post_status'           => 'publish',
				'post_title'            => $post->post_title,
				'db_id'                 => 0,
				'menu_item_parent'      => (string) $owner,
				'object_id'             => (string) $post->ID,
				'object'                => 'post',
				'type'                  => 'post_type',
				'type_label'            => '',
				'url'                   => (string) get_permalink( $post ),
				'title'                 => (string) $post->post_title,
				'target'                => '',
				'attr_title'            => '',
				'description'           => '',
				'classes'               => array( self::LATEST_CARD ),
				'xfn'                   => '',
				'current'               => false,
				'current_item_ancestor' => false,
				'current_item_parent'   => false,
				'is_mega_menu'          => false,
			)
		);
	}

	/**
	 * Card markup: label, picture (loaded when the dropdown first shows), title and date.
	 *
	 * @param int $post_id Article id.
	 */
	private static function card( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$time = (int) get_post_timestamp( $post );
		$date = wp_date( wp_date( 'Y' ) === wp_date( 'Y', $time ) ? 'j F' : 'j F Y', $time );
		return '<a class="hs-nav-latest-link" href="' . esc_url( (string) get_permalink( $post ) ) . '">'
			. '<span class="hs-nav-heading-label">Свежая статья</span>'
			. '<span class="hs-nav-latest-media">' . self::picture( (int) get_post_thumbnail_id( $post ) ) . '</span>'
			. '<span class="hs-nav-latest-title">' . esc_html( wp_strip_all_tags( get_the_title( $post ) ) ) . '</span>'
			. '<time class="hs-nav-latest-date" datetime="' . esc_attr( (string) wp_date( 'c', $time ) ) . '">' . esc_html( (string) $date ) . '</time>'
			. '</a>';
	}

	/**
	 * Card picture: the 300px thumbnail, the 533px crop for sharp screens. Lazy, so only a visitor who opens the
	 * dropdown downloads it.
	 *
	 * @param int $image Attachment id.
	 */
	private static function picture( int $image ): string {
		$small = $image ? wp_get_attachment_image_src( $image, 'medium' ) : false;
		// A missing size falls back to the original, which can be several megabytes.
		if ( ! $small || ( empty( $small[3] ) && $small[1] > 600 ) ) {
			return '';
		}
		$large  = wp_get_attachment_image_src( $image, 'td_533x261' );
		$srcset = $large && ! empty( $large[3] ) ? ' srcset="' . esc_url( $small[0] ) . ' ' . (int) $small[1] . 'w, ' . esc_url( $large[0] ) . ' ' . (int) $large[1] . 'w" sizes="232px"' : '';
		return '<img src="' . esc_url( $small[0] ) . '"' . $srcset . ' width="' . (int) $small[1] . '" height="' . (int) $small[2] . '" alt="" loading="lazy" decoding="async">';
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
	 * `?ver=<crc32 of the file>` for a tile picture, hashed once per request; '' if the file is missing.
	 *
	 * @param string $name Known picture name.
	 */
	private static function picture_version( string $name ): string {
		if ( ! isset( self::$hashes[ $name ] ) ) {
			$file                  = __DIR__ . '/hs-manacost-nav-menu/tiles/' . $name . '.webp';
			self::$hashes[ $name ] = is_readable( $file ) ? hash_file( 'crc32b', $file ) : false;
		}
		return false === self::$hashes[ $name ] ? '' : '?ver=' . self::$hashes[ $name ];
	}

	/**
	 * Picture of a tile link: a known tiles/<name>.webp named by its `hs-nav-art-<name>` class, decorative, loaded only
	 * when the dropdown first shows. Empty without the `hs-nav-pic` class or with an unknown name. Pictures are served
	 * immutable for a year, so the address carries a hash of the file: a replaced picture gets a new address.
	 *
	 * @param array<int|string, mixed> $classes Item classes.
	 */
	public static function tile_art( array $classes ): string {
		if ( ! in_array( self::PIC, $classes, true ) ) {
			return '';
		}
		foreach ( $classes as $class ) {
			if ( is_string( $class ) && 1 === preg_match( self::ART_CLASS, $class, $match ) && isset( self::TILE_ARTS[ $match[1] ] ) ) {
				list( $width, $height ) = self::TILE_ARTS[ $match[1] ];
				$src                    = plugin_dir_url( __FILE__ ) . 'hs-manacost-nav-menu/tiles/' . $match[1] . '.webp' . self::picture_version( $match[1] );
				return '<span class="hs-nav-pic-art" aria-hidden="true"><img src="' . esc_url( $src ) . '" width="' . $width . '" height="' . $height . '" alt="" loading="lazy" decoding="async"></span>';
			}
		}
		return '';
	}

	/**
	 * Whether the menu is the desktop bar: its classes include `sf-menu` (Newspaper passes exactly that; its small
	 * fallback theme adds `tagdiv-small-theme-menu`).
	 *
	 * @param object $args wp_nav_menu() arguments.
	 */
	private static function is_desktop( object $args ): bool {
		$classes = preg_split( '/\s+/', trim( (string) ( $args->menu_class ?? '' ) ) );
		return is_array( $classes ) && in_array( self::DESKTOP, $classes, true );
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
