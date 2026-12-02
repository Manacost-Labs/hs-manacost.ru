<?php
/**
 * Advertising slots: public markup and the hooks that place each wired slot.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders nothing unless the owner has a live creative in the slot, so an
 * empty configuration leaves every page exactly as it was.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 */
final class HS_Ad_Slots_Render {

	public const VERSION = '1.0.0';

	/**
	 * Slots already printed once on this request.
	 *
	 * @var array<string, bool>
	 */
	private static array $printed = array();

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( 'hs_ad', array( self::class, 'shortcode' ) );
		add_filter( 'the_content', array( self::class, 'article' ), 20 );
		add_filter( 'manacost_partner_header_extra_items', array( self::class, 'header_item' ) );
		add_filter( 'hs_decks_feed_ad_card_html', array( self::class, 'feed_card' ), 10, 2 );
		add_filter( 'hs_decks_feed_ad_cache_salt', array( self::class, 'feed_salt' ) );
		add_action( 'get_sidebar', array( self::class, 'category_sidebar' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'styles' ) );
		add_action( 'wp_footer', array( self::class, 'footer' ), 5 );
	}

	/**
	 * Markup of one live slot or ''.
	 *
	 * @param string $slot Slot key.
	 */
	public static function slot( string $slot ): string {
		$def      = HS_Ad_Slots_Catalog::get( $slot );
		$creative = HS_Ad_Slots_Model::live( $slot );
		if ( null === $def || null === $creative ) {
			return '';
		}
		switch ( $def['kind'] ) {
			case 'card':
				return self::card( $creative );
			case 'line':
				return self::line( $creative );
			case 'promo':
				return self::promo( $creative );
			case 'sticky':
				return self::sticky( $creative );
			default:
				return self::banner( $creative );
		}
	}

	/**
	 * [hs_ad slot="collection_card"] for slots that editors place by hand.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'slot' => '' ), is_array( $atts ) ? $atts : array(), 'hs_ad' );
		$slot = sanitize_key( (string) $atts['slot'] );
		$def  = HS_Ad_Slots_Catalog::get( $slot );
		if ( null === $def || 'shortcode' !== $def['placement'] || is_feed() ) {
			return '';
		}
		return self::slot( $slot );
	}

	/**
	 * Banner after the first paragraph and a card after the article text.
	 *
	 * @param mixed $content Post content.
	 * @return mixed
	 */
	public static function article( $content ) {
		if ( ! is_string( $content ) || ! self::is_article_request() || doing_filter( 'get_the_excerpt' ) ) {
			return $content;
		}
		// Markers instead of a per-request flag: a later filter may re-render the content.
		if ( false === strpos( $content, 'hs-ad--article_lead' ) ) {
			$at = self::first_paragraph_end( $content );
			if ( null !== $at ) {
				$content = substr_replace( $content, self::slot( 'article_lead' ), $at, 0 );
			}
		}
		if ( false === strpos( $content, 'hs-ad--article_end' ) ) {
			$content .= self::slot( 'article_end' );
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
		$creative = HS_Ad_Slots_Model::live( 'header' );
		if ( null === $creative ) {
			return is_string( $html ) ? $html : '';
		}
		$image = self::image(
			$creative,
			array(
				'loading'      => 'eager',
				'data-no-lazy' => '1',
			)
		);
		return ( is_string( $html ) ? $html : '' )
			. '<a class="site-partnership__item hs-ad-header" data-hs-ad="' . esc_attr( (string) $creative['id'] ) . '" href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener" aria-label="' . esc_attr( 'Реклама: ' . $creative['advertiser'] ) . '">'
			. '<span class="site-partnership__fallback">' . esc_html( $creative['advertiser'] ) . '</span>'
			. $image
			. '<span class="hs-ad-header__label">' . esc_html( self::label( $creative ) ) . '</span>'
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
		$card = self::slot( 'feed_card' );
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

	/** Card at the top of the category sidebar on desktop. */
	public static function category_sidebar(): void {
		if ( ! is_category() || is_admin() ) {
			return;
		}
		echo self::once( 'category_sidebar' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}

	/**
	 * Stylesheet and view counter when at least one slot is live; cached deck
	 * feeds and blocks loaded later by AJAX are counted by the same script.
	 */
	public static function styles(): void {
		if ( ! self::any_live() ) {
			return;
		}
		wp_enqueue_style( 'hs-ad-slots', plugins_url( 'public.css', __FILE__ ), array(), self::VERSION );
		wp_enqueue_script( 'hs-ad-slots', plugins_url( 'public.js', __FILE__ ), array(), self::VERSION, true );
		wp_localize_script(
			'hs-ad-slots',
			'hsAdSlots',
			array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => HS_Ad_Slots_Stats::ACTION,
			)
		);
	}

	/** Bottom bar for phones, printed once at the end of the page. */
	public static function footer(): void {
		if ( is_admin() || is_feed() ) {
			return;
		}
		echo self::once( 'mobile_sticky' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}

	/**
	 * Click URL that counts the click and redirects to the advertiser.
	 *
	 * @param array{id: int} $creative Creative.
	 */
	public static function click_url( array $creative ): string {
		return home_url( '/' . HS_Ad_Slots_Route::CLICK_BASE . '/' . $creative['id'] . '/' );
	}

	/**
	 * Visible advertising label required by Russian law.
	 *
	 * @param array{advertiser: string, erid: string} $creative Creative.
	 */
	public static function label( array $creative ): string {
		$parts = array( 'Реклама', $creative['advertiser'] );
		if ( '' !== $creative['erid'] ) {
			$parts[] = 'erid: ' . $creative['erid'];
		}
		return implode( ' · ', array_filter( $parts, static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * Image creative.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function banner( array $creative ): string {
		return self::open( $creative, 'banner' )
			. '<a class="hs-ad__media" href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener">' . self::image( $creative ) . '</a>'
			. self::label_html( $creative ) . '</aside>';
	}

	/**
	 * Card with image, title, text and a button.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function card( array $creative ): string {
		$url = esc_url( self::click_url( $creative ) );
		return self::open( $creative, 'card' )
			. '<div class="hs-ad__head"><span class="hs-ad__brand">' . esc_html( $creative['advertiser'] ) . '</span><span class="hs-ad__chip">Реклама</span></div>'
			. '<a class="hs-ad__media" href="' . $url . '" target="_blank" rel="nofollow sponsored noopener" tabindex="-1">' . self::image( $creative ) . '</a>'
			. self::optional( 'p', 'hs-ad__title', $creative['title'] )
			. self::optional( 'p', 'hs-ad__text', $creative['text'] )
			. '<a class="hs-ad__cta" href="' . $url . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( self::cta( $creative ) ) . '</a>'
			. self::label_html( $creative ) . '</aside>';
	}

	/**
	 * «При поддержке» line with an optional logo.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function line( array $creative ): string {
		return self::open( $creative, 'line' )
			. self::logo( $creative )
			. '<span class="hs-ad__body"><a class="hs-ad__line-link" href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( $creative['text'] ) . '</a>'
			. self::label_html( $creative ) . '</span></aside>';
	}

	/**
	 * Promo code box.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function promo( array $creative ): string {
		return self::open( $creative, 'promo' )
			. '<div class="hs-ad__row">' . self::logo( $creative ) . '<span class="hs-ad__body"><span class="hs-ad__title">' . esc_html( $creative['title'] ) . '</span>' . self::optional( 'span', 'hs-ad__text', $creative['text'] ) . '</span></div>'
			. '<div class="hs-ad__row"><code class="hs-ad__code">' . esc_html( $creative['code'] ) . '</code>'
			. '<a class="hs-ad__cta" href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( self::cta( $creative, 'Перейти' ) ) . '</a></div>'
			. self::label_html( $creative ) . '</aside>';
	}

	/**
	 * Bottom bar for phones; hidden until the script checks the dismissal.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function sticky( array $creative ): string {
		return '<aside class="hs-ad hs-ad--sticky" data-hs-ad="' . esc_attr( (string) $creative['id'] ) . '" aria-label="' . esc_attr( 'Реклама: ' . $creative['advertiser'] ) . '" hidden>'
			. self::logo( $creative )
			. '<span class="hs-ad__body"><span class="hs-ad__title">' . esc_html( $creative['title'] ) . '</span>' . self::label_html( $creative ) . '</span>'
			. '<a class="hs-ad__cta" href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( self::cta( $creative ) ) . '</a>'
			. '<button class="hs-ad__close" type="button" aria-label="Закрыть рекламу">×</button></aside>';
	}

	/**
	 * Opening wrapper shared by inline layouts.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 * @param string               $kind     Layout.
	 */
	private static function open( array $creative, string $kind ): string {
		return '<aside class="hs-ad hs-ad--' . esc_attr( $kind ) . ' hs-ad--' . esc_attr( $creative['slot'] ) . '" data-hs-ad="' . esc_attr( (string) $creative['id'] ) . '" aria-label="' . esc_attr( 'Реклама: ' . $creative['advertiser'] ) . '">';
	}

	/**
	 * Responsive attachment image.
	 *
	 * @param array<string, mixed>  $creative Creative.
	 * @phpstan-param Creative $creative
	 * @param array<string, string> $extra    Extra attributes.
	 */
	private static function image( array $creative, array $extra = array() ): string {
		if ( $creative['image_id'] < 1 ) {
			return '';
		}
		$attrs = array_merge(
			array(
				'class'    => 'hs-ad__img',
				'alt'      => '' !== $creative['alt'] ? $creative['alt'] : $creative['advertiser'],
				'loading'  => 'lazy',
				'decoding' => 'async',
			),
			$extra
		);
		return (string) wp_get_attachment_image( $creative['image_id'], 'full', false, $attrs );
	}

	/**
	 * Small logo for line, promo and sticky layouts.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function logo( array $creative ): string {
		$image = self::image(
			$creative,
			array(
				'class' => 'hs-ad__logo',
				'alt'   => '',
			)
		);
		return '' === $image ? '' : '<span class="hs-ad__logo-wrap">' . $image . '</span>';
	}

	/**
	 * Label paragraph.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function label_html( array $creative ): string {
		return '<span class="hs-ad__label">' . esc_html( self::label( $creative ) ) . '</span>';
	}

	/**
	 * Element only when the text is not empty.
	 *
	 * @param string $tag   Tag name.
	 * @param string $css_class CSS class.
	 * @param string $text  Plain text.
	 */
	private static function optional( string $tag, string $css_class, string $text ): string {
		return '' === $text ? '' : '<' . $tag . ' class="' . esc_attr( $css_class ) . '">' . esc_html( $text ) . '</' . $tag . '>';
	}

	/**
	 * Button text with a default.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 * @param string               $fallback Default text.
	 */
	private static function cta( array $creative, string $fallback = 'Подробнее' ): string {
		return '' !== $creative['cta'] ? $creative['cta'] : $fallback;
	}

	/**
	 * Slot markup printed at most once per request.
	 *
	 * @param string $slot Slot key.
	 */
	private static function once( string $slot ): string {
		if ( isset( self::$printed[ $slot ] ) ) {
			return '';
		}
		$html = self::slot( $slot );
		if ( '' !== $html ) {
			self::$printed[ $slot ] = true;
		}
		return $html;
	}

	/** Main-query single article on a public page. */
	private static function is_article_request(): bool {
		if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return is_singular( 'post' ) && in_the_loop() && is_main_query();
	}

	/** Whether any wired slot is live right now. */
	private static function any_live(): bool {
		foreach ( array_keys( HS_Ad_Slots_Catalog::wired() ) as $slot ) {
			if ( null !== HS_Ad_Slots_Model::live( $slot ) ) {
				return true;
			}
		}
		return false;
	}
}
