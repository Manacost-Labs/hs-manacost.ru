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

	/** Word joiner: the quotes never wrap away from the name they enclose. */
	private const JOIN = "\u{2060}";

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param array<string, string> $links Site tag address by tag slug; a set or extra set without one is not a link.
	 */
	public static function page( array $links ): string {
		$years    = HS_Expansions_Data::by_year();
		$sections = '';
		$index    = 0;
		foreach ( $years as $year => $sets ) {
			$cards = '';
			foreach ( $sets as $set ) {
				$extra  = null === $set['extra'] ? '' : ( $links[ $set['extra']['tag'] ] ?? '' );
				$cards .= self::card( $set, $links[ $set['tag'] ] ?? '', $index < self::EAGER, $extra );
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
	 * One set: its art, the logo over it, the kind and the release day, then the card of its
	 * mini-set or class sets. A link to the site's tag of the set when there is one. A space
	 * separates the kind from the day (and a mini-set's logo, name and day from each other) so link
	 * names read «Дополнение 17 марта 2026» even without the stylesheet; the layout ignores it.
	 *
	 * @param array<string, mixed> $set        Set from HS_Expansions_Data::sets().
	 * @param string               $link       Address of its site tag, or ''.
	 * @param bool                 $eager      Whether its images load right away.
	 * @param string               $extra_link Address of its extra set's site tag, or ''.
	 */
	public static function card( array $set, string $link, bool $eager, string $extra_link = '' ): string {
		$slug    = (string) $set['slug'];
		$loading = $eager ? self::NOW : self::LATER;
		$base    = plugin_dir_url( __FILE__ );
		$art     = '<img class="hs-exp-card__art" src="' . esc_url( $base . 'art/' . $slug . '.webp' ) . '" alt="" width="' . (int) $set['art'][0] . '" height="' . (int) $set['art'][1] . '" decoding="async"' . $loading . '>';
		$logo    = is_array( $set['logo'] )
			? '<h3 class="hs-exp-card__name"><img class="hs-exp-card__logo" src="' . esc_url( $base . 'logos/' . $slug . '.webp' ) . '" alt="' . esc_attr( (string) $set['name'] ) . '" width="' . (int) $set['logo'][0] . '" height="' . (int) $set['logo'][1] . '" decoding="async"' . $loading . '></h3>'
			: '<h3 class="hs-exp-card__name"><span class="hs-exp-card__logo hs-exp-card__wordmark"><img class="hs-exp-card__icon" src="' . esc_url( $base . 'icons/' . $slug . '.svg' ) . '" alt="" width="64" height="64" decoding="async"' . $loading . '>'
				. '<span class="hs-exp-card__title">' . esc_html( (string) $set['name'] ) . '</span></span></h3>';
		$meta    = '<p class="hs-exp-card__meta"><span class="hs-exp-card__kind">' . esc_html( HS_Expansions_Data::KINDS[ $set['kind'] ] ?? '' ) . '</span> '
			. '<time class="hs-exp-card__date" datetime="' . esc_attr( (string) $set['date'] ) . '">' . esc_html( HS_Expansions_Data::day( (string) $set['date'] ) ) . '</time></p>';
		$inner   = $art . '<span class="hs-exp-card__shade" aria-hidden="true"></span>' . $logo . $meta;
		$card    = '' === $link
			? '<div class="hs-exp-card__in">' . $inner . '</div>'
			: '<a class="hs-exp-card__in" href="' . esc_url( $link ) . '">' . $inner . '</a>';
		$extra   = is_array( $set['extra'] ?? null ) ? self::extra( $set, $extra_link, $eager ) : '';
		return '<li class="hs-exp-card' . ( '' === $extra ? '' : ' has-extra' ) . '">' . $card . $extra . '</li>';
	}

	/**
	 * Card of the mini-set or class sets under an expansion: the announcement art, the set's own
	 * logo (its ribbon names the kind, so the image's text alternative is the kind), the name and the
	 * release day. A link to the extra set's own site tag when it has posts.
	 *
	 * @param array<string, mixed> $set   Expansion with its extra set.
	 * @param string               $link  Address of the extra set's site tag, or ''.
	 * @param bool                 $eager Whether its images load right away.
	 */
	private static function extra( array $set, string $link, bool $eager ): string {
		$extra   = $set['extra'];
		$slug    = (string) $set['slug'];
		$loading = $eager ? self::NOW : self::LATER;
		$base    = plugin_dir_url( __FILE__ );
		$inner   = '<img class="hs-exp-mini__art" src="' . esc_url( $base . 'mini/' . $slug . '.webp' ) . '" alt="" width="' . HS_Expansions_Data::MINI_ART[0] . '" height="' . HS_Expansions_Data::MINI_ART[1] . '" decoding="async"' . $loading . '>'
			. '<span class="hs-exp-mini__shade" aria-hidden="true"></span>'
			. '<span class="hs-exp-mini__badge"><img class="hs-exp-mini__logo" src="' . esc_url( $base . 'mini-logos/' . $slug . '.webp' ) . '" alt="' . esc_attr( HS_Expansions_Data::EXTRA_KINDS[ $extra['kind'] ] ?? '' ) . '" width="' . (int) $extra['logo'][0] . '" height="' . (int) $extra['logo'][1] . '" decoding="async"' . $loading . '></span>'
			. ' <span class="hs-exp-mini__text"><span class="hs-exp-mini__name">' . esc_html( '«' . self::JOIN . $extra['name'] . self::JOIN . '»' ) . '</span> '
			. '<time class="hs-exp-mini__date" datetime="' . esc_attr( $extra['date'] ) . '">' . esc_html( HS_Expansions_Data::day( $extra['date'] ) ) . '</time></span>';
		if ( '' === $link ) {
			return '<div class="hs-exp-mini">' . $inner . '</div>';
		}
		return '<a class="hs-exp-mini" href="' . esc_url( $link ) . '">' . $inner . '</a>';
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
		$expansions = count( array_filter( $sets, static fn( array $set ): bool => 'expansion' === $set['kind'] ) );
		$minis      = count( array_filter( $sets, static fn( array $set ): bool => 'mini' === ( $set['extra']['kind'] ?? '' ) ) );
		$dates      = array_column( $sets, 'date' );
		sort( $dates );
		$first = (int) substr( $dates[0] ?? '', 0, 4 );
		$stats = '<li><b>' . $expansions . '</b> ' . esc_html( self::plural( $expansions, 'дополнение', 'дополнения', 'дополнений' ) ) . '</li>'
			. '<li><b>' . $adventures . '</b> ' . esc_html( self::plural( $adventures, 'приключение', 'приключения', 'приключений' ) ) . '</li>'
			. '<li><b>' . $minis . '</b> ' . esc_html( self::plural( $minis, 'мини-набор', 'мини-набора', 'мини-наборов' ) ) . '</li>'
			. '<li>с <b>' . $first . '</b> года</li>';
		return '<header class="hs-exp-band"><div class="td-container hs-exp-band__in"><div class="hs-exp-band__text">'
			. '<nav class="hs-exp-band__crumbs" aria-label="Вы здесь"><a href="' . esc_url( home_url( '/' ) ) . '">Главная</a><span class="hs-exp-band__sep" aria-hidden="true">›</span><span aria-current="page">Дополнения</span></nav>'
			. '<h1 class="hs-exp-band__title">Дополнения Hearthstone</h1>'
			. '<p class="hs-exp-band__desc">Все дополнения, приключения и мини-наборы по годам с датами выхода. Выберите набор — откроются наши новости, колоды и гайды по нему.</p>'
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
