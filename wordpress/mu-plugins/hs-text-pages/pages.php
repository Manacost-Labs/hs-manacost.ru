<?php
/**
 * Closed list of the text pages: masthead, notes and links of each one.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pages by path. Everything that is not listed keeps the theme template.
 *
 * - art: artwork key of the category mastheads;
 * - desc: one line under the title;
 * - facts: callback with the facts of the masthead;
 * - year: the last year the page was kept up to date, marks an archive page;
 * - now: the section that took its place, path and name;
 * - body: «stored» shows the content as it is, «clean» without old decoration, «rating» as a table, «none» only the lead and the links;
 * - lead: a sentence instead of a lost form or widget;
 * - edit: patterns replaced in the stored content before cleaning;
 * - links: titled lists under the text.
 *
 * @phpstan-type Links array<string, list<array{0: string, 1: string}>>
 * @phpstan-type Page array{art: string, body: string, desc?: string, facts?: array{0: string, 1: string}, year?: int, now?: array{0: string, 1: string}, lead?: string, edit?: array<string, string>, links?: Links}
 */
final class HS_Text_Pages_List {

	/** Section of the league pages, shown on each of them. */
	private const LEAGUE = array(
		'Лига' => array(
			array( '/mhl/pravila/', 'Правила' ),
			array( '/mhl/kalendar/', 'Календарь турниров' ),
			array( '/mhl/priz/', 'Призы первого сезона' ),
		),
	);

	/** What replaced the old offers to advertisers. */
	private const PARTNERS = array(
		'Сейчас на сайте' => array(
			array( '/reklama-na-sajte/', 'Реклама на сайте' ),
			array( '/feedback/', 'Обратная связь' ),
		),
	);

	/** Statistics that replaced the old ratings and deck lists. */
	private const DECKS = array(
		'Сейчас на сайте' => array(
			array( '/hearthstone-top-decks/', 'Лента колод' ),
			array( '/meta/', 'Мета' ),
			array( '/archetypes/', 'Архетипы' ),
			array( '/category/gajdy-hearthstone/', 'Гайды' ),
		),
	);

	/** Links of the old texts that no longer answer. */
	public const LOST = array(
		'http://hs-manacost.ru/o-nas/manacost-team-po-hearthstone/',
		'http://hs-manacost.ru/sc-rejting-mexanika-kart-nachalnaya-koloda-terranov/',
		'http://hs-manacost.ru/gajd-na-xadzhir-goga/',
		'http://hots-manacost.ru/',
		'http://vk.com/hotsmanacost',
		'https://vk.com/zaltirccgportal',
		'https://vk.com/onlyy_smiles',
		'http://vk.com/tridevilhs',
	);

	/**
	 * Settings of a page, null for every other page.
	 *
	 * @param string $path Page path without slashes at the ends.
	 * @return array<string, mixed>|null
	 * @phpstan-return Page|null
	 */
	public static function find( string $path ): ?array {
		return self::service()[ $path ] ?? self::archive()[ $path ] ?? null;
	}

	/**
	 * Pages in use: their own content under the common masthead.
	 *
	 * @return array<string, array<string, mixed>>
	 * @phpstan-return array<string, Page>
	 */
	public static function service(): array {
		return array(
			'o-nas'                      => array(
				'art'   => 'about',
				'body'  => 'stored',
				'desc'  => 'Гайды, колоды и разборы каждого патча — для тех, кто играет в рейтинге, на Арене и на Полях сражений.',
				'facts' => array( 'HS_About_Render', 'facts' ),
			),
			'reklama-na-sajte'           => array(
				'art'  => 'partners',
				'body' => 'stored',
			),
			'politika-konfidencialnosti' => array(
				'art'  => 'privacy',
				'body' => 'clean',
			),
			'jobs'                       => array(
				'art'   => 'jobs',
				'body'  => 'stored',
				'desc'  => 'Пишем, снимаем и рисуем про Hearthstone. Ищем людей в команду — удалённо.',
				'facts' => array( 'HS_Jobs_List', 'facts' ),
			),
			'feedback'                   => array(
				'art'  => 'feedback',
				'body' => 'stored',
				'desc' => 'Нашли ошибку или есть идея? Каждое сообщение читает команда Манакоста.',
			),
		);
	}

	/**
	 * Pages nobody has updated for years. The text stays, the broken part of it is not shown.
	 *
	 * @return array<string, array<string, mixed>>
	 * @phpstan-return array<string, Page>
	 */
	public static function archive(): array {
		return array(
			'o-nas/nashi-kontakty'              => array(
				'art'   => 'feedback',
				'body'  => 'clean',
				'year'  => 2016,
				'now'   => array( '/feedback/', 'Обратная связь' ),
				'links' => self::PARTNERS,
			),
			'contacts'                          => array(
				'art'   => 'feedback',
				'body'  => 'none',
				'year'  => 2016,
				'now'   => array( '/feedback/', 'Обратная связь' ),
				'lead'  => 'Форма вопросов по турниру закрыта.',
				'links' => array(
					'Сейчас на сайте' => array(
						array( '/feedback/', 'Обратная связь' ),
						array( '/pravila-turnira/', 'Правила турниров Manacost' ),
						array( '/tag/turnir-manacost/', 'Статьи о турнирах Manacost' ),
					),
				),
			),
			'o-nas/soc-set'                     => array(
				'art'   => 'feedback',
				'body'  => 'clean',
				'year'  => 2016,
				'now'   => array( '/o-nas/#soczseti', 'Где нас читать' ),
				'links' => array(),
			),
			'o-nas/nashi-partnery'              => array(
				'art'   => 'partners',
				'body'  => 'clean',
				'year'  => 2017,
				'now'   => array( '/reklama-na-sajte/', 'Реклама на сайте' ),
				'links' => array(
					'Партнёры 2017 года' => array(
						array( 'http://www.twitch.tv/setzerr', 'Setzerr на Twitch' ),
						array( 'https://www.youtube.com/user/PhenomenGames', 'PhenomenGames на YouTube' ),
						array( 'https://www.youtube.com/channel/UCAlKWectI6Uyt4SCpp2_Eww', 'Таверна Грува на YouTube' ),
						array( 'http://www.team-empire.org/', 'Team Empire' ),
					),
				),
			),
			'youtube'                           => array(
				'art'   => 'bg-video',
				'body'  => 'clean',
				'year'  => 2017,
				'now'   => array( '/reklama-na-sajte/', 'Реклама на сайте' ),
				'edit'  => array(
					// The price stood in a heading of its own under the name of the package.
					'~</h3>\s*<h3\b[^>]*>\s*<strong>\s*Бесплатно\s*</strong>\s*</h3>~u' => ' — бесплатно</h3>',
					'~</h3>\s*<h3\b[^>]*>\s*<strong>\s*(\d+ руб[^<]*)</strong>\s*</h3>~u' => ' — $1</h3>',
					'~Баннер нашего сайта для блогеров.*?тут[^\n]*~us' => '',
					'~Если вы хотите оформить заказ.*?способ связи\.~us' => '',
				),
				'links' => self::PARTNERS,
			),
			'hscafe'                            => array(
				'art'   => 'old-pages',
				'body'  => 'clean',
				'year'  => 2016,
				'now'   => array( '/reklama-na-sajte/', 'Реклама на сайте' ),
				'edit'  => array(
					// The price stood in a heading of its own under the name of the package.
					'~</h3>\s*<h3\b[^>]*>\s*<strong>\s*Бесплатно\s*</strong>\s*</h3>~u' => ' — бесплатно</h3>',
					'~</h3>\s*<h3\b[^>]*>\s*<strong>\s*(\d+ руб[^<]*)</strong>\s*</h3>~u' => ' — $1</h3>',
					'~Банер нашего сайта для стримов.*?тут[^\n]*~us' => '',
					'~Любой вопрос, а также[^\n]*~u' => '',
				),
				'links' => self::PARTNERS,
			),
			'design'                            => array(
				'art'   => 'assets',
				'body'  => 'clean',
				'year'  => 2016,
				'now'   => array( '/reklama-na-sajte/', 'Реклама на сайте' ),
				'edit'  => array(
					'~\s*Ниже вы можете увидеть примеры наших работ\.~u' => '',
					'~<h4\b.*?</h4>~s' => '',
				),
				'links' => self::PARTNERS,
			),
			'strimy'                            => array(
				'art'   => 'streamers',
				'body'  => 'none',
				'year'  => 2019,
				'now'   => array( '/streamers/', 'Стримеры' ),
				'lead'  => 'Список идущих трансляций теперь в разделе «Стримеры».',
				'links' => array(
					'Сейчас на сайте' => array(
						array( '/streamers/', 'Стримеры Hearthstone' ),
						array( '/strimy/top-strimery-sng/', 'Стримеры СНГ 2015 года' ),
					),
				),
			),
			'strimy/top-strimery-sng'           => array(
				'art'   => 'streamers',
				'body'  => 'clean',
				'year'  => 2015,
				'now'   => array( '/streamers/', 'Стримеры' ),
				'edit'  => array(
					'~<h4\b[^>]*>\s*Наши стримеры\s*</h4>~u' => '<h2>Наши стримеры</h2>',
				),
				'links' => array(),
			),
			'predstoyashhie-turniry'            => array(
				'art'   => 'tournament',
				'body'  => 'none',
				'year'  => 2016,
				'now'   => array( '/category/novosti/', 'Новости' ),
				'lead'  => 'Анонсы турниров здесь больше не выходят.',
				'links' => array(
					'Сейчас на сайте' => array(
						array( '/category/novosti/', 'Новости Hearthstone' ),
						array( '/tag/turnir-manacost/', 'Статьи о турнирах Manacost' ),
						array( '/pravila-turnira/', 'Правила турниров Manacost' ),
					),
				),
			),
			'rejting-top-kolod-hearthstone'     => array(
				'art'   => 'deck-articles',
				'body'  => 'rating',
				'year'  => 2018,
				'now'   => array( '/meta/', 'Мета' ),
				'links' => self::DECKS,
			),
			'293745-2'                          => array(
				'art'   => 'newbies',
				'body'  => 'none',
				'links' => array(
					'Новичкам'       => array(
						array( '/gajd-kak-nachat-igrat-hearthstone/', 'Как начать играть' ),
						array( '/category/gajdy-hearthstone/', 'Гайды' ),
						array( '/hearthstone-top-decks/', 'Лента колод' ),
					),
					'Игровые режимы' => array(
						array( '/rezhimy-kotorye-ispolzuyut-vashu-kollekciyu/', 'Режимы с вашей коллекцией' ),
						array( '/arena-rezhim-dlya-nastoyashhix-gladiatorov/', 'Арена' ),
						array( '/potasovka-lyogkij-i-vesyolyj-rezhim-hearthstone/', 'Потасовка' ),
						array( '/category/polya-srazhenij/', 'Поля сражений' ),
					),
					'Карты'          => array(
						array( '/expansions/', 'Дополнения и мини-наборы' ),
						array( '/library/', 'Библиотека карт' ),
						array( '/archetypes/', 'Архетипы' ),
						array( '/cosmetics/', 'Косметика' ),
					),
				),
			),
			'bazovye-kolody'                    => array(
				'art'   => 'cheap',
				'body'  => 'clean',
				'year'  => 2015,
				'now'   => array( '/hearthstone-top-decks/', 'Лента колод' ),
				'edit'  => array(
					'~<h6\b.*?</h6>~s' => '',
					'~<strong>Обновлено в январе 2015</strong>~u' => '',
				),
				'links' => self::DECKS,
			),
			'arxiv-kolod-ot-manakost-2013-2014' => array(
				'art'   => 'classic',
				'body'  => 'none',
				'year'  => 2015,
				'now'   => array( '/hearthstone-top-decks/', 'Лента колод' ),
				'lead'  => 'Ссылки на колоды 2013–2014 годов не сохранились.',
				'links' => self::DECKS,
			),
			'pravila-turnira'                   => array(
				'art'  => 'tournament',
				'body' => 'clean',
				'year' => 2017,
				'now'  => array( '/tag/turnir-manacost/', 'Турниры Manacost' ),
			),
			'turnir-ok23'                       => array(
				'art'   => 'tournament',
				'body'  => 'clean',
				'year'  => 2016,
				'now'   => array( '/tag/turnir-manacost/', 'Турниры Manacost' ),
				'edit'  => array(
					'~\s*Снизу вы можете увидеть список участников\.~u' => '',
					'~\s*You can see the list of participants below\.~' => '',
				),
				'links' => array(),
			),
			// The two adventures keep their stored heading: hs-manacost-seo-audit puts the guides in its place.
			'cg'                                => array(
				'art'  => 'blackrock',
				'body' => 'stored',
			),
			'naxx'                              => array(
				'art'  => 'naxxramas',
				'body' => 'stored',
			),
			'gora-1'                            => array(
				'art'  => 'blackrock',
				'body' => 'clean',
				'year' => 2016,
				'now'  => array( '/cg/', 'Боссы Черной горы' ),
				'edit' => array(
					'~<h5\b[^>]*>Быстрая навигация.*?</h5>\s*В разработке~us' => '',
				),
			),
			'mhl'                               => array(
				'art'   => 'tournament',
				'body'  => 'none',
				'year'  => 2015,
				'now'   => array( '/tag/turnir-manacost/', 'Турниры Manacost' ),
				'lead'  => 'Лига турниров в кафе. Первый сезон начался осенью 2015 года.',
				'links' => self::LEAGUE,
			),
			'mhl/ladder'                        => array(
				'art'   => 'tournament',
				'body'  => 'none',
				'year'  => 2015,
				'now'   => array( '/mhl/', 'О лиге' ),
				'lead'  => 'Таблица с рейтингом игроков не сохранилась.',
				'links' => self::LEAGUE,
			),
			'mhl/pravila'                       => array(
				'art'   => 'tournament',
				'body'  => 'clean',
				'year'  => 2015,
				'now'   => array( '/mhl/', 'О лиге' ),
				'edit'  => array( '~<h2\b.*?</h2>|<h\d\b[^>]*>(?:(?!</h\d).)*НАВЕРХ.*?</h\d>~us' => '' ),
				'links' => self::LEAGUE,
			),
			'mhl/kalendar'                      => array(
				'art'   => 'tournament',
				'body'  => 'clean',
				'year'  => 2015,
				'now'   => array( '/mhl/', 'О лиге' ),
				'links' => self::LEAGUE,
			),
			'mhl/priz'                          => array(
				'art'   => 'tournament',
				'body'  => 'clean',
				'year'  => 2015,
				'now'   => array( '/mhl/', 'О лиге' ),
				'edit'  => array(
					'~<h\d\b[^>]*>(?:(?!</h\d).)*(?:НАВЕРХ|Призовые Сезона 1|Фотографии некоторых|Бронза|Спонсоры Manacost).*?</h\d>~us' => '',
					'~<strong>(Для всех:)(?:</strong>|(?=<span))~u' => '$1<strong>',
				),
				'links' => self::LEAGUE,
			),
			'star-crusade-top-kolody'           => array(
				'art'   => 'old-pages',
				'body'  => 'clean',
				'year'  => 2016,
				'edit'  => array( '~<h4\b.*?</h4>~s' => '' ),
				'links' => array(
					'Статьи о Star Crusade' => array(
						array( '/star-crusade-3-top-kolody-poslednego-sezona/', '3 топ колоды последнего сезона' ),
						array( '/star-crusade-top-10-kart/', 'Топ 10 карт' ),
						array( '/star-crusade-3-byudzhetnye-kolody-dlya-novichkov/', '3 бюджетные колоды для новичков' ),
						array( '/star-crusade-pervye-krafty-dlya-novichka/', 'Первые крафты для новичка' ),
					),
				),
			),
			'legends-of-runeterra'              => array(
				'art'   => 'old-pages',
				'body'  => 'none',
				'year'  => 2020,
				'lead'  => 'Новые статьи о Legends of Runeterra больше не выходят, старые остались на сайте.',
				'links' => array(
					'Статьи о Legends of Runeterra' => array(
						array( '/tag/legends-of-runeterra/', 'Все статьи' ),
						array( '/top-sovetov-dlya-pobedy-v-legends-of-runeterra/', 'Советы для победы' ),
						array( '/luchshie-kolody-legends-of-runeterra-yanvar-2021/', 'Лучшие колоды, январь 2021' ),
						array( '/5-interesnyx-kolod-runeterra-dlya-rejtinga/', '5 колод для рейтинга' ),
						array( '/shurima-midrejndzh/', 'Шурима Мидрейндж' ),
						array( '/lissandra-trall-lor/', 'Лиссандра Тралл' ),
					),
				),
			),
		);
	}
}
