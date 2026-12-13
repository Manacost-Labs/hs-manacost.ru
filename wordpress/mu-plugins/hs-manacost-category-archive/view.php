<?php
/**
 * Markup of category pages. Every value is escaped here.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the header, tabs and article list from the arrays built by HS_Category_Archive_Data.
 */
final class HS_Category_Archive_View {

	/** Rows a hub page needs before the two cards under the lead card appear; shorter lists stay plain rows. */
	public const CARDS_MIN_ROWS = 6;

	private const ICON_DOC  = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 1h7l3 3v11H3V1zm6 1v3h3L9 2zM5 7h6v1H5V7zm0 2.5h6v1H5v-1zM5 12h4v1H5v-1z"/></svg>';
	private const ICON_UP   = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M1 12l4.5-4.5 3 3L13 6V9h1.5V3.5H9V5h2.9L8.5 8.4l-3-3L0 10.9z"/></svg>';
	private const ICON_CAL  = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4 0h1.5v2h5V0H12v2h3v14H1V2h3V0zm-1.5 6v8.5h11V6h-11zm2 1.5h2.5V10H4.5V7.5z"/></svg>';
	private const ICON_EYE  = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 3C4.4 3 1.7 5.4.6 8c1.1 2.6 3.8 5 7.4 5s6.3-2.4 7.4-5C14.3 5.4 11.6 3 8 3zm0 8.2A3.2 3.2 0 118 4.8a3.2 3.2 0 010 6.4zM8 6.3A1.7 1.7 0 108 9.7 1.7 1.7 0 008 6.3z"/></svg>';
	private const ICON_LOCK = '<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2.5 4V3a2.5 2.5 0 015 0v1H8.5v6h-7V4h1zm1 0h3V3a1.5 1.5 0 00-3 0v1z"/></svg>';

	/**
	 * Tier lists use the category masthead with a sample summary in place of article counters.
	 *
	 * @param string                            $title  Page title.
	 * @param list<array{0: string, 1: string}> $trail  Breadcrumbs from the page schema.
	 * @param non-empty-array<int, string>      $images Banner URLs keyed by width, smallest first.
	 * @param array<int, string>                $facts  Statistics of the selected sample.
	 * @param int                               $height Height of the smallest banner in pixels.
	 */
	public static function tier_list_head( string $title, array $trail, array $images, array $facts, int $height = 315 ): string {
		$crumbs = array();
		foreach ( $trail as $index => list( $name, $url ) ) {
			$crumbs[] = array(
				'label' => $name,
				'url'   => array_key_last( $trail ) === $index ? '' : $url,
			);
		}
		$small   = array_key_first( $images );
		$sources = array();
		foreach ( $images as $width => $image ) {
			$sources[] = esc_url( $image ) . ' ' . (int) $width . 'w';
		}
		$page = array(
			'title'  => $title,
			'crumbs' => $crumbs,
			'crest'  => '',
			'art'    => array(
				'kind'   => 'wide',
				'src'    => $images[ $small ],
				'srcset' => implode( ', ', $sources ),
				'sizes'  => '(max-width: 767px) 100vw, 78vw',
				'focus'  => 50,
				'width'  => $small,
				'height' => $height,
			),
		);
		$html = '<div class="hs-cat td-container-wrap">' . self::heading( $page, true );
		if ( $facts ) {
			$html .= '<ul class="hs-cat-head__stats">';
			foreach ( $facts as $fact ) {
				$html .= '<li>' . esc_html( $fact ) . '</li>';
			}
			$html .= '</ul>';
		}
		return $html . '</div></div></section></div>';
	}

	/**
	 * Open the shared masthead through the title row.
	 *
	 * @param array<string, mixed> $page  Art, breadcrumbs, crest and title.
	 * @param bool                 $eager Keep the tier list banner out of lazy loading.
	 */
	private static function heading( array $page, bool $eager = false ): string {
		$art   = $page['art'];
		$html  = '<section class="hs-cat-head hs-cat-head--' . esc_attr( $art['kind'] ) . '">';
		$html .= '<img class="hs-cat-head__art" src="' . esc_url( $art['src'] ) . '"'
			. ( '' !== $art['srcset'] ? ' srcset="' . esc_attr( $art['srcset'] ) . '" sizes="' . esc_attr( $art['sizes'] ) . '"' : '' )
			. ( 'wide' === $art['kind'] && 50 !== $art['focus'] ? ' style="object-position:' . (int) $art['focus'] . '% 50%"' : '' )
			. ' width="' . (int) $art['width'] . '" height="' . (int) $art['height'] . '" alt=""'
			. ( $eager ? ' loading="eager"' : '' )
			. ' fetchpriority="high" decoding="async" data-no-lazy="1">';
		$html .= '<div class="td-container hs-cat-head__in"><div class="hs-cat-head__text">' . self::crumbs( $page['crumbs'] );
		// The class crest sits in the title line, so crumbs, description and counters share the page's left edge.
		$crest = '' !== $page['crest'] ? '<img class="hs-cat-head__crest" src="' . esc_url( $page['crest'] ) . '" width="56" height="56" alt="" data-no-lazy="1">' : '';
		$html .= '<div class="hs-cat-head__titlerow">' . $crest . '<h1 class="hs-cat-head__title">' . esc_html( $page['title'] ) . '</h1></div>';
		return $html;
	}

	/**
	 * Header: art, breadcrumbs, title, description, counters and rubric tabs.
	 *
	 * @param array<string, mixed> $page Page model from HS_Category_Archive::page_model().
	 */
	public static function head( array $page ): string {
		$stats = $page['stats'];
		$html  = self::heading( $page );
		if ( '' !== $page['description'] ) {
			$html .= '<p class="hs-cat-head__desc">' . esc_html( $page['description'] ) . '</p>';
		}
		if ( ! empty( $page['cta'] ) ) {
			$html .= '<p class="hs-cat-head__cta"><a class="hs-cat-head__btn" href="' . esc_url( $page['cta']['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $page['cta']['label'] ) . '</a>'
				. '<span class="hs-cat-head__note">' . esc_html( $page['cta']['note'] ) . '</span></p>';
		}
		$html .= '<ul class="hs-cat-head__stats">';
		// Unit of the total in three plural forms; deck pages count decks, not articles.
		$unit  = $stats['unit'] ?? array( 'материал', 'материала', 'материалов' );
		$html .= '<li>' . self::ICON_DOC . '<b>' . esc_html( number_format_i18n( $stats['total'] ) ) . '</b> ' . esc_html( self::plural( $stats['total'], $unit[0], $unit[1], $unit[2] ) ) . '</li>';
		if ( $stats['recent'] >= 3 ) {
			$html .= '<li>' . self::ICON_UP . '<b>' . esc_html( number_format_i18n( $stats['recent'] ) ) . '</b> за 30 дней</li>';
		}
		if ( $stats['latest'] > 0 ) {
			$html .= '<li>' . self::ICON_CAL . 'обновлено <b>' . esc_html( self::date( $stats['latest'], $page['now'] ) ) . '</b></li>';
		}
		// Sponsor line from «Реклама → Рекламные места»; empty unless a creative is live.
		$html .= '</ul>' . (string) apply_filters( 'hs_ad_slot_html', '', 'category_head' ) . '</div></div></section>';
		return '<div class="hs-cat td-container-wrap">' . $html . self::tabs( $page['tabs'], $page['crest_base'], $page['tabs_label'] ?? 'Рубрики', $page['crest_label'] ?? '' ) . '</div>';
	}

	/**
	 * Article list with month groups, the sort switch, «Показать ещё» and page numbers.
	 *
	 * @param array<string, mixed> $page Page model.
	 */
	public static function listing( array $page ): string {
		$popular = 'popular' === $page['sort'];
		$html    = '<div class="hs-cat-list" data-hs-cat-list>';
		$html   .= '<div class="hs-cat-list__bar"><nav class="hs-cat-sort" aria-label="Порядок материалов">'
			. '<a href="' . esc_url( $page['sort_urls']['new'] ) . '"' . ( $popular ? '' : ' aria-current="page"' ) . '>Новые</a>'
			. '<a href="' . esc_url( $page['sort_urls']['popular'] ) . '" rel="nofollow"' . ( $popular ? ' aria-current="page"' : '' ) . '>Популярные</a>'
			. '</nav><span class="hs-cat-list__note">' . ( $popular ? 'по просмотрам за всё время' : 'сначала свежие' ) . '</span></div>';

		if ( array() === $page['rows'] ) {
			$html .= '<p class="hs-cat-list__empty">' . esc_html( $page['empty'] ?? 'В этой рубрике пока нет материалов.' ) . '</p>';
		}
		$rows = $page['rows'];
		if ( ! empty( $page['lead'] ) && ! $popular && 1 === $page['paged'] && array() !== $rows ) {
			// Hub pages open with the newest material as a large card and the next two as smaller cards;
			// page 2 continues with ordinary rows.
			$html .= '<div class="hs-cat-top">' . self::row( array_shift( $rows ), $page['now'], true );
			$cards = array_splice( $rows, 0, count( $page['rows'] ) >= self::CARDS_MIN_ROWS ? 2 : 0 );
			if ( array() !== $cards ) {
				$html .= '<div class="hs-cat-top__cards">' . implode( '', array_map( static fn( array $row ): string => self::card( $row, $page['now'] ), $cards ) ) . '</div>';
			}
			$html .= '</div>';
		}
		$month = '';
		$shown = 0;
		foreach ( $rows as $row ) {
			if ( ! $popular && $row['time'] > 0 ) {
				$key = wp_date( 'Y-m', $row['time'] );
				if ( $key !== $month ) {
					$month = (string) $key;
					$html .= '<div class="hs-cat-month" data-month="' . esc_attr( $month ) . '">' . esc_html( self::month( $row['time'] ) ) . '</div>';
				}
			}
			$html .= self::row( $row, $page['now'] );
			// A partner entry in third place on the first page; «Показать ещё» copies only article rows.
			if ( 2 === ++$shown && 1 === $page['paged'] ) {
				$html .= (string) apply_filters( 'hs_ad_slot_html', '', 'category_row' );
			}
		}
		$html .= '</div>';

		if ( '' !== $page['next_url'] ) {
			$html .= '<div class="hs-cat-more"><button type="button" class="hs-cat-more__btn" data-next="' . esc_url( $page['next_url'] ) . '" hidden>Показать ещё</button>'
				. '<p class="hs-cat-more__status" role="status" aria-live="polite"></p></div>';
		}
		return $html . self::pages( $page['page_links'], $page['paged'], $page['max_pages'] );
	}

	/**
	 * One article row.
	 *
	 * @param array<string, mixed> $row  Row from HS_Category_Archive_Data::rows().
	 * @param int                  $now  Current Unix time.
	 * @param bool                 $lead Large first card of a hub page: an h2 title in a wider layout.
	 */
	public static function row( array $row, int $now, bool $lead = false ): string {
		$labels = '';
		if ( $row['vip'] ) {
			$labels .= '<span class="hs-cat-lb hs-cat-lb--vip">' . self::ICON_LOCK . 'VIP</span>';
		} elseif ( $row['new'] ) {
			$labels .= '<span class="hs-cat-lb hs-cat-lb--new">Новое</span>';
		}
		$thumb_labels = $labels;
		if ( isset( $row['rubrics'][0] ) ) {
			$thumb_labels .= '<span class="hs-cat-lb">' . esc_html( $row['rubrics'][0]['label'] ) . '</span>';
		}

		$image = '' !== $row['image'] ? $row['image'] : '<span class="hs-cat-row__noimg"></span>';
		$html  = '<article class="hs-cat-row' . ( $lead ? ' hs-cat-lead' : '' ) . '">';
		$html .= '<a class="hs-cat-row__thumb" href="' . esc_url( $row['url'] ) . '" tabindex="-1" aria-hidden="true">' . $image
			. ( '' !== $thumb_labels ? '<span class="hs-cat-row__labels">' . $thumb_labels . '</span>' : '' ) . '</a>';
		$html .= '<div class="hs-cat-row__body">';
		if ( '' !== $labels ) {
			$html .= '<div class="hs-cat-row__mlabels">' . $labels . '</div>';
		}
		$tag   = $lead ? 'h2' : 'h3';
		$html .= '<' . $tag . ' class="hs-cat-row__title"><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a></' . $tag . '>';
		if ( '' !== $row['excerpt'] ) {
			$html .= '<p class="hs-cat-row__ex">' . esc_html( $row['excerpt'] ) . '</p>';
		}
		$html .= '<div class="hs-cat-row__meta">';
		if ( $row['time'] > 0 ) {
			$html .= '<time datetime="' . esc_attr( gmdate( 'c', $row['time'] ) ) . '">' . esc_html( self::date( $row['time'], $now ) ) . '</time>';
		}
		if ( $row['views'] > 0 ) {
			$html .= '<span class="hs-cat-row__views">' . self::ICON_EYE . '<span class="screen-reader-text">Просмотры: </span>' . esc_html( self::views( $row['views'] ) ) . '</span>';
		}
		foreach ( $row['rubrics'] as $rubric ) {
			$html .= '<a class="hs-cat-row__rubric" href="' . esc_url( $rubric['url'] ) . '">' . esc_html( $rubric['label'] ) . '</a>';
		}
		return $html . '</div></div></article>';
	}

	/**
	 * Smaller card under the lead card: image on top, title and date.
	 *
	 * @param array<string, mixed> $row Row from HS_Category_Archive_Data::rows().
	 * @param int                  $now Current Unix time.
	 */
	public static function card( array $row, int $now ): string {
		$labels = $row['vip'] ? '<span class="hs-cat-lb hs-cat-lb--vip">' . self::ICON_LOCK . 'VIP</span>' : ( $row['new'] ? '<span class="hs-cat-lb hs-cat-lb--new">Новое</span>' : '' );
		if ( isset( $row['rubrics'][0] ) ) {
			$labels .= '<span class="hs-cat-lb">' . esc_html( $row['rubrics'][0]['label'] ) . '</span>';
		}
		$image = '' !== $row['image'] ? $row['image'] : '<span class="hs-cat-row__noimg"></span>';
		$html  = '<article class="hs-cat-card"><a class="hs-cat-row__thumb" href="' . esc_url( $row['url'] ) . '" tabindex="-1" aria-hidden="true">' . $image
			. ( '' !== $labels ? '<span class="hs-cat-row__labels">' . $labels . '</span>' : '' ) . '</a>';
		$html .= '<h3 class="hs-cat-card__title"><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a></h3><div class="hs-cat-row__meta">';
		if ( $row['time'] > 0 ) {
			$html .= '<time datetime="' . esc_attr( gmdate( 'c', $row['time'] ) ) . '">' . esc_html( self::date( $row['time'], $now ) ) . '</time>';
		}
		if ( $row['views'] > 0 ) {
			$html .= '<span class="hs-cat-row__views">' . self::ICON_EYE . '<span class="screen-reader-text">Просмотры: </span>' . esc_html( self::views( $row['views'] ) ) . '</span>';
		}
		return $html . '</div></article>';
	}

	/**
	 * Sidebar block of a hub page: the VIP offer or the newest decks of the mode.
	 *
	 * @param array<string, mixed> $aside      Block model from HS_Category_Archive_Hubs.
	 * @param string               $crest_base Crest directory URL.
	 * @param int                  $now        Current Unix time.
	 */
	public static function aside( array $aside, string $crest_base, int $now ): string {
		$kind = $aside['kind'] ?? '';
		if ( 'vip' === $kind ) {
			return self::offer( $aside );
		}
		return 'decks' === $kind && array() !== $aside['decks'] ? self::decks( $aside, $crest_base, $now ) : '';
	}

	/**
	 * «Что внутри VIP» with the subscription button.
	 *
	 * @param array<string, mixed> $offer Result of HS_Category_Archive_Hubs::vip_offer().
	 */
	private static function offer( array $offer ): string {
		$list = '';
		foreach ( $offer['items'] as $item ) {
			$list .= '<li>' . ( $item['n'] > 0 ? '<b class="hs-cat-offer__n">' . esc_html( number_format_i18n( $item['n'] ) ) . '</b> ' : '' )
				. '<span class="hs-cat-offer__label">' . esc_html( $item['label'] ) . '</span><span class="hs-cat-offer__text">' . esc_html( $item['text'] ) . '</span></li>';
		}
		return '<section class="hs-cat-aside hs-cat-offer" aria-labelledby="hs-cat-offer-title"><h2 class="hs-cat-offer__title" id="hs-cat-offer-title">' . self::ICON_LOCK . 'Что внутри VIP</h2>'
			. '<ul class="hs-cat-offer__list">' . $list . '</ul>'
			. '<a class="hs-cat-offer__btn" href="' . esc_url( $offer['cta']['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $offer['cta']['label'] ) . '</a>'
			. '<p class="hs-cat-offer__note">' . esc_html( $offer['cta']['note'] ) . '</p></section>';
	}

	/**
	 * «Свежие колоды» with links to the deck feed and statistics.
	 *
	 * @param array<string, mixed> $block      Deck block model.
	 * @param string               $crest_base Crest directory URL.
	 * @param int                  $now        Current Unix time.
	 */
	private static function decks( array $block, string $crest_base, int $now ): string {
		$list = '';
		foreach ( $block['decks'] as $deck ) {
			$list .= '<li>' . self::deck_row( $deck, $crest_base, $now ) . '</li>';
		}
		$more = '';
		foreach ( $block['links'] as $i => $link ) {
			$local = str_starts_with( $link[2], '/' );
			$label = 0 === $i && $block['total'] > 0 ? $link[0] . ' · ' . number_format_i18n( $block['total'] ) : $link[0];
			$more .= '<a class="hs-cat-decks__more' . ( 0 === $i ? ' hs-cat-decks__more--main' : '' ) . '" href="' . esc_url( $local ? home_url( $link[2] ) : $link[2] ) . '"' . ( $local ? '' : ' target="_blank" rel="noopener"' ) . '>'
				. esc_html( $label ) . ' <span aria-hidden="true">' . ( $local ? '→' : '↗' ) . '</span></a>';
		}
		return '<section class="hs-cat-aside hs-cat-decks" aria-labelledby="hs-cat-decks-title"><h2 class="hs-cat-decks__title" id="hs-cat-decks-title">Свежие колоды</h2>'
			. '<ul class="hs-cat-decks__list">' . $list . '</ul>' . $more . '</section>';
	}

	/**
	 * One deck: class crest, name, win rate, games, dust and date.
	 *
	 * @param array{title: string, url: string, class: string, dust: int, wins: int, losses: int, time: int} $deck       Deck.
	 * @param string                                                                                         $crest_base Crest directory URL.
	 * @param int                                                                                            $now        Current Unix time.
	 */
	private static function deck_row( array $deck, string $crest_base, int $now ): string {
		$games = $deck['wins'] + $deck['losses'];
		$meta  = array();
		if ( $games > 0 ) {
			$meta[] = '<b>' . esc_html( number_format_i18n( round( 100 * $deck['wins'] / $games, 1 ), 1 ) ) . '%</b> побед · ' . esc_html( number_format_i18n( $games ) ) . ' ' . esc_html( self::plural( $games, 'игра', 'игры', 'игр' ) );
		}
		if ( $deck['dust'] > 0 ) {
			$meta[] = esc_html( number_format_i18n( $deck['dust'] ) ) . ' пыли';
		}
		$crest = '' !== $deck['class']
			? '<img class="hs-cat-deck__crest" src="' . esc_url( $crest_base . $deck['class'] . '.webp' ) . '" width="32" height="32" alt="" loading="lazy" data-no-lazy="1">'
			: '<span class="hs-cat-deck__crest"></span>';
		$date  = $deck['time'] > 0 ? '<time class="hs-cat-deck__date" datetime="' . esc_attr( gmdate( 'c', $deck['time'] ) ) . '">' . esc_html( self::date( $deck['time'], $now ) ) . '</time>' : '';
		return '<a class="hs-cat-deck" href="' . esc_url( $deck['url'] ) . '">' . $crest . '<span class="hs-cat-deck__body"><span class="hs-cat-deck__name">' . esc_html( $deck['title'] ) . '</span>'
			. '<span class="hs-cat-deck__meta">' . implode( ' · ', $meta ) . '</span></span>' . $date . '</a>';
	}

	/**
	 * Shortcut cards above the hub list: decks, statistics.
	 *
	 * @param list<array{0: string, 1: string, 2: string}> $links Title, text and URL; a URL starting with / stays on the site.
	 */
	public static function links( array $links ): string {
		if ( array() === $links ) {
			return '';
		}
		$html = '';
		foreach ( $links as $link ) {
			$local = str_starts_with( $link[2], '/' );
			$url   = $local ? home_url( $link[2] ) : $link[2];
			$html .= '<li><a class="hs-cat-link" href="' . esc_url( $url ) . '"' . ( $local ? '' : ' target="_blank" rel="noopener"' ) . '>'
				. '<b class="hs-cat-link__title">' . esc_html( $link[0] ) . '</b><span class="hs-cat-link__text">' . esc_html( $link[1] ) . '</span>'
				. '<span class="hs-cat-link__go" aria-hidden="true">' . ( $local ? '→' : '↗' ) . '</span></a></li>';
		}
		return '<nav class="hs-cat-links" aria-label="Разделы"><ul>' . $html . '</ul></nav>';
	}

	/**
	 * Short view counter: 950, 10,9 тыс., 1,2 млн.
	 *
	 * @param int $views Views.
	 */
	public static function views( int $views ): string {
		if ( $views >= 1000000 ) {
			return str_replace( '.', ',', (string) round( $views / 1000000, 1 ) ) . ' млн';
		}
		if ( $views >= 1000 ) {
			return str_replace( '.', ',', (string) round( $views / 1000, 1 ) ) . ' тыс.';
		}
		return (string) $views;
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $n    Number.
	 * @param string $one  1 материал.
	 * @param string $few  2 материала.
	 * @param string $many 5 материалов.
	 */
	public static function plural( int $n, string $one, string $few, string $many ): string {
		$m10  = $n % 10;
		$m100 = $n % 100;
		if ( 1 === $m10 && 11 !== $m100 ) {
			return $one;
		}
		return $m10 >= 2 && $m10 <= 4 && ( $m100 < 10 || $m100 >= 20 ) ? $few : $many;
	}

	/**
	 * «25 ноября», with the year when it is not the current one.
	 *
	 * @param int $time Unix time.
	 * @param int $now  Current Unix time.
	 */
	public static function date( int $time, int $now ): string {
		$same_year = wp_date( 'Y', $time ) === wp_date( 'Y', $now );
		return (string) wp_date( $same_year ? 'j F' : 'j F Y', $time );
	}

	/**
	 * Month group heading: «Ноябрь 2026».
	 *
	 * @param int $time Unix time.
	 */
	private static function month( int $time ): string {
		$names = array( 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь' );
		return $names[ (int) wp_date( 'n', $time ) - 1 ] . ' ' . wp_date( 'Y', $time );
	}

	/**
	 * Breadcrumbs.
	 *
	 * @param list<array{label: string, url: string}> $crumbs Trail.
	 */
	private static function crumbs( array $crumbs ): string {
		$parts = array();
		foreach ( $crumbs as $crumb ) {
			$parts[] = '' !== $crumb['url']
				? '<a href="' . esc_url( $crumb['url'] ) . '">' . esc_html( $crumb['label'] ) . '</a>'
				: '<span aria-current="page">' . esc_html( $crumb['label'] ) . '</span>';
		}
		return '<nav class="hs-cat-head__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-cat-head__sep" aria-hidden="true">›</span>', $parts ) . '</nav>';
	}

	/**
	 * Rubric tabs; class rubrics are shown as crests.
	 *
	 * @param list<array{label: string, url: string, count: int|null, current: bool, crest: string}> $tabs       Tabs.
	 * @param string                                                                                 $crest_base Crest directory URL.
	 * @param string                                                                                 $label      Accessible name of the tab strip.
	 * @param string                                                                                 $crests     Caption before the class crests (hub pages); empty for none.
	 */
	private static function tabs( array $tabs, string $crest_base, string $label, string $crests = '' ): string {
		if ( array() === $tabs ) {
			return '';
		}
		$html = '';
		foreach ( $tabs as $tab ) {
			$current = $tab['current'] ? ' aria-current="page"' : '';
			if ( '' !== $tab['crest'] && '' !== $crests ) {
				$html  .= '<span class="hs-cat-tabs__group" aria-hidden="true">' . esc_html( $crests ) . '</span>';
				$crests = '';
			}
			if ( '' !== $tab['crest'] ) {
				$html .= '<a class="hs-cat-tab hs-cat-tab--crest" href="' . esc_url( $tab['url'] ) . '" title="' . esc_attr( $tab['label'] ) . '"' . $current . '>'
					. '<img src="' . esc_url( $crest_base . $tab['crest'] . '.webp' ) . '" width="28" height="28" alt="' . esc_attr( $tab['label'] ) . '" loading="lazy" data-no-lazy="1"></a>';
				continue;
			}
			$count = null !== $tab['count'] ? '<span class="hs-cat-tab__n">' . esc_html( number_format_i18n( $tab['count'] ) ) . '</span>' : '';
			$html .= '<a class="hs-cat-tab" href="' . esc_url( $tab['url'] ) . '"' . $current . '>' . esc_html( $tab['label'] ) . $count . '</a>';
		}
		$html .= (string) apply_filters( 'hs_ad_slot_html', '', 'category_tab' );
		return '<nav class="hs-cat-tabs" aria-label="' . esc_attr( $label ) . '"><div class="td-container"><div class="hs-cat-tabs__scroll">' . $html . '</div></div></nav>';
	}

	/**
	 * Page numbers.
	 *
	 * @param string[] $links     Links from paginate_links().
	 * @param int      $paged     Current page.
	 * @param int      $max_pages Total pages.
	 */
	private static function pages( array $links, int $paged, int $max_pages ): string {
		if ( $max_pages < 2 ) {
			return '';
		}
		// no-prerender: category-archive.js swaps these pages in place, a prerender would load them twice.
		return '<nav class="hs-cat-pages no-prerender" aria-label="Страницы">' . implode( '', $links )
			. '<span class="hs-cat-pages__of">Страница ' . (int) $paged . ' из ' . (int) $max_pages . '</span></nav>';
	}
}
