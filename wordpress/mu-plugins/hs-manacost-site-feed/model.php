<?php
/**
 * Site feed rules: filters, post classification and request parsing.
 *
 * Pure helpers stay free of WordPress calls so the fixture can test them.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classification and request rules for the «Лента сайта» page.
 */
final class HS_Site_Feed_Model {

	/** Posts in the «Последние статьи» block, pinned above every filter and page and left out of the lists. */
	public const TOP = 5;

	/** Feed rows per page. */
	public const PER_PAGE = 15;

	/** Highest page number the feed answers; later pages are 404. */
	public const MAX_PAGE = 400;

	/** Filter tabs: query value => label. */
	public const FILTERS = array(
		'novosti'   => 'Новости',
		'gaidy'     => 'Гайды',
		'meta'      => 'Мета-отчёты',
		'kolody'    => 'Колоды',
		'polya'     => 'Поля сражений',
		'arena'     => 'Арена',
		'volnyj'    => 'Вольный',
		'potasovka' => 'Потасовка',
		'vip'       => 'VIP',
	);

	/** Category groups by slug. */
	public const GROUPS = array(
		'brawl' => array( 'pot' ),
		'meta'  => array( 'meta-game' ),
		'decks' => array( 'top-decks-article' ),
		'news'  => array( 'novosti', 'bluepost', 'new-dopolnenie' ),
		'bg'    => array( 'polya-srazhenij', 'gajdy-po-strategijam-polej-srazhenij', 'gajdy-polja-srazhenij' ),
		'arena' => array( 'arena-hearthstone' ),
		'wild'  => array( 'volnyj-rezhim' ),
		'vip'   => array( 'vip' ),
	);

	/** Class key => [category slug, label]; order matches the crest sprite. */
	public const CLASSES = array(
		'deathknight' => array( 'deathknight-hearthstone', 'Рыцарь смерти' ),
		'demonhunter' => array( 'oxotnik-na-demonov', 'Охотник на демонов' ),
		'druid'       => array( 'druid-hearthstone', 'Друид' ),
		'hunter'      => array( 'hunter-hearthstone', 'Охотник' ),
		'mage'        => array( 'mage-hearthstone', 'Маг' ),
		'paladin'     => array( 'paladin-hearthstone', 'Паладин' ),
		'priest'      => array( 'zhrec', 'Жрец' ),
		'rogue'       => array( 'rogue-hearthstone', 'Разбойник' ),
		'shaman'      => array( 'shaman-hearthstone', 'Шаман' ),
		'warlock'     => array( 'lock-hearthstone', 'Чернокнижник' ),
		'warrior'     => array( 'warrior-hearthstone', 'Воин' ),
	);

	/** Meta reports are often filed under guides, so the title decides too. */
	public const META_TITLE = '/мета-отч[её]т|vicious syndicate/iu';

	/**
	 * Read the filter, class, category and page from a query array; unknown values fall back to defaults.
	 * A category from the «Все рубрики» list replaces the tab and class filters.
	 *
	 * @param array<string, mixed> $query   Raw query arguments.
	 * @param string[]             $rubrics Allowed category slugs.
	 * @return array{tip: string, klass: string, rubrika: string, page: int}
	 */
	public static function parse_request( array $query, array $rubrics = array() ): array {
		$tip     = isset( $query['tip'] ) && is_string( $query['tip'] ) ? $query['tip'] : '';
		$tip     = isset( self::FILTERS[ $tip ] ) ? $tip : '';
		$klass   = isset( $query['klass'] ) && is_string( $query['klass'] ) ? $query['klass'] : '';
		$klass   = 'gaidy' === $tip && isset( self::CLASSES[ $klass ] ) ? $klass : '';
		$page    = isset( $query['str'] ) && is_string( $query['str'] ) && preg_match( '/^[1-9][0-9]{0,3}$/', $query['str'] ) ? (int) $query['str'] : 1;
		$rubrika = isset( $query['rubrika'] ) && is_string( $query['rubrika'] ) && in_array( $query['rubrika'], $rubrics, true ) ? $query['rubrika'] : '';
		if ( '' !== $rubrika ) {
			$tip   = '';
			$klass = '';
		}
		return array(
			'tip'     => $tip,
			'klass'   => $klass,
			'rubrika' => $rubrika,
			'page'    => $page,
		);
	}

	/**
	 * Main type of a post: brawl, meta, decks, news or guide (first match wins).
	 *
	 * @param string[] $slugs Category slugs of the post.
	 * @param string   $title Post title.
	 */
	public static function type( array $slugs, string $title ): string {
		if ( self::in_group( $slugs, 'brawl' ) ) {
			return 'brawl';
		}
		if ( self::in_group( $slugs, 'meta' ) || 1 === preg_match( self::META_TITLE, $title ) ) {
			return 'meta';
		}
		foreach ( array( 'decks', 'news' ) as $group ) {
			if ( self::in_group( $slugs, $group ) ) {
				return $group;
			}
		}
		return 'guide';
	}

	/**
	 * Short label shown on the card.
	 *
	 * @param string[] $slugs Category slugs of the post.
	 * @param string   $title Post title.
	 */
	public static function type_label( array $slugs, string $title ): string {
		switch ( self::type( $slugs, $title ) ) {
			case 'brawl':
				return 'Потасовка';
			case 'meta':
				return 'Мета-отчёт';
			case 'decks':
				return 'Подборка колод';
			case 'news':
				if ( 1 === preg_match( '/^обновление|патч/iu', $title ) ) {
					return 'Патч';
				}
				return in_array( 'bluepost', $slugs, true ) ? 'Блюпост' : 'Новости';
		}
		return in_array( 'analitika-hearthstone', $slugs, true ) ? 'Аналитика' : 'Гайд';
	}

	/**
	 * Game mode text: «Поля сражений», «Арена», «Вольный», «Все режимы» or «Стандарт».
	 *
	 * @param string[] $slugs Category slugs of the post.
	 * @param string   $title Post title.
	 */
	public static function mode_label( array $slugs, string $title ): string {
		$modes = array();
		foreach ( array(
			'bg'    => 'Поля сражений',
			'arena' => 'Арена',
			'wild'  => 'Вольный',
		) as $group => $label ) {
			if ( self::in_group( $slugs, $group ) ) {
				$modes[] = $label;
			}
		}
		if ( count( $modes ) > 2 ) {
			return 'Все режимы';
		}
		if ( $modes ) {
			return implode( ', ', $modes );
		}
		return in_array( self::type( $slugs, $title ), array( 'guide', 'meta', 'decks' ), true ) ? 'Стандарт' : '';
	}

	/**
	 * Class key of a class guide, or an empty string.
	 *
	 * @param string[] $slugs Category slugs of the post.
	 */
	public static function class_key( array $slugs ): string {
		foreach ( self::CLASSES as $key => $class ) {
			if ( in_array( $class[0], $slugs, true ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Reading time in minutes for a word count.
	 *
	 * @param int $words Words in the article body.
	 */
	public static function read_minutes( int $words ): int {
		return max( 1, (int) round( $words / 200 ) );
	}

	/**
	 * Compact view counter: 950, «2,9 тыс.», «12 тыс.».
	 *
	 * @param int $views Total views.
	 */
	public static function views_label( int $views ): string {
		if ( $views < 1000 ) {
			return (string) $views;
		}
		$thousands = $views >= 10000 ? (string) round( $views / 1000 ) : str_replace( '.', ',', (string) round( $views / 1000, 1 ) );
		return preg_replace( '/,0$/', '', $thousands ) . ' тыс.';
	}

	/**
	 * Number of feed pages for a result size (the top block's posts are already left out).
	 *
	 * @param int $found Posts matching the filter.
	 */
	public static function page_count( int $found ): int {
		return min( self::MAX_PAGE, max( 1, (int) ceil( $found / self::PER_PAGE ) ) );
	}

	/**
	 * Page numbers of the pager: first, last, the current page with its neighbours,
	 * four numbers near either end, and never a «…» in place of one page.
	 *
	 * @param int $current Current page.
	 * @param int $pages Page count.
	 * @return int[]
	 */
	public static function pager_numbers( int $current, int $pages ): array {
		$numbers = array( 1, $pages, $current - 1, $current, $current + 1 );
		if ( $current <= 3 ) {
			array_push( $numbers, 2, 3, 4 );
		}
		if ( $current >= $pages - 2 ) {
			array_push( $numbers, $pages - 1, $pages - 2, $pages - 3 );
		}
		$numbers = array_values( array_unique( array_filter( $numbers, static fn( int $n ): bool => $n >= 1 && $n <= $pages ) ) );
		sort( $numbers );
		// A «…» that would hide a single page shows that page instead.
		$filled = array();
		foreach ( $numbers as $number ) {
			$last = end( $filled );
			if ( false !== $last && $number === $last + 2 ) {
				$filled[] = $last + 1;
			}
			$filled[] = $number;
		}
		return $filled;
	}

	/**
	 * Row offset of a page.
	 *
	 * @param int $page Page number from 1.
	 */
	public static function offset( int $page ): int {
		return ( max( 1, $page ) - 1 ) * self::PER_PAGE;
	}

	/**
	 * Whether a post belongs to a category group.
	 *
	 * @param string[] $slugs Category slugs of the post.
	 * @param string   $group Group key from GROUPS.
	 */
	public static function in_group( array $slugs, string $group ): bool {
		return (bool) array_intersect( $slugs, self::GROUPS[ $group ] ?? array() );
	}
}
