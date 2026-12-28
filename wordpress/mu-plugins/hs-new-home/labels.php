<?php
/**
 * Short captions of an article: game mode, topic and kind.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Captions come only from the article's own categories and title. */
final class HS_New_Home_Labels {

	public const NEWS = array( 'novosti', 'bluepost' );

	private const MODES = array(
		'std'   => 'Стандарт',
		'bg'    => 'Поля сражений',
		'wild'  => 'Вольный',
		'arena' => 'Арена',
		'brawl' => 'Потасовка',
		'news'  => 'Новости',
	);

	/** Categories that decide the game mode, most telling first. */
	private const MODE_BY_CATEGORY = array(
		'polya-srazhenij'   => 'bg',
		'volnyj-rezhim'     => 'wild',
		'arena-hearthstone' => 'arena',
		'top-decks-article' => 'std',
		'pot'               => 'brawl',
	);

	private const CLASSES = array(
		'warrior-hearthstone'     => 'Воин',
		'druid-hearthstone'       => 'Друид',
		'zhrec'                   => 'Жрец',
		'mage-hearthstone'        => 'Маг',
		'hunter-hearthstone'      => 'Охотник',
		'oxotnik-na-demonov'      => 'Охотник на демонов',
		'paladin-hearthstone'     => 'Паладин',
		'rogue-hearthstone'       => 'Разбойник',
		'deathknight-hearthstone' => 'Рыцарь смерти',
		'lock-hearthstone'        => 'Чернокнижник',
		'shaman-hearthstone'      => 'Шаман',
	);

	private const TOPICS = array(
		'meta-game'                            => 'Мета',
		'gajdy-po-strategijam-polej-srazhenij' => 'Стратегии',
		'gajdy-geroi-polej-srazhenij'          => 'Герои',
		'top-decks-article'                    => 'Подборка',
		'podborka'                             => 'Подборка',
		'new-player-hearthstone'               => 'Новичкам',
	);

	/** Words of a news title and their caption. */
	private const NEWS_TOPICS = array(
		'/нерф|баланс/iu'             => 'Баланс',
		'/^(обновлени|патч|тизер)/iu' => 'Патч',
		'/киберспорт|masters/iu'      => 'Киберспорт',
		'/потасовк/iu'                => 'Потасовка',
	);

	/**
	 * Game mode key: std, bg, wild, arena, brawl or news.
	 *
	 * @param string[] $slugs Category slugs.
	 */
	public static function mode( array $slugs ): string {
		if ( array_intersect( self::NEWS, $slugs ) ) {
			return 'news';
		}
		foreach ( self::MODE_BY_CATEGORY as $slug => $mode ) {
			if ( in_array( $slug, $slugs, true ) ) {
				return $mode;
			}
		}
		return 'std';
	}

	/**
	 * Caption of a mode.
	 *
	 * @param string $mode Mode key.
	 */
	public static function mode_name( string $mode ): string {
		return self::MODES[ $mode ] ?? self::MODES['std'];
	}

	/**
	 * Topic inside a section where the mode is already in its heading.
	 *
	 * @param string[] $slugs Category slugs.
	 * @param string   $title Article title.
	 */
	public static function topic( array $slugs, string $title ): string {
		$mode = self::mode( $slugs );
		if ( 'news' === $mode ) {
			foreach ( self::NEWS_TOPICS as $pattern => $name ) {
				if ( 1 === preg_match( $pattern, $title ) ) {
					return $name;
				}
			}
			return 'Новости';
		}
		if ( 'brawl' === $mode ) {
			return self::MODES['brawl'];
		}
		foreach ( self::CLASSES + self::TOPICS as $slug => $name ) {
			if ( in_array( $slug, $slugs, true ) ) {
				return $name;
			}
		}
		return 1 === preg_match( '/мета-отч[её]т/iu', $title ) ? 'Мета' : 'Гайд';
	}

	/**
	 * Kind of the article beside its mode; empty when the mode says it all.
	 *
	 * @param string[] $slugs Category slugs.
	 * @param string   $title Article title.
	 */
	public static function kind( array $slugs, string $title ): string {
		$mode = self::mode( $slugs );
		if ( 'news' === $mode || 'brawl' === $mode ) {
			return '';
		}
		$topic = self::topic( $slugs, $title );
		if ( 'Мета' === $topic || in_array( 'analitika-hearthstone', $slugs, true ) ) {
			return 'Аналитика';
		}
		return 'Подборка' === $topic ? $topic : 'Гайд';
	}
}
