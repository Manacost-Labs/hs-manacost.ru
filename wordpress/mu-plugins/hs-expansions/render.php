<?php
/**
 * Hearthstone expansions: markup of /expansions/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the page from HS_Expansions_Data. Every value is escaped here; the result is printed
 * as is by template.php.
 */
final class HS_Expansions_Render {

	/**
	 * Cards printed with immediate images: the first row on a wide screen. The others keep the
	 * browser's lazy loading, which starts a screen or two ahead of the reader.
	 */
	private const EAGER = 3;

	/** Immediate image: WP Rocket leaves it alone (loading="eager" and data-no-lazy exclude it). */
	private const NOW = ' loading="eager" data-no-lazy="1"';

	/** Image the browser loads when the reader comes near it. */
	private const LATER = ' loading="lazy"';

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param array<string, string> $links Site tag address by tag slug; sets without one are not links.
	 */
	public static function page( array $links ): string {
		$years    = HS_Expansions_Data::by_year();
		$sections = '';
		$index    = 0;
		foreach ( $years as $year => $sets ) {
			$cards = '';
			foreach ( $sets as $set ) {
				$cards .= self::card( $set, $links[ $set['tag'] ] ?? '', $index < self::EAGER );
				++$index;
			}
			list( $title, $span ) = HS_Expansions_Data::YEARS[ $year ];
			$sections            .= '<section class="hs-exp-year" id="' . esc_attr( self::anchor( $year ) ) . '" aria-labelledby="' . esc_attr( self::anchor( $year ) ) . '-title">'
				. '<h2 class="hs-exp-year__title" id="' . esc_attr( self::anchor( $year ) ) . '-title">' . esc_html( $title ) . ' <span class="hs-exp-year__span">' . esc_html( $span ) . '</span></h2>'
				. '<ul class="hs-exp-grid" role="list">' . $cards . '</ul></section>';
		}
		return self::frame( self::years( $years ) . $sections, self::masthead() );
	}

	/**
	 * One set: its art, the logo over it, the kind and the release day. A link to the site's tag
	 * of the set when there is one.
	 *
	 * @param array<string, mixed> $set   Set from HS_Expansions_Data::sets().
	 * @param string               $link  Address of its site tag, or ''.
	 * @param bool                 $eager Whether its images load right away.
	 */
	public static function card( array $set, string $link, bool $eager ): string {
		$slug    = (string) $set['slug'];
		$loading = $eager ? self::NOW : self::LATER;
		$base    = plugin_dir_url( __FILE__ );
		$art     = '<img class="hs-exp-card__art" src="' . esc_url( $base . 'art/' . $slug . '.webp' ) . '" alt="" width="' . (int) $set['art'][0] . '" height="' . (int) $set['art'][1] . '" decoding="async"' . $loading . '>';
		$logo    = '<h3 class="hs-exp-card__name"><img class="hs-exp-card__logo" src="' . esc_url( $base . 'logos/' . $slug . '.webp' ) . '" alt="' . esc_attr( (string) $set['name'] ) . '" width="' . (int) $set['logo'][0] . '" height="' . (int) $set['logo'][1] . '" decoding="async"' . $loading . '></h3>';
		$meta    = '<p class="hs-exp-card__meta"><span class="hs-exp-card__kind">' . esc_html( HS_Expansions_Data::KINDS[ $set['kind'] ] ?? '' ) . '</span>'
			. '<time class="hs-exp-card__date" datetime="' . esc_attr( (string) $set['date'] ) . '">' . esc_html( HS_Expansions_Data::day( (string) $set['date'] ) ) . '</time></p>';
		$inner   = $art . '<span class="hs-exp-card__shade" aria-hidden="true"></span>' . $logo . $meta;
		if ( '' === $link ) {
			return '<li class="hs-exp-card"><div class="hs-exp-card__in">' . $inner . '</div></li>';
		}
		return '<li class="hs-exp-card"><a class="hs-exp-card__in" href="' . esc_url( $link ) . '">' . $inner . '</a></li>';
	}

	/**
	 * Anchor of a year section: #god-2026.
	 *
	 * @param int $year Year group.
	 */
	public static function anchor( int $year ): string {
		return 'god-' . $year;
	}

	/**
	 * Art of the newest set, preloaded as the largest image of the first screen.
	 *
	 * @return array{url: string, width: int, height: int}
	 */
	public static function lead_art(): array {
		$set = HS_Expansions_Data::sets()[0];
		return array(
			'url'    => plugin_dir_url( __FILE__ ) . 'art/' . $set['slug'] . '.webp',
			'width'  => (int) $set['art'][0],
			'height' => (int) $set['art'][1],
		);
	}

	/** Heading band in the style of the site's category pages: crumbs, title, one line and the counts. */
	private static function masthead(): string {
		$sets       = HS_Expansions_Data::sets();
		$adventures = count( array_filter( $sets, static fn( array $set ): bool => 'adventure' === $set['kind'] ) );
		$expansions = count( $sets ) - $adventures;
		$dates      = array_column( $sets, 'date' );
		sort( $dates );
		$first = (int) substr( $dates[0] ?? '', 0, 4 );
		$stats = '<li><b>' . $expansions . '</b> ' . esc_html( self::plural( $expansions, 'дополнение', 'дополнения', 'дополнений' ) ) . '</li>'
			. '<li><b>' . $adventures . '</b> ' . esc_html( self::plural( $adventures, 'приключение', 'приключения', 'приключений' ) ) . '</li>'
			. '<li>с <b>' . $first . '</b> года</li>';
		return '<header class="hs-exp-band"><div class="td-container hs-exp-band__in"><div class="hs-exp-band__text">'
			. '<nav class="hs-exp-band__crumbs" aria-label="Вы здесь"><a href="' . esc_url( home_url( '/' ) ) . '">Главная</a><span class="hs-exp-band__sep" aria-hidden="true">›</span><span aria-current="page">Дополнения</span></nav>'
			. '<h1 class="hs-exp-band__title">Дополнения Hearthstone</h1>'
			. '<p class="hs-exp-band__desc">Все дополнения и приключения по годам с датами выхода. Выберите набор — откроются наши новости, колоды и гайды по нему.</p>'
			. '<ul class="hs-exp-band__stats">' . $stats . '</ul>'
			. '</div></div></header>';
	}

	/**
	 * Jump links to the year sections.
	 *
	 * @param array<int, list<array<string, mixed>>> $years Sets by year group.
	 */
	private static function years( array $years ): string {
		$links = '';
		foreach ( array_keys( $years ) as $year ) {
			$links .= '<li><a href="#' . esc_attr( self::anchor( $year ) ) . '">' . esc_html( HS_Expansions_Data::YEARS[ $year ][1] ) . '</a></li>';
		}
		return '<nav class="hs-exp-years" aria-label="Годы"><ul role="list">' . $links . '</ul></nav>';
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $count Number.
	 * @param string $one   Form for 1, 21 and so on.
	 * @param string $few   Form for 2–4, 22–24 and so on.
	 * @param string $many  Form for 0, 5–20 and so on.
	 */
	private static function plural( int $count, string $one, string $few, string $many ): string {
		$tens = $count % 100;
		$unit = $count % 10;
		if ( $tens >= 11 && $tens <= 14 ) {
			return $many;
		}
		if ( 1 === $unit ) {
			return $one;
		}
		return $unit >= 2 && $unit <= 4 ? $few : $many;
	}

	/**
	 * The heading band across the site's content width, then the Newspaper content frame.
	 *
	 * @param string $body Page markup.
	 * @param string $head Heading band.
	 */
	private static function frame( string $body, string $head ): string {
		return '<main id="hs-expansions" class="hs-exp">'
			. '<div class="td-container-wrap hs-exp-headwrap">' . $head . '</div>'
			. '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content"><div class="hs-exp-body">'
			. $body . '</div></div></div></div></div></main>';
	}
}
