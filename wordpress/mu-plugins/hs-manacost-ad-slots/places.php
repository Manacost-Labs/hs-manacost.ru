<?php
/**
 * Advertising slots: the hooks that put each automatic slot on its page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every callback prints nothing while its slot has no live creative.
 */
final class HS_Ad_Slots_Places {

	/** Slots our own plugins request with apply_filters( 'hs_ad_slot_html', '', $slot ). */
	private const HOSTED = array( 'category_head', 'category_tab', 'category_row', 'class_sponsor', 'lenta_tile', 'lenta_row', 'arena_sponsor', 'arena_card' );

	/** Hosted slots shown only on category archives. */
	private const CATEGORY_ONLY = array( 'category_head', 'category_tab', 'category_row' );

	/**
	 * Theme blocks without a server hook: the footer prints the creative in a
	 * template and the script moves it next to the first matching element.
	 */
	private const MOVED = array(
		'home_tile' => array(
			'target' => '.td_flex_block_1.td_with_ajax_pagination .td_block_inner',
			'at'     => '2',
		),
		'read_also' => array(
			'target' => '.td_block_related_posts',
			'at'     => 'end',
		),
	);

	/** Automatic article blocks an editor may also put by hand with [hs_ad slot="…"]. */
	public const MOVABLE = array( 'patch_summary', 'article_lead', 'article_end' );

	/** Post meta with the automatic places switched off for one article. */
	public const OFF_META = '_hs_ad_off';

	/** Categories of news posts; a patch also has «обновление» or «патч» in the title. */
	private const NEWS_CATEGORIES = array( 'novosti', 'bluepost', 'new-dopolnenie' );

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'article' ), 20 );
		add_filter( 'manacost_partner_header_extra_items', array( self::class, 'header_item' ) );
		add_filter( 'manacost_partner_rotation_seconds', array( HS_Ad_Slots_Model::class, 'rotation' ) );
		add_filter( 'manacost_partner_item', array( self::class, 'opening' ), 20, 2 );
		add_filter( 'hs_decks_feed_ad_card_html', array( self::class, 'feed_card' ), 10, 2 );
		add_filter( 'hs_decks_feed_ad_cache_salt', array( self::class, 'feed_salt' ) );
		add_filter( 'hs_ad_slot_html', array( self::class, 'hosted' ), 10, 2 );
		add_filter( 'wp_nav_menu', array( self::class, 'mobile_menu' ), 10, 2 );
		add_filter( 'hs_manacost_site_header_panel_end', array( self::class, 'header_panel' ) );
		add_filter( 'do_shortcode_tag', array( self::class, 'feed_sponsor' ), 10, 3 );
		add_action( 'get_sidebar', array( self::class, 'category_sidebar' ) );
		add_action( 'wp_footer', array( self::class, 'footer' ), 5 );
		foreach ( array( 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets' ) as $hook ) {
			add_filter( $hook, array( self::class, 'preserve_assets' ) );
		}
	}

	/**
	 * Keeps the counter, the block mover and the styles of blocks loaded later out of optimizers.
	 *
	 * @param mixed $exclusions Existing optimizer rules.
	 * @return mixed
	 */
	public static function preserve_assets( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-manacost-ad-slots/public.js';
		$exclusions[] = '/wp-content/mu-plugins/hs-manacost-ad-slots/public.css';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Patch sponsor at the top, a banner after the first paragraph and a card after the text.
	 *
	 * @param mixed $content Post content.
	 * @return mixed
	 */
	public static function article( $content ) {
		if ( ! is_string( $content ) || ! self::is_article_request() || doing_filter( 'get_the_excerpt' ) ) {
			return $content;
		}
		// Markers instead of a per-request flag: a later filter may re-render the content.
		// A block the editor put by hand has its marker too, so it is not added twice.
		$off = self::off();
		if ( false === strpos( $content, 'hs-ad--patch_summary' ) && ! in_array( 'patch_summary', $off, true ) && self::is_patch() ) {
			$content = self::after_opening( $content, HS_Ad_Slots_Render::slot( 'patch_summary' ) );
		}
		if ( false === strpos( $content, 'hs-ad--article_lead' ) && ! in_array( 'article_lead', $off, true ) ) {
			$at = self::first_paragraph_end( $content );
			if ( null !== $at ) {
				$content = substr_replace( $content, HS_Ad_Slots_Render::slot( 'article_lead' ), $at, 0 );
			}
		}
		if ( false === strpos( $content, 'hs-ad--article_end' ) && ! in_array( 'article_end', $off, true ) ) {
			$content .= HS_Ad_Slots_Render::slot( 'article_end' );
		}
		return $content;
	}

	/**
	 * Offset right after the first top-level paragraph, or null.
	 *
	 * @param string $html Post content.
	 */
	public static function first_paragraph_end( string $html ): ?int {
		if ( false === preg_match_all( '#<(/?)(p|blockquote|table|div|details|figure|aside|ul|ol|section)\b[^>]*>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$depth = 0;
		foreach ( $tags as $tag ) {
			$closing = '/' === $tag[1][0];
			$name    = strtolower( $tag[2][0] );
			if ( 'p' === $name ) {
				if ( $closing && 0 === $depth ) {
					return $tag[0][1] + strlen( $tag[0][0] );
				}
				continue;
			}
			$depth = max( 0, $depth + ( $closing ? -1 : 1 ) );
		}
		return null;
	}

	/**
	 * Extra slide for the partner carousel under the site header.
	 *
	 * @param mixed $html Markup from earlier filters.
	 */
	public static function header_item( $html ): string {
		$html     = is_string( $html ) ? $html : '';
		$creative = HS_Ad_Slots_Render::creative( 'header' );
		if ( null === $creative ) {
			return $html;
		}
		$image = HS_Ad_Slots_Render::image(
			$creative,
			array(
				'loading'      => 'eager',
				'data-no-lazy' => '1',
			)
		);
		return $html
			. '<a class="site-partnership__item hs-ad-header"' . HS_Ad_Slots_Render::tracking( $creative ) . ' href="' . esc_url( HS_Ad_Slots_Render::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener" aria-label="' . esc_attr( 'Реклама' ) . '">'
			. '<span class="site-partnership__fallback">Реклама</span>'
			. $image
			. '<span class="hs-ad-header__label">' . esc_html( HS_Ad_Slots_Render::label( $creative ) ) . '</span>'
			. '</a>';
	}

	/**
	 * Card in the deck feed that replaces the built-in promo while live.
	 *
	 * @param mixed $html Markup from earlier filters.
	 * @param mixed $slot Position of the ad in the feed.
	 */
	public static function feed_card( $html, $slot = 0 ): string {
		unset( $slot );
		$card = HS_Ad_Slots_Render::slot( 'feed_card' );
		if ( '' === $card ) {
			return is_string( $html ) ? $html : '';
		}
		return '<article class="deck-card hs-decks-ad-card hs-ad-deck-card">' . $card . '</article>';
	}

	/**
	 * Cache key part for the deck feed: changes when the feed creative changes.
	 *
	 * @param mixed $salt Earlier value.
	 */
	public static function feed_salt( $salt ): string {
		$salt     = is_string( $salt ) ? $salt : '';
		$creative = HS_Ad_Slots_Model::live( 'feed_card' );
		return null === $creative ? $salt : $salt . 'hs-ad:' . $creative['id'] . '-' . $creative['updated'];
	}

	/**
	 * Slots requested by the category archive, the site feed and the Arena feed.
	 *
	 * @param mixed $html Markup from earlier filters.
	 * @param mixed $slot Slot key.
	 */
	public static function hosted( $html, $slot = '' ): string {
		$html = is_string( $html ) ? $html : '';
		if ( ! is_string( $slot ) || ! in_array( $slot, self::HOSTED, true ) ) {
			return $html;
		}
		if ( in_array( $slot, self::CATEGORY_ONLY, true ) && ! is_category() ) {
			return $html;
		}
		return $html . HS_Ad_Slots_Render::once( $slot );
	}

	/**
	 * Card under the items of the Newspaper mobile menu.
	 *
	 * @param mixed $menu Menu markup.
	 * @param mixed $args wp_nav_menu() arguments.
	 */
	public static function mobile_menu( $menu, $args = null ): string {
		$menu = is_string( $menu ) ? $menu : '';
		if ( ! is_object( $args ) || ! isset( $args->menu_class ) || 'td-mobile-main-menu' !== $args->menu_class ) {
			return $menu;
		}
		$card = HS_Ad_Slots_Render::once( 'mobile_menu' );
		return '' === $card ? $menu : $menu . '<div class="hs-ad-menu">' . $card . '</div>';
	}

	/**
	 * The same card at the end of the new site header's phone panel, which replaces the Newspaper mobile menu.
	 *
	 * @param mixed $html Markup added so far.
	 */
	public static function header_panel( $html ): string {
		$html = is_string( $html ) ? $html : '';
		$card = HS_Ad_Slots_Render::once( 'mobile_menu' );
		return '' === $card ? $html : $html . '<div class="hs-ad-menu">' . $card . '</div>';
	}

	/**
	 * Sponsor line above the filters of the deck feed ([hs_decks] without a class).
	 *
	 * @param mixed $output Shortcode output.
	 * @param mixed $tag    Shortcode name.
	 * @param mixed $attr   Shortcode attributes.
	 * @return mixed
	 */
	public static function feed_sponsor( $output, $tag = '', $attr = array() ) {
		if ( 'hs_decks' !== $tag || ! is_string( $output ) || ( is_array( $attr ) && ! empty( $attr['class'] ) ) || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $output;
		}
		return HS_Ad_Slots_Render::once( 'feed_sponsor' ) . $output;
	}

	/** Card at the top of the category sidebar on desktop. */
	public static function category_sidebar(): void {
		if ( ! is_category() || is_admin() ) {
			return;
		}
		echo HS_Ad_Slots_Render::once( 'category_sidebar' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}

	/** Phone bar, the copy message and the blocks the script moves into theme markup. */
	public static function footer(): void {
		if ( is_admin() || is_feed() ) {
			return;
		}
		echo HS_Ad_Slots_Render::once( 'mobile_sticky' ) . HS_Ad_Slots_Render::once( 'copy_toast' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		if ( HS_Ad_Slots_Preview::active() ) {
			return;
		}
		$pages = array(
			'home_tile' => is_front_page(),
			'read_also' => is_singular( 'post' ) && ! in_array( 'read_also', self::off(), true ),
		);
		foreach ( self::MOVED as $slot => $move ) {
			$html = $pages[ $slot ] ? HS_Ad_Slots_Render::once( $slot ) : '';
			if ( '' !== $html ) {
				echo '<template class="hs-ad-move" data-target="' . esc_attr( $move['target'] ) . '" data-at="' . esc_attr( $move['at'] ) . '">' . $html . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			}
		}
	}

	/**
	 * Automatic places switched off in the «Реклама в статье» panel of the current article.
	 *
	 * @return list<string>
	 */
	public static function off(): array {
		$id  = is_singular( 'post' ) ? get_queried_object_id() : 0;
		$off = $id > 0 ? get_post_meta( $id, self::OFF_META, true ) : array();
		return is_array( $off ) ? array_values( array_filter( $off, 'is_string' ) ) : array();
	}

	/**
	 * Hides the partner banner over the text when it is switched off for this article.
	 *
	 * @param mixed $item Partner item or null.
	 * @param mixed $key  primary, secondary or opening.
	 * @return mixed
	 */
	public static function opening( $item, $key = '' ) {
		return 'opening' === $key && in_array( 'article_top', self::off(), true ) ? null : $item;
	}

	/**
	 * Whether the article is about a patch or a game update.
	 */
	private static function is_patch(): bool {
		// the_content has already expanded shortcodes, so look at the stored post text.
		$post = get_post();
		if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'hs_card_changes' ) ) {
			return true;
		}
		$slugs = wp_list_pluck( get_the_category(), 'slug' );
		return array() !== array_intersect( self::NEWS_CATEGORIES, $slugs )
			&& 1 === preg_match( '/^обновление|патч/iu', (string) get_the_title() );
	}

	/**
	 * Inserts markup after the partner banner that opens the article, or at the top.
	 *
	 * @param string $content Post content.
	 * @param string $html    Markup to insert.
	 */
	private static function after_opening( string $content, string $html ): string {
		if ( '' === $html ) {
			return $content;
		}
		if ( str_starts_with( $content, '<aside class="site-opening-note"' ) ) {
			$end = strpos( $content, '</aside>' );
			if ( false !== $end ) {
				return substr_replace( $content, $html, $end + 8, 0 );
			}
		}
		return $html . $content;
	}

	/** Main-query single article on a public page. */
	private static function is_article_request(): bool {
		if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return is_singular( 'post' ) && in_the_loop() && is_main_query();
	}
}
