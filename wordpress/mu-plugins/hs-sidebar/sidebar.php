<?php
/**
 * What the right column shows on each page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';

/**
 * Prints its sections in place of the known widgets of the `td-default` area; any other widget stays as it is.
 *
 * The widgets themselves are left in the database, so removing this module brings the old column back.
 */
final class HS_Sidebar {

	/** «Последние статьи» of Newspaper. */
	private const LATEST_WIDGET = 'td_block_8_widget-9';

	/** «VIP» of Newspaper. */
	private const VIP_WIDGET = 'td_block_8_widget-8';

	/** The additional menu and the popular categories repeat the site header. */
	private const REPEATED_WIDGETS = array( 'nav_menu-2', 'td_block_popular_categories_widget-5' );

	private const LATEST = 5;
	private const VIP    = 3;

	/** The current article and every article above the VIP block may be among the newest VIP ones. */
	private const VIP_POOL = self::VIP + self::LATEST + 1;

	/** Modes without a block of numbers of their own. */
	private const NO_NUMBERS = array( 'wild', 'arena' );

	/**
	 * Articles already in the column.
	 *
	 * @var list<int>
	 */
	private static array $shown = array();

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'sidebars_widgets', array( self::class, 'drop_repeated' ) );
		add_filter( 'widget_display_callback', array( self::class, 'widget' ), 30, 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
	}

	/** The column stands on most public pages, so its style is in the head: the sections never appear unstyled. */
	public static function enqueue(): void {
		if ( ! is_front_page() ) {
			wp_enqueue_style( 'hs-sidebar', plugin_dir_url( __FILE__ ) . 'sidebar.css', array(), hs_static_asset_version( __DIR__ . '/sidebar.css', '1.0.0' ) );
		}
	}

	/** Whether this page has the new column: not the present home page, not a request without a page. */
	private static function active(): bool {
		return ! is_admin() && did_action( 'wp' ) && ! is_front_page();
	}

	/**
	 * Take the repeated menus out of the list: tagDiv prints core widgets itself, before `widget_display_callback` can skip them.
	 *
	 * @param mixed $sidebars Widgets by sidebar.
	 * @return mixed
	 */
	public static function drop_repeated( $sidebars ) {
		if ( is_array( $sidebars ) && is_array( $sidebars['td-default'] ?? null ) && self::active() ) {
			$sidebars['td-default'] = array_values( array_diff( $sidebars['td-default'], self::REPEATED_WIDGETS ) );
		}
		return $sidebars;
	}

	/**
	 * Print a section and skip the widget it replaces.
	 *
	 * @param array<string, mixed>|false $instance Widget settings, or false when another filter has skipped it.
	 * @param WP_Widget                  $widget   Widget about to be shown.
	 * @return array<string, mixed>|false
	 */
	public static function widget( $instance, WP_Widget $widget ) {
		if ( ! is_array( $instance ) || ! self::active() ) {
			return $instance;
		}
		$html = '';
		if ( self::LATEST_WIDGET === $widget->id ) {
			$html = self::latest();
		} elseif ( self::VIP_WIDGET === $widget->id ) {
			// Decks carry no subscription advertising.
			$html = self::vip( array(), ! is_singular( 'hs_deck' ) );
		}
		if ( '' === $html ) {
			return $instance;
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by HS_Sidebar_Render.
		return false;
	}

	/**
	 * VIP block with the newest articles that are not on the page yet.
	 *
	 * @param int[] $skip Articles the page already shows.
	 * @param bool  $join Whether to offer the subscription.
	 */
	public static function vip( array $skip = array(), bool $join = true ): string {
		$skip = array_merge( $skip, self::$shown, array( self::current() ) );
		return HS_Sidebar_Render::vip( self::pick( self::VIP, self::VIP_POOL, array( 'vip' ), $skip ), $join );
	}

	/** Newest articles and the numbers of the game mode the page is about. */
	private static function latest(): string {
		$items = self::pick( self::LATEST, self::LATEST + 1, array(), array( self::current() ) );
		if ( ! $items ) {
			return '';
		}
		self::$shown = array_column( $items, 'id' );
		return HS_Sidebar_Render::latest( $items ) . self::numbers();
	}

	/**
	 * Articles without the ones on the page. The query is the same everywhere, so all pages share its cached result.
	 *
	 * @param int      $count How many to show.
	 * @param int      $pool  How many to read.
	 * @param string[] $in    Any of these categories.
	 * @param int[]    $skip  Articles on the page.
	 * @return list<array<string, mixed>>
	 */
	private static function pick( int $count, int $pool, array $in, array $skip ): array {
		$items = array_filter( HS_New_Home_Posts::newest( $pool, $in ), static fn( array $item ): bool => ! in_array( $item['id'], $skip, true ) );
		return array_slice( array_values( $items ), 0, $count );
	}

	/** Article or deck the page is about, 0 on a list. */
	private static function current(): int {
		return is_singular() ? (int) get_queried_object_id() : 0;
	}

	/** Battlegrounds heroes beside Battlegrounds articles, the deck of the day beside the rest, nothing beside another deck. */
	private static function numbers(): string {
		if ( is_singular( 'hs_deck' ) ) {
			return '';
		}
		// News of a mode keep the numbers of that mode.
		$mode = HS_New_Home_Labels::mode( array_values( array_diff( self::categories(), HS_New_Home_Labels::NEWS ) ) );
		if ( in_array( $mode, self::NO_NUMBERS, true ) ) {
			return '';
		}
		if ( 'bg' === $mode ) {
			return HS_Sidebar_Render::heroes( HS_New_Home_Today::heroes() );
		}
		$deck = HS_New_Home_Today::deck();
		return null === $deck ? '' : HS_Sidebar_Render::deck( $deck );
	}

	/**
	 * Categories that tell the game mode of the page: of the article, or the opened one with its parents.
	 *
	 * @return list<string>
	 */
	private static function categories(): array {
		$object = get_queried_object();
		if ( $object instanceof WP_Post ) {
			return array_values( wp_list_pluck( get_the_category( $object->ID ), 'slug' ) );
		}
		if ( ! $object instanceof WP_Term || 'category' !== $object->taxonomy ) {
			return array();
		}
		$slugs = array( $object->slug );
		foreach ( get_ancestors( $object->term_id, 'category', 'taxonomy' ) as $parent ) {
			$term = get_term( $parent, 'category' );
			if ( $term instanceof WP_Term ) {
				$slugs[] = $term->slug;
			}
		}
		return $slugs;
	}
}
