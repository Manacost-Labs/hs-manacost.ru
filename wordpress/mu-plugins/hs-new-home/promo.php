<?php
/**
 * Hand-kept part of the new home page: events, two season panels and first steps.
 *
 * An event shows from `from` through `until` (Moscow dates) and then leaves by itself. The season panels change with an
 * expansion or a Battlegrounds season: replace the name, the picture and the links here.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Nothing here comes from readers or the database. */
final class HS_New_Home_Promo {

	public const BOOSTY = 'https://boosty.to/kolodahearthstone';

	/** Slugs of the articles in «С чего начать», in order. */
	public const STARTER = array( 'gajd-kak-nachat-igrat-hearthstone', 'gajd-po-kraftu-epikov-i-legendarok-temnoj-imperii', 'tir-odin-sushestva-polya-srazhenii' );

	private const PATCH = '/obnovlenie-37-2-15-j-sezone-polej-srazhenij-5-novyh-kart-standarta/';

	/**
	 * `bar` is the short name in «Прямо сейчас»; without it the event shows only in the list, where `text` is a few words.
	 * The link opens the article at `part`, the id of an anchor in it, and at `find`, words of the heading below that
	 * anchor. For a browser that cannot look for words home.js leaves the anchor alone.
	 */
	private const EVENTS = array(
		array(
			'icon'  => 'winter',
			'bar'   => 'Зимний покров',
			'when'  => 'до 29 декабря',
			'short' => 'до 29 дек',
			'title' => 'Зимний покров',
			'text'  => 'Награды за задания',
			'path'  => self::PATCH,
			'part'  => 'events',
			'find'  => 'Событие «Зимний покров»',
			'from'  => '2026-12-01',
			'until' => '2026-12-29',
		),
		array(
			'icon'  => 'calendar',
			'bar'   => 'Новый год',
			'when'  => 'до 12 января',
			'short' => 'до 12 янв',
			'title' => 'Новый год',
			'text'  => 'Новые задания',
			'path'  => self::PATCH,
			'part'  => 'events',
			'find'  => 'Событие «Новый год!»',
			'from'  => '2026-12-29',
			'until' => '2027-01-12',
		),
		array(
			'icon'  => 'parcel',
			'bar'   => 'Рубашка в подарок',
			'when'  => 'до 12 января',
			'short' => '',
			'title' => 'Рубашка «Карнавал»',
			'text'  => 'Бесплатно в магазине игры',
			'path'  => self::PATCH,
			'part'  => 'gift',
			'find'  => 'Забирайте бесплатную рубашку карт «Карнавал»',
			'from'  => '2026-12-01',
			'until' => '2027-01-12',
		),
		array(
			'icon'  => 'bg',
			'bar'   => '15-й сезон БГ',
			'when'  => '',
			'short' => '',
			'title' => 'Искажённая Империя',
			'text'  => '15-й сезон Полей сражений',
			'path'  => self::PATCH,
			'part'  => 'bg',
			'find'  => '',
			'from'  => '2026-12-01',
			'until' => '2027-04-01',
		),
		array(
			'icon'  => 'news',
			'bar'   => '',
			'when'  => '',
			'short' => '',
			'title' => 'Патч 37.2.2',
			'text'  => 'Нерфы Стандарта и баны Арены',
			'path'  => '/obnovlenie-37-2-2-balans-standarta-polej-srazhenij-i-areny/',
			'part'  => 'standart',
			'find'  => 'Комментарий разработчиков: Приветствуем',
			'from'  => '2026-12-11',
			'until' => '2027-01-20',
		),
	);

	/** Two panels; `tab` is the short name on phones. Each link: icon, name, path. */
	public const SEASONS = array(
		'addon'  => array(
			'tab'   => array( 'allcards', 'Дополнение' ),
			'over'  => 'Дополнение Hearthstone',
			'name'  => 'Власть Тёмной Империи',
			'image' => array( 'img/addon.webp', 800, 400 ),
			'links' => array(
				array( 'allcards', 'Все карты', '/vse-karty-dopolneniya-vlast-temnoj-imperii/' ),
				array( 'dust', 'Что крафтить', '/gajd-po-kraftu-epikov-i-legendarok-temnoj-imperii/' ),
				array( 'star', 'Колоды для Легенды', '/luchshie-kolody-temnoj-imperii-dlya-vzyatiya-legendy-dekabrj/' ),
				array( 'shard', 'Бюджетные колоды', '/top-10-byudzhetnyh-kolod-temnoj-imperii-za-5000-pyli/' ),
				array( 'rewards', 'Лента наград', '/novaya-lenta-nagrad-v-dopolnenii-vlast-temnoj-imperii/' ),
				array( 'trend', 'Разбор меты', '/category/meta-game/' ),
			),
		),
		'season' => array(
			'tab'   => array( 'bg', 'БГ · 15-й сезон' ),
			'over'  => 'Поля сражений · 15-й сезон',
			'name'  => 'Искажённая Империя',
			'image' => array( 'img/season.webp', 900, 457 ),
			'links' => array(
				array( 'helm', 'Тир-лист героев', '/luchshie-i-xudshie-geroi-polej-srazhenij/' ),
				array( 'portal', 'Мета и Хрономалии', '/battleground-meta/' ),
				array( 'tactics', '10 стратегий', '/10-strategij-iz-rannego-dostupa-15-go-sezona-polej-srazhenij/' ),
				array( 'hourglass', 'Гайд по Вечносу', '/gajd-po-vechnosu-na-polyah-srazhenij/' ),
				array( 'scroll', 'Все изменения', '/vse-izmeneniya-15-go-sezona-polej-srazhenij-sushhestva-zaklinaniya-hronomalii/' ),
				array( 'balance', 'Баланс 37.2.2', '/obzor-patcha-polej-srazhenij-37-2-2/' ),
			),
		),
	);

	/**
	 * Events of a day, ending soonest first; `path` leads to the right part of the article.
	 *
	 * @param string $today Moscow date, Y-m-d.
	 * @return list<array<string, string>>
	 */
	public static function events( string $today ): array {
		$events = array_filter( self::EVENTS, static fn( array $event ): bool => $event['from'] <= $today && $today <= $event['until'] );
		usort( $events, static fn( array $a, array $b ): int => $a['until'] <=> $b['until'] );
		return array_map(
			static function ( array $event ): array {
				$event['path'] .= '#' . $event['part'] . ( '' === $event['find'] ? '' : ':~:text=' . rawurlencode( $event['find'] ) );
				return $event;
			},
			$events
		);
	}
}
