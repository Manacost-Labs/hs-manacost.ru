<?php
/**
 * Site sections an article can advertise: copy, link and header art of every promo block.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fixed list of promoted pages. The blocks advertise a section; they never show its content.
 *
 * @phpstan-type Page array{path: string, group: string, label: string, kicker: string, title: string, text: string, note: string, cta: string, art: string, focus: int}
 */
final class HS_Page_Promos_Pages {

	/** Dialog groups in display order. */
	public const GROUPS = array(
		'decks'  => 'Колоды',
		'arena'  => 'Арена',
		'bg'     => 'Поля сражений',
		'topics' => 'Разделы и рубрики',
	);

	/**
	 * Bundled art: small file (plaque) and large file (banner), each with its size.
	 * The files are copies of the category header art, owned by this plugin so inserted blocks never
	 * depend on another plugin's assets.
	 */
	public const ARTS = array(
		'ragnaros'         => array( 'ragnaros-700.webp', 700, 233, 'ragnaros-1400.webp', 1400, 467 ),
		'deathwing'        => array( 'deathwing-700.webp', 700, 233, 'deathwing-1400.webp', 862, 287 ),
		'battlegrounds'    => array( 'battlegrounds-820.webp', 820, 315, 'battlegrounds-1640.webp', 1640, 630 ),
		'finley'           => array( 'finley-700.webp', 700, 233, 'finley-1400.webp', 1000, 333 ),
		'brann'            => array( 'brann-700.webp', 700, 233, 'brann-1400.webp', 1200, 400 ),
		'reno'             => array( 'reno-700.webp', 700, 233, 'reno-1400.webp', 1200, 400 ),
		'gurubashi'        => array( 'gurubashi-700.webp', 700, 233, 'gurubashi-1400.webp', 1319, 439 ),
		'arcane-intellect' => array( 'arcane-intellect-700.webp', 700, 233, 'arcane-intellect-1400.webp', 1371, 457 ),
		'alexstrasza'      => array( 'alexstrasza-700.webp', 700, 233, 'alexstrasza-1400.webp', 1042, 347 ),
		'heroes'           => array( 'heroes-838.webp', 838, 216, 'heroes-1676.webp', 1676, 432 ),
		'leeroy'           => array( 'leeroy-700.webp', 700, 233, 'leeroy-1400.webp', 1050, 350 ),
		'kelthuzad'        => array( 'kelthuzad-700.webp', 700, 233, 'kelthuzad-1400.webp', 1024, 341 ),
		'ysera'            => array( 'ysera-700.webp', 700, 233, 'ysera-1400.webp', 1018, 339 ),
		'sylvanas'         => array( 'sylvanas-700.webp', 700, 233, 'sylvanas-1400.webp', 1068, 356 ),
		'bg-heroes'        => array( 'bg-heroes-820.webp', 820, 315, 'bg-heroes-1640.webp', 1640, 630 ),
	);

	/**
	 * Pages served by another plugin that may not be deployed yet: page key => a class of that plugin.
	 * The dialog offers such a page only once its plugin runs, so an article never gets a link to a 404.
	 */
	public const REQUIRES = array(
		'arena-classes' => 'HS_Arena_Class_Tiers_Page',
	);

	/**
	 * Page key => section path, dialog group and label, promo copy (the note sits beside the button and may be
	 * empty), art and its horizontal focus (%).
	 *
	 * @var array<string, Page>
	 */
	public const PAGES = array(
		'top-decks'     => array(
			'path'   => '/hearthstone-top-decks/',
			'group'  => 'decks',
			'label'  => 'Топ колоды — лента колод',
			'kicker' => 'Лента колод',
			'title'  => 'Топ колоды Hearthstone на сегодня',
			'text'   => 'Свежие колоды Легенды с винрейтом и кодом для копирования. Выбирайте и сразу играйте.',
			'note'   => 'Обновляется каждый день',
			'cta'    => 'Открыть ленту колод',
			'art'    => 'ragnaros',
			'focus'  => 72,
		),
		'arena'         => array(
			'path'   => '/arena-decks/',
			'group'  => 'arena',
			'label'  => 'Колоды Арены',
			'kicker' => 'Арена',
			'title'  => 'Колоды Арены на 12 побед',
			'text'   => 'Свежие колоды Арены, набравшие 12 побед, с фильтрами по классу, результату и патчу.',
			'note'   => 'Обновляется каждый день',
			'cta'    => 'Смотреть колоды Арены',
			'art'    => 'gurubashi',
			'focus'  => 58,
		),
		'arena-legends' => array(
			'path'   => '/arena/legendary-groups/',
			'group'  => 'arena',
			'label'  => 'Легендарные группы Арены',
			'kicker' => 'Арена · статистика',
			'title'  => 'Легендарные группы на Арене',
			'text'   => 'Какую легендарку брать на Арене: процент побед, частота выбора и карты, которые приходят вместе с ней.',
			'note'   => 'Фильтр по классу и поиск',
			'cta'    => 'Выбрать легендарку',
			'art'    => 'kelthuzad',
			'focus'  => 65,
		),
		'arena-classes' => array(
			'path'   => '/arena/class-tier-list/',
			'group'  => 'arena',
			'label'  => 'Тир-лист классов Арены',
			'kicker' => 'Арена · тир-лист',
			'title'  => 'Тир-лист классов Арены',
			'text'   => 'Какой класс брать на Арене: процент побед, доля забегов на 7+ побед и частота выбора по дням патча.',
			'note'   => 'Графики и тренд по дням',
			'cta'    => 'Выбрать класс',
			'art'    => 'sylvanas',
			'focus'  => 55,
		),
		'deck-articles' => array(
			'path'   => '/category/top-decks-article/',
			'group'  => 'decks',
			'label'  => 'Подборки колод',
			'kicker' => 'Подборки колод',
			'title'  => 'Подборки сильных колод',
			'text'   => 'Лучшие колоды меты, собранные в одном материале. Найдите колоду под свой стиль игры.',
			'note'   => '',
			'cta'    => 'Смотреть подборки',
			'art'    => 'alexstrasza',
			'focus'  => 40,
		),
		'vs-radar'      => array(
			'path'   => '/vs-radar/',
			'group'  => 'decks',
			'label'  => 'Радар Vicious Syndicate',
			'kicker' => 'Радар Vicious Syndicate',
			'title'  => 'Из каких карт собраны архетипы',
			'text'   => 'Интерактивный радар для каждого класса: популярные архетипы и карты, которые играют вместе.',
			'note'   => 'Все 11 классов',
			'cta'    => 'Открыть радар',
			'art'    => 'arcane-intellect',
			'focus'  => 50,
		),
		'bg-games'      => array(
			'path'   => '/battleground/games/',
			'group'  => 'bg',
			'label'  => 'Финальные столы — игры на Полях сражений',
			'kicker' => 'Поля сражений',
			'title'  => 'Финальные столы сильных игроков',
			'text'   => 'Свежие партии: герой, хрономальные карты, итоговый стол и как он собирался на каждом уровне таверны.',
			'note'   => 'Новые партии каждый час',
			'cta'    => 'Смотреть партии',
			'art'    => 'battlegrounds',
			'focus'  => 50,
		),
		'bg-hero-tiers' => array(
			'path'   => '/battleground/heroes/',
			'group'  => 'bg',
			'label'  => 'Тир-лист героев Полей сражений',
			'kicker' => 'Поля сражений · тир-лист',
			'title'  => 'Тир-лист героев Полей сражений',
			'text'   => 'Какого героя брать: среднее место, доля топ-1 и топ-4, частота выбора, сила героя и лучшие сборки.',
			'note'   => 'Фильтры по рейтингу и броне',
			'cta'    => 'Выбрать героя',
			'art'    => 'bg-heroes',
			'focus'  => 50,
		),
		'bg-timewarp'   => array(
			'path'   => '/battleground/timewarp/',
			'group'  => 'bg',
			'label'  => 'Хрономальные карты — тир-лист Полей сражений',
			'kicker' => 'Поля сражений · тир-лист',
			'title'  => 'Тир-лист хрономальных карт',
			'text'   => 'Какие хрономальные карты сильнее всего: среднее место, доля первых мест и частота выбора по рейтинговым партиям.',
			'note'   => 'Фильтры по рейтингу игроков',
			'cta'    => 'Открыть тир-лист',
			'art'    => 'ysera',
			'focus'  => 58,
		),
		'bg-video'      => array(
			'path'   => '/battleground/video/',
			'group'  => 'bg',
			'label'  => 'Видео по Полям сражений',
			'kicker' => 'Поля сражений · видео',
			'title'  => 'Видео по Полям сражений',
			'text'   => 'Партии сильных игроков с русским дубляжом и переведёнными картами. Новые ролики появляются сами.',
			'note'   => 'С русским дубляжом',
			'cta'    => 'Смотреть видео',
			'art'    => 'leeroy',
			'focus'  => 55,
		),
		'bg-heroes'     => array(
			'path'   => '/category/polya-srazhenij/gajdy-geroi-polej-srazhenij/',
			'group'  => 'bg',
			'label'  => 'Гайды по героям Полей сражений',
			'kicker' => 'Поля сражений · гайды',
			'title'  => 'Гайды по героям Полей сражений',
			'text'   => 'Руководства по героям Полей сражений: как разыгрывать силу героя и во что собираться.',
			'note'   => '',
			'cta'    => 'Читать гайды по героям',
			'art'    => 'finley',
			'focus'  => 52,
		),
		'bg-strategies' => array(
			'path'   => '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/',
			'group'  => 'bg',
			'label'  => 'Гайды по стратегиям Полей сражений',
			'kicker' => 'Поля сражений · гайды',
			'title'  => 'Стратегии для Полей сражений',
			'text'   => 'Сборки, ключевые связки и темп по уровням таверны: гайды, которые помогают поднимать рейтинг.',
			'note'   => '',
			'cta'    => 'Читать гайды по стратегиям',
			'art'    => 'brann',
			'focus'  => 55,
		),
		'vip'           => array(
			'path'   => '/viprazdel/',
			'group'  => 'topics',
			'label'  => 'VIP-раздел',
			'kicker' => 'VIP-раздел',
			'title'  => 'Мета-отчёты и большие гайды для подписчиков',
			'text'   => 'Разборы меты, подробные гайды по колодам и статистика hearthpulse.net в одном разделе.',
			'note'   => 'Для подписчиков на Boosty',
			'cta'    => 'Перейти в VIP-раздел',
			'art'    => 'deathwing',
			'focus'  => 62,
		),
		'wild'          => array(
			'path'   => '/volnyj/',
			'group'  => 'topics',
			'label'  => 'Вольный формат',
			'kicker' => 'Вольный формат',
			'title'  => 'Всё для Вольного формата',
			'text'   => 'Мета-отчёты, гайды и подборки колод для Вольного формата Hearthstone в одном разделе.',
			'note'   => '',
			'cta'    => 'Открыть раздел',
			'art'    => 'reno',
			'focus'  => 64,
		),
		'news'          => array(
			'path'   => '/category/novosti/',
			'group'  => 'topics',
			'label'  => 'Новости Hearthstone',
			'kicker' => 'Новости',
			'title'  => 'Новости Hearthstone',
			'text'   => 'Патчи, анонсы дополнений, изменения баланса и события — следите за игрой вместе с Манакостом.',
			'note'   => '',
			'cta'    => 'Читать новости',
			'art'    => 'heroes',
			'focus'  => 50,
		),
	);

	/**
	 * One promoted page or null for an unknown key.
	 *
	 * @param string $key Page key.
	 * @phpstan-return Page|null
	 * @return array<string, mixed>|null
	 */
	public static function get( string $key ): ?array {
		return self::PAGES[ $key ] ?? null;
	}

	/**
	 * Pages the dialog may offer now: every page whose serving plugin is loaded.
	 *
	 * @phpstan-return array<string, Page>
	 * @return array<string, array<string, mixed>>
	 */
	public static function available(): array {
		return array_filter(
			self::PAGES,
			static fn ( string $key ): bool => ! isset( self::REQUIRES[ $key ] ) || class_exists( self::REQUIRES[ $key ], false ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Section address on the current host.
	 *
	 * @param string $key Page key.
	 */
	public static function url( string $key ): string {
		$page = self::get( $key );
		return null === $page ? '' : home_url( $page['path'] );
	}

	/**
	 * Art file of a page: the large one for the banner, the small one for the plaque.
	 *
	 * @param string $key   Page key.
	 * @param bool   $large Banner size.
	 * @return array{url: string, width: int, height: int}|null
	 */
	public static function art( string $key, bool $large ): ?array {
		$page = self::get( $key );
		$art  = null === $page ? null : ( self::ARTS[ $page['art'] ] ?? null );
		if ( null === $art ) {
			return null;
		}
		list( $file, $width, $height ) = $large ? array_slice( $art, 3, 3 ) : array_slice( $art, 0, 3 );
		return array(
			'url'    => plugins_url( 'art/' . $file, __FILE__ ),
			'width'  => (int) $width,
			'height' => (int) $height,
		);
	}
}
