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

	/** Constructed cards without the long texts: what lists, filters and related cards need. */
	public const CARDS_OPTION = 'hs_card_library_cards';

	/** Long texts of constructed cards, split by dbf so a card page reads one small option. */
	public const TEXT_OPTION = 'hs_card_library_text_';

	/** Number of text chunks. */
	public const TEXT_CHUNKS = 16;

	/** Deck statistics of constructed cards per format and rank. */
	public const STATS_OPTION = 'hs_card_library_stats';

	/** Lower-case plain texts of constructed cards, read only when someone searches. */
	public const SEARCH_OPTION = 'hs_card_library_search';

	/** Battlegrounds cards of every kind with their statistics. */
	public const BG_OPTION = 'hs_card_library_bg';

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
		'minions'         => array( 'minion', 'Существа', 'Существо', 'Существа Полей сражений' ),
		'spells'          => array( 'spell', 'Заклинания таверны', 'Заклинание таверны', 'Заклинания таверны' ),
		'trinkets'        => array( 'trinket', 'Аксессуары', 'Аксессуар', 'Аксессуары Полей сражений' ),
		'anomalies'       => array( 'anomaly', 'Аномалии', 'Аномалия', 'Аномалии Полей сражений' ),
		'quests'          => array( 'quest', 'Задания', 'Задание', 'Задания Полей сражений' ),
		'rewards'         => array( 'reward', 'Награды', 'Награда', 'Награды за задания' ),
		'darkmoon-prizes' => array( 'darkmoon_prize', 'Призы Ярмарки', 'Приз Ярмарки Новолуния', 'Призы Ярмарки Новолуния' ),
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
	 * Request-level cache of the options.
	 *
	 * @var array<string, array<int|string, mixed>>
	 */
	private static $cache = array();

	/**
	 * Request-level cache of validated statistics slices.
	 *
	 * @var array<string, array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null>
	 */
	private static $slices = array();

	/** Forget the request cache (tests and the import). */
	public static function forget(): void {
		self::$cache  = array();
		self::$slices = array();
	}

	/**
	 * Stored option, read once per request.
	 *
	 * @param string $name Option name.
	 * @return array<int|string, mixed>
	 */
	private static function read( string $name ): array {
		if ( ! array_key_exists( $name, self::$cache ) ) {
			$value                = get_option( $name, array() );
			self::$cache[ $name ] = is_array( $value ) ? $value : array();
		}
		return self::$cache[ $name ];
	}

	/**
	 * Store one snapshot without autoload.
	 *
	 * @param string                   $name  Option name.
	 * @param array<int|string, mixed> $value Snapshot.
	 */
	public static function write( string $name, array $value ): void {
		update_option( $name, $value, false );
		self::$cache[ $name ] = $value;
		self::$slices         = array();
	}

	/**
	 * Constructed cards keyed by dbf.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function cards(): array {
		$cards = self::read( self::CARDS_OPTION )['cards'] ?? array();
		return is_array( $cards ) ? $cards : array();
	}

	/** Time of the constructed catalog import, or zero. */
	public static function cards_fetched(): int {
		return (int) ( self::read( self::CARDS_OPTION )['fetched'] ?? 0 );
	}

	/**
	 * One constructed card.
	 *
	 * @param int $dbf Card dbf id.
	 * @return array<string, mixed>|null
	 */
	public static function card( int $dbf ): ?array {
		return self::cards()[ $dbf ] ?? null;
	}

	/**
	 * Constructed card by its game id (old addresses carry it).
	 *
	 * @param string $id Card id.
	 * @return array<string, mixed>|null
	 */
	public static function card_by_id( string $id ): ?array {
		foreach ( self::cards() as $card ) {
			if ( 0 === strcasecmp( (string) $card['id'], $id ) ) {
				return $card;
			}
		}
		return null;
	}

	/**
	 * Card text in search form; reads the search option on the first call.
	 *
	 * @param int $dbf Card dbf id.
	 */
	public static function search_text( int $dbf ): string {
		return (string) ( self::read( self::SEARCH_OPTION )[ $dbf ] ?? '' );
	}

	/**
	 * Search form of a text: lower case, «ё» as «е», no tags.
	 *
	 * @param string $text Text.
	 */
	public static function fold( string $text ): string {
		return mb_strtolower( str_replace( array( 'ё', 'Ё' ), 'е', wp_strip_all_tags( $text ) ) );
	}

	/**
	 * Long texts of one card.
	 *
	 * @param int $dbf Card dbf id.
	 * @return array{text: string, flavor: string, artist: string}
	 */
	public static function texts( int $dbf ): array {
		$row = self::read( self::TEXT_OPTION . ( $dbf % self::TEXT_CHUNKS ) )[ $dbf ] ?? null;
		return array(
			'text'   => is_array( $row ) ? (string) ( $row['text'] ?? '' ) : '',
			'flavor' => is_array( $row ) ? (string) ( $row['flavor'] ?? '' ) : '',
			'artist' => is_array( $row ) ? (string) ( $row['artist'] ?? '' ) : '',
		);
	}

	/**
	 * Statistics of one format and rank: fetched time and rows keyed by dbf.
	 *
	 * @param string $format Public format.
	 * @param string $rank   Public rank.
	 * @return array{fetched: int, rows: array<int, array<string, mixed>>}|null
	 */
	public static function stats( string $format, string $rank = self::DEFAULT_RANK ): ?array {
		$key = 'deck:' . $format . ':' . $rank;
		if ( ! array_key_exists( $key, self::$slices ) ) {
			self::$slices[ $key ] = self::slice( self::read( self::STATS_OPTION )[ $format . ':' . $rank ] ?? null );
		}
		$slice = self::$slices[ $key ];
		return null === $slice ? null : array(
			'fetched' => $slice['fetched'],
			'rows'    => $slice['rows'],
		);
	}

	/**
	 * A stored statistics slice with its rows keyed by dbf, or null when it is missing or empty.
	 *
	 * @param mixed $slice Stored value.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	private static function slice( $slice ): ?array {
		if ( ! is_array( $slice ) || ! is_array( $slice['rows'] ?? null ) ) {
			return null;
		}
		$rows = array();
		foreach ( $slice['rows'] as $dbf => $row ) {
			if ( is_int( $dbf ) && is_array( $row ) ) {
				$rows[ $dbf ] = $row;
			}
		}
		return array() === $rows ? null : array(
			'fetched' => (int) ( $slice['fetched'] ?? 0 ),
			'label'   => (string) ( $slice['label'] ?? '' ),
			'rows'    => $rows,
		);
	}

	/**
	 * Every stored statistics slice.
	 *
	 * @return array<int|string, mixed>
	 */
	public static function all_stats(): array {
		return self::read( self::STATS_OPTION );
	}

	/**
	 * Battlegrounds snapshot: cards by kind and statistics by kind.
	 *
	 * @return array{fetched: int, cards: array<string, array<int, array<string, mixed>>>, stats: array<string, array<string, mixed>>}
	 */
	public static function bg(): array {
		$bg = self::read( self::BG_OPTION );
		return array(
			'fetched' => (int) ( $bg['fetched'] ?? 0 ),
			'cards'   => is_array( $bg['cards'] ?? null ) ? $bg['cards'] : array(),
			'stats'   => is_array( $bg['stats'] ?? null ) ? $bg['stats'] : array(),
		);
	}

	/**
	 * Battlegrounds cards of one kind keyed by dbf.
	 *
	 * @param string $kind Kind key (minion, spell, …).
	 * @return array<int, array<string, mixed>>
	 */
	public static function bg_cards( string $kind ): array {
		return self::bg()['cards'][ $kind ] ?? array();
	}

	/**
	 * Statistics of one Battlegrounds kind.
	 *
	 * @param string $kind Kind key.
	 * @return array{fetched: int, label: string, rows: array<int, array<string, mixed>>}|null
	 */
	public static function bg_stats( string $kind ): ?array {
		$key = 'bg:' . $kind;
		if ( ! array_key_exists( $key, self::$slices ) ) {
			self::$slices[ $key ] = self::slice( self::bg()['stats'][ $kind ] ?? null );
		}
		return self::$slices[ $key ];
	}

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
