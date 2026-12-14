<?php
/**
 * Arena card tier list: markup of the pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure HTML builders; every value is escaped where it is printed. Without JavaScript the pages are
 * complete: the filter form submits as GET, column headers are sort links, every card opens full
 * size as a plain link. card-tiers.js applies the same filters and sorts instantly on top.
 */
final class HS_Arena_Card_Tiers_Render {

	public const ART_HOST = 'https://art.hearthstonejson.com';

	private const RENDER = self::ART_HOST . '/v1/render/latest/ruRU/';
	public const TILE    = self::ART_HOST . '/v1/tiles/';

	/** Rows whose tile art loads at once: the first screen. The rest is lazy. */
	private const EAGER = 8;

	/** Layout widths of the heading art, shared by the image and its preload. */
	public const BAND_SIZES = '(max-width: 767px) 100vw, 1100px';

	/** Arena rubric art of the category pages (hs-manacost-category-archive), without its -700/-1400 suffix. */
	private const BAND_ART = 'hs-manacost-category-archive/art/gurubashi';

	/**
	 * Figure columns: key => [header, short header, help, digits]. Order of the table and of data-v.
	 */
	public const FIGURES = array(
		'wr'     => array( 'Винрейт колоды', 'Винрейт', 'Доля побед колод, в которых есть эта карта', 1 ),
		'pick'   => array( 'Частота выбора', 'Выбор', 'Как часто карту берут, когда её предлагают на драфте', 1 ),
		'played' => array( 'Винрейт при розыгрыше', 'Сыграна', 'Доля побед в матчах, где карту разыграли', 1 ),
		'drawn'  => array( 'Винрейт в руке', 'В руке', 'Доля побед в матчах, где карта пришла в руку', 1 ),
		'offer'  => array( 'Частота предложения', 'Предлагают', 'Как часто карта появляется среди вариантов на драфте', 2 ),
		'decks'  => array( 'Доля колод', 'В колодах', 'Доля колод Арены, в которых есть карта', 2 ),
		'copies' => array( 'Копий в колоде', 'Копий', 'Среднее число копий карты в колоде', 2 ),
		'games'  => array( 'Розыгрышей', 'Игр', 'Сколько раз карту разыграли за период', 0 ),
	);

	/** Sorting choices (figures plus cost and name); the first one is the default. */
	public const SORTS = array(
		'wr'     => 'Винрейт колоды',
		'pick'   => 'Частота выбора',
		'played' => 'Винрейт при розыгрыше',
		'drawn'  => 'Винрейт в руке',
		'offer'  => 'Частота предложения',
		'decks'  => 'Доля колод',
		'copies' => 'Копий в колоде',
		'games'  => 'Розыгрышей',
		'cost'   => 'Стоимость',
		'name'   => 'Название',
	);

	/** Mana cost filter: «7» means seven and more. */
	public const COSTS = array( '0', '1', '2', '3', '4', '5', '6', '7' );

	/** Win rate (percent) from which a figure is marked good, and below which it is marked weak. */
	public const WINRATE_GOOD = 55.0;
	public const WINRATE_WEAK = 49.0;

	public const SEARCH = '<svg class="hs-ctl-search__icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M15.5 14h-.79l-.28-.27A6.47 6.47 0 0 0 16 9.5 6.5 6.5 0 1 0 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14"/></svg>';
	/** Neutral crest: a plain ring, the class crests are pictures. */
	private const NEUTRAL = '<svg class="hs-ctl-crest" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9.5" fill="#8a8f94" stroke="#4b5156" stroke-width="2"/><path d="M12 6.5l4 5.5-4 5.5-4-5.5z" fill="#eef0f2"/></svg>';

	/**
	 * Filter state from query values: only known keys and values survive.
	 *
	 * @param array<string, string> $query Sanitized query values.
	 * @param string                $page  'all' or a class slug.
	 * @return array{q: string, tier: string, rarity: string, cost: string, type: string, cards: string, sort: string, order: string}
	 */
	public static function state( array $query, string $page ): array {
		$pick  = static fn( string $key, array $allowed ): string => isset( $query[ $key ] ) && in_array( $query[ $key ], $allowed, true ) ? $query[ $key ] : '';
		$sort  = $pick( 'sort', array_keys( self::SORTS ) );
		$sort  = '' === $sort ? 'wr' : $sort;
		$order = $pick( 'order', array( 'asc', 'desc' ) );
		$cards = 'all' === $page || 'neutral' === $page ? '' : $pick( 'cards', array( 'class', 'neutral' ) );
		return array(
			'q'      => mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $query['q'] ?? '' ) ), 0, 60 ),
			'tier'   => $pick( 'tier', HS_Arena_Card_Tiers_Data::TIERS ),
			'rarity' => $pick( 'rarity', array_keys( HS_Arena_Card_Tiers_Data::RARITIES ) ),
			'cost'   => $pick( 'cost', self::COSTS ),
			'type'   => $pick( 'type', array_keys( HS_Arena_Card_Tiers_Data::TYPES ) ),
			'cards'  => $cards,
			'sort'   => $sort,
			'order'  => '' === $order ? self::default_order( $sort ) : $order,
		);
	}

	/**
	 * Whether a state differs from the plain page (filtered or re-sorted).
	 *
	 * @param array<string, string> $state Filter state.
	 */
	public static function filtered( array $state ): bool {
		foreach ( array( 'q', 'tier', 'rarity', 'cost', 'type', 'cards' ) as $key ) {
			if ( '' !== $state[ $key ] ) {
				return true;
			}
		}
		return 'wr' !== $state['sort'] || self::default_order( $state['sort'] ) !== $state['order'];
	}

	/**
	 * Natural order of a sort key: names and cost from low to high, figures from high to low.
	 *
	 * @param string $sort Sort key.
	 */
	public static function default_order( string $sort ): string {
		return in_array( $sort, array( 'cost', 'name' ), true ) ? 'asc' : 'desc';
	}

	/**
	 * Page title without the brand: the H1.
	 *
	 * @param string $page 'all' or a class slug.
	 */
	public static function heading( string $page ): string {
		if ( 'all' === $page ) {
			return 'Тир-лист карт Арены Hearthstone';
		}
		if ( 'neutral' === $page ) {
			return 'Тир-лист нейтральных карт Арены';
		}
		return 'Тир-лист карт ' . HS_Arena_Card_Tiers_Data::GENITIVE[ $page ] . ' на Арене';
	}

	/**
	 * Short name of a page for crumbs and the switcher.
	 *
	 * @param string $page 'all' or a class slug.
	 */
	public static function label( string $page ): string {
		if ( 'all' === $page ) {
			return 'Лучшие карты';
		}
		return 'neutral' === $page ? 'Нейтральные' : HS_Arena_Card_Tiers_Data::CLASSES[ $page ];
	}

	/**
	 * One page inside the Newspaper content frame.
	 *
	 * @param string                                                                                            $page   'all' or a class slug.
	 * @param array{cards: list<array<string, mixed>>, fetched_at: int, days: int, checked: int, error: string} $stored Stored list.
	 * @param array<string, string>                                                                             $state  Filter state.
	 */
	public static function page( string $page, array $stored, array $state ): string {
		$cards = HS_Arena_Card_Tiers_Data::for_page( $stored['cards'], $page );
		$head  = self::masthead( $page, count( $cards ), $stored['fetched_at'], $stored['days'] );
		$nav   = self::switcher( $page );
		if ( array() === $cards ) {
			return self::frame(
				$nav . '<p class="hs-ctl-note">Статистика карт загружается и появится здесь в течение часа. Пока можно посмотреть <a href="' . esc_url( home_url( '/arena/class-tier-list/' ) ) . '">тир-лист классов Арены</a> и <a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">колоды на 12 побед</a>.</p>' . HS_Arena_Card_Tiers_Blocks::more( $page ),
				$head,
				$page
			);
		}
		$rows = self::sorted( $cards, $state['sort'], $state['order'] );
		$body = '';
		$seen = 0;
		foreach ( $rows as $index => $card ) {
			$shown = self::matches( $card, $state, $page );
			$seen += $shown ? 1 : 0;
			$body .= HS_Arena_Card_Tiers_Blocks::row( $card, $page, $shown, $index < self::EAGER );
		}
		return self::frame(
			$nav
			. '<p class="hs-ctl-intro">' . self::intro( $page, count( $cards ), $stored['days'] ) . '</p>'
			. HS_Arena_Card_Tiers_Blocks::filters( $page, $cards, $state, $seen )
			. HS_Arena_Card_Tiers_Blocks::table( $page, $body, $state )
			. '<p class="hs-ctl-note hs-ctl-empty" data-empty' . ( 0 === $seen ? '' : ' hidden' ) . '>Ничего не нашлось: ослабьте фильтры или <a href="' . esc_url( HS_Arena_Card_Tiers_Page::path( $page ) ) . '" data-reset>сбросьте их</a>.</p>'
			. ( 'all' === $page ? HS_Arena_Card_Tiers_Blocks::overview( $stored['cards'] ) : '' )
			. HS_Arena_Card_Tiers_Blocks::legend( $stored['cards'] )
			. HS_Arena_Card_Tiers_Blocks::more( $page ),
			$head,
			$page
		);
	}

	/**
	 * Cards in the order of a sort key; ties keep the tier order.
	 *
	 * @param list<array<string, mixed>> $cards Cards, best first.
	 * @param string                     $sort  Sort key.
	 * @param string                     $order asc or desc.
	 * @return list<array<string, mixed>>
	 */
	public static function sorted( array $cards, string $sort, string $order ): array {
		$position = array_flip( array_column( $cards, 'id' ) );
		usort(
			$cards,
			static function ( array $a, array $b ) use ( $sort, $order, $position ): int {
				$left  = 'name' === $sort ? mb_strtolower( (string) $a['name'] ) : $a[ $sort ];
				$right = 'name' === $sort ? mb_strtolower( (string) $b['name'] ) : $b[ $sort ];
				if ( $left !== $right ) {
					// A missing figure is always last.
					if ( null === $left || null === $right ) {
						return null === $left ? 1 : -1;
					}
					$result = 'name' === $sort ? strcmp( $left, $right ) : $left <=> $right;
					return 'asc' === $order ? $result : -$result;
				}
				return $position[ $a['id'] ] <=> $position[ $b['id'] ];
			}
		);
		return $cards;
	}

	/**
	 * Whether a card passes the filters.
	 *
	 * @param array<string, mixed>  $card  Card.
	 * @param array<string, string> $state Filter state.
	 * @param string                $page  'all' or a class slug.
	 */
	public static function matches( array $card, array $state, string $page ): bool {
		if ( '' !== $state['tier'] && $card['tier'] !== $state['tier'] ) {
			return false;
		}
		if ( '' !== $state['rarity'] && $card['rarity'] !== $state['rarity'] ) {
			return false;
		}
		if ( '' !== $state['type'] && $card['type'] !== $state['type'] ) {
			return false;
		}
		if ( '' !== $state['cost'] && ( null === $card['cost'] || ( '7' === $state['cost'] ? $card['cost'] < 7 : (string) $card['cost'] !== $state['cost'] ) ) ) {
			return false;
		}
		if ( '' !== $state['cards'] && ( 'neutral' === $card['class'] ) !== ( 'neutral' === $state['cards'] ) ) {
			return false;
		}
		unset( $page );
		return '' === $state['q'] || str_contains( self::search_text( $card['name'] . ' ' . $card['id'] ), self::search_text( $state['q'] ) );
	}

	/**
	 * Heading band: Arena art, crumbs, title, one line and two counters.
	 *
	 * @param string $page    'all' or a class slug.
	 * @param int    $count   Cards on the page.
	 * @param int    $fetched When the statistics were collected.
	 * @param int    $days    Days the statistics cover.
	 */
	private static function masthead( string $page, int $count, int $fetched, int $days ): string {
		$stats = '';
		if ( $count > 0 ) {
			$stats .= '<li><b>' . $count . '</b> ' . esc_html( self::plural( $count, 'карта', 'карты', 'карт' ) ) . '</li>';
		}
		if ( $days > 0 ) {
			$stats .= '<li>статистика за <b>' . $days . '</b> ' . esc_html( self::plural( $days, 'день', 'дня', 'дней' ) ) . '</li>';
		}
		if ( $fetched > 0 ) {
			$stats .= '<li>обновлено <b><time datetime="' . esc_attr( gmdate( 'c', $fetched ) ) . '">' . esc_html( self::date( $fetched ) ) . '</time></b></li>';
		}
		$crest = 'all' === $page ? '' : self::crest( $page, 40, true );
		return '<header class="hs-ctl-band">' . self::band_art()
			. '<div class="td-container hs-ctl-band__in"><div class="hs-ctl-band__text">'
			. self::crumbs( $page )
			. '<h1 class="hs-ctl-band__title">' . $crest . '<span>' . esc_html( self::heading( $page ) ) . '</span></h1>'
			. '<p class="hs-ctl-band__desc">' . esc_html( self::lead( $page ) ) . '</p>'
			. ( '' !== $stats ? '<ul class="hs-ctl-band__stats">' . $stats . '</ul>' : '' )
			. '</div></div></header>';
	}

	/**
	 * One line under the title.
	 *
	 * @param string $page 'all' or a class slug.
	 */
	private static function lead( string $page ): string {
		if ( 'all' === $page ) {
			return 'Какие карты брать на драфте Арены: тиры от S до F, винрейт колоды и частота выбора каждой карты.';
		}
		if ( 'neutral' === $page ) {
			return 'Нейтральные карты, которые попадаются любому классу: тир, винрейт и как часто их берут на драфте.';
		}
		return 'Классовые и нейтральные карты, которые может предложить драфт за ' . HS_Arena_Card_Tiers_Data::GENITIVE[ $page ] . ': тир, винрейт и частота выбора.';
	}

	/**
	 * Introduction under the switcher: what the page shows and how to read it.
	 *
	 * @param string $page  'all' or a class slug.
	 * @param int    $count Cards on the page.
	 * @param int    $days  Days the statistics cover.
	 */
	private static function intro( string $page, int $count, int $days ): string {
		$period = $days > 0 ? ' за последние ' . $days . ' ' . self::plural( $days, 'день', 'дня', 'дней' ) : '';
		if ( 'all' === $page ) {
			$text = 'Здесь собраны карты тиров S и A всех классов — ' . $count . ' ' . self::plural( $count, 'карта', 'карты', 'карт' )
				. ', которые чаще всего приводят колоду к победам на Арене' . $period . '. Тир зависит от винрейта колод с картой: чем он выше, тем ближе карта к S. '
				. 'Выберите класс выше, чтобы увидеть все его карты вместе с нейтральными, или отфильтруйте список по стоимости, редкости и типу.';
		} elseif ( 'neutral' === $page ) {
			$text = 'Все ' . $count . ' ' . self::plural( $count, 'нейтральная карта', 'нейтральные карты', 'нейтральных карт' ) . ' Арены с тиром и статистикой' . $period
				. '. Нейтральные карты приходят на драфте любому классу, поэтому их оценка — общая для всех. Сравнивайте винрейт колоды с частотой выбора: карта с высоким винрейтом, которую редко берут, часто недооценена.';
		} else {
			$text = 'Тир-лист для драфта за ' . HS_Arena_Card_Tiers_Data::GENITIVE[ $page ] . ': ' . $count . ' ' . self::plural( $count, 'карта', 'карты', 'карт' )
				. ' — классовые и нейтральные' . $period . '. Тир зависит от винрейта колод с картой: чем он выше, тем ближе карта к S. '
				. 'Фильтр «Карты» оставляет только классовые или только нейтральные, а заголовки столбцов сортируют таблицу.';
		}
		return esc_html( $text );
	}

	/**
	 * Главная › Арена › Тир-лист карт [› Класс].
	 *
	 * @param string $page 'all' or a class slug.
	 */
	private static function crumbs( string $page ): string {
		$crumbs = array( '<a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>', '<a href="' . esc_url( home_url( '/arena/' ) ) . '">Арена</a>' );
		if ( 'all' === $page ) {
			$crumbs[] = '<span aria-current="page">Тир-лист карт</span>';
		} else {
			$crumbs[] = '<a href="' . esc_url( HS_Arena_Card_Tiers_Page::url() ) . '">Тир-лист карт</a>';
			$crumbs[] = '<span aria-current="page">' . esc_html( self::label( $page ) ) . '</span>';
		}
		return '<nav class="hs-ctl-band__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-ctl-band__sep" aria-hidden="true">›</span>', $crumbs ) . '</nav>';
	}

	/** The Arena art of the category pages behind the band; the band keeps its gradient without it. */
	private static function band_art(): string {
		$art = self::band_sources();
		if ( null === $art ) {
			return '';
		}
		return '<img class="hs-ctl-band__art" src="' . esc_url( $art['small'] ) . '" srcset="' . esc_attr( self::band_srcset( $art ) ) . '" sizes="' . esc_attr( self::BAND_SIZES ) . '" alt="" width="1319" height="439" fetchpriority="high" decoding="async" loading="eager" data-no-lazy="1">';
	}

	/**
	 * Files of the heading art: 700 px and 1319 px wide. Null when the category art is missing.
	 *
	 * @return array{small: string, large: string, width: int, height: int}|null
	 */
	public static function band_sources(): ?array {
		$file = dirname( __DIR__ ) . '/' . self::BAND_ART;
		if ( ! is_file( $file . '-700.webp' ) || ! is_file( $file . '-1400.webp' ) ) {
			return null;
		}
		$base = plugin_dir_url( $file . '-700.webp' ) . basename( self::BAND_ART );
		return array(
			'small'  => $base . '-700.webp',
			'large'  => $base . '-1400.webp',
			'width'  => 1319,
			'height' => 439,
		);
	}

	/**
	 * Responsive set of the heading art, escaped as URLs (the caller escapes the attribute).
	 *
	 * @param array{small: string, large: string} $art Heading art files.
	 */
	public static function band_srcset( array $art ): string {
		return esc_url( $art['small'] ) . ' 700w, ' . esc_url( $art['large'] ) . ' 1319w';
	}

	/**
	 * Class switcher: plain links to the overview, every class page and the neutral page.
	 *
	 * @param string $page Current page.
	 */
	private static function switcher( string $page ): string {
		$items = '';
		foreach ( array_merge( array( 'all' ), array_keys( HS_Arena_Card_Tiers_Data::CLASSES ) ) as $key ) {
			$current = $key === $page ? ' aria-current="page"' : '';
			$name    = 'all' === $key ? 'Лучшие' : ( 'neutral' === $key ? 'Нейтральные' : HS_Arena_Card_Tiers_Data::CLASSES[ $key ] );
			$icon    = 'all' === $key ? '<span class="hs-ctl-switch__all" aria-hidden="true">S·A</span>' : self::crest( $key, 28, false );
			$items  .= '<li><a href="' . esc_url( HS_Arena_Card_Tiers_Page::path( $key ) ) . '"' . $current . ' title="' . esc_attr( 'all' === $key ? 'Лучшие карты всех классов' : $name ) . '">'
				. $icon . '<span class="hs-ctl-switch__name">' . esc_html( $name ) . '</span></a></li>';
		}
		return '<nav class="hs-ctl-switch" aria-label="Класс"><ul>' . $items . '</ul></nav>';
	}

	/**
	 * Class crest: the local class picture, a plain ring for neutral cards.
	 *
	 * @param string $key   Class slug or neutral.
	 * @param int    $size  Pixels.
	 * @param bool   $eager Whether it is above the fold (no lazy loading).
	 */
	public static function crest( string $key, int $size, bool $eager ): string {
		if ( 'neutral' === $key || ! isset( HS_Arena_Card_Tiers_Data::GENITIVE[ $key ] ) ) {
			return str_replace( array( 'width="24" height="24"' ), array( 'width="' . $size . '" height="' . $size . '"' ), self::NEUTRAL );
		}
		$file = dirname( __DIR__ ) . '/hs-arena-legendaries/classes/' . str_replace( '-', '', $key ) . '.webp';
		return '<img class="hs-ctl-crest" src="' . esc_url( plugin_dir_url( $file ) . basename( $file ) ) . '" alt="" width="' . $size . '" height="' . $size . '" decoding="async"' . ( $eager ? ' data-no-lazy="1"' : ' loading="lazy"' ) . '>';
	}

	/**
	 * «60,8%», «1,25», «12 345» or a dash.
	 *
	 * @param string     $key   Figure key.
	 * @param float|null $value Value.
	 */
	public static function figure( string $key, $value ): string {
		if ( null === $value ) {
			return '—';
		}
		if ( 'games' === $key ) {
			return number_format( (float) $value, 0, ',', ' ' );
		}
		$digits = self::FIGURES[ $key ][3];
		return number_format( (float) $value, $digits, ',', '' ) . ( 'copies' === $key ? '' : '%' );
	}

	/**
	 * Good or weak mark of a win rate cell.
	 *
	 * @param string     $key   Figure key.
	 * @param float|null $value Value.
	 */
	public static function mark( string $key, $value ): string {
		if ( null === $value || ! in_array( $key, array( 'wr', 'played', 'drawn' ), true ) ) {
			return '';
		}
		if ( $value >= self::WINRATE_GOOD ) {
			return 'is-good';
		}
		return $value < self::WINRATE_WEAK ? 'is-weak' : '';
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $count Number.
	 * @param string $one   Form for 1, 21.
	 * @param string $few   Form for 2–4, 22–24.
	 * @param string $many  Form for 0, 5–20.
	 */
	public static function plural( int $count, string $one, string $few, string $many ): string {
		$mod100 = $count % 100;
		$mod10  = $count % 10;
		if ( $mod100 >= 11 && $mod100 <= 14 ) {
			return $many;
		}
		if ( 1 === $mod10 ) {
			return $one;
		}
		return $mod10 >= 2 && $mod10 <= 4 ? $few : $many;
	}

	/**
	 * Rendered Russian card image.
	 *
	 * @param string $id    Card id.
	 * @param int    $width 256 or 512.
	 */
	public static function render( string $id, int $width ): string {
		return self::RENDER . $width . 'x/' . rawurlencode( $id ) . '.png';
	}

	/**
	 * Lower case without «ё», as the script compares it.
	 *
	 * @param string $text Card name.
	 */
	public static function search_text( string $text ): string {
		return str_replace( 'ё', 'е', mb_strtolower( $text ) );
	}

	/**
	 * «5 декабря, 20:00» in the site time zone.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function date( int $timestamp ): string {
		$text = wp_date( 'j F, H:i', $timestamp );
		return false === $text ? '' : $text;
	}

	/**
	 * The heading band across the site's content width, then the Newspaper content frame.
	 *
	 * @param string $body Page markup.
	 * @param string $head Heading band.
	 * @param string $page Page key.
	 */
	private static function frame( string $body, string $head, string $page ): string {
		return '<main id="hs-arena-card-tiers" class="hs-ctl" data-page="' . esc_attr( $page ) . '" data-card-base="' . esc_url( self::RENDER . '256x/' ) . '">'
			. '<div class="td-container-wrap hs-ctl-headwrap">' . $head . '</div>'
			. '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content"><div class="hs-ctl-body">'
			. $body . '</div></div></div></div></div></main>';
	}
}
