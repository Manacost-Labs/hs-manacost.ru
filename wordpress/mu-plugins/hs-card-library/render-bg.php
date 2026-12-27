<?php
/**
 * Card library: Battlegrounds pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Overview, kind lists and card pages of the Battlegrounds library. Minion grids defer comparison
 * pictures until hover, focus or tap. The card link works without JavaScript.
 */
final class HS_Card_Library_Render_BG {

	private const EAGER = 4;

	/** Maximum number of text links in the archive preview. */
	private const ARCHIVE_LINKS = 12;

	/** Neighbouring Battlegrounds sections. */
	private const RELATED = array(
		array( '/battleground/heroes/', 'Тир-лист героев' ),
		array( '/battleground/strategies/', 'Тир-лист стратегий' ),
		array( '/battleground/timewarp/', 'Хрономальные карты' ),
		array( '/battleground/games/', 'Сборки финальных столов' ),
		array( '/category/polya-srazhenij/', 'Все материалы по Полям сражений' ),
	);

	/**
	 * Kinds with their cards in the pool, for tabs and the overview.
	 *
	 * @return array<string, int> Kind slug => cards in the pool.
	 */
	private static function counts(): array {
		$counts = array();
		foreach ( HS_Card_Library_Data::BG_KINDS as $slug => $info ) {
			$pool = count( array_filter( HS_Card_Library_Snapshot::bg_cards( $info[0] ), static fn( array $card ): bool => $card['pool'] ) );
			$all  = count( HS_Card_Library_Snapshot::bg_cards( $info[0] ) );
			if ( $all > 0 ) {
				$counts[ $slug ] = $pool;
			}
		}
		return $counts;
	}

	/**
	 * Tabs of the kinds that have cards.
	 *
	 * @param string $active Active kind slug or ''.
	 */
	private static function tabs( string $active ): string {
		$html = '<nav class="hscl-kinds" aria-label="Карты Полей сражений"><ul>';
		foreach ( array_keys( self::counts() ) as $slug ) {
			$html .= '<li><a href="' . esc_url( home_url( HS_Card_Library_Page::BG_PATH . $slug . '/' ) ) . '"' . ( $slug === $active ? ' aria-current="page"' : '' ) . '>' . esc_html( HS_Card_Library_Data::BG_KINDS[ $slug ][1] ) . '</a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * Battlegrounds banner images.
	 *
	 * @return non-empty-array<int, string>
	 */
	private static function images(): array {
		if ( class_exists( 'HS_BG_Heroes_Page' ) ) {
			return array(
				820  => HS_BG_Heroes_Page::asset( 'banner-820.webp' ),
				1240 => HS_BG_Heroes_Page::asset( 'banner-1240.webp' ),
				1640 => HS_BG_Heroes_Page::asset( 'banner-1640.webp' ),
			);
		}
		return HS_Card_Library_Render::band( '' );
	}

	/** Banner height of the smallest Battlegrounds image. */
	private static function height(): int {
		return class_exists( 'HS_BG_Heroes_Page' ) ? 315 : 233;
	}

	/** Overview of the Battlegrounds library. */
	public static function landing(): string {
		$counts = self::counts();
		$total  = array_sum( $counts );
		$facts  = array( 'Поля сражений' );
		if ( $total > 0 ) {
			$facts[] = HS_Card_Library_Render::count( $total ) . ' ' . HS_Card_Library_Render::plural( $total, 'карта', 'карты', 'карт' ) . ' в библиотеке';
		}
		$fetched = HS_Card_Library_Snapshot::bg()['fetched'];
		if ( $fetched > 0 ) {
			$facts[] = 'обновлено ' . HS_Card_Library_Render::date( $fetched );
		}
		$header = HS_Card_Library_Render::banner( 'Библиотека Полей сражений', HS_Card_Library_Meta::trail(), self::images(), $facts, self::height() );
		$html   = HS_Card_Library_Render::modes( 'bg' );
		if ( array() === $counts ) {
			$html .= '<p class="hscl-empty">Библиотека Полей сражений обновляется. Загляните через несколько минут.</p>';
			return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Ещё по Полям сражений', self::RELATED ) );
		}
		// Share the list boundary so tab navigation can paint the controls before replacing the cards.
		$controls = $html;
		$html     = '<ul class="hscl-overview">';
		foreach ( $counts as $slug => $count ) {
			$info   = HS_Card_Library_Data::BG_KINDS[ $slug ];
			$sample = self::top( $info[0], 1 );
			$html  .= '<li><a href="' . esc_url( home_url( HS_Card_Library_Page::BG_PATH . $slug . '/' ) ) . '">'
				. ( array() === $sample ? '' : HS_Card_Library_Render::image( (string) $sample[0]['img'], '', 96, 146, false, '', self::sources( $sample[0] ) ) )
				. '<span class="hscl-overview__title">' . esc_html( $info[1] ) . '</span>'
				. '<span class="hscl-overview__count">' . ( $count > 0 ? esc_html( HS_Card_Library_Render::count( $count ) . ( 'timewarped' === $info[0] ? ' в библиотеке' : ' в пуле' ) ) : 'Архив' ) . '</span></a></li>';
		}
		$html .= '</ul>';
		$best  = self::top( 'minion', 12, 'impact' );
		if ( array() !== $best && null !== HS_Card_Library_Snapshot::bg_stats( 'minion' ) ) {
			$html .= '<section class="hscl-section">' . HS_Card_Library_Render::heading( 'Существа, которые сильнее всего улучшают место', 'best-minions' )
				. self::grid( $best ) . '<p><a class="hscl-more" href="' . esc_url( HS_Card_Library_Filters::url( HS_Card_Library_Page::BG_PATH . 'minions/', array(), array( 'sort' => 'impact' ) ) ) . '">Все существа по влиянию</a></p></section>';
		}
		$warped = self::top( 'timewarped', 8, 'pick' );
		if ( array() === $warped ) {
			$warped = self::top( 'timewarped', 8, 'name' );
		}
		if ( array() !== $warped ) {
			$html .= '<section class="hscl-section">' . HS_Card_Library_Render::heading( 'Хрономальные существа', 'best-timewarped' )
				. self::grid( $warped ) . '<p><a class="hscl-more" href="' . esc_url( home_url( HS_Card_Library_Page::BG_PATH . 'timewarped-minions/' ) ) . '">Все хрономальные существа</a></p></section>';
		}
		return $header . HS_Card_Library_Render::frame( $controls . HS_Card_Library_Render::results( $html ) . HS_Card_Library_Render::related( 'Ещё по Полям сражений', self::RELATED ) );
	}

	/**
	 * Best cards of a kind in the pool.
	 *
	 * @param string $kind  Kind key.
	 * @param int    $limit How many.
	 * @param string $sort  Sort order.
	 * @return list<array<string, mixed>>
	 */
	private static function top( string $kind, int $limit, string $sort = '' ): array {
		$stats     = HS_Card_Library_Snapshot::bg_stats( $kind );
		$selection = array(
			'q'     => '',
			'tier'  => '',
			'tribe' => '',
			'group' => '',
			'pool'  => '',
			'sort'  => '' === $sort ? HS_Card_Library_Filters::default_bg_sort( $kind ) : $sort,
		);
		$list      = HS_Card_Library_Filters::battlegrounds( HS_Card_Library_Snapshot::bg_cards( $kind ), $selection, null === $stats ? null : $stats['rows'] );
		if ( 'impact' === $sort ) {
			$list = array_values( array_filter( $list, static fn( array $card ): bool => is_array( $card['stats'] ) && ( $card['stats']['games'] ?? 0 ) >= 1000 ) );
		} elseif ( 'pick' === $sort ) {
			$list = array_values( array_filter( $list, static fn( array $card ): bool => is_array( $card['stats'] ) && null !== $card['stats']['pick'] ) );
		}
		return array_slice( $list, 0, $limit );
	}

	/**
	 * List of one kind.
	 *
	 * @param string               $slug      Kind slug.
	 * @param array<string, mixed> $selection Selection.
	 */
	public static function kind( string $slug, array $selection ): string {
		$info    = HS_Card_Library_Data::BG_KINDS[ $slug ];
		$kind    = $info[0];
		$path    = HS_Card_Library_Page::BG_PATH . $slug . '/';
		$cards   = HS_Card_Library_Snapshot::bg_cards( $kind );
		$stats   = 'trinket' === $kind ? null : HS_Card_Library_Snapshot::bg_stats( $kind );
		$pool    = count( array_filter( $cards, static fn( array $card ): bool => $card['pool'] ) );
		$archive = count( $cards ) - $pool;
		$facts   = array( 'Поля сражений' );
		if ( $pool > 0 ) {
			$facts[] = HS_Card_Library_Render::count( $pool ) . ( 'timewarped' === $kind ? ' в библиотеке' : ' в пуле' );
		}
		if ( $archive > 0 ) {
			$facts[] = HS_Card_Library_Render::count( $archive ) . ' в архиве';
		}
		if ( null !== $stats ) {
			$facts[] = 'статистика обновлена ' . HS_Card_Library_Render::date( (int) $stats['fetched'] );
		}
		$header = HS_Card_Library_Render::banner( $info[3], HS_Card_Library_Meta::trail(), self::images(), $facts, self::height() );
		$html   = HS_Card_Library_Render::modes( 'bg' ) . self::tabs( $slug );
		if ( array() === $cards ) {
			$html .= '<p class="hscl-empty">Раздел обновляется. Загляните через несколько минут.</p>';
			return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Ещё по Полям сражений', self::RELATED ) );
		}
		$list    = HS_Card_Library_Filters::battlegrounds( $cards, $selection, null === $stats ? null : $stats['rows'] );
		$page    = HS_Card_Library_Filters::paginate( $list, (int) $selection['page'] );
		$html   .= self::form( $path, $kind, $selection, null === $stats ? array() : $stats['rows'], $archive > 0 );
		$preview = $archive > 0 && HS_Card_Library_Page::is_clean();
		$found   = '<div class="hscl-summary">' . HS_Card_Library_Controls::summary( count( $list ), $path, $selection ) . HS_Card_Library_Controls::density() . '</div>';
		if ( $preview && 0 === $pool ) {
			$found = '<p><a class="hscl-more" href="' . esc_url( HS_Card_Library_Filters::url( $path, array(), array( 'pool' => 'archive' ) ) ) . '">Открыть архив</a></p>';
		} elseif ( array() === $list ) {
			$found .= '<p class="hscl-empty">Таких карт нет. <a href="' . esc_url( home_url( $path ) ) . '">Сбросить фильтры</a></p>';
		} elseif ( 'tier' === $selection['sort'] ) {
			$found .= self::tiers( $page['items'], $kind );
		} else {
			$found .= self::grid( $page['items'] );
		}
		$found .= HS_Card_Library_Render::pages( $path, $selection, $page['page'], $page['pages'] );
		if ( $preview ) {
			$found .= self::archive_links( $cards, 0, $page['page'], $page['pages'] );
		}
		$html .= HS_Card_Library_Render::results( $found );
		return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Ещё по Полям сражений', self::RELATED ) );
	}

	/**
	 * The archive filter is noindex. Spread a preview across the unfiltered list pages
	 * and let readers continue alphabetically from any archived card with an effect.
	 *
	 * @param array<int, array<string, mixed>> $cards   Cards of this kind keyed by dbf.
	 * @param int                              $current Archived card, or zero on a list.
	 * @param int                              $page    Pool list page.
	 * @param int                              $pages   Number of pool list pages.
	 */
	private static function archive_links( array $cards, int $current, int $page = 1, int $pages = 1 ): string {
		$names = array();
		foreach ( $cards as $dbf => $card ) {
			if ( ! $card['pool'] && '' !== $card['text'] ) {
				$names[ $dbf ] = mb_strtolower( $card['name'] );
			}
		}
		asort( $names, SORT_STRING );
		$ids   = array_keys( $names );
		$count = count( $ids );
		$links = array();
		if ( $current ) {
			$at = array_search( $current, $ids, true );
			if ( false === $at || $count <= self::ARCHIVE_LINKS ) {
				return '';
			}
			$start = max( 0, $at - intdiv( self::ARCHIVE_LINKS, 2 ) );
			$links = array_diff( array_slice( $ids, $start, self::ARCHIVE_LINKS + 1 ), array( $current ) );
		} else {
			$size = (int) ceil( $count / $pages );
			$step = max( 1, (int) ceil( $size / self::ARCHIVE_LINKS ) );
			$end  = min( $count, $page * $size );
			for ( $i = ( $page - 1 ) * $size; $i < $end; $i += $step ) {
				$links[] = $ids[ $i ];
			}
		}
		if ( array() === $links ) {
			return '';
		}
		$html = '<details class="hscl-extra hscl-archive"><summary>' . ( $current ? 'Рядом по алфавиту в архиве' : 'Карты из архива' ) . '</summary><ul>';
		foreach ( $links as $dbf ) {
			$row   = $cards[ $dbf ];
			$html .= '<li><a href="' . esc_url( home_url( HS_Card_Library_Page::bg_card_path( $row ) ) ) . '">' . esc_html( HS_Card_Library_Meta::card_heading( $row ) ) . '</a></li>';
		}
		return $html . '</ul></details>';
	}

	/**
	 * Prices available in this snapshot, including the previous import format.
	 *
	 * @param string $selected Selected price.
	 */
	private static function chronums( string $selected ): string {
		$prices = array();
		foreach ( HS_Card_Library_Snapshot::bg_cards( 'timewarped' ) as $entry ) {
			$price = $entry['chronum_cost'] ?? $entry['cost'] ?? null;
			if ( null !== $price ) {
				$prices[ $price ] = (string) $price;
			}
		}
		if ( array() === $prices ) {
			return '';
		}
		ksort( $prices, SORT_NUMERIC );
		return HS_Card_Library_Render::select( 'chronum', 'Хрономы', array( '' => 'Любая цена' ) + $prices, $selected );
	}

	/**
	 * Filter form of a kind.
	 *
	 * @param string                           $path      Clean path.
	 * @param string                           $kind      Kind key.
	 * @param array<string, mixed>             $selection Selection.
	 * @param array<int, array<string, mixed>> $rows Statistics rows by dbf; empty without statistics.
	 * @param bool                             $archive   Archive has cards.
	 */
	private static function form( string $path, string $kind, array $selection, array $rows, bool $archive ): string {
		$html  = '<form class="hscl-filters" method="get" action="' . esc_url( home_url( $path ) ) . '" role="search" aria-label="Фильтры карт"><div class="hscl-filters__row">'
			. HS_Card_Library_Render::search_field( (string) $selection['q'], 'Название или текст' );
		$sorts = array();
		foreach ( HS_Card_Library_Filters::BG_SORTS as $key => $info ) {
			$needs = in_array( $key, array( 'place', 'impact', 'pop', 'pick' ), true );
			// A statistic the provider sends empty for every card is no order at all.
			$filled = array() !== array_filter( array_column( $rows, $key ), static fn( $value ): bool => null !== $value );
			if ( in_array( $kind, $info[1], true ) && ( ! $needs || ( $filled && '' === $selection['pool'] ) ) ) {
				$sorts[ $key ] = $info[0];
			}
		}
		if ( $archive || 'trinket' === $kind || count( $sorts ) > 1 || in_array( $kind, array( 'minion', 'timewarped', 'spell', 'darkmoon_prize' ), true ) ) {
			$html .= HS_Card_Library_Controls::filter_toggle( $selection );
		}
		if ( 'trinket' === $kind ) {
			$html .= HS_Card_Library_Render::select(
				'group',
				'Аксессуар',
				array(
					''        => 'Малые и большие',
					'lesser'  => 'Малые',
					'greater' => 'Большие',
				),
				(string) $selection['group']
			);
		}
		if ( 'timewarped' === $kind ) {
			$html .= self::chronums( (string) $selection['chronum'] );
		}
		if ( count( $sorts ) > 1 ) {
			$html .= HS_Card_Library_Render::select( 'sort', 'Сортировка', $sorts, (string) $selection['sort'], (string) $selection['default_sort'] );
		}
		$html .= HS_Card_Library_Render::hidden(
			array(
				'tribe' => (string) $selection['tribe'],
				'tier'  => (string) $selection['tier'],
				'pool'  => (string) $selection['pool'],
			)
		) . '<button type="submit" class="hscl-button">Показать</button></div></form>';
		if ( in_array( $kind, array( 'minion', 'timewarped' ), true ) ) {
			$html .= HS_Card_Library_Controls::tribes( $path, $selection );
		}
		if ( in_array( $kind, array( 'minion', 'timewarped', 'spell', 'darkmoon_prize' ), true ) ) {
			$present = array_unique( array_filter( array_column( HS_Card_Library_Snapshot::bg_cards( $kind ), 'tier' ) ) );
			sort( $present );
			$tiers = array( '' => array( 'Все', '' ) );
			foreach ( $present as $tier ) {
				$tiers[ (string) $tier ] = array( 'Уровень ' . $tier, content_url( 'mu-plugins/hs-bg-games/assets/tier' . $tier . '.webp' ) );
			}
			$html .= HS_Card_Library_Render::icon_links( 'darkmoon_prize' === $kind ? 'Уровень приза' : 'Уровень таверны', $path, $selection, 'tier', $tiers );
		}
		if ( $archive ) {
			$html .= HS_Card_Library_Render::links(
				'Карты',
				$path,
				$selection,
				'pool',
				array(
					''        => 'В пуле',
					'archive' => 'Архив',
				)
			);
		}
		return $html;
	}

	/**
	 * Cards grouped by tier with headings.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the page.
	 * @param string                     $kind  Kind key.
	 */
	private static function tiers( array $cards, string $kind ): string {
		$groups = array();
		foreach ( $cards as $card ) {
			$groups[ (int) $card['tier'] ][] = $card;
		}
		$html   = '';
		$offset = 0;
		foreach ( $groups as $tier => $group ) {
			$label = 'Без уровня';
			$badge = '';
			if ( $tier > 0 ) {
				$label = ( 'darkmoon_prize' === $kind ? 'Приз уровня ' : 'Уровень таверны ' ) . $tier;
				$badge = '<img src="' . esc_url( content_url( 'mu-plugins/hs-bg-games/assets/tier' . $tier . '.webp' ) ) . '" width="36" height="36" alt="">';
			}
			$html   .= '<h2 class="hscl-tier">' . $badge . esc_html( $label ) . '</h2>' . self::grid( $group, $offset );
			$offset += count( $group );
		}
		return $html;
	}

	/**
	 * Card images with their statistics.
	 *
	 * @param list<array<string, mixed>> $cards  Cards.
	 * @param int                        $offset Cards already rendered on this page.
	 */
	private static function grid( array $cards, int $offset = 0 ): string {
		$html = '<ul class="hscl-grid hscl-grid--bg">';
		foreach ( $cards as $index => $card ) {
			$stats = $card['stats'] ?? null;
			$meta  = '';
			$panel = '';
			$price = $card['chronum_cost'] ?? $card['cost'] ?? null;
			if ( 'timewarped' === $card['kind'] && null !== $price ) {
				$meta = '<span>Хрономы <b>' . (int) $price . '</b></span>';
			}
			if ( 'minion' === $card['kind'] ) {
				$data  = class_exists( 'HS_Card_Renders' ) ? HS_Card_Library_Snapshot::minion_panel( $card ) : array();
				$panel = ' data-minion="' . esc_attr( (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '"';
			} elseif ( is_array( $stats ) && array_key_exists( 'pick', $stats ) ) {
				$meta .= ( '' !== $stats['tier'] ? '<span>Тир <b>' . esc_html( $stats['tier'] ) . '</b></span>' : '' )
					. ( null !== $stats['place'] ? '<span>Место <b>' . esc_html( HS_Card_Library_Render::decimal( $stats['place'] ) ) . '</b></span>' : '' )
					. ( null !== $stats['pick'] ? '<span>Выбирают <b>' . esc_html( HS_Card_Library_Render::percent( $stats['pick'] ) ) . '</b></span>' : '' );
			}
			$image = HS_Card_Library_Render::image( (string) $card['img'], (string) $card['name'], 192, 291, $offset + $index < self::EAGER, '', self::sources( $card ), 0 === $offset + $index );
			$link  = '<a class="hscl-card__link" href="' . esc_url( home_url( HS_Card_Library_Page::bg_card_path( $card ) ) ) . '"' . $panel . '>';
			$html .= '<li class="hscl-card" data-download-id="' . esc_attr( (string) $card['id'] ) . '">' . $link . $image
				. '<span class="hscl-card__name">' . esc_html( $card['name'] ) . '</span>'
				. ( '' === $meta ? '' : '<span class="hscl-card__stats">' . $meta . '</span>' ) . '</a></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Preserve the old local or remote image if the API file is missing.
	 *
	 * @param array<string, mixed> $card BG row.
	 * @return array{0:string,1:string}
	 */
	private static function sources( array $card ): array {
		$url = (string) $card['img'];
		$hq  = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( (string) $card['id'] ) : '';
		if ( ! $hq ) {
			return HS_Card_Library_Art::url( $url );
		}
		$local = HS_Card_Library_Art::local( 'u' . md5( $url ) );
		return array( $hq, $local ? $local : $url );
	}

	/**
	 * Full Russian BG render, stored locally when available. The name remains a separate link.
	 *
	 * @param array<string, mixed> $card  Card row.
	 * @param string               $image Escaped thumbnail.
	 */
	private static function zoom( array $card, string $image ): string {
		$big = str_replace( '/ruRU/256x/', '/ruRU/512x/', (string) $card['img'] );
		$id  = (string) $card['id'];
		$hq  = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, 0 ) : '';
		return '<a class="hscl-card__zoom"' . HS_Card_Library_Render::zoom_backups( $id, $big ) . ' href="' . esc_url( $hq ? $hq : HS_Card_Library_Art::url( $big )[0] ) . '" rel="nofollow" data-hs-lightbox data-card="' . esc_attr( $card['id'] )
			. '" data-caption="' . esc_attr( $card['name'] ) . '">' . $image . '</a>';
	}

	/**
	 * Number with an explicit sign.
	 *
	 * @param float $value Value.
	 */
	private static function signed( float $value ): string {
		return ( $value > 0 ? '+' : ( $value < 0 ? '−' : '' ) ) . HS_Card_Library_Render::decimal( abs( $value ) );
	}

	/**
	 * Page of one Battlegrounds card.
	 *
	 * @param string $slug Kind slug.
	 * @param int    $dbf  Card dbf id.
	 */
	public static function card( string $slug, int $dbf ): string {
		$info = HS_Card_Library_Data::BG_KINDS[ $slug ];
		$card = HS_Card_Library_Snapshot::bg_card( $info[0], $dbf );
		if ( null === $card ) {
			return '';
		}
		$facts  = 'timewarped' === $card['kind'] ? array( $info[2] ) : array( $info[2], $card['pool'] ? 'в пуле' : 'в архиве' );
		$header = HS_Card_Library_Render::banner( HS_Card_Library_Meta::card_heading( $card ), HS_Card_Library_Meta::trail(), self::images(), $facts, self::height() );
		$big    = str_replace( '/ruRU/256x/', '/ruRU/512x/', (string) $card['img'] );
		$html   = HS_Card_Library_Render::modes( 'bg' ) . self::tabs( $slug ) . HS_Card_Library_Controls::neighbours( $card, true );
		$hq     = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( (string) $card['id'], 512 ) : '';
		$image  = HS_Card_Library_Render::image( (string) $card['img'], (string) $card['name'], 256, 388, true, $hq ? $hq : $big, self::sources( $card ) );
		$html  .= '<article class="hscl-detail hscl-detail--card"><figure class="hscl-detail__card" data-bg-card data-render-id="' . esc_attr( $card['id'] ) . '">'
			. ( $hq || $big !== $card['img'] ? self::zoom( $card, $image ) : $image )
			. '</figure><div class="hscl-detail__info">';
		$media  = (array) json_decode( $card['media'] ?? '', true );
		if ( 'minion' === $card['kind'] ) {
			$html .= self::versions( $card, $media );
		} elseif ( '' !== $card['text'] ) {
			$html .= '<p class="hscl-detail__text">' . esc_html( $card['text'] ) . '</p>';
		}
		$html .= self::facts( $card, $media );
		if ( 'minion' !== $card['kind'] && ! empty( $media['ability'] ) && $media['ability'] !== $card['text'] ) {
			$html .= '<p class="hscl-golden"><b>Золотая версия</b> ' . esc_html( $media['ability'] ) . '</p>';
		}
		$html .= '</div></article>';
		if ( 'trinket' !== $card['kind'] ) {
			$html .= self::card_stats( $card );
		}
		$html .= HS_Card_Library_Render_Card::gallery( $card, $card['media'] ?? '' );
		$html .= self::similar( $card );
		if ( ! $card['pool'] ) {
			$html .= self::archive_links( HS_Card_Library_Snapshot::bg_cards( $info[0] ), $dbf );
		}
		$back = array( array( HS_Card_Library_Page::BG_PATH . $slug . '/', 'Все: ' . mb_strtolower( $info[1] ) ) );
		return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Ещё по Полям сражений', array_merge( $back, self::RELATED ) ), 'hscl--detail' );
	}

	/**
	 * Keep each minion finish with its own effect and sample.
	 *
	 * @param array<string,mixed> $card  Minion.
	 * @param array<string,mixed> $media Golden attributes.
	 */
	private static function versions( array $card, array $media ): string {
		$stats = HS_Card_Library_Snapshot::minion_finishes( $card );
		$base  = isset( $card['atk'], $card['hp'] ) ? $card['atk'] . '/' . $card['hp'] : '';
		$gold  = str_replace( ' ', '', $media['premium'] ?? '' );
		$rows  = array(
			self::version_row( 'Обычная', $base, $card['text'], $stats['normal'] ),
			self::version_row( 'Золотая', $gold, $media['ability'] ?? '', $stats['golden'] ),
		);
		$rows  = array_filter( $rows );
		return $rows ? '<div class="hscl-detail__text">' . implode( '<hr>', $rows ) . '</div>' : '';
	}

	/**
	 * Show only metrics supplied for this finish.
	 *
	 * @param string              $label Finish.
	 * @param string              $power Attack and health.
	 * @param string              $text  Localized effect.
	 * @param array<string,mixed> $row   Matching sample only.
	 */
	private static function version_row( string $label, string $power, string $text, array $row ): string {
		$metrics = array();
		if ( isset( $row['impact'] ) ) {
			$metrics[] = 'Влияние на место ' . self::signed( $row['impact'] );
		}
		if ( isset( $row['combat'] ) ) {
			$metrics[] = 'Винрейт боёв ' . HS_Card_Library_Render::percent( $row['combat'] );
		}
		if ( isset( $row['pop'] ) ) {
			$metrics[] = 'Популярность ' . HS_Card_Library_Render::percent( $row['pop'] );
		}
		if ( '' === $power && '' === $text && ! $metrics ) {
			return '';
		}
		$html = '<div><strong>' . esc_html( trim( $label . ' ' . $power ) ) . '</strong>';
		if ( '' !== $text ) {
			$html .= '<div>' . esc_html( $text ) . '</div>';
		}
		if ( $metrics ) {
			$html .= '<small>' . esc_html( implode( ' · ', $metrics ) ) . '</small>';
		}
		return $html . '</div>';
	}

	/**
	 * Facts of a Battlegrounds card; empty ones are left out.
	 *
	 * @param array<string, mixed> $card  Card.
	 * @param array<string, mixed> $media Additional facts.
	 */
	private static function facts( array $card, array $media ): string {
		$tier   = null === $card['tier'] ? '' : (string) $card['tier'];
		$tavern = in_array( $card['kind'], array( 'minion', 'timewarped', 'spell' ), true );
		$groups = array(
			'lesser'  => 'Малый аксессуар',
			'greater' => 'Большой аксессуар',
		);
		$rows   = array(
			'На английском'    => $media['en'] ?? '',
			'Золотая версия'   => $media['premium'] ?? '',
			'Художник'         => $media['artist'] ?? '',
			'Механики'         => HS_Card_Library_Parse::mechanics( (string) ( $media['terms'] ?? '' ) ),
			'Уровень таверны'  => $tavern ? $tier : '',
			'Уровень приза'    => 'darkmoon_prize' === $card['kind'] ? $tier : '',
			'Тип существа'     => in_array( $card['kind'], array( 'minion', 'timewarped' ), true ) && isset( HS_Card_Library_Data::TRIBES[ $card['tribe'] ] ) ? HS_Card_Library_Data::TRIBES[ $card['tribe'] ][1] : '',
			'Атака / здоровье' => null !== $card['atk'] && null !== $card['hp'] ? $card['atk'] . ' / ' . $card['hp'] : '',
			'Вид'              => $groups[ $card['group'] ] ?? '',
			'Режим'            => $card['duos'] ? 'Только в «Дуэтах»' : '',
		);
		if ( 'minion' === $card['kind'] ) {
			unset( $rows['Золотая версия'], $rows['Атака / здоровье'] );
		}
		$rows += self::cost_facts( $card );
		return HS_Card_Library_Render_Card::facts_list( $rows, 'hscl-facts--3' );
	}

	/**
	 * Show only the currency used for this card.
	 *
	 * @param array<string, mixed> $card Card.
	 * @return array<string, string>
	 */
	private static function cost_facts( array $card ): array {
		if ( 'timewarped' === $card['kind'] ) {
			return array( 'Хрономы' => (string) ( $card['chronum_cost'] ?? $card['cost'] ?? '' ) );
		}
		return array( 'Стоимость' => (string) ( $card['cost'] ?? '' ) );
	}

	/**
	 * Statistics of a regular or timewarped minion or a trinket; left out without data.
	 *
	 * @param array<string, mixed> $card Card.
	 */
	private static function card_stats( array $card ): string {
		$stats = HS_Card_Library_Snapshot::bg_stats( (string) $card['kind'] );
		$row   = $card['pool'] && null !== $stats ? ( $stats['rows'][ $card['dbf'] ] ?? null ) : null;
		if ( ! is_array( $row ) ) {
			return '';
		}
		if ( 'minion' === $card['kind'] ) {
			$rows = array(
				'Среднее место, когда существо взяли' => HS_Card_Library_Render::decimal( $row['place'] ),
				'Среднее место без него'              => HS_Card_Library_Render::decimal( $row['without'] ),
				'Партий с существом'                  => HS_Card_Library_Render::count( (int) $row['games'] ),
			);
		} else {
			$rows = array(
				'Тир'              => '' === $row['tier'] ? '—' : $row['tier'],
				'Среднее место'    => HS_Card_Library_Render::decimal( $row['place'] ),
				'Частота выбора'   => HS_Card_Library_Render::percent( $row['pick'] ),
				'Партий в выборке' => null === $row['games'] ? '—' : HS_Card_Library_Render::count( (int) $row['games'] ),
			);
		}
		// Rows the provider left empty are not shown at all.
		$rows = array_filter( $rows, static fn( string $value ): bool => '—' !== $value );
		if ( array() === $rows ) {
			return '';
		}
		$meters  = 'minion' === $card['kind'] ? array() : array( 'Частота выбора' => $row['pick'] );
		$caption = ( '' !== $stats['label'] ? 'Рейтинговые партии: ' . $stats['label'] : 'Рейтинговые партии' ) . ', обновлено ' . HS_Card_Library_Render::date( (int) $stats['fetched'] );
		return '<section class="hscl-section">' . HS_Card_Library_Render::heading( 'Статистика', 'stats' )
			. HS_Card_Library_Render_Card::metrics( $caption, $rows, $meters ) . '</section>';
	}

	/**
	 * Other cards of the same kind: same tier and tribe for minions, same group for trinkets.
	 *
	 * @param array<string, mixed> $card Card.
	 */
	private static function similar( array $card ): string {
		$stats = 'trinket' === $card['kind'] ? null : HS_Card_Library_Snapshot::bg_stats( (string) $card['kind'] );
		$found = array();
		foreach ( HS_Card_Library_Snapshot::bg_cards( (string) $card['kind'] ) as $other ) {
			if ( $other['dbf'] === $card['dbf'] || $other['pool'] !== $card['pool'] ) {
				continue;
			}
			if ( in_array( $card['kind'], array( 'minion', 'timewarped' ), true ) && ( $other['tribe'] !== $card['tribe'] || abs( (int) $other['tier'] - (int) $card['tier'] ) > 1 ) ) {
				continue;
			}
			if ( in_array( $card['kind'], array( 'spell', 'darkmoon_prize' ), true ) && $other['tier'] !== $card['tier'] ) {
				continue;
			}
			if ( 'trinket' === $card['kind'] && $other['group'] !== $card['group'] ) {
				continue;
			}
			$other['stats'] = $card['pool'] && null !== $stats ? ( $stats['rows'][ $other['dbf'] ] ?? null ) : null;
			$found[]        = $other;
		}
		if ( array() === $found ) {
			return '';
		}
		usort(
			$found,
			static fn( array $a, array $b ): int => array( $a['stats']['place'] ?? 9, $a['tier'] ?? 9, $a['dbf'] ) <=> array( $b['stats']['place'] ?? 9, $b['tier'] ?? 9, $b['dbf'] )
		);
		$title = in_array( $card['kind'], array( 'minion', 'timewarped' ), true ) && ! in_array( $card['tribe'], array( 'none', 'all' ), true ) ? 'Похожие существа: ' . mb_strtolower( HS_Card_Library_Data::TRIBES[ $card['tribe'] ][0] ) : 'Похожие карты';
		return '<section class="hscl-section">' . HS_Card_Library_Render::heading( $title, 'similar' ) . self::grid( array_slice( $found, 0, 12 ) ) . '</section>';
	}
}
