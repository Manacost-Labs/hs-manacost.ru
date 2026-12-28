<?php
/**
 * Navigation tree of the site header: one source for the desktop bar and the phone panel.
 *
 * Paths are site-relative; the renderer passes them through home_url(), so the mirror and staging link to themselves.
 * Every address of the old «Шапка» menu stays reachable from here or from the footer (tests/fixtures/site_header.php
 * checks the list).
 *
 * A section: label, `mobile` (its name in the phone panel), url (the label link opens the catalogue), icon (phone
 * panel), groups shown in its dropdown, an optional `card` (the newest
 * article of the given category slugs; `tool` is shown when nothing is fresh), `more` (the link under the dropdown)
 * and `also` (pages that belong to the section without a link in it). A section without groups is a plain link.
 * A group: title, layout and items. Layouts `list`, `tiles` (pictures) and `classes` (crests in columns) stand side by
 * side; `heroes` (class pictures of hs-manacost-site-header/classes/, built by ops/site-header/build-class-art.py),
 * `crests` (one row of class crests) and `line` (links in a row) take the dropdown's whole width above them. The phone
 * panel shows `crests` as `classes` and `line` as `list`.
 * `only` on a group or an item (`phone` or `desktop`) keeps it out of the other menu.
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

// A page module that is switched off leaves the menu; the class is missing only in tests.
$hs_header_off = static fn( string $page ): bool => class_exists( $page ) && $page::disabled();

$hs_header_meta       = class_exists( 'HS_Meta_Page' ) && ! HS_Meta_Page::disabled();
$hs_header_archetypes = class_exists( 'HS_Archetypes_Page' ) && ! HS_Archetypes_Page::disabled();

return array(
	// The deck feed with its trophy: the first button of the desktop bar (the phone panel lists it first too, see `panel`).
	'lead'      => array(
		'label' => 'Лента колод',
		'url'   => '/hearthstone-top-decks/',
	),
	'sections'  => array(
		array(
			'id'     => 'decks',
			'label'  => 'Колоды',
			'url'    => '/hearthstone-top-decks/',
			'icon'   => 'cards',
			'also'   => array( '/category/gajdy-hearthstone/fun-kolodi/' ),
			'groups' => array(
				array(
					'title'  => 'Колоды по классам',
					'layout' => 'crests',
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
					'layout' => 'line',
					'items'  => array(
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
								'label' => 'Колоды стримеров',
								'url'   => '/streamers/',
								'icon'  => 'video',
							),
						) ),
					),
				),
			),
		),
		array(
			'id'     => 'meta',
			'label'  => 'Мета',
			'mobile' => 'Мета и карты',
			'url'    => $hs_header_meta ? '/meta/' : '/category/meta-game/',
			'icon'   => 'trend',
			'also'   => array( '/vs-radar/' ),
			'groups' => array(
				array(
					'title'  => 'Статистика',
					'layout' => 'list',
					'items'  => array(
						...( ! $hs_header_meta ? array() : array(
							array(
								'label' => 'Мета Hearthstone',
								'url'   => '/meta/',
								'icon'  => 'trend',
							),
						) ),
						...( ! $hs_header_archetypes ? array() : array(
							array(
								'label' => 'Архетипы',
								'url'   => '/archetypes/',
								'icon'  => 'category',
							),
						) ),
						...( ! $hs_header_archetypes || ! class_exists( 'HS_Matchups_Page' ) || HS_Matchups_Page::disabled() ? array() : array(
							array(
								'label' => 'Матчапы',
								'url'   => '/matchups/',
								'icon'  => 'compare',
							),
						) ),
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
						...( $hs_header_off( 'HS_Assemble_Page' ) ? array() : array(
							array(
								'label' => 'Механика «Сборка»',
								'url'   => '/standard/assemble/',
								'icon'  => 'build',
							),
						) ),
					),
				),
				array(
					'title'  => 'Карты и обновления',
					'layout' => 'list',
					'items'  => array(
						...( $hs_header_off( 'HS_Card_Library_Page' ) ? array() : array(
							array(
								'label' => 'Библиотека карт',
								'url'   => '/library/',
								'icon'  => 'library',
							),
						) ),
						array(
							'label' => 'Дополнения',
							'url'   => '/expansions/',
							'icon'  => 'star',
						),
						...( $hs_header_off( 'HS_Expansions_Page' ) ? array() : array(
							array(
								'label' => 'Патчи',
								'url'   => '/patches/',
								'icon'  => 'patch',
							),
						) ),
						...( get_option( 'hs_cosmetics_disabled' ) ? array() : array(
							array(
								'label' => 'Косметика',
								'url'   => '/cosmetics/',
								'icon'  => 'hero',
							),
						) ),
					),
				),
			),
			'card'   => array(
				'title'      => 'Свежий мета-отчёт',
				'categories' => array( 'meta-game' ),
			),
		),
		array(
			'id'     => 'bg',
			'label'  => 'Поля сражений',
			'url'    => '/category/polya-srazhenij/',
			'icon'   => 'shield',
			'also'   => array( '/battleground/video/' ),
			'groups' => array(
				array(
					'title'  => 'Инструменты',
					'layout' => 'tiles',
					'items'  => array(
						array(
							'label' => 'Тир-лист стратегий',
							'url'   => '/battleground/strategies/',
							'art'   => 'strategies',
						),
						array(
							'label' => 'Сборки БГ',
							'url'   => '/battleground/games/',
							'art'   => 'games',
						),
						array(
							'label' => 'Тир-лист героев',
							'url'   => '/battleground/heroes/',
							'art'   => 'heroes',
						),
						array(
							'label' => 'Хрономалии',
							'url'   => '/battleground/timewarp/',
							'art'   => 'timewarp',
						),
					),
				),
				array(
					'title'  => 'Гайды и карты',
					'layout' => 'list',
					'items'  => array(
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
						...( $hs_header_off( 'HS_Card_Library_Page' ) ? array() : array(
							array(
								'label' => 'Библиотека карт',
								'url'   => '/library/battlegrounds/',
								'icon'  => 'library',
							),
						) ),
						array(
							'label' => 'История сезонов',
							'url'   => '/battleground/seasons/',
							'icon'  => 'calendar',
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
				...( $hs_header_off( 'HS_Arena_Card_Tiers_Page' ) ? array() : array(
					array(
						'title'  => 'Тир-лист карт по классам',
						'layout' => 'heroes',
						'items'  => $hs_header_heroes(),
					),
				) ),
				array(
					'layout' => 'line',
					'items'  => array(
						array(
							'label' => 'Обзор Арены',
							'url'   => '/arena/',
							'icon'  => 'sword',
							'only'  => 'phone',
						),
						array(
							'label' => 'Тир-лист классов',
							'url'   => '/arena/class-tier-list/',
							'icon'  => 'medal',
						),
						...( $hs_header_off( 'HS_Arena_Card_Tiers_Page' ) ? array() : array(
							array(
								'label' => 'Тир-лист карт',
								'url'   => '/arena/card-tier-list/',
								'icon'  => 'rated',
							),
						) ),
						array(
							'label' => 'Легендарные группы',
							'url'   => '/arena/legendary-groups/',
							'icon'  => 'groups',
						),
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
		),
		array(
			'id'     => 'guides',
			'label'  => 'Гайды',
			'url'    => '/category/gajdy-hearthstone/',
			'icon'   => 'book',
			'also'   => array( '/category/naemniki/' ),
			'groups' => array(
				array(
					'title'  => 'Гайды по классам',
					'layout' => 'crests',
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
				array(
					'layout' => 'line',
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
							'only'  => 'desktop',
						),
						array(
							'label' => 'Все гайды',
							'url'   => '/category/gajdy-hearthstone/',
							'icon'  => 'book',
						),
					),
				),
			),
		),
		array(
			'id'    => 'news',
			'label' => 'Новости',
			'url'   => '/category/novosti/',
			'icon'  => 'news',
			'also'  => array( '/category/blog/', '/lenta-sajta-hearthstone/' ),
		),
	),
	// Desktop second row: plain words, the pictures belong to the first row and the dropdowns.
	'secondary' => array(
		array(
			'label' => 'Все публикации',
			'url'   => '/lenta-sajta-hearthstone/',
		),
		array(
			'label' => 'Потасовки',
			'url'   => '/category/pot/',
		),
		array(
			'label' => 'Как начать играть',
			'url'   => '/category/gajdy-hearthstone/new-player-hearthstone/',
		),
		...( $hs_header_off( 'HS_Card_Library_Page' ) ? array() : array(
			array(
				'label' => 'Библиотека карт',
				'url'   => '/library/',
			),
		) ),
	),
	// Phone panel; desktop has the strip right under the header.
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
			'label' => 'Стратегии БГ',
			'url'   => '/battleground/strategies/',
		),
		array(
			'label' => 'Новости',
			'url'   => '/category/novosti/',
		),
	),
	// Phone panel, first level: sections by id (one with groups opens its second level) and links.
	'panel'     => array(
		array(
			'label' => 'Лента колод',
			'url'   => '/hearthstone-top-decks/',
			'icon'  => 'trophy',
		),
		'decks',
		'meta',
		'bg',
		'arena',
		'guides',
		'news',
		array(
			'label' => 'Потасовки',
			'url'   => '/category/pot/',
			'icon'  => 'mug',
		),
		array(
			'label' => 'Все публикации',
			'url'   => '/lenta-sajta-hearthstone/',
			'icon'  => 'feed',
		),
	),
);
