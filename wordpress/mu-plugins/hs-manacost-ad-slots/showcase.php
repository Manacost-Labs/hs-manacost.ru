<?php
/**
 * Advertising slots: the gallery of mockups for advertisers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';

/**
 * One gallery is used by the public showcase page and by the admin screen.
 *
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Showcase {

	public const CONTACT_EMAIL = 'ad@hs-manacost.ru';

	/** Full standalone HTML page for advertisers. */
	public static function document(): string {
		$css   = plugins_url( 'showcase.css', __FILE__ ) . '?ver=' . rawurlencode( hs_static_asset_version( __DIR__ . '/showcase.css', HS_Ad_Slots_Render::VERSION ) );
		$rates = home_url( '/reklama-na-sajte/' );
		$icon  = get_site_icon_url( 64 );
		return '<!doctype html><html lang="ru"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex, nofollow">'
			. '<title>Рекламные места — Манакост</title>'
			. ( '' !== $icon ? '<link rel="icon" href="' . esc_url( $icon ) . '">' : '' )
			. '<link rel="stylesheet" href="' . esc_url( $css ) . '">' // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone page outside the theme, no wp_head().
			. '</head><body class="hs-ad-showcase-page">'
			. '<header class="hs-ad-sc-top"><a class="hs-ad-sc-home" href="' . esc_url( home_url( '/' ) ) . '">Манакост</a>'
			. '<a class="hs-ad-sc-button" href="' . esc_url( $rates ) . '">Цены и охват</a></header>'
			. '<main class="hs-ad-sc-main">'
			. '<section class="hs-ad-sc-hero"><h1>Рекламные места на Манакосте</h1>'
			. '<p>Сайт о Hearthstone с 2014 года. Ниже — все места, где может стоять ваша реклама: так блоки выглядят на телефоне и на компьютере. Розовая рамка с номером показывает место, «Ваш бренд» — пример креатива.</p>'
			. '<p class="hs-ad-sc-actions"><a class="hs-ad-sc-button" href="' . esc_url( $rates ) . '">Цены, охват и отзывы</a>'
			. '<a class="hs-ad-sc-button is-light" href="' . esc_url( HS_Ad_Slots_Route::trial_url() ) . '">Все места вживую на сайте</a>'
			. '<a class="hs-ad-sc-link" href="' . esc_url( 'mailto:' . self::CONTACT_EMAIL ) . '">' . esc_html( self::CONTACT_EMAIL ) . '</a></p></section>'
			. self::gallery( false )
			. '<section class="hs-ad-sc-contact"><h2>Обсудить размещение</h2><p>Напишите, какие места интересны, — пришлём охват, свободные даты и цену. Все размещения помечаются «Реклама».</p>'
			. '<p class="hs-ad-sc-actions"><a class="hs-ad-sc-button" href="' . esc_url( 'mailto:' . self::CONTACT_EMAIL ) . '">Написать на ' . esc_html( self::CONTACT_EMAIL ) . '</a>'
			. '<a class="hs-ad-sc-link" href="' . esc_url( $rates ) . '">Страница «Реклама на сайте»</a></p></section>'
			. '</main></body></html>';
	}

	/**
	 * Gallery grouped by site section.
	 *
	 * @param bool $admin Whether to show the "works on the site" status.
	 */
	public static function gallery( bool $admin ): string {
		$html = '';
		foreach ( HS_Ad_Slots_Catalog::GROUPS as $group => $label ) {
			$slots = array_filter( HS_Ad_Slots_Catalog::showcase(), static fn( array $slot ): bool => $slot['group'] === $group );
			if ( array() === $slots ) {
				continue;
			}
			uasort( $slots, static fn( array $a, array $b ): int => $a['n'] <=> $b['n'] );
			$html .= '<section class="hs-ad-sc-group"><h2>' . esc_html( $label ) . '</h2><div class="hs-ad-sc-grid">';
			foreach ( $slots as $slot ) {
				$html .= self::card( $slot, $admin );
			}
			$html .= '</div></section>';
		}
		return '<div class="hs-ad-sc">' . $html . '</div>';
	}

	/**
	 * URL of one bundled mockup file.
	 *
	 * @param string $file Relative file name.
	 */
	public static function mockup_url( string $file ): string {
		return plugins_url( $file, __FILE__ );
	}

	/**
	 * Width and height attributes of a bundled screenshot, so lazy images keep their space.
	 *
	 * @param string $file Relative file name.
	 */
	private static function dimensions( string $file ): string {
		$path = __DIR__ . '/' . $file;
		$size = is_file( $path ) ? getimagesize( $path ) : false;
		if ( false === $size ) {
			return '';
		}
		return ' width="' . esc_attr( (string) $size[0] ) . '" height="' . esc_attr( (string) $size[1] ) . '"';
	}

	/**
	 * One place with its screenshots.
	 *
	 * @param array<string, mixed> $slot  Slot definition.
	 * @phpstan-param SlotDef $slot
	 * @param bool                 $admin Whether to show the status.
	 */
	private static function card( array $slot, bool $admin ): string {
		$status = '';
		if ( $admin ) {
			$status = $slot['wired']
				? '<span class="hs-ad-sc-status is-on">Работает на сайте</span>'
				: '<span class="hs-ad-sc-status">Пока только макет</span>';
		}
		$devices = count( $slot['devices'] ) > 1 ? 'Телефон и компьютер' : ( 'mobile' === $slot['devices'][0] ? 'Только телефон' : 'Только компьютер' );
		$figures = '';
		foreach ( HS_Ad_Slots_Catalog::mockups( $slot ) as $device => $file ) {
			$url      = self::mockup_url( $file );
			$caption  = 'mobile' === $device ? 'Телефон' : 'Компьютер';
			$figures .= '<figure class="hs-ad-sc-shot is-' . esc_attr( $device ) . '"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">'
				. '<img src="' . esc_url( $url ) . '"' . self::dimensions( $file ) . ' alt="' . esc_attr( $slot['title'] . ' — ' . $caption ) . '" loading="lazy" decoding="async"></a>'
				. '<figcaption>' . esc_html( $caption ) . '</figcaption></figure>';
		}
		return '<article class="hs-ad-sc-card" id="mesto-' . esc_attr( (string) $slot['n'] ) . '">'
			. '<header><span class="hs-ad-sc-num">' . esc_html( (string) $slot['n'] ) . '</span><div><h3>' . esc_html( $slot['title'] ) . '</h3>'
			. '<p class="hs-ad-sc-meta">' . esc_html( $devices ) . $status . '</p></div></header>'
			. '<p class="hs-ad-sc-where">' . esc_html( $slot['where'] ) . '</p>'
			. '<div class="hs-ad-sc-shots">' . $figures . '</div></article>';
	}
}
