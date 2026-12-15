<?php
/**
 * Card library: dictionaries and the stored snapshots.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dictionaries and access to the snapshots the hourly import keeps in non-autoloaded options.
 * Nothing here makes a network request; provider rows are validated by HS_Card_Library_Parse.
 */
final class HS_Card_Library_Data {

	/** Rates are shown only from this many games with the card. */
	public const MIN_GAMES = 100;

	/** Card id and slug shapes accepted from the provider and the address bar. */
	public const CARD_ID = '/^[A-Za-z0-9_]{2,64}$/D';

	/** Formats: public slug => [Russian label, provider game type]. */
	public const FORMATS = array(
		'standard' => array( 'Стандарт', 'RANKED_STANDARD' ),
		'wild'     => array( 'Вольный', 'RANKED_WILD' ),
	);

	/** Rank groups of the deck statistics: public slug => [label, dataset part, provider rank range]. */
	public const RANKS = array(
		'legend'  => array( 'Легенда', 'legend', 'LEGEND' ),
		'diamond' => array( 'Алмаз', 'diamond', 'DIAMOND' ),
	);

	public const DEFAULT_RANK = 'legend';

	/** Classes: public slug => [provider enum, Russian name, name in the genitive for headings]. */
	public const CLASSES = array(
		'deathknight' => array( 'DEATHKNIGHT', 'Рыцарь смерти', 'Рыцаря смерти' ),
		'demonhunter' => array( 'DEMONHUNTER', 'Охотник на демонов', 'Охотника на демонов' ),
		'druid'       => array( 'DRUID', 'Друид', 'Друида' ),
		'hunter'      => array( 'HUNTER', 'Охотник', 'Охотника' ),
		'mage'        => array( 'MAGE', 'Маг', 'Мага' ),
		'paladin'     => array( 'PALADIN', 'Паладин', 'Паладина' ),
		'priest'      => array( 'PRIEST', 'Жрец', 'Жреца' ),
		'rogue'       => array( 'ROGUE', 'Разбойник', 'Разбойника' ),
		'shaman'      => array( 'SHAMAN', 'Шаман', 'Шамана' ),
		'warlock'     => array( 'WARLOCK', 'Чернокнижник', 'Чернокнижника' ),
		'warrior'     => array( 'WARRIOR', 'Воин', 'Воина' ),
		'neutral'     => array( 'NEUTRAL', 'Нейтральная', 'нейтральные' ),
	);

	/** Site deck pages of each class (the header menu uses the same addresses). */
	public const CLASS_DECKS = array(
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
	);

	public const RARITIES = array(
		'free'      => array( 'FREE', 'Базовая' ),
		'common'    => array( 'COMMON', 'Обычная' ),
		'rare'      => array( 'RARE', 'Редкая' ),
		'epic'      => array( 'EPIC', 'Эпическая' ),
		'legendary' => array( 'LEGENDARY', 'Легендарная' ),
	);

	public const TYPES = array(
		'minion'   => array( 'MINION', 'Существо', 'Существа' ),
		'spell'    => array( 'SPELL', 'Заклинание', 'Заклинания' ),
		'weapon'   => array( 'WEAPON', 'Оружие', 'Оружие' ),
		'location' => array( 'LOCATION', 'Локация', 'Локации' ),
		'hero'     => array( 'HERO', 'Герой', 'Герои' ),
	);

	public const RACES = array(
		'BEAST'      => 'Зверь',
		'DEMON'      => 'Демон',
		'DRAGON'     => 'Дракон',
		'ELEMENTAL'  => 'Элементаль',
		'MECHANICAL' => 'Механизм',
		'MURLOC'     => 'Мурлок',
		'NAGA'       => 'Нага',
		'PIRATE'     => 'Пират',
		'QUILBOAR'   => 'Свинобраз',
		'TOTEM'      => 'Тотем',
		'UNDEAD'     => 'Нежить',
		'DRAENEI'    => 'Дреней',
		'ALL'        => 'Все типы',
	);

	public const SCHOOLS = array(
		'ARCANE' => 'Тайная магия',
		'FEL'    => 'Магия Скверны',
		'FIRE'   => 'Огонь',
		'FROST'  => 'Лёд',
		'HOLY'   => 'Свет',
		'NATURE' => 'Природа',
		'SHADOW' => 'Тьма',
	);

	/**
	 * Sets, newest first: provider code => [Russian name, slug of the set in the expansions section or ''].
	 * Unknown codes keep a readable fallback name and sort last.
	 */
	public const SETS = array(
		'BE'                      => array( 'Власть Темной Империи', 'reign-of-the-black-empire' ),
		'ESCAPEFROM_VIOLET_HOLD'  => array( 'Побег из Аметистовой крепости', 'escape-from-violet-hold' ),
		'CATACLYSM'               => array( 'Катаклизм', 'cataclysm' ),
		'TIME_TRAVEL'             => array( 'Сквозь потоки времени', 'across-the-timeways' ),
		'THE_LOST_CITY'           => array( 'Затерянный город Ун\'Горо', 'the-lost-city-of-ungoro' ),
		'EMERALD_DREAM'           => array( 'Объятия Изумрудного сна', 'into-the-emerald-dream' ),
		'SPACE'                   => array( 'Великая Запредельная Тьма', 'the-great-dark-beyond' ),
		'ISLAND_VACATION'         => array( 'Раздор в тропиках', 'perils-in-paradise' ),
		'WHIZBANGS_WORKSHOP'      => array( 'Мастерская Чудастера', 'whizbangs-workshop' ),
		'WILD_WEST'               => array( 'Битва в Бесплодных землях', 'showdown-in-the-badlands' ),
		'WONDERS'                 => array( 'Пещеры Времени', 'caverns-of-time' ),
		'TITANS'                  => array( 'ТИТАНЫ', 'titans' ),
		'BATTLE_OF_THE_BANDS'     => array( 'Фестиваль легенд', 'festival-of-legends' ),
		'RETURN_OF_THE_LICH_KING' => array( 'Марш Короля-лича', 'march-of-the-lich-king' ),
		'PATH_OF_ARTHAS'          => array( 'Путь Артаса', '' ),
		'REVENDRETH'              => array( 'Убийство в замке Нафрия', 'murder-at-castle-nathria' ),
		'THE_SUNKEN_CITY'         => array( 'Путешествие в Затонувший город', 'voyage-to-the-sunken-city' ),
		'ALTERAC_VALLEY'          => array( 'Разделенные Альтераком', 'fractured-in-alterac-valley' ),
		'STORMWIND'               => array( 'Сплоченные Штормградом', 'united-in-stormwind' ),
		'THE_BARRENS'             => array( 'Закаленные Степями', 'forged-in-the-barrens' ),
		'DARKMOON_FAIRE'          => array( 'Ярмарка безумия', 'madness-at-the-darkmoon-faire' ),
		'SCHOLOMANCE'             => array( 'Некроситет', 'scholomance-academy' ),
		'BLACK_TEMPLE'            => array( 'Руины Запределья', 'ashes-of-outland' ),
		'DEMON_HUNTER_INITIATE'   => array( 'Новичок охотник на демонов', '' ),
		'YEAR_OF_THE_DRAGON'      => array( 'Пробуждение Галакронда', 'galakronds-awakening' ),
		'DRAGONS'                 => array( 'Натиск драконов', 'descent-of-dragons' ),
		'ULDUM'                   => array( 'Спасители Ульдума', 'saviors-of-uldum' ),
		'DALARAN'                 => array( 'Возмездие теней', 'rise-of-shadows' ),
		'TROLL'                   => array( 'Растахановы игрища', 'rastakhans-rumble' ),
		'BOOMSDAY'                => array( 'Проект Бумного дня', 'the-boomsday-project' ),
		'GILNEAS'                 => array( 'Ведьмин лес', 'the-witchwood' ),
		'LOOTAPALOOZA'            => array( 'Кобольды и катакомбы', 'kobolds-and-catacombs' ),
		'ICECROWN'                => array( 'Рыцари Ледяного Трона', 'knights-of-the-frozen-throne' ),
		'UNGORO'                  => array( 'Экспедиция в Ун\'Горо', 'journey-to-ungoro' ),
		'GANGS'                   => array( 'Злачный город Прибамбасск', 'mean-streets-of-gadgetzan' ),
		'KARA'                    => array( 'Вечеринка в Каражане', 'one-night-in-karazhan' ),
		'OG'                      => array( 'Пробуждение древних богов', 'whispers-of-the-old-gods' ),
		'LOE'                     => array( 'Лига исследователей', 'league-of-explorers' ),
		'TGT'                     => array( 'Большой турнир', 'the-grand-tournament' ),
		'BRM'                     => array( 'Черная гора', 'blackrock-mountain' ),
		'GVG'                     => array( 'Гоблины и гномы', 'goblins-vs-gnomes' ),
		'NAXX'                    => array( 'Проклятие Наксрамаса', 'naxxramas' ),
		'CORE'                    => array( 'Основной набор', '' ),
		'EXPERT1'                 => array( 'Классический набор', '' ),
		'LEGACY'                  => array( 'Наследие', '' ),
		'VANILLA'                 => array( 'Классика', '' ),
		'EVENT'                   => array( 'Событийный набор', '' ),
		'PLACEHOLDER_202204'      => array( 'Мини-наборы', '' ),
	);

	/** Battlegrounds kinds: public slug => [kind key, plural title, singular label, page heading]. */
	public const BG_KINDS = array(
		'minions'            => array( 'minion', 'Существа', 'Существо', 'Существа Полей сражений' ),
		'timewarped-minions' => array( 'timewarped', 'Хрономальные существа', 'Хрономальное существо', 'Хрономальные существа Полей сражений' ),
		'spells'             => array( 'spell', 'Заклинания таверны', 'Заклинание таверны', 'Заклинания таверны' ),
		'trinkets'           => array( 'trinket', 'Аксессуары', 'Аксессуар', 'Аксессуары Полей сражений' ),
		'anomalies'          => array( 'anomaly', 'Аномалии', 'Аномалия', 'Аномалии Полей сражений' ),
		'quests'             => array( 'quest', 'Задания', 'Задание', 'Задания Полей сражений' ),
		'rewards'            => array( 'reward', 'Награды', 'Награда', 'Награды за задания' ),
		'darkmoon-prizes'    => array( 'darkmoon_prize', 'Призы Ярмарки', 'Приз Ярмарки Новолуния', 'Призы Ярмарки Новолуния' ),
	);

	/** Battlegrounds minion types: provider slug => [Russian plural, Russian singular]. */
	public const TRIBES = array(
		'beast'      => array( 'Звери', 'Зверь' ),
		'demon'      => array( 'Демоны', 'Демон' ),
		'dragon'     => array( 'Драконы', 'Дракон' ),
		'elemental'  => array( 'Элементали', 'Элементаль' ),
		'mech'       => array( 'Механизмы', 'Механизм' ),
		'murloc'     => array( 'Мурлоки', 'Мурлок' ),
		'naga'       => array( 'Наги', 'Нага' ),
		'pirate'     => array( 'Пираты', 'Пират' ),
		'quilboar'   => array( 'Свинобразы', 'Свинобраз' ),
		'undead'     => array( 'Нежить', 'Нежить' ),
		'aberration' => array( 'Аберрации', 'Аберрация' ),
		'all'        => array( 'Все типы', 'Все типы' ),
		'none'       => array( 'Без типа', 'Без типа' ),
	);

	/**
	 * Public slug of a Battlegrounds kind key.
	 *
	 * @param string $kind Kind key.
	 */
	public static function bg_kind_slug( string $kind ): string {
		foreach ( self::BG_KINDS as $slug => $info ) {
			if ( $info[0] === $kind ) {
				return $slug;
			}
		}
		return '';
	}

	/* ---------- Labels ---------- */

	/**
	 * Search form of a text: lower case, «ё» as «е», no tags.
	 *
	 * @param string $text Text.
	 */
	public static function fold( string $text ): string {
		return mb_strtolower( str_replace( array( 'ё', 'Ё' ), 'е', wp_strip_all_tags( $text ) ) );
	}

	/**
	 * Russian name of a set code.
	 *
	 * @param string $code Provider set code.
	 */
	public static function set_name( string $code ): string {
		if ( isset( self::SETS[ $code ] ) ) {
			return self::SETS[ $code ][0];
		}
		return '' === $code ? '' : mb_convert_case( strtolower( str_replace( '_', ' ', $code ) ), MB_CASE_TITLE, 'UTF-8' );
	}

	/**
	 * Public class slug of a provider class.
	 *
	 * @param string $hero_class Provider class enum.
	 */
	public static function class_slug( string $hero_class ): string {
		foreach ( self::CLASSES as $slug => $info ) {
			if ( $info[0] === $hero_class ) {
				return $slug;
			}
		}
		return 'neutral';
	}

	/**
	 * Public slug of a provider enum in one of the dictionaries.
	 *
	 * @param array<string, array<int, string>> $dictionary Dictionary.
	 * @param string                            $value      Provider enum.
	 */
	public static function slug_of( array $dictionary, string $value ): string {
		foreach ( $dictionary as $slug => $info ) {
			if ( $info[0] === $value ) {
				return $slug;
			}
		}
		return '';
	}
}
