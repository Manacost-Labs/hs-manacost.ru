<?php
/**
 * Markup of the right column.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-card-data/image.php';

/** Escaped sections; articles, deck and heroes come from the modules of the new home page. */
final class HS_Sidebar_Render {

	private const FEED_PATH   = '/lenta-sajta-hearthstone/';
	private const VIP_PATH    = '/viprazdel/';
	private const DECKS_PATH  = '/hearthstone-top-decks/';
	private const HEROES_PATH = '/battleground/heroes/';

	/** Width of the column: the whole screen without margins on phones, a third of the container above. */
	private const COVER_SIZES = '(max-width: 767px) calc(100vw - 40px), 324px';

	/**
	 * The newest article as a cover, the next ones as rows.
	 *
	 * @param non-empty-list<array<string, mixed>> $items Articles of HS_New_Home_Posts.
	 */
	public static function latest( array $items ): string {
		$lead = array_shift( $items );
		$rows = '';
		foreach ( $items as $item ) {
			$rows .= '<li><a class="hs-side-row" href="' . esc_url( $item['url'] ) . '">' . self::cover( $item, '104px' )
				. '<span class="hs-side-row__text">' . self::meta( $item ) . '<span class="hs-side-title">' . esc_html( $item['title'] ) . '</span></span></a></li>';
		}
		return self::section(
			'latest',
			self::head( 'latest', 'Последние статьи', 'Вся лента', self::FEED_PATH )
			. '<a class="hs-side-lead" href="' . esc_url( $lead['url'] ) . '">' . self::cover( $lead, self::COVER_SIZES )
			. '<span class="hs-side-lead__text">' . self::meta( $lead ) . '<span class="hs-side-title">' . esc_html( $lead['title'] ) . '</span></span></a>'
			. ( '' === $rows ? '' : '<ul>' . $rows . '</ul>' )
		);
	}

	/**
	 * Battlegrounds heroes with the best average place.
	 *
	 * @param array{at: int, rows: list<array{name: string, image: string, place: string}>} $heroes See HS_New_Home_Today::heroes().
	 */
	public static function heroes( array $heroes ): string {
		$rows = '';
		foreach ( $heroes['rows'] as $hero ) {
			$rows .= '<span class="hs-side-hero"><span class="hs-side-hero__img">' . self::art( $hero['image'], 36, 36 ) . '</span>'
				. '<span class="hs-side-hero__name">' . esc_html( $hero['name'] ) . '</span><span class="hs-side-hero__place">' . esc_html( $hero['place'] ) . '</span></span>';
		}
		if ( '' === $rows ) {
			return '';
		}
		$note = 'Среднее место за 7 дней' . ( $heroes['at'] > 0 ? ', данные на ' . wp_date( 'j F', $heroes['at'] ) : '' );
		return self::section(
			'heroes',
			self::head( 'heroes', 'Лидеры Полей сражений', 'Все герои', self::HEROES_PATH )
			. '<a class="hs-side-heroes" href="' . esc_url( home_url( self::HEROES_PATH ) ) . '"><span class="hs-side-note">' . esc_html( $note ) . '</span>' . $rows . '</a>'
		);
	}

	/**
	 * Deck of the day over the hero of its class.
	 *
	 * @param array<string, mixed> $deck See HS_New_Home_Today::deck().
	 */
	public static function deck( array $deck ): string {
		$stats = number_format( $deck['winrate'], 1, ',', '' ) . '% побед · ' . number_format_i18n( $deck['games'] ) . ' ' . HS_Archetypes_Render_Parts::plural( $deck['games'], 'игра', 'игры', 'игр' );
		$dust  = $deck['dust'] > 0 ? number_format( $deck['dust'], 0, ',', "\u{202F}" ) . ' пыли' : '';
		return self::section(
			'deck',
			self::head( 'deck', 'Колода дня', 'Все колоды', self::DECKS_PATH )
			. '<a class="hs-side-deck" href="' . esc_url( $deck['url'] ) . '">' . self::art( HS_New_Home_Today::class_art( $deck['class'] ), 324, 128 )
			. '<span class="hs-side-deck__text"><span class="hs-side-title">' . esc_html( $deck['title'] ) . '</span><span class="hs-side-deck__stats">' . esc_html( $stats ) . '</span>'
			. ( '' === $dust ? '' : '<span class="hs-side-deck__dust">' . esc_html( $dust ) . '</span>' ) . '</span></a>'
		);
	}

	/**
	 * What subscribers read and where to join them.
	 *
	 * @param list<array<string, mixed>> $items Newest VIP articles.
	 * @param bool                       $join  Whether to offer the subscription.
	 */
	public static function vip( array $items, bool $join ): string {
		if ( ! $items && ! $join ) {
			return '';
		}
		$rows = '';
		foreach ( $items as $item ) {
			$rows .= '<li><a class="hs-side-vip__row" href="' . esc_url( $item['url'] ) . '">' . self::meta( $item, false )
				. '<span class="hs-side-title">' . esc_html( $item['title'] ) . '</span></a></li>';
		}
		$price = (int) apply_filters( 'hs_vip_price_from', 0 );
		return self::section(
			'vip',
			'<div class="hs-side-vip__head">' . self::art( HS_New_Home_Page::asset( 'img/vip.webp' ), 630, 354 )
			. '<div class="hs-side-vip__brand">' . HS_New_Home_Parts::crest() . '<div><h2 class="hs-side-vip__name" id="hs-side-vip">Manacost <span>VIP</span></h2>'
			. '<span class="hs-side-vip__about">Мета-отчёты, гайды топ‑игроков и статистика HearthPulse</span></div></div></div>'
			. ( '' === $rows ? '' : '<ul>' . $rows . '</ul>' )
			. ( $join ? '<a class="hs-side-vip__join" href="' . esc_url( HS_New_Home_Promo::BOOSTY ) . '" target="_blank" rel="noopener">Подписаться на Boosty'
				. ( $price > 0 ? '<span>от ' . esc_html( (string) $price ) . ' ₽ в месяц</span>' : '' ) . '</a>' : '' )
			. '<a class="hs-side-vip__all" href="' . esc_url( home_url( self::VIP_PATH ) ) . '">Все VIP-статьи</a>'
		);
	}

	/**
	 * One named part of the column.
	 *
	 * @param string $name Part.
	 * @param string $html Escaped content with a heading `hs-side-<name>`.
	 */
	private static function section( string $name, string $html ): string {
		return '<section class="hs-side hs-side--' . $name . '" aria-labelledby="hs-side-' . $name . '">' . $html . '</section>';
	}

	/**
	 * Heading with a link to the full list.
	 *
	 * @param string $name  Part the heading names.
	 * @param string $title Heading.
	 * @param string $link  Link text.
	 * @param string $path  Address of the list.
	 */
	private static function head( string $name, string $title, string $link, string $path ): string {
		return '<div class="hs-side-head"><h2 id="hs-side-' . $name . '">' . esc_html( $title ) . '</h2><a href="' . esc_url( home_url( $path ) ) . '">' . esc_html( $link ) . '</a></div>';
	}

	/**
	 * Mode, day and the subscribers' mark.
	 *
	 * @param array<string, mixed> $item Article.
	 * @param bool                 $vip  Whether to show the mark.
	 */
	private static function meta( array $item, bool $vip = true ): string {
		return '<span class="hs-side-meta hs-side-meta--' . esc_attr( $item['mode'] ) . '"><span>' . esc_html( HS_New_Home_Labels::mode_name( $item['mode'] ) ) . '</span> '
			. '<time datetime="' . esc_attr( $item['date'] ) . '">' . esc_html( $item['day'] ) . '</time>'
			. ( $vip && $item['vip'] ? ' <span class="hs-side-meta__vip">' . HS_New_Home_Parts::glyph( 'crown' ) . 'VIP</span>' : '' ) . '</span>';
	}

	/**
	 * Cover in a frame of constant shape; the frame keeps its colour when the picture is missing.
	 *
	 * @param array<string, mixed> $item  Article.
	 * @param string               $sizes Displayed width.
	 */
	private static function cover( array $item, string $sizes ): string {
		$attributes = array(
			'alt'      => '',
			'sizes'    => $sizes,
			'loading'  => 'lazy',
			'decoding' => 'async',
		);
		return '<span class="hs-side-cover">' . ( $item['thumb'] ? wp_get_attachment_image( $item['thumb'], 'td_696x0', false, $attributes ) : '' ) . '</span>';
	}

	/**
	 * Decorative picture; one that did not come leaves the colour behind it.
	 *
	 * @param string $url    Address or ''.
	 * @param int    $width  Width.
	 * @param int    $height Height.
	 */
	private static function art( string $url, int $width, int $height ): string {
		return '' === $url ? '' : '<img src="' . esc_url( $url ) . '" alt="" width="' . $width . '" height="' . $height . '" loading="lazy" decoding="async"' . HS_Card_Image::attributes( '' ) . '>';
	}
}
