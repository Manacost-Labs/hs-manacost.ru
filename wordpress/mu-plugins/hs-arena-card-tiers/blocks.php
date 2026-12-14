<?php
/**
 * Arena card tier list: blocks of the page body — the filter form, the card table and its rows,
 * the class overview, the tier legend and the links after the list.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Body blocks; HS_Arena_Card_Tiers_Render assembles the page.
 */
final class HS_Arena_Card_Tiers_Blocks {

	/**
	 * Filter form: plain GET without JavaScript, instant with it.
	 *
	 * @param string                     $page  'all' or a class slug.
	 * @param list<array<string, mixed>> $cards Cards of the page.
	 * @param array<string, string>      $state Filter state.
	 * @param int                        $seen  Cards that pass the filters.
	 */
	public static function filters( string $page, array $cards, array $state, int $seen ): string {
		$tiers = '<label><input type="radio" name="tier" value=""' . checked( '', $state['tier'], false ) . '><span>Все</span></label>';
		foreach ( HS_Arena_Card_Tiers_Data::tier_counts( $cards ) as $tier => $count ) {
			$tiers .= '<label title="' . esc_attr( $count . ' ' . HS_Arena_Card_Tiers_Render::plural( $count, 'карта', 'карты', 'карт' ) ) . '"><input type="radio" name="tier" value="' . esc_attr( $tier ) . '"' . checked( $tier, $state['tier'], false ) . '><span>' . esc_html( $tier ) . '<small>' . (int) $count . '</small></span></label>';
		}
		$costs = '<label><input type="radio" name="cost" value=""' . checked( '', $state['cost'], false ) . '><span>Все</span></label>';
		foreach ( HS_Arena_Card_Tiers_Render::COSTS as $cost ) {
			$costs .= '<label><input type="radio" name="cost" value="' . esc_attr( $cost ) . '"' . checked( $cost, $state['cost'], false ) . '><span>' . esc_html( '7' === $cost ? '7+' : $cost ) . '</span></label>';
		}
		$scope = '';
		if ( 'all' !== $page && 'neutral' !== $page ) {
			$scope = '<fieldset class="hs-ctl-seg" data-field="cards"><legend>Карты</legend>'
				. '<label><input type="radio" name="cards" value=""' . checked( '', $state['cards'], false ) . '><span>Все</span></label>'
				. '<label><input type="radio" name="cards" value="class"' . checked( 'class', $state['cards'], false ) . '><span>Классовые</span></label>'
				. '<label><input type="radio" name="cards" value="neutral"' . checked( 'neutral', $state['cards'], false ) . '><span>Нейтральные</span></label></fieldset>';
		}
		$examples = array_filter( array_map( static fn( array $card ): string => (string) $card['name'], array_slice( $cards, 0, 2 ) ) );
		return '<form class="hs-ctl-filters" method="get" action="' . esc_url( HS_Arena_Card_Tiers_Page::path( $page ) ) . '" role="search" aria-label="Фильтры карт" data-filters>'
			. '<div class="hs-ctl-filters__row">'
			. '<label class="hs-ctl-search">' . HS_Arena_Card_Tiers_Render::SEARCH . '<span class="screen-reader-text">Найти карту</span>'
			. '<input type="search" name="q" value="' . esc_attr( $state['q'] ) . '" placeholder="' . esc_attr( 'Найти карту' . ( array() === $examples ? '' : ': ' . implode( ', ', $examples ) ) ) . '" autocomplete="off" spellcheck="false" enterkeyhint="search" aria-keyshortcuts="/"></label>'
			. self::select( 'rarity', 'Редкость', array( '' => 'Любая редкость' ) + HS_Arena_Card_Tiers_Data::RARITIES, $state['rarity'] )
			. self::select( 'type', 'Тип', array( '' => 'Любой тип' ) + HS_Arena_Card_Tiers_Data::TYPES, $state['type'] )
			. self::select( 'sort', 'Сортировка', HS_Arena_Card_Tiers_Render::SORTS, $state['sort'], true )
			. '<input type="hidden" name="order" value="' . esc_attr( $state['order'] ) . '" data-order>'
			. '</div><div class="hs-ctl-filters__row">'
			. '<fieldset class="hs-ctl-seg hs-ctl-seg--tier" data-field="tier"><legend>Тир</legend>' . $tiers . '</fieldset>'
			. '<fieldset class="hs-ctl-seg" data-field="cost"><legend>Мана</legend>' . $costs . '</fieldset>'
			. $scope
			. '</div><div class="hs-ctl-filters__foot">'
			. '<p class="hs-ctl-count" data-count aria-live="polite">Показано: <b>' . (int) $seen . '</b> из ' . count( $cards ) . '</p>'
			. '<a class="hs-ctl-reset" href="' . esc_url( HS_Arena_Card_Tiers_Page::path( $page ) ) . '" data-reset' . ( HS_Arena_Card_Tiers_Render::filtered( $state ) ? '' : ' hidden' ) . '>Сбросить фильтры</a>'
			. '<button type="submit" class="hs-ctl-apply" data-nojs>Показать</button>'
			. '</div></form>';
	}

	/**
	 * A labelled select of the filter form.
	 *
	 * @param string                $name    Field name.
	 * @param string                $label   Visible label.
	 * @param array<string, string> $options Value => text.
	 * @param string                $value   Current value.
	 * @param bool                  $sort    Whether this is the sort field.
	 */
	public static function select( string $name, string $label, array $options, string $value, bool $sort = false ): string {
		$items = '';
		foreach ( $options as $key => $text ) {
			$items .= '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $key, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		return '<label class="hs-ctl-select' . ( $sort ? ' hs-ctl-select--sort' : '' ) . '"><span>' . esc_html( $label ) . '</span><select name="' . esc_attr( $name ) . '">' . $items . '</select></label>';
	}

	/**
	 * The card table: a real table with sortable column headers.
	 *
	 * @param string                $page  'all' or a class slug.
	 * @param string                $rows  Escaped rows.
	 * @param array<string, string> $state Filter state.
	 */
	public static function table( string $page, string $rows, array $state ): string {
		$head = '<th scope="col"><abbr title="Тир: от S (лучшие) до F">Тир</abbr></th>'
			. '<th scope="col"' . self::aria_sort( 'name', $state ) . '>' . self::sort_link( $page, 'name', 'Карта', $state ) . '</th>';
		foreach ( HS_Arena_Card_Tiers_Render::FIGURES as $key => $figure ) {
			$head .= '<th scope="col"' . self::aria_sort( $key, $state ) . ' title="' . esc_attr( $figure[2] ) . '">'
				. self::sort_link( $page, $key, $figure[1], $state ) . '</th>';
		}
		$caption = 'all' === $page ? 'Лучшие карты Арены: тиры S и A всех классов' : HS_Arena_Card_Tiers_Render::heading( $page );
		return '<div class="hs-ctl-scroll" tabindex="0" role="region" aria-label="' . esc_attr( $caption ) . '">'
			. '<table class="hs-ctl-table' . ( 'all' === $page ? ' hs-ctl-table--all' : '' ) . '" data-table>'
			. '<caption class="screen-reader-text">' . esc_html( $caption ) . ': тир, винрейт и частота выбора каждой карты</caption>'
			. '<thead><tr>' . $head . '</tr></thead><tbody data-rows>' . $rows . '</tbody></table></div>';
	}

	/**
	 * Current sort direction of a column for assistive technology.
	 *
	 * @param string                $key   Sort key.
	 * @param array<string, string> $state Filter state.
	 */
	public static function aria_sort( string $key, array $state ): string {
		return $key === $state['sort'] ? ' aria-sort="' . ( 'asc' === $state['order'] ? 'ascending' : 'descending' ) . '"' : '';
	}

	/**
	 * Column header as a sort link (the current column links to the opposite order).
	 *
	 * @param string                $page  Page key.
	 * @param string                $key   Sort key.
	 * @param string                $label Header text.
	 * @param array<string, string> $state Filter state.
	 */
	public static function sort_link( string $page, string $key, string $label, array $state ): string {
		$order = $key === $state['sort'] ? ( 'asc' === $state['order'] ? 'desc' : 'asc' ) : HS_Arena_Card_Tiers_Render::default_order( $key );
		$query = array_filter(
			array_merge(
				$state,
				array(
					'sort'  => $key,
					'order' => $order,
				)
			),
			static fn( string $value ): bool => '' !== $value
		);
		if ( 'wr' === $query['sort'] && 'desc' === $query['order'] ) {
			unset( $query['sort'], $query['order'] );
		} elseif ( HS_Arena_Card_Tiers_Render::default_order( $key ) === $order ) {
			unset( $query['order'] );
		}
		$url = HS_Arena_Card_Tiers_Page::path( $page ) . ( array() === $query ? '' : '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
		return '<a href="' . esc_url( $url ) . '" rel="nofollow" data-sort="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * One card row, kept compact: a class page prints hundreds. Figures are read back from the cell
	 * text by the script; the column order is FIGURES.
	 *
	 * @param array<string, mixed> $card  Card.
	 * @param string               $page  'all' or a class slug.
	 * @param bool                 $shown Whether it passes the filters.
	 * @param bool                 $eager Whether its art loads at once.
	 */
	public static function row( array $card, string $page, bool $shown, bool $eager ): string {
		$id    = (string) $card['id'];
		$name  = '' !== (string) $card['name'] ? (string) $card['name'] : $id;
		$few   = HS_Arena_Card_Tiers_Data::few( $card );
		$crest = self::crests( $card, $page, $eager );
		$note  = self::note( $card, $page, $few );
		return '<tr data-t="' . esc_attr( $card['tier'] ) . '" data-r="' . esc_attr( $card['rarity'] ) . '" data-c="' . esc_attr( null === $card['cost'] ? '' : (string) $card['cost'] ) . '" data-y="' . esc_attr( $card['type'] ) . '" data-k="' . ( 'neutral' === $card['class'] ? 'n' : 'c' ) . '"'
			. ( $few ? ' class="is-few"' : '' ) . ( $shown ? '' : ' hidden' ) . '>'
			. '<td>' . self::tier( (string) $card['tier'] ) . '</td>'
			. '<th scope="row">' . ( '' === $crest ? '' : '<span class="hs-ctl-cc">' . $crest )
			. '<a class="hs-ctl-tile' . ( '' === $card['rarity'] ? '' : ' hs-ctl-tile--' . esc_attr( $card['rarity'] ) ) . '" href="' . esc_url( HS_Arena_Card_Tiers_Render::render( $id, 512 ) ) . '" rel="nofollow" data-hs-lightbox data-caption="' . esc_attr( $name ) . '">'
			. '<b>' . ( null === $card['cost'] ? '' : (int) $card['cost'] ) . '</b>'
			. '<span>' . esc_html( $name ) . ( '' === $note ? '' : '<i class="screen-reader-text">' . esc_html( $note ) . '</i>' ) . '</span>'
			. '<img src="' . esc_url( HS_Arena_Card_Tiers_Render::TILE . rawurlencode( $id ) . '.webp' ) . '" alt="" width="256" height="59"' . ( $eager ? ' data-no-lazy="1"' : ' loading="lazy"' ) . '>'
			. '</a>' . ( '' === $crest ? '' : '</span>' ) . '</th>' . self::cells( $card ) . '</tr>';
	}

	/**
	 * Crests before the card: its class (or the neutral crest) on the overview, and every class of a
	 * multi-class card on any page.
	 *
	 * @param array<string, mixed> $card  Card.
	 * @param string               $page  'all' or a class slug.
	 * @param bool                 $eager Whether its art loads at once.
	 */
	public static function crests( array $card, string $page, bool $eager ): string {
		$keys = count( $card['classes'] ) > 1 || 'all' === $page ? $card['classes'] : array();
		if ( 'all' === $page && 'neutral' === $card['class'] ) {
			$keys = array( 'neutral' );
		}
		$crests = '';
		foreach ( $keys as $key ) {
			$crests .= HS_Arena_Card_Tiers_Render::crest( $key, 20, $eager );
		}
		return $crests;
	}

	/**
	 * Figure cells of a row, in the order of FIGURES.
	 *
	 * @param array<string, mixed> $card Card.
	 */
	public static function cells( array $card ): string {
		$cells = '';
		foreach ( array_keys( HS_Arena_Card_Tiers_Render::FIGURES ) as $key ) {
			$mark   = HS_Arena_Card_Tiers_Render::mark( $key, $card[ $key ] );
			$cells .= '<td' . ( '' === $mark ? '' : ' class="' . $mark . '"' ) . '>' . esc_html( HS_Arena_Card_Tiers_Render::figure( $key, $card[ $key ] ) ) . '</td>';
		}
		return $cells;
	}

	/**
	 * Words read after the card name by screen readers: its class where rows of several classes
	 * mix, and a low-sample warning.
	 *
	 * @param array<string, mixed> $card Card.
	 * @param string               $page 'all' or a class slug.
	 * @param bool                 $few  Whether the card has few plays.
	 */
	public static function note( array $card, string $page, bool $few ): string {
		$note  = '';
		$names = array_map( static fn( string $key ): string => HS_Arena_Card_Tiers_Data::CLASSES[ $key ], $card['classes'] );
		if ( 'neutral' === $card['class'] ) {
			$note = 'neutral' === $page ? '' : ', нейтральная';
		} elseif ( count( $names ) > 1 || ( 'all' === $page && array() !== $names ) ) {
			$note = ', ' . implode( ' и ', $names );
		}
		return $note . ( $few ? ', мало данных' : '' );
	}

	/**
	 * Tier letter: the letter itself for screen readers and search, drawn by card-tiers.css with
	 * the tier art of the class tier list (S–D) or as a styled letter (E, F).
	 *
	 * @param string $tier Tier.
	 */
	public static function tier( string $tier ): string {
		return '<span class="hs-ctl-l hs-ctl-l--' . esc_attr( strtolower( $tier ) ) . '">' . esc_html( $tier ) . '</span>';
	}

	/**
	 * Class overview of the main page: every class with its tier spread and best cards.
	 *
	 * @param list<array<string, mixed>> $cards All stored cards, best first.
	 */
	public static function overview( array $cards ): string {
		$items = '';
		foreach ( array_keys( HS_Arena_Card_Tiers_Data::CLASSES ) as $key ) {
			$own = array_values( array_filter( $cards, static fn( array $card ): bool => ( 'neutral' === $key ? 'neutral' === $card['class'] : in_array( $key, $card['classes'], true ) ) && ! HS_Arena_Card_Tiers_Data::few( $card ) ) );
			if ( array() === $own ) {
				continue;
			}
			$counts = HS_Arena_Card_Tiers_Data::tier_counts( $own );
			$spread = '';
			foreach ( $counts as $tier => $count ) {
				$spread .= '<li>' . self::tier( $tier ) . (int) $count . '</li>';
			}
			$best = '';
			foreach ( array_slice( $own, 0, 3 ) as $card ) {
				$best .= '<li>' . self::tier( (string) $card['tier'] ) . ' ' . esc_html( '' !== $card['name'] ? $card['name'] : $card['id'] ) . ' <b>' . esc_html( HS_Arena_Card_Tiers_Render::figure( 'wr', $card['wr'] ) ) . '</b></li>';
			}
			$label  = 'neutral' === $key ? 'Нейтральные' : HS_Arena_Card_Tiers_Data::CLASSES[ $key ];
			$items .= '<li class="hs-ctl-class"><a href="' . esc_url( HS_Arena_Card_Tiers_Page::path( $key ) ) . '">'
				. '<span class="hs-ctl-class__head">' . HS_Arena_Card_Tiers_Render::crest( $key, 32, false ) . '<span class="hs-ctl-class__name">' . esc_html( $label ) . '</span>'
				. '<span class="hs-ctl-class__count">' . count( $own ) . ' ' . esc_html( HS_Arena_Card_Tiers_Render::plural( count( $own ), 'карта', 'карты', 'карт' ) ) . '</span></span>'
				. '<ul class="hs-ctl-spread" aria-label="Карт по тирам">' . $spread . '</ul>'
				. '<ol class="hs-ctl-best" aria-label="Лучшие карты">' . $best . '</ol></a></li>';
		}
		return '' === $items ? '' : '<section class="hs-ctl-section" aria-labelledby="hs-ctl-classes-title"><h2 class="hs-ctl-h2" id="hs-ctl-classes-title">Тир-лист по классам</h2>'
			. '<ul class="hs-ctl-classes">' . $items . '</ul></section>';
	}

	/**
	 * What the figures mean; the tier bounds are read from the current statistics.
	 *
	 * @param list<array<string, mixed>> $cards All stored cards.
	 */
	public static function legend( array $cards ): string {
		$bounds = array();
		foreach ( HS_Arena_Card_Tiers_Data::tier_floors( $cards ) as $tier => $floor ) {
			$bounds[] = $tier . ' — от ' . HS_Arena_Card_Tiers_Render::figure( 'wr', $floor );
		}
		$items = '<div><dt>Тир</dt><dd>оценка по винрейту колод с картой' . ( array() === $bounds ? '' : ': ' . esc_html( implode( ', ', $bounds ) ) ) . '.</dd></div>';
		foreach ( HS_Arena_Card_Tiers_Render::FIGURES as $figure ) {
			$items .= '<div><dt>' . esc_html( $figure[0] ) . '</dt><dd>' . esc_html( mb_strtolower( mb_substr( $figure[2], 0, 1 ) ) . mb_substr( $figure[2], 1 ) ) . '.</dd></div>';
		}
		$items .= '<div><dt>Мало данных</dt><dd>карту разыграли меньше ' . HS_Arena_Card_Tiers_Data::FEW_GAMES . ' раз: её цифры могут сильно меняться, строка приглушена.</dd></div>';
		return '<details class="hs-ctl-legend"><summary>Что значат цифры</summary><dl>' . $items . '</dl></details>';
	}

	/**
	 * Where to go next on the Arena.
	 *
	 * @param string $page Current page.
	 */
	public static function more( string $page ): string {
		$links = array(
			array( home_url( '/arena/' ), 'Обзор Арены', 'рейтинг классов и свежие забеги' ),
			array( home_url( '/arena/class-tier-list/' ), 'Тир-лист классов', 'какой класс выбрать на Арене' ),
			array( home_url( '/arena/legendary-groups/' ), 'Легендарные группы', 'какую легендарку брать в начале драфта' ),
			array( home_url( '/arena-decks/' ), 'Колоды для Арены', 'сборки, которые дошли до 12 побед' ),
		);
		if ( 'all' !== $page ) {
			array_unshift( $links, array( HS_Arena_Card_Tiers_Page::url(), 'Лучшие карты Арены', 'тиры S и A всех классов' ) );
		}
		$category = get_category_by_slug( 'arena-hearthstone' );
		if ( $category instanceof WP_Term ) {
			$links[] = array( (string) get_category_link( $category ), 'Гайды по Арене', 'как драфтить и играть забеги' );
		}
		$items = '';
		foreach ( $links as list( $url, $title, $note ) ) {
			$items .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a><span>' . esc_html( $note ) . '</span></li>';
		}
		return '<nav class="hs-ctl-more" aria-labelledby="hs-ctl-more-title"><h2 class="hs-ctl-h2" id="hs-ctl-more-title">Ещё по Арене</h2><ul>' . $items . '</ul></nav>';
	}
}
