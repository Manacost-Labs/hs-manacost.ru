<?php
/**
 * Navigation tree of the site header: one source for the desktop bar and the phone panel.
 *
 * Paths are site-relative; the renderer passes them through home_url(), so the mirror and staging link to themselves.
 * Every address of the old «Шапка» menu stays reachable from here (tests/test_site_header.py checks the list).
 *
 * A section: label, url (the label link opens the catalogue), icon, groups shown in its dropdown, an optional
 * `card` (the newest article of the given category slugs; `tool` is shown when nothing is fresh) and `more` (the
 * link under the dropdown). A group: title, layout (`list`, `tiles` with pictures, `classes` with crests) and items.
 * Layout `heroes` is a full-width row of class pictures (hs-manacost-site-header/classes/, built by
 * ops/site-header/build-class-art.py) over the other groups.
 * An item: label, url, optional icon (a name from HS_Manacost_Site_Header_Render::ICONS, or `cls-<class>` for a crest),
 * art (tile picture of hs-manacost-nav-menu/tiles/, or a class picture in a `heroes` group), dynamic (`bg-meta`: the newest Battlegrounds meta report, `url`
 * when none) and new: a new feature gets array( 'id', 'version', 'since' => release date, Y-m-d in Moscow ). It then
 * shows a «НОВОЕ» plate for 7 days, until the reader opens its page; a new version shows again.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_header_classes = static function ( string $base, array $slugs ): array {
	$names = array(
		'deathknight' => 'Рыцарь смерти',
		'demonhunter' => 'Охотник на демонов',
		'druid'       => 'Друид',
		'hunter'      => 'Охотник',
		'mage'        => 'Маг',
		'paladin'     => 'Паладин',
		'priest'      => 'Жрец',
		'rogue'       => 'Разбойник',
		'shaman'      => 'Шаман',
		'warlock'     => 'Чернокнижник',
		'warrior'     => 'Воин',
	);
	$items = array();
	foreach ( $slugs as $class => $slug ) {
		$items[] = array(
			'label' => $names[ $class ],
			'url'   => $base . $slug . '/',
			'icon'  => 'cls-' . $class,
		);
	}
	return $items;
};

// Arena card tier list of each class, with the class's hero portrait; neutral cards close the row.
$hs_header_heroes = static function () use ( $hs_header_classes ): array {
	$slugs = array(
		'deathknight' => 'death-knight',
		'demonhunter' => 'demon-hunter',
		'druid'       => 'druid',
		'hunter'      => 'hunter',
		'mage'        => 'mage',
		'paladin'     => 'paladin',
		'priest'      => 'priest',
		'rogue'       => 'rogue',
		'shaman'      => 'shaman',
		'warlock'     => 'warlock',
		'warrior'     => 'warrior',
	);
	$items = array();
	foreach ( $hs_header_classes( '/arena/card-tier-list/', $slugs ) as $item ) {
		$item['art'] = substr( (string) $item['icon'], 4 );
		unset( $item['icon'] );
		$items[] = $item;
	}
	$items[] = array(
		'label' => 'Нейтральные',
		'url'   => '/arena/card-tier-list/neutral/',
		'art'   => 'neutral',
	);
	return $items;
};

// The patch archive: the second row on desktop and «Новости», the only one of the two that phones have.
$hs_header_patches = class_exists( 'HS_Expansions_Page' ) && HS_Expansions_Page::disabled()
	? array()
	: array(
		array(
			'label' => 'Патчи',
			'url'   => '/patches/',
			'icon'  => 'patch',
		),
	);

return array(
	// The deck feed with its trophy: the first button of the desktop bar, as in the old menu (the phone panel lists it
	// first too, see `panel`).
	'lead'      => array(
		'label' => 'Лента колод',
		'url'   => '/hearthstone-top-decks/',
	),
	'sections'  => array(
		array(
			'id'     => 'decks',
			'label'  => 'Колоды',
			'mobile' => 'Колоды по классам',
			'url'    => '/hearthstone-top-decks/',
			'icon'   => 'cards',
			'groups' => array(
				array(
					'title'  => 'Колоды по классам',
					'layout' => 'classes',
					'items'  => $hs_header_classes(
						'/hearthstone-top-decks/',
						array(
							'deathknight' => 'death-knight',
							'demonhunter' => 'oxotnik-na-demonov',
							'druid'       => 'druid',
							'hunter'      => 'oxotnik',
							'mage'        => 'mag',
							'paladin'     => 'paladin',
							'priest'      => 'zhrec',
							'rogue'       => 'razbojnik',
							'shaman'      => 'shaman',
							'warlock'     => 'chernoknizhnik',
							'warrior'     => 'voin',
						)
					),
				),
				array(
					'title'  => 'Подборки',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Все колоды',
							'url'   => '/hearthstone-top-decks/',
							'icon'  => 'cards',
						),
						array(
							'label' => 'Вольный формат',
							'url'   => '/volnyj/',
							'icon'  => 'infinity',
						),
						array(
							'label' => 'Подборки колод',
							'url'   => '/category/top-decks-article/',
							'icon'  => 'grid',
						),
						...( get_option( 'hs_fun_decks_disabled' ) ? array() : array(
							array(
								'label' => 'Фан-колоды',
								'url'   => '/fun-decks/',
								'icon'  => 'dice',
							),
						) ),
						...( get_option( 'hs_streamers_disabled' ) ? array() : array(
							array(
								'label' => 'Стримеры',
								'url'   => '/streamers/',
								'icon'  => 'video',
							),
						) ),
						array(
							'label' => 'Статьи о фан-колодах',
							'url'   => '/category/gajdy-hearthstone/fun-kolodi/',
							'icon'  => 'pen',
						),
						...(
							class_exists( 'HS_Card_Library_Page' ) && HS_Card_Library_Page::disabled()
							? array()
							: array(
								array(
									'label' => 'Библиотека карт',
									'url'   => '/library/',
									'icon'  => 'book',
								),
							)
						),
					),
				),
				array(
					'title'  => 'Мета',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Мета-отчёт недели',
							'url'   => '/category/meta-game/',
							'icon'  => 'report',
						),
						...( get_option( 'hs_leaderboards_disabled' ) ? array() : array(
							array(
								'label' => 'Таблицы лидеров',
								'url'   => '/leaderboards/',
								'icon'  => 'medal',
							),
						) ),
						...( get_option( 'hs_cosmetics_disabled' ) ? array() : array(
							array(
								'label' => 'Косметика',
								'url'   => '/cosmetics/',
								'icon'  => 'star',
							),
						) ),
						array(
							'label' => 'VS Радар',
							'url'   => '/vs-radar/',
							'icon'  => 'radar',
						),
						...(
							class_exists( 'HS_Meta_Page' ) && ! HS_Meta_Page::disabled()
							? array(
								array(
									'label' => 'Мета Hearthstone',
									'url'   => '/meta/',
									'icon'  => 'trend',
								),
							)
							: array()
						),
						...(
							class_exists( 'HS_Archetypes_Page' ) && ! HS_Archetypes_Page::disabled()
							? array(
								array(
									'label' => 'Архетипы',
									'url'   => '/archetypes/',
									'icon'  => 'category',
								),
							)
							: array()
						),
						...(
							class_exists( 'HS_Matchups_Page' ) && ! HS_Matchups_Page::disabled() && ! HS_Archetypes_Page::disabled()
							? array(
								array(
									'label' => 'Матчапы',
									'url'   => '/matchups/',
									'icon'  => 'compare',
								),
							)
							: array()
						),
						...(
							class_exists( 'HS_Assemble_Page' ) && HS_Assemble_Page::disabled()
							? array()
							: array(
								array(
									'label' => 'Сборка',
									'url'   => '/standard/assemble/',
									'icon'  => 'build',
								),
							)
						),
					),
				),
			),
			'more'   => array(
				'label' => 'Все колоды',
				'url'   => '/hearthstone-top-decks/',
			),
		),
		array(
			'id'     => 'bg',
			'label'  => 'Поля сражений',
			'url'    => '/category/polya-srazhenij/',
			'icon'   => 'shield',
			'groups' => array(
				array(
					'title'  => 'Инструменты',
					'layout' => 'tiles',
					'items'  => array(
						array(
							'label' => 'Сборки БГ',
							'url'   => '/battleground/games/',
							'icon'  => 'layers',
							'art'   => 'games',
						),
						array(
							'label' => 'Тир-лист героев',
							'url'   => '/battleground/heroes/',
							'icon'  => 'chart',
							'art'   => 'heroes',
						),
						array(
							'label' => 'Хрономалии',
							'url'   => '/battleground/timewarp/',
							'icon'  => 'hourglass',
							'art'   => 'timewarp',
						),
						array(
							'label' => 'История сезонов',
							'url'   => '/battleground/seasons/',
							'icon'  => 'calendar',
							'art'   => 'seasons',
							// Release date of the mark: set it to the day the header goes live.
							'new'   => array(
								'id'      => 'bg-seasons',
								'version' => 1,
								'since'   => '2026-12-13',
							),
						),
					),
				),
				array(
					'title'  => 'Гайды',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Тир-лист стратегий',
							'url'   => '/battleground/strategies/',
							'icon'  => 'strategy',
							'new'   => array(
								'id'      => 'bg-strategies',
								'version' => 1,
								'since'   => '2026-12-14',
							),
						),
						...(
							class_exists( 'HS_Card_Library_Page' ) && HS_Card_Library_Page::disabled()
							? array()
							: array(
								array(
									'label' => 'Библиотека карт',
									'url'   => '/library/battlegrounds/',
									'icon'  => 'library',
								),
							)
						),
						array(
							'label' => 'Гайды по стратегиям',
							'url'   => '/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/',
							'icon'  => 'route',
						),
						array(
							'label' => 'Гайды по героям',
							'url'   => '/category/polya-srazhenij/gajdy-geroi-polej-srazhenij/',
							'icon'  => 'hero',
						),
						array(
							'label' => 'Видеоразборы',
							'url'   => '/battleground/video/',
							'icon'  => 'video',
						),
						array(
							'label' => 'Другие гайды',
							'url'   => '/category/polya-srazhenij/gajdy-polja-srazhenij/',
							'icon'  => 'school',
						),
						array(
							'label'   => 'Мета БГ · VIP',
							'url'     => '/category/meta-game/',
							'icon'    => 'crown',
							'dynamic' => 'bg-meta',
							'vip'     => true,
						),
					),
				),
			),
			'card'   => array(
				'title'      => 'Свежий разбор',
				'categories' => array( 'polya-srazhenij' ),
				'tool'       => array(
					'label' => 'Тир-лист героев',
					'url'   => '/battleground/heroes/',
					'art'   => 'heroes',
				),
			),
			'more'   => array(
				'label' => 'Все материалы по Полям сражений',
				'url'   => '/category/polya-srazhenij/',
			),
		),
		array(
			'id'     => 'arena',
			'label'  => 'Арена',
			'url'    => '/arena/',
			'icon'   => 'sword',
			'groups' => array(
				...(
					class_exists( 'HS_Arena_Card_Tiers_Page' ) && HS_Arena_Card_Tiers_Page::disabled()
					? array()
					: array(
						array(
							'title'  => 'Тир-лист карт по классам',
							'layout' => 'heroes',
							'items'  => $hs_header_heroes(),
						),
					)
				),
				array(
					'title'  => 'Инструменты',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Обзор Арены',
							'url'   => '/arena/',
							'icon'  => 'sword',
						),
						array(
							'label' => 'Тир-лист классов',
							'url'   => '/arena/class-tier-list/',
							'icon'  => 'medal',
						),
						...(
							class_exists( 'HS_Arena_Card_Tiers_Page' ) && HS_Arena_Card_Tiers_Page::disabled()
							? array()
							: array(
								array(
									'label' => 'Тир-лист карт',
									'url'   => '/arena/card-tier-list/',
									'icon'  => 'rated',
								),
							)
						),
						array(
							'label' => 'Легендарные группы',
							'url'   => '/arena/legendary-groups/',
							'icon'  => 'groups',
						),
					),
				),
				array(
					'title'  => 'Колоды и гайды',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Колоды для Арены',
							'url'   => '/arena-decks/',
							'icon'  => 'deck',
						),
						array(
							'label' => 'Гайды по Арене',
							'url'   => '/category/gajdy-hearthstone/arena-hearthstone/',
							'icon'  => 'map',
						),
					),
				),
			),
			'card'   => array(
				'title'      => 'Свежая статья',
				'categories' => array( 'arena-hearthstone' ),
			),
			'more'   => array(
				'label' => 'Все материалы по Арене',
				'url'   => '/category/gajdy-hearthstone/arena-hearthstone/',
			),
		),
		array(
			'id'     => 'guides',
			'label'  => 'Гайды',
			'url'    => '/category/gajdy-hearthstone/',
			'icon'   => 'book',
			'groups' => array(
				array(
					'title'  => 'С чего начать',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Раздел новичков',
							'url'   => '/category/gajdy-hearthstone/new-player-hearthstone/',
							'icon'  => 'sprout',
						),
						array(
							'label' => 'Потасовки',
							'url'   => '/category/pot/',
							'icon'  => 'mug',
						),
						array(
							'label' => 'Дополнения',
							'url'   => '/expansions/',
							'icon'  => 'star',
						),
					),
				),
				array(
					'title'  => 'Режимы',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Классический режим',
							'url'   => '/category/gajdy-hearthstone/klassicheskij-rezhim/',
							'icon'  => 'history',
						),
						array(
							'label' => 'Наёмники',
							'url'   => '/category/naemniki/',
							'icon'  => 'team',
						),
						array(
							'label' => 'Анти-гайды',
							'url'   => '/category/gajdy-hearthstone/anti-guides/',
							'icon'  => 'ban',
						),
					),
				),
				array(
					'title'  => 'Гайды по классам',
					'layout' => 'classes',
					'items'  => $hs_header_classes(
						'/category/gajdy-hearthstone/',
						array(
							'deathknight' => 'deathknight-hearthstone',
							'demonhunter' => 'oxotnik-na-demonov',
							'druid'       => 'druid-hearthstone',
							'hunter'      => 'hunter-hearthstone',
							'mage'        => 'mage-hearthstone',
							'paladin'     => 'paladin-hearthstone',
							'priest'      => 'zhrec',
							'rogue'       => 'rogue-hearthstone',
							'shaman'      => 'shaman-hearthstone',
							'warlock'     => 'lock-hearthstone',
							'warrior'     => 'warrior-hearthstone',
						)
					),
				),
			),
			'more'   => array(
				'label' => 'Все гайды',
				'url'   => '/category/gajdy-hearthstone/',
			),
		),
		array(
			'id'     => 'news',
			'label'  => 'Новости',
			'url'    => '/category/novosti/',
			'icon'   => 'news',
			'groups' => array(
				array(
					'title'  => 'Лента',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Новости',
							'url'   => '/category/novosti/',
							'icon'  => 'news',
						),
						array(
							'label' => 'Все публикации',
							'url'   => '/lenta-sajta-hearthstone/',
							'icon'  => 'feed',
						),
					),
				),
				array(
					'title'  => 'Разделы',
					'layout' => 'list',
					'items'  => array(
						array(
							'label' => 'Дополнения',
							'url'   => '/expansions/',
							'icon'  => 'star',
						),
						...$hs_header_patches,
						array(
							'label' => 'Блог',
							'url'   => '/category/blog/',
							'icon'  => 'pen',
						),
					),
				),
			),
			'card'   => array(
				'title'      => 'Свежая новость',
				'categories' => array( 'novosti' ),
			),
			'more'   => array(
				'label' => 'Все новости',
				'url'   => '/category/novosti/',
			),
		),
	),
	// Desktop second row (left) and its right-hand link.
	'secondary' => array(
		array(
			'label' => 'Все публикации',
			'url'   => '/lenta-sajta-hearthstone/',
			'icon'  => 'feed',
		),
		array(
			'label' => 'Потасовки',
			'url'   => '/category/pot/',
			'icon'  => 'mug',
		),
		array(
			'label' => 'Как начать играть',
			'url'   => '/category/gajdy-hearthstone/new-player-hearthstone/',
			'icon'  => 'sprout',
		),
		...(
			class_exists( 'HS_Archetypes_Page' ) && ! HS_Archetypes_Page::disabled()
			? array(
				array(
					'label' => 'Архетипы',
					'url'   => '/archetypes/',
					'icon'  => 'category',
				),
			)
			: array()
		),
		...(
			class_exists( 'HS_Card_Library_Page' ) && HS_Card_Library_Page::disabled()
			? array()
			: array(
				array(
					'label' => 'Библиотека карт',
					'url'   => '/library/',
					'icon'  => 'book',
				),
			)
		),
		...$hs_header_patches,
	),
	'telegram'  => array(
		'label' => 'Telegram',
		'url'   => 'https://t.me/manacost_ru',
	),
	'vip'       => array(
		'label' => 'VIP',
		'url'   => '/viprazdel/',
	),
	// Phone: the second row, always visible.
	'quick'     => array(
		array(
			'label' => 'Колоды',
			'url'   => '/hearthstone-top-decks/',
		),
		array(
			'label' => 'Сборки БГ',
			'url'   => '/battleground/games/',
		),
		array(
			'label' => 'Герои БГ',
			'url'   => '/battleground/heroes/',
		),
		array(
			'label' => 'Новости',
			'url'   => '/category/novosti/',
		),
	),
	// Phone panel, first level: links, sections by id (they open their second level) and «Другие разделы».
	'panel'     => array(
		array(
			'label' => 'Лента колод',
			'url'   => '/hearthstone-top-decks/',
			'icon'  => 'trophy',
		),
		array(
			'label' => 'Все публикации',
			'url'   => '/lenta-sajta-hearthstone/',
			'icon'  => 'feed',
		),
		'decks',
		'bg',
		'arena',
		'guides',
		array(
			'label' => 'Потасовки',
			'url'   => '/category/pot/',
			'icon'  => 'mug',
		),
		'news',
	),
);
