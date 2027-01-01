<?php
/**
 * Hearthstone expansions: markup of /expansions/ and /battleground/seasons/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/masthead.php';

/**
 * Builds both galleries: the sets of HS_Expansions_Data and the seasons of HS_Expansions_Seasons,
 * drawn the same way. Every value is escaped here; the result is printed as is by template.php.
 */
final class HS_Expansions_Render {

	/**
	 * Cards printed with immediate images: the first row on a wide screen. The others keep the
	 * browser's lazy loading, which starts a screen or two ahead of the reader.
	 */
	private const EAGER = 3;

	/** Mark between breadcrumbs. */
	private const SEPARATOR = '<span class="hs-exp-band__sep" aria-hidden="true">›</span>';

	/** Immediate image: WP Rocket leaves it alone (loading="eager" and data-no-lazy exclude it). */
	private const NOW = ' loading="eager" data-no-lazy="1"';

	/** Image the browser loads when the reader comes near it. */
	private const LATER = ' loading="lazy"';

	/** Word joiner: the quotes never wrap away from the name they enclose. */
	private const JOIN = "\u{2060}";

	/**
	 * The expansions page inside the Newspaper content frame: sets by Hearthstone year.
	 *
	 * @param array<string, string> $links Site tag address by tag slug; a set or extra set without one is not a link.
	 */
	public static function page( array $links ): string {
		$groups = array();
		foreach ( HS_Expansions_Data::by_year() as $year => $sets ) {
			list( $title, $span ) = HS_Expansions_Data::YEARS[ $year ];
			$groups[]             = array(
				'year'  => $year,
				'title' => $title,
				'span'  => $span,
				'sets'  => $sets,
			);
		}
		return self::gallery( $groups, $links, self::masthead_sets() );
	}

	/**
	 * The Battlegrounds seasons page: seasons by the calendar year they started in.
	 *
	 * @param array<string, string> $links Site tag address by tag slug; a season without one is not a link.
	 */
	public static function seasons_page( array $links ): string {
		$groups = array();
		foreach ( HS_Expansions_Seasons::by_year() as $year => $sets ) {
			$groups[] = array(
				'year'  => $year,
				'title' => (string) $year,
				'span'  => '',
				'sets'  => $sets,
			);
		}
		return self::gallery( $groups, $links, self::masthead_seasons() );
	}

	/**
	 * Year links, then one section per year group with its cards.
	 *
	 * @param list<array{year: int, title: string, span: string, sets: list<array<string, mixed>>}> $groups Year groups, newest first.
	 * @param array<string, string>                                                                 $links  Site tag address by tag slug.
	 * @param string                                                                                $head   Heading band.
	 */
	private static function gallery( array $groups, array $links, string $head ): string {
		$sections = '';
		$nav      = '';
		$index    = 0;
		foreach ( $groups as $group ) {
			$cards = '';
			foreach ( $group['sets'] as $set ) {
				$extra  = null === $set['extra'] ? '' : ( $links[ $set['extra']['tag'] ] ?? '' );
				$cards .= self::card( $set, $links[ $set['tag'] ] ?? '', $index < self::EAGER, $extra );
				++$index;
			}
			$anchor    = self::anchor( $group['year'] );
			$span      = '' === $group['span'] ? '' : ' <span class="hs-exp-year__span">' . esc_html( $group['span'] ) . '</span>';
			$sections .= '<section class="hs-exp-year" id="' . esc_attr( $anchor ) . '" aria-labelledby="' . esc_attr( $anchor ) . '-title">'
				. '<h2 class="hs-exp-year__title" id="' . esc_attr( $anchor ) . '-title">' . esc_html( $group['title'] ) . $span . '</h2>'
				. '<ul class="hs-exp-grid" role="list">' . $cards . '</ul></section>';
			$nav      .= '<li><a href="#' . esc_attr( $anchor ) . '">' . esc_html( '' === $group['span'] ? $group['title'] : $group['span'] ) . '</a></li>';
		}
		return self::frame( '<nav class="hs-exp-years" aria-label="Годы"><ul role="list">' . $nav . '</ul></nav>' . $sections, $head );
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
		$art     = '<img class="hs-exp-card__art" src="' . esc_url( $base . ( $set['image'] ?? 'art/' . $slug . '.webp' ) ) . '" alt="" width="' . (int) $set['art'][0] . '" height="' . (int) $set['art'][1] . '" decoding="async"' . $loading . '>';
		$icon    = is_array( $set['icon'] ?? null )
			? '<img class="hs-exp-card__icon" src="' . esc_url( $base . $set['icon'][0] ) . '" alt="" width="' . (int) $set['icon'][1] . '" height="' . (int) $set['icon'][2] . '" decoding="async"' . $loading . '>'
			: '';
		$logo    = is_array( $set['logo'] )
			? '<h3 class="hs-exp-card__name"><img class="hs-exp-card__logo" src="' . esc_url( $base . 'logos/' . $slug . '.webp' ) . '" alt="' . esc_attr( (string) $set['name'] ) . '" width="' . (int) $set['logo'][0] . '" height="' . (int) $set['logo'][1] . '" decoding="async"' . $loading . '></h3>'
			: '<h3 class="hs-exp-card__name"><span class="hs-exp-card__logo hs-exp-card__wordmark">' . $icon
				. '<span class="hs-exp-card__title">' . esc_html( (string) $set['name'] ) . '</span></span></h3>';
		$meta    = '<p class="hs-exp-card__meta"><span class="hs-exp-card__kind">' . esc_html( $set['label'] ?? HS_Expansions_Data::KINDS[ $set['kind'] ] ?? '' ) . '</span> '
			. '<time class="hs-exp-card__date" datetime="' . esc_attr( (string) $set['date'] ) . '">' . esc_html( HS_Expansions_Data::day( (string) $set['date'] ) ) . '</time></p>';
		$inner   = $art . '<span class="hs-exp-card__shade" aria-hidden="true"></span>' . $logo . $meta;
		$card    = '' === $link
			? '<div class="hs-exp-card__in">' . $inner . '</div>'
			: '<a class="hs-exp-card__in" href="' . esc_url( $link ) . '">' . $inner . '</a>';
		$extra   = is_array( $set['extra'] ?? null ) ? self::extra( $set, $extra_link, $eager ) : '';
		return '<li class="hs-exp-card' . ( '' === $extra ? '' : ' has-extra' ) . '">' . $card . $extra . '</li>';
	}

	/**
	 * Mini-set ribbons name the kind. Class sets only have English ribbons, so show the Russian
	 * expansion logo and the kind as text over the original announcement art.
	 *
	 * @param array<string, mixed> $set   Expansion with its extra set.
	 * @param string               $link  Address of the extra set's site tag, or ''.
	 * @param bool                 $eager Whether its images load right away.
	 */
	private static function extra( array $set, string $link, bool $eager ): string {
		$extra   = $set['extra'];
		$slug    = (string) $set['slug'];
		$kind    = HS_Expansions_Data::EXTRA_KINDS[ $extra['kind'] ] ?? '';
		$class   = 'class' === $extra['kind'] && is_array( $set['logo'] );
		$folder  = $class ? 'logos/' : 'mini-logos/';
		$size    = $class ? $set['logo'] : $extra['logo'];
		$label   = $class ? '<span class="hs-exp-mini__kind">' . esc_html( $kind ) . '</span> ' : '';
		$loading = $eager ? self::NOW : self::LATER;
		$base    = plugin_dir_url( __FILE__ );
		$inner   = '<img class="hs-exp-mini__art" src="' . esc_url( $base . 'mini/' . $slug . '.webp' ) . '" alt="" width="' . HS_Expansions_Data::MINI_ART[0] . '" height="' . HS_Expansions_Data::MINI_ART[1] . '" decoding="async"' . $loading . '>'
			. '<span class="hs-exp-mini__shade" aria-hidden="true"></span>'
			. '<span class="hs-exp-mini__badge"><img class="hs-exp-mini__logo" src="' . esc_url( $base . $folder . $slug . '.webp' ) . '" alt="' . esc_attr( $class ? '' : $kind ) . '" width="' . (int) $size[0] . '" height="' . (int) $size[1] . '" decoding="async"' . $loading . '></span>'
			. ' <span class="hs-exp-mini__text">' . $label . '<span class="hs-exp-mini__name">' . esc_html( '«' . self::JOIN . $extra['name'] . self::JOIN . '»' ) . '</span> '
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
	 * Header art of a page, the largest image of its first screen: the newest set's or season's band.
	 *
	 * @param string $page sets or seasons.
	 * @return array{src: string, srcset: string, sizes: string, width: int, height: int, focus: int}|null
	 */
	public static function band_art( string $page ): ?array {
		$first = 'seasons' === $page ? HS_Expansions_Seasons::sets()[0] : HS_Expansions_Data::sets()[0];
		return HS_Expansions_Band::image( $first['slug'] );
	}

	/** Patch archive in the same frame as the seasons. */
	public static function patches_page(): string {
		$entry = HS_Patch_Archive::current();
		$trail = $entry ? '<a href="' . esc_url( home_url( '/patches/' ) ) . '">Патчи</a>' : '<span aria-current="page">Патчи</span>';
		$head  = '<header class="hp-banner"><div class="td-container"><nav class="hs-exp-band__crumbs" aria-label="Вы здесь"><a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>' . self::SEPARATOR . $trail
			. ( $entry ? self::SEPARATOR . '<span aria-current="page">' . esc_html( $entry['name'] ) . '</span>' : '' ) . '</nav>';
		if ( $entry ) {
			$head .= '<img src="' . esc_url( plugin_dir_url( __FILE__ ) . HS_Patch_Archive::picture( $entry['cover'][0] ) ) . '" alt="" width="' . (int) $entry['cover'][1] . '" height="' . (int) $entry['cover'][2] . '" fetchpriority="high"' . self::NOW . '>';
			$head .= '<div><h1>Патч <strong>' . esc_html( $entry['name'] ) . '</strong></h1><time datetime="' . esc_attr( $entry['date'] ) . '">' . esc_html( HS_Expansions_Data::day( $entry['date'] ) ) . '</time></div>';
		} else {
			$art = HS_Section_Masthead::head_art( 'patches' );
			if ( null !== $art ) {
				$head .= '<img class="hp-banner__own" src="' . esc_url( $art['src'] ) . '" srcset="' . esc_attr( $art['srcset'] ) . '" sizes="' . esc_attr( $art['sizes'] ) . '" alt="" width="960" height="260" fetchpriority="high"' . self::NOW . '>';
			}
			$head .= '<h1>Патчи Hearthstone</h1>';
		}
		$head .= '</div></header>';
		return self::frame( HS_Patch_Archive::render(), $head );
	}

	/** Heading band of the expansions page: crumbs, title, one line and the counts. */
	private static function masthead_sets(): string {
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
		return self::band(
			array( array( 'Дополнения', '' ) ),
			'Дополнения Hearthstone',
			'Все дополнения, приключения и мини-наборы по годам с датами выхода. Выберите набор — откроются наши новости, колоды и гайды по нему.',
			$stats,
			self::band_art( 'sets' )
		);
	}

	/** Heading band of the seasons page: crumbs through the Battlegrounds rubric, title, one line and the counts. */
	private static function masthead_seasons(): string {
		$seasons  = count( array_filter( HS_Expansions_Seasons::sets(), static fn( array $set ): bool => 'season' === $set['kind'] ) );
		$crumbs   = array();
		$category = get_category_by_slug( 'polya-srazhenij' );
		if ( $category instanceof WP_Term ) {
			$crumbs[] = array( $category->name, (string) get_category_link( $category ) );
		}
		$crumbs[] = array( 'Сезоны', '' );
		$stats    = '<li><b>' . $seasons . '</b> ' . esc_html( self::plural( $seasons, 'сезон', 'сезона', 'сезонов' ) ) . '</li>'
			. '<li>режим с <b>2019</b> года</li>';
		return self::band(
			$crumbs,
			'Сезоны Полей сражений',
			'Все сезоны Полей сражений с датами начала и время до сезонов — с запуска режима в 2019 году. Выберите сезон — откроются наши статьи о нём.',
			$stats,
			self::band_art( 'seasons' )
		);
	}

	/**
	 * Heading band in the style of the site's category pages: the page's art on the right, crumbs,
	 * title, one line and the counts.
	 *
	 * @param list<array{0: string, 1: string}> $crumbs Crumbs after «Главная»: label and address ('' for the current page).
	 * @param string                            $title  Page heading.
	 * @param string                            $desc   One line under it.
	 * @param string                            $stats  Escaped counter items.
	 * @param array<string, mixed>|null         $art    Header art from HS_Expansions_Band::image(), or null.
	 */
	private static function band( array $crumbs, string $title, string $desc, string $stats, ?array $art ): string {
		$trail = '<a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>';
		foreach ( $crumbs as list( $label, $url ) ) {
			$trail .= self::SEPARATOR
				. ( '' === $url ? '<span aria-current="page">' . esc_html( $label ) . '</span>' : '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' );
		}
		$image = null === $art ? '' : '<img class="hs-exp-band__art" src="' . esc_url( (string) $art['src'] ) . '" srcset="' . esc_attr( (string) $art['srcset'] ) . '" sizes="' . esc_attr( (string) $art['sizes'] ) . '" alt="" width="' . (int) $art['width'] . '" height="' . (int) $art['height'] . '" fetchpriority="high" decoding="async"' . self::NOW . '>';
		return '<header class="hs-exp-band">' . $image . '<div class="td-container hs-exp-band__in"><div class="hs-exp-band__text">'
			. '<nav class="hs-exp-band__crumbs" aria-label="Вы здесь">' . $trail . '</nav>'
			. '<h1 class="hs-exp-band__title">' . esc_html( $title ) . '</h1>'
			. '<p class="hs-exp-band__desc">' . esc_html( $desc ) . '</p>'
			. '<ul class="hs-exp-band__stats">' . $stats . '</ul>'
			. '</div></div></header>';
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
