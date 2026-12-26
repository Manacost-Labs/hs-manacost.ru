<?php
/**
 * Advertising slots: public markup of every creative layout.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';

/**
 * Renders nothing unless the owner has a live creative in the slot, so an
 * empty configuration leaves every page exactly as it was. On the trial page
 * the same markup is built from demo creatives without counters.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 */
final class HS_Ad_Slots_Render {

	public const VERSION = '1.4.0';

	/** Slots whose host needs another shape than the default of their kind. */
	private const LAYOUTS = array(
		'home_tile'    => 'row',
		'read_also'    => 'row',
		'category_row' => 'row',
		'lenta_row'    => 'row',
		'lenta_tile'   => 'tile',
		'category_tab' => 'tab',
		'text_link'    => 'inline',
		'copy_toast'   => 'toast',
	);

	/**
	 * Slots already printed once on this request.
	 *
	 * @var array<string, bool>
	 */
	private static array $printed = array();

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( 'hs_ad', array( self::class, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'styles' ) );
	}

	/**
	 * Creative to show now: the live one, or the demo one on the trial page.
	 *
	 * @param string $slot Slot key.
	 * @return Creative|null
	 */
	public static function creative( string $slot ): ?array {
		return HS_Ad_Slots_Preview::active() ? HS_Ad_Slots_Preview::creative( $slot ) : HS_Ad_Slots_Model::live( $slot );
	}

	/**
	 * Markup of one slot or ''.
	 *
	 * @param string $slot Slot key.
	 */
	public static function slot( string $slot ): string {
		$def      = HS_Ad_Slots_Catalog::get( $slot );
		$creative = self::creative( $slot );
		if ( null === $def || null === $creative ) {
			return '';
		}
		$layout = self::LAYOUTS[ $slot ] ?? $def['kind'];
		switch ( $layout ) {
			case 'card':
				return self::card( $creative );
			case 'row':
			case 'tile':
				return self::row( $creative, $layout );
			case 'tab':
				return self::tab( $creative );
			case 'inline':
				return self::inline( $creative );
			case 'toast':
				return self::toast( $creative );
			case 'line':
				return self::line( $creative );
			case 'tip':
				return self::tip( $creative );
			case 'promo':
				return self::promo( $creative );
			case 'sticky':
				return self::sticky( $creative );
			default:
				return self::banner( $creative );
		}
	}

	/**
	 * Slot markup printed at most once per request.
	 *
	 * @param string $slot Slot key.
	 */
	public static function once( string $slot ): string {
		if ( isset( self::$printed[ $slot ] ) ) {
			return '';
		}
		$html = self::slot( $slot );
		if ( '' !== $html ) {
			self::$printed[ $slot ] = true;
		}
		return $html;
	}

	/**
	 * [hs_ad slot="collection_card"] for slots that editors place by hand, and for
	 * the automatic article blocks an editor moves to a chosen spot.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'slot' => '' ), is_array( $atts ) ? $atts : array(), 'hs_ad' );
		$slot = sanitize_key( (string) $atts['slot'] );
		$def  = HS_Ad_Slots_Catalog::get( $slot );
		if ( null === $def || is_feed() ) {
			return '';
		}
		// An automatic article block put by hand shows once, there instead of its usual spot.
		if ( in_array( $slot, HS_Ad_Slots_Places::MOVABLE, true ) ) {
			return is_singular( 'post' ) ? self::once( $slot ) : '';
		}
		return 'shortcode' === $def['placement'] ? self::slot( $slot ) : '';
	}

	/**
	 * Version shared by the theme, standalone pages and admin screens.
	 *
	 * @param string $file Bundled stylesheet or script.
	 */
	public static function asset_version( string $file ): string {
		return hs_static_asset_version( __DIR__ . '/' . $file, self::VERSION );
	}

	/**
	 * Stylesheet and view counter when at least one slot is live; cached deck
	 * feeds and blocks loaded later by AJAX are counted by the same script.
	 */
	public static function styles(): void {
		if ( ! HS_Ad_Slots_Preview::active() && ! self::any_live() ) {
			return;
		}
		wp_enqueue_style( 'hs-ad-slots', plugins_url( 'public.css', __FILE__ ), array(), self::asset_version( 'public.css' ) );
		wp_enqueue_script( 'hs-ad-slots', plugins_url( 'public.js', __FILE__ ), array(), self::asset_version( 'public.js' ), true );
		wp_localize_script(
			'hs-ad-slots',
			'hsAdSlots',
			array(
				'url'    => admin_url( 'admin-ajax.php', 'relative' ),
				'maxIds' => HS_Ad_Slots_Stats::MAX_IDS,
				'action' => HS_Ad_Slots_Stats::ACTION,
			)
		);
	}

	/**
	 * Click URL that counts the click and redirects to the advertiser; demo and
	 * preview creatives (id 0) link straight to their address.
	 *
	 * @param array{id: int, link: string} $creative Creative.
	 */
	public static function click_url( array $creative ): string {
		return $creative['id'] > 0 ? home_url( '/' . HS_Ad_Slots_Route::CLICK_BASE . '/' . $creative['id'] . '/' ) : $creative['link'];
	}

	/**
	 * Visible advertising mark.
	 *
	 * @param array<string, mixed> $creative Creative (kept for callers; the mark is the same for all).
	 */
	public static function label( array $creative ): string {
		unset( $creative );
		return 'Реклама';
	}

	/**
	 * Picture URL of a creative or ''.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 * @param string               $size     Image size.
	 */
	public static function image_url( array $creative, string $size = 'full' ): string {
		if ( $creative['image_id'] > 0 ) {
			return (string) wp_get_attachment_image_url( $creative['image_id'], $size );
		}
		return $creative['src'] ?? '';
	}

	/**
	 * Responsive attachment image, or the bundled picture of a demo creative.
	 *
	 * @param array<string, mixed>  $creative Creative.
	 * @phpstan-param Creative $creative
	 * @param array<string, string> $extra    Extra attributes.
	 */
	public static function image( array $creative, array $extra = array() ): string {
		$attrs = array_merge(
			array(
				'class'    => 'hs-ad__img',
				'alt'      => '' !== $creative['alt'] ? $creative['alt'] : ( '' !== $creative['title'] ? $creative['title'] : 'Реклама' ),
				'loading'  => 'lazy',
				'decoding' => 'async',
			),
			$extra
		);
		if ( $creative['image_id'] > 0 ) {
			return (string) wp_get_attachment_image( $creative['image_id'], 'full', false, $attrs );
		}
		if ( empty( $creative['src'] ) ) {
			return '';
		}
		$html = '<img src="' . esc_url( $creative['src'] ) . '"';
		foreach ( $attrs as $name => $value ) {
			$html .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return $html . '>';
	}

	/**
	 * Tracking attribute: only real creatives are counted.
	 *
	 * @param array{id: int} $creative Creative.
	 */
	public static function tracking( array $creative ): string {
		return $creative['id'] > 0 ? ' data-hs-ad="' . esc_attr( (string) $creative['id'] ) . '"' : '';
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
			. '<div class="hs-ad__head"><span class="hs-ad__chip">Реклама</span></div>'
			. '<a class="hs-ad__media" href="' . $url . '" target="_blank" rel="nofollow sponsored noopener" tabindex="-1" aria-hidden="true">' . self::image( $creative ) . '</a>'
			. self::optional( 'p', 'hs-ad__title', $creative['title'] )
			. self::optional( 'p', 'hs-ad__text', $creative['text'] )
			. '<a class="hs-ad__cta" href="' . $url . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( self::cta( $creative ) ) . '</a>'
			. self::label_html( $creative ) . '</aside>';
	}

	/**
	 * Entry in the style of an article row or tile in a list.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 * @param string               $layout   row or tile.
	 */
	private static function row( array $creative, string $layout ): string {
		$url   = esc_url( self::click_url( $creative ) );
		$title = '' !== $creative['title'] ? $creative['title'] : 'Подробнее';
		return self::open( $creative, $layout )
			. '<a class="hs-ad__media" href="' . $url . '" target="_blank" rel="nofollow sponsored noopener" tabindex="-1" aria-hidden="true">' . self::image( $creative ) . '</a>'
			. '<div class="hs-ad__body"><span class="hs-ad__chip">Реклама</span>'
			. '<a class="hs-ad__title" href="' . $url . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( $title ) . '</a>'
			. self::optional( 'p', 'hs-ad__text', $creative['text'] )
			. self::label_html( $creative ) . '</div></aside>';
	}

	/**
	 * Partner tab next to the category tabs.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function tab( array $creative ): string {
		return '<a class="hs-cat-tab hs-ad hs-ad--tab hs-ad--' . esc_attr( $creative['slot'] ) . '"' . self::tracking( $creative ) . ' href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener" title="' . esc_attr( self::label( $creative ) ) . '">'
			. esc_html( $creative['text'] ) . '<span class="hs-ad__chip">Реклама</span></a>';
	}

	/**
	 * Link inside the article text with its advertising mark.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function inline( array $creative ): string {
		return '<span class="hs-ad hs-ad--inline hs-ad--' . esc_attr( $creative['slot'] ) . '"' . self::tracking( $creative ) . '>'
			. '<a href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( $creative['text'] ) . '</a>'
			. ' <span class="hs-ad__mark">(' . esc_html( self::label( $creative ) ) . ')</span></span>';
	}

	/**
	 * Message shown for a few seconds after a deck code is copied.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function toast( array $creative ): string {
		return '<div class="hs-ad hs-ad--toast"' . self::tracking( $creative ) . ' role="status" aria-label="' . esc_attr( 'Реклама' ) . '" hidden>'
			. self::logo( $creative )
			. '<span class="hs-ad__body"><span class="hs-ad__done">Код колоды скопирован.</span> <a class="hs-ad__line-link" href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( $creative['text'] ) . '</a>'
			. self::label_html( $creative ) . '</span>'
			. '<button class="hs-ad__close" type="button" aria-label="Закрыть">×</button></div>';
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
	 * «Совет партнёра» box written by the editors.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function tip( array $creative ): string {
		return self::open( $creative, 'tip' )
			. '<div class="hs-ad__head">' . self::logo( $creative ) . '<span class="hs-ad__brand">Совет партнёра</span></div>'
			. '<p class="hs-ad__title">' . esc_html( $creative['title'] ) . '</p>'
			. '<p class="hs-ad__text">' . esc_html( $creative['text'] ) . '</p>'
			. '<a class="hs-ad__line-link" href="' . esc_url( self::click_url( $creative ) ) . '" target="_blank" rel="nofollow sponsored noopener">' . esc_html( self::cta( $creative ) ) . ' →</a>'
			. self::label_html( $creative ) . '</aside>';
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
		return '<aside class="hs-ad hs-ad--sticky"' . self::tracking( $creative ) . ' aria-label="' . esc_attr( 'Реклама' ) . '" hidden>'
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
		return '<aside class="hs-ad hs-ad--' . esc_attr( $kind ) . ' hs-ad--' . esc_attr( $creative['slot'] ) . '"' . self::tracking( $creative ) . ' aria-label="' . esc_attr( 'Реклама' ) . '">';
	}

	/**
	 * Small logo for line, promo, tip and sticky layouts.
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
	 * @param string $tag       Tag name.
	 * @param string $css_class CSS class.
	 * @param string $text      Plain text.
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

	/** Whether any slot is live right now. */
	private static function any_live(): bool {
		foreach ( array_keys( HS_Ad_Slots_Partners::BUILTIN_IDS ) as $slot ) {
			if ( HS_Ad_Slots_Partners::builtin_counter( $slot ) > 0 ) {
				return true;
			}
		}
		foreach ( array_keys( HS_Ad_Slots_Model::store()['slots'] ) as $slot ) {
			if ( null !== HS_Ad_Slots_Model::live( $slot ) ) {
				return true;
			}
		}
		return false;
	}
}
