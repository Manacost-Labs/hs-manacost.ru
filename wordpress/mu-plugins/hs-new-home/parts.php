<?php
/**
 * Icons, covers and article cards of the new home page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** One card markup for every list; home.css gives it the look of its section. */
class HS_New_Home_Parts {

	/** Pictures of img/icons.webp, five in a row. */
	private const SPRITE = array( 'std', 'wild', 'bg', 'bg-teal', 'dust', 'flame', 'star', 'helm', 'hourglass', 'portal', 'tactics', 'shard', 'scroll', 'rewards', 'allcards' );

	/** Line icons, 24×24. */
	private const GLYPHS = array(
		'copy'     => '<rect x="8" y="7.5" width="13.5" height="14" rx="2.6"/><path d="M4.5 16H4a1.8 1.8 0 0 1-1.7-2V4.5a2 2 0 0 1 2-2h10a1.7 1.7 0 0 1 1.8 1.7"/>',
		'chev'     => '<path d="m5.5 9 6.5 6.5L18.5 9"/>',
		'right'    => '<path d="M9 5.5 15.5 12 9 18.5"/>',
		'check'    => '<path d="m4 12 5 5L20 6"/>',
		'close'    => '<path d="M5 5l14 14M5 19 19 5"/>',
		'bookmark' => '<path d="M5.2 4.7c0-1 .7-1.7 1.7-1.7h10.2c1 0 1.7.7 1.7 1.7v16.5L12 17l-6.8 4.2Z"/>',
		'crown'    => '<path fill="currentColor" fill-rule="evenodd" stroke="none" d="m1 5 6.7 4.7L12 2l4.3 7.7L23 5l-3.1 12H4.1ZM12 10l-2 2.5 2 2.5 2-2.5ZM4.6 19h14.8v2.3H4.6Z"/>',
		'refresh'  => '<path d="M20.7 4.5v6h-6m-11.2 9v-6h6M20 10a8.4 8.4 0 0 0-15-3m-1 7a8.4 8.4 0 0 0 15 3"/>',
		'news'     => '<path d="M5 8H2.5v10a3 3 0 0 0 3 3H18a3 3 0 0 0 3-3V3H6v15a3 3 0 0 1-1.7 2.7" fill="currentColor" fill-opacity=".12"/><path d="M10 8h7m-7 4h7m-7 4h4"/>',
		'dice'     => '<rect x="3" y="3" width="18" height="18" rx="4" fill="currentColor" fill-opacity=".08"/><g fill="currentColor" stroke="none"><circle cx="8" cy="8" r="1.4"/><circle cx="16" cy="8" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="8" cy="16" r="1.4"/><circle cx="16" cy="16" r="1.4"/></g>',
		'calendar' => '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7.5 2.75v4.5m9-4.5v4.5M3 10h18m-13.5 4h.15m4.3 0h.15m4.3 0h.15"/>',
	);

	/** Painted icons, 32×32. */
	private const PAINTED = array(
		'trend'   => '<path d="M2 22 11 12 16 16 22 9 18 5 30 4 29 16 25 12 16 23 11 19 5 26Z" fill="#34d3a2" stroke="#21213b" stroke-width="1.7"/><path d="M2.8 22 11 13 16 17 23 9 20 6 29 5 16 20 11 16Z" fill="#a3ffdb"/>',
		'history' => '<path d="M6 6A13 13 0 1 1 4 23L8 21A9 9 0 1 0 9 9L14 14H2V2Z" fill="#429ce6"/><path d="M14 9H17V16L22 19 20 22 14 18Z" fill="currentColor"/>',
		'spark'   => '<path d="M17 2H27L19 13H27L9 30 13 19H5Z" fill="#ffc45d" stroke="#ad5521" stroke-width="1.7"/><path d="M17 3H24L12 17H7Z" fill="#fff0a1"/>',
		'plant'   => '<path d="M14 29V21Q2 21 2 7Q12 6 16 16Q17 4 30 3Q30 19 18 19V29Z" fill="#42c882" stroke="#126658" stroke-width="1.7"/><path d="M16 19Q20 5 29 5ZM14 20Q5 19 3 8Z" fill="#aeef72"/>',
		'winter'  => '<path stroke="#4aaaea" stroke-width="3.1" stroke-linecap="round" fill="none" d="M16 2v28M4 9l24 14M4 23 28 9M12 5l4 4 4-4M12 27l4-4 4 4M4 14l6-2-1-6m14 20-1-6 6-2M4 18l6 2-1 6M23 6l-1 6 6 2"/><circle cx="16" cy="16" r="4" fill="#86edff"/>',
		'parcel'  => '<path d="M4 11H28V28H4Z" fill="#d93852" stroke="#21213b" stroke-width="1.7"/><path d="M4 13H16V27H5Z" fill="#ff6458"/><path d="M16 9C-1 8 7-5 16 7 25-5 33 8 16 9Z" fill="none" stroke="#ffc45d" stroke-width="3"/><path d="M2 9H30V15H2Z" fill="#ee5455" stroke="#21213b" stroke-width="1.7"/><path d="M13 8H19V28H13Z" fill="#ffc45d"/>',
		'balance' => '<path d="M4 9 14 6 16 2 18 6 28 9 28 12 18 10 18 24 23 26 23 29 9 29 9 26 14 24 14 10 4 12Z" fill="#ffc45d" stroke="#21213b" stroke-width="1.7"/><path d="M2 19 6 10 10 19M22 19 26 10 30 19" fill="none" stroke="#fff0a1" stroke-width="1.7"/><path d="M.5 18H11.5Q11 24 6 24T.5 18ZM20.5 18H31.5Q31 24 26 24T20.5 18Z" fill="#ffc45d" stroke="#21213b" stroke-width="1.7"/><circle cx="16" cy="8" r="2.7" fill="#3365ad"/>',
	);

	/** Icon beside the mode name on the front covers. */
	private const MODE_ICONS = array(
		'std'  => 'std',
		'wild' => 'wild',
		'bg'   => 'bg',
	);

	/** Shapes used more than once are drawn once and referenced. */
	protected static function symbols(): string {
		$html = '<svg class="hsh-symbols" aria-hidden="true" width="0" height="0">';
		foreach ( self::GLYPHS as $name => $shape ) {
			$html .= '<symbol id="hsh-' . $name . '" viewBox="0 0 24 24">' . $shape . '</symbol>';
		}
		foreach ( self::PAINTED as $name => $shape ) {
			$html .= '<symbol id="hsh-' . $name . '" viewBox="0 0 32 32">' . $shape . '</symbol>';
		}
		return $html . '</svg>';
	}

	/** Crown of the VIP section. */
	public static function crest(): string {
		return '<svg class="hsh-crest" aria-hidden="true" focusable="false" viewBox="0 0 56 54" fill="none"><defs><linearGradient id="hsh-metal" x1="0" x2=".28" y1="0" y2="1"><stop stop-color="#fff5be"/><stop offset=".37" stop-color="#ffdc72"/><stop offset=".76" stop-color="#ee952d"/><stop offset="1" stop-color="#fff0a2"/></linearGradient></defs><path d="M28 4 38 21 51 12 45 39Q28 35 11 39L5 12 18 21Z" fill="url(#hsh-metal)" stroke="#ffe8a0" stroke-width="1.5" stroke-linejoin="round"/><path d="m6 14 12 9-6 13zm44 0-12 9 6 13z" fill="#ce731a"/><path d="M28 5v30l-9-13z" fill="#fff3a7"/><path d="m28 15 7 11-7 9-7-9z" fill="#a15623"/><path d="m28 18 4.7 8-4.7 6.5-4.7-6.5z" fill="#2c88cf"/><path d="m28 18 1 7-5.7 1Z" fill="#b4fbff"/><path d="M11 43q17-4 34 0l-1 5q-16-3.5-32 0z" fill="url(#hsh-metal)"/><g fill="#fff0a1"><circle cx="5" cy="12" r="3"/><circle cx="51" cy="12" r="3"/><circle cx="28" cy="5" r="3.5"/></g></svg>';
	}

	/**
	 * Line icon for a page without symbols().
	 *
	 * @param string $name Icon.
	 */
	public static function glyph( string $name ): string {
		return '<svg aria-hidden="true" focusable="false" viewBox="0 0 24 24">' . ( self::GLYPHS[ $name ] ?? '' ) . '</svg>';
	}

	/**
	 * Decorative icon; the text beside it is the name.
	 *
	 * @param string $name Icon.
	 */
	protected static function icon( string $name ): string {
		$place = array_search( $name, self::SPRITE, true );
		if ( false !== $place ) {
			return '<span class="hsh-i hsh-i--art hsh-i--' . $name . '" style="--x:' . ( $place % 5 ) . ';--y:' . intdiv( $place, 5 ) . '" aria-hidden="true"></span>';
		}
		return '<svg class="hsh-i hsh-i--' . esc_attr( $name ) . '" aria-hidden="true" focusable="false"><use href="#hsh-' . esc_attr( $name ) . '"/></svg>';
	}

	/**
	 * Article in a list.
	 *
	 * @param array<string, mixed> $item    HS_New_Home_Posts article.
	 * @param string               $caption `mode` names the section of the site, `topic` the subject inside it.
	 * @param string               $sizes   Displayed cover widths.
	 * @param array<string, mixed> $options `date` shows the day, `hidden` keeps the card for the script.
	 */
	protected static function card( array $item, string $caption, string $sizes, array $options = array() ): string {
		$name = 'mode' === $caption ? HS_New_Home_Labels::mode_name( $item['mode'] ) : $item['topic'];
		return '<article class="hsh-card" data-id="' . (int) $item['id'] . '" data-tags="' . esc_attr( self::tags( $item ) ) . '"' . ( empty( $item['previous_patch'] ) ? '' : ' data-previous-patch' ) . ( empty( $options['hidden'] ) ? '' : ' hidden' ) . '>'
			. '<a class="hsh-card__link" href="' . esc_url( $item['url'] ) . '">' . self::cover( $item, $sizes )
			. '<span class="hsh-card__text"><span class="hsh-card__meta"><b>' . esc_html( $name ) . '</b>' . self::vip( $item )
			. ( empty( $options['date'] ) ? '' : self::day( $item ) ) . '</span>'
			. '<span class="hsh-card__title" role="heading" aria-level="3">' . esc_html( $item['title'] ) . '</span></span></a>'
			. self::save( $item ) . '</article>';
	}

	/**
	 * One of the six covers on top.
	 *
	 * @param array<string, mixed> $item  Article.
	 * @param int                  $index Place, 0 first.
	 */
	protected static function lead( array $item, int $index ): string {
		$hero  = $index < 2;
		$class = 'hsh-lead hsh-lead--' . ( $hero ? 'hero' : 'compact' ) . ' hsh-lead--' . $item['mode'] . ( $item['vip'] ? ' is-vip' : '' );
		$sizes = $hero ? '(max-width: 767px) ' . ( 0 === $index ? '100vw' : '125px' ) . ', 526px' : '(max-width: 767px) 110px, 170px';
		return '<article class="' . $class . '" data-id="' . (int) $item['id'] . '" data-tags="' . esc_attr( self::tags( $item ) ) . '">'
			. '<a class="hsh-lead__link" href="' . esc_url( $item['url'] ) . '">' . self::cover( $item, $sizes, 0 === $index ? 'first' : ( $hero ? 'eager' : '' ) )
			. '<span class="hsh-lead__text"><span class="hsh-lead__meta">' . self::vip( $item )
			. '<b>' . ( isset( self::MODE_ICONS[ $item['mode'] ] ) ? self::icon( self::MODE_ICONS[ $item['mode'] ] ) : '' ) . esc_html( HS_New_Home_Labels::mode_name( $item['mode'] ) ) . '</b>'
			. ( $hero && '' !== $item['kind'] ? '<span class="hsh-kind">' . esc_html( $item['kind'] ) . '</span>' : '' )
			. self::day( $item ) . '</span>'
			. '<span class="hsh-lead__title" role="heading" aria-level="2">' . esc_html( $item['title'] ) . '</span></span></a>'
			. self::save( $item ) . '</article>';
	}

	/**
	 * Subjects of the article; the script finds related ones by them.
	 *
	 * @param array<string, mixed> $item Article.
	 */
	private static function tags( array $item ): string {
		return implode( ' ', array_merge( array( $item['mode'] ), $item['tags'] ) );
	}

	/**
	 * Cover in a frame of constant shape; the frame keeps its colour when the picture is missing.
	 *
	 * @param array<string, mixed> $item     Article.
	 * @param string               $sizes    Displayed widths.
	 * @param string               $priority `first` for the largest picture, `eager` above the fold, '' lazy.
	 */
	private static function cover( array $item, string $sizes, string $priority = '' ): string {
		$attributes = array(
			'alt'      => '',
			'class'    => 'hsh-cover__img',
			'sizes'    => $sizes,
			'decoding' => 'async',
			'loading'  => '' === $priority ? 'lazy' : 'eager',
		);
		if ( 'first' === $priority ) {
			$attributes['fetchpriority'] = 'high';
		}
		$image = $item['thumb'] ? wp_get_attachment_image( $item['thumb'], 'td_696x0', false, $attributes ) : '';
		return '<span class="hsh-cover">' . $image . '</span>';
	}

	/**
	 * Day of publication.
	 *
	 * @param array<string, mixed> $item Article.
	 */
	private static function day( array $item ): string {
		return '<time datetime="' . esc_attr( $item['date'] ) . '">' . esc_html( $item['day'] ) . '</time>';
	}

	/**
	 * Mark of a subscribers' article.
	 *
	 * @param array<string, mixed> $item Article.
	 */
	private static function vip( array $item ): string {
		return $item['vip'] ? '<span class="hsh-vip">' . self::icon( 'crown' ) . 'VIP</span>' : '';
	}

	/**
	 * Bookmark button; home.js fills in its state.
	 *
	 * @param array<string, mixed> $item Article.
	 */
	private static function save( array $item ): string {
		return '<button type="button" class="hsh-save" data-hsh-save aria-pressed="false" aria-label="' . esc_attr( 'В закладки: ' . $item['title'] ) . '">' . self::icon( 'bookmark' ) . '</button>';
	}
}
