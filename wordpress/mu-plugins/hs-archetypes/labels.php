<?php
/**
 * Local display names shared by the archetype catalogue, decks and VS Radar.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Never merge two provider identities or overwrite a later editorial translation. */
final class HS_Archetypes_Labels {

	/**
	 * English identity => Russian name and optional incorrect dictionary label.
	 *
	 * @var array<string, array{0: string, 1?: string}>
	 */
	private const NAMES = array(
		// Exact keys from the English catalogue. Correct only missing translations or the specified stale value.
		'Archmage Paladin'            => array( 'Паладин с Пленным верховным магом', 'Чистый Паладин' ),
		'Beast DH'                    => array( 'Охотник на демонов со зверями' ),
		'Burn Rogue'                  => array( 'Берн Разбойник', 'Агро Разбойник' ),
		'Cannon Warrior'              => array( 'Воин с Главным канониром', 'Cannon Воин' ),
		'Garona Rogue'                => array( 'Разбойник с Гароной', 'Агро Разбойник' ),
		'Herald Shaman'               => array( 'Шаман на возвещении', 'Шаман на возвещение' ),
		'Hybrid Warrior'              => array( 'Гибридный Воин' ),
		"Lo'Gosh Warrior"             => array( "Воин с Ло'гошем", 'Йогг-Сарон Контроль Воин' ),
		'Magmaw Hunter'               => array( 'Охотник с Магмарем' ),
		'Merithra Druid'              => array( 'Друид с Меритрой', 'Дракон Друид' ),
		'Mug Shaman'                  => array( "Шаман с Граб'Зи на заклинаниях", 'Граб Шаман' ),
		'Summoner Mage'               => array( 'Маг-призыватель', 'Манашторм Маг' ),
		"Void C'Thun DH"              => array( "Охотник на демонов Бездны с К'Туном", "К'Тун Охотник на демонов" ),
		'Void Soul DH'                => array( 'Охотник на демонов с Душой Бездны', 'Охотник на демонов Бездны' ),
		'Weapon Rogue'                => array( 'Разбойник с оружием', 'Разбойник на оружие' ),
		"Zee C'Thun Shaman"           => array( "Шаман с Граб'Зи и К'Туном", "Зи К'Тун Шаман" ),
		'Zee Shaman'                  => array( "Шаман с Граб'Зи на существах", 'Зи Шаман' ),

		// Wild decks, including different quest cards and builds with Reno or Prince Renathal.
		'Auctioneer Shaman'           => array( 'Шаман с Аукционистом' ),
		'Barnes Druid'                => array( 'ОТК Друид с Барнсом', 'ОТК Друид' ),
		'Big LC Quest Priest'         => array( 'Биг Квест Жрец из Затерянного города', 'Биг Квест Жрец' ),
		'Big SoU Quest Priest'        => array( 'Биг Квест Жрец из Ульдума', 'Биг Квест Жрец' ),
		'Champions Druid'             => array( 'Друид с Защитниками Азерота', 'ОТК Друид' ),
		'Clone CtA Paladin'           => array( 'Паладин с «К оружию!» и копиями', 'Паладин через Призыв к оружию' ),
		'CtA Paladin'                 => array( 'Паладин с «К оружию!»', 'Паладин через Призыв к оружию' ),
		'Cute Paladin'                => array( 'Паладин на существах за 0 маны' ),
		'DMH Warrior'                 => array( 'Воин с Рукой мертвеца', 'Сультраз Воин' ),
		'Even Warrior'                => array( 'Четный Воин' ),
		'Highlander Shaman'           => array( 'Хайландер Шаман' ),
		'HL Blood DK'                 => array( 'Рено Рыцарь смерти Крови' ),
		'HL Igneous Warrior'          => array( 'Рено Воин с Пылающим магмоедом', 'Ренатал Контроль Воин' ),
		'HL LC Quest Priest'          => array( 'Рено Квест Жрец из Затерянного города' ),
		'HL LC Quest Warrior'         => array( 'Рено Квест Воин из Затерянного города' ),
		'HL SoU Quest Shaman'         => array( 'Рено Квест Шаман из Ульдума' ),
		'Hostage Rogue'               => array( 'Разбойник с Тесс и Ускользанием', 'Квазар Разбойник' ),
		'Igneous Odyn Warrior'        => array( 'Воин с Одином и Пылающим магмоедом', 'Один Воин' ),
		'Insanity Warlock'            => array( 'Чернокнижник с Ползучим безумием', 'Фатиг Чернокнижник' ),
		'LC Quest Warlock'            => array( 'Квест Чернокнижник из Затерянного города' ),
		'Leoroxx Hunter'              => array( 'Охотник с Леороксом' ),
		'Mine Rogue'                  => array( 'Разбойник с Морской миной' ),
		'Owl Druid'                   => array( 'Друид с совой' ),
		'Starship Hunter'             => array( 'Охотник на звездолете' ),
		'XL Champions Druid'          => array( 'Ренатал Друид с Защитниками Азерота', 'ОТК Друид' ),
		'XL CtA Paladin'              => array( 'Ренатал Паладин с «К оружию!»', 'Хайландер Агро Паладин' ),
		'XL Deios Death Knight'       => array( 'Ренатал Рыцарь смерти с Дейосом' ),
		'XL Deios Paladin'            => array( 'Ренатал Паладин с Дейосом' ),
		'XL Discolock'                => array( 'Ренатал Чернокнижник на сбросе' ),
		'XL Elemental Shaman'         => array( 'Ренатал Шаман на элементалях' ),
		'XL Exodia Paladin'           => array( 'Ренатал Экзодия Паладин' ),
		'XL Freeze Mage'              => array( 'Ренатал Фриз Маг' ),
		'XL Highlander Warlock'       => array( 'Ренатал Хайландер Чернокнижник', 'Хайландер Чернокнижник' ),
		'XL HL Big Spell Mage'        => array( 'Ренатал Рено Биг Спелл Маг', 'Ренатал Биг Спелл Маг' ),
		'XL HL Exodia Mage'           => array( 'Ренатал Рено Экзодия Маг', 'Хайландер Ренатал Маг' ),
		'XL HL Exodia Paladin'        => array( 'Ренатал Рено Экзодия Паладин', 'Ренатал Хайландер Паладин' ),
		'XL HL Igneous Warrior'       => array( 'Ренатал Рено Воин с Пылающим магмоедом', 'Ренатал Хайландер Воин' ),
		'XL HL Infinity Paladin'      => array( 'Ренатал Рено Паладин с Бесконечностью', 'Рено Паладин с Бесконечностью' ),
		'XL HL LC Quest DH'           => array( 'Ренатал Рено ДХ с «Освободить колосса»' ),
		'XL HL LC Quest Death Knight' => array( 'Ренатал Рено ДК с «Возрождением кошмара»', 'Ренатал Рено Квест Рыцарь смерти с Затерянного города' ),
		'XL HL LC Quest Shaman'       => array( 'Ренатал Рено Шаман с «Духом горы»', 'Ренатал Рено Квест Шаман с Затерянного города' ),
		'XL HL LC Quest Warrior'      => array( 'Ренатал Рено Квест Воин Затерянного города', 'Ренатал Хайландер Квест Воин' ),
		'XL HL Leoroxx Hunter'        => array( 'Ренатал Хайландер Охотник с Леороксом', 'Ренатал Хайландер Охотник' ),
		'XL HL LPG Mage'              => array( 'Ренатал Рено Маг с Микрогалактикой Луны', 'Ренатал Хайландер Маг' ),
		'XL HL Quest Shaman'          => array( 'Ренатал Рено Квест Шаман' ),
		'XL HL Questline Mage'        => array( 'Ренатал Рено Квестлайн Маг' ),
		'XL HL Shudder Shaman'        => array( 'Ренатал Рено Дрыжеглот Шаман', 'Дрыжеглот Шаман' ),
		'XL HL SoU Quest Shaman'      => array( 'Ренатал Рено Квест Шаман из Ульдума', 'Ренатал Хайландер Квест Шаман' ),
		'XL HL SoU Quest Warlock'     => array( 'Ренатал Рено Квест Чернокнижник из Ульдума' ),
		'XL HL Thief Priest'          => array( 'Ренатал Хайландер Жрец на воровстве', 'Ренатал Хайландер Разбойник на воровстве' ),
		'XL HL Tick Tock Warlock'     => array( 'Ренатал Рено Тик-Ток Чернокнижник', 'Хайландер Тик-Ток Чернокнижник' ),
		'XL HL Tog Druid'             => array( 'Ренатал Рено Друид с Вихлепыхом', 'Рено Друид' ),
		'XL Hostage Mage'             => array( 'Ренатал Маг с Ледяной глыбой', 'Рено Контроль Маг' ),
		'XL Hostage Rogue'            => array( 'Ренатал Разбойник с Тесс и Ускользанием' ),
		'XL Igneous Odyn Warrior'     => array( 'Ренатал Воин с Одином и Пылающим магмоедом', 'Ренатал Один Воин' ),
		'XL Kingsbane Rogue'          => array( 'Ренатал Разбойник с Погибелью Королей' ),
		'XL LC Quest Death Knight'    => array( 'Ренатал ДК с «Возрождением кошмара»' ),
		'XL LC Quest Priest'          => array( 'Ренатал Квест Жрец из Затерянного города', 'Хайландер Квест Жрец' ),
		'XL LC Quest Rogue'           => array( 'Ренатал Квест Разбойник Затерянного города', 'Ренатал Квест Разбойник с Затерянного города' ),
		'XL Libram Paladin'           => array( 'Ренатал Манускрипт Паладин' ),
		'XL Linecracker Druid'        => array( 'Ренатал Друид с Пробойником' ),
		'XL LPG Mage'                 => array( 'Ренатал Маг с Микрогалактикой Луны', 'Ренатал Маг' ),
		"XL N'Zoth Hunter"            => array( "Ренатал Н'Зот Охотник" ),
		"XL N'Zoth Paladin"           => array( "Ренатал Н'Зот Паладин" ),
		'XL Paladin'                  => array( 'Ренатал Паладин' ),
		'XL Protoss Mage'             => array( 'Ренатал Протосс Маг' ),
		'XL Questline Shaman'         => array( 'Ренатал Квестлайн Шаман' ),
		'XL SoU Quest Shaman'         => array( 'Ренатал Квест Шаман из Ульдума', 'Ренатал Квест Шаман' ),
		'XL Thief SoU Quest Priest'   => array( 'Ренатал Квест Жрец из Ульдума на воровстве' ),
		'XL Tick Tock Warlock'        => array( 'Ренатал Тик-Ток Чернокнижник' ),

		// The provider lists Standard builds in the Wild sample under separate STD identities.
		'STD Ayaya Rogue'             => array( 'Айя Разбойник из Стандарта', 'Айя Разбойник' ),
		'STD Blood DK'                => array( 'Рыцарь смерти Крови из Стандарта', 'Рыцарь смерти Крови' ),
		'STD Burn Mage'               => array( 'Берн Маг из Стандарта', 'Берн Маг' ),
		'STD Chef Druid'              => array( 'Шеф Друид из Стандарта', 'Шеф Друид' ),
		"STD C'Thun DH"               => array( "К'Тун Охотник на демонов из Стандарта" ),
		"STD C'Thun Druid"            => array( "К'Тун Друид из Стандарта", "К'Тун Друид" ),
		"STD C'Thun Priest"           => array( "К'Тун Жрец из Стандарта", "К'Тун Жрец" ),
		'STD Deathrattle Druid'       => array( 'Друид на предсмертных хрипах из Стандарта' ),
		'STD Dragon Warrior'          => array( 'Дракон Воин из Стандарта', 'Дракон Воин' ),
		'STD Elemental Shaman'        => array( 'Шаман на элементалях из Стандарта', 'Элем Шаман' ),
		'STD Harold Blood DK'         => array( 'ДК Крови на возвещении из Стандарта', 'ДК Крови на возвещении' ),
		'STD Harold Rogue'            => array( 'Разбойник на возвещении из Стандарта' ),
		'STD Harold Shaman'           => array( 'Шаман на возвещении из Стандарта', 'Шаман на возвещении' ),
		'STD Holy Paladin'            => array( 'Паладин Света из Стандарта', 'Паладин Света' ),
		'STD Imbue Priest'            => array( 'Жрец на силе героя из Стандарта' ),
		'STD Leyline Mage'            => array( 'Лейлайн Маг из Стандарта', 'Лейлайн Маг' ),
		"STD Lo'Gosh Warrior"         => array( "Воин с Ло'гошем из Стандарта" ),
		'STD Mill Rogue'              => array( 'Милл Разбойник из Стандарта' ),
		'STD Mug Shaman'              => array( "Шаман с Граб'Зи на заклинаниях из Стандарта", 'Граб Шаман' ),
		"STD N'Zoth Mech Hunter"      => array( "Н'Зот Мех Охотник из Стандарта", "Н'Зот Мех Охотник" ),
		"STD N'Zoth Priest"           => array( "Н'Зот Жрец из Стандарта" ),
		"STD N'Zoth Rogue"            => array( "Н'Зот Разбойник из Стандарта" ),
		'STD Overload Shaman'         => array( 'Шаман на перегрузке из Стандарта' ),
		'STD Pirate Warrior'          => array( 'Пират Воин из Стандарта', 'Пират Воин' ),
		'STD Pure Paladin'            => array( 'Чистый Паладин из Стандарта', 'Чистый Паладин' ),
		'STD Quest Priest'            => array( 'Квест Жрец из Стандарта' ),
		'STD Rafaamlock'              => array( 'Рафаам Чернокнижник из Стандарта' ),
		'STD Raza DH'                 => array( 'Раза Охотник на демонов из Стандарта' ),
		'STD Shadow Priest'           => array( 'Жрец Тьмы из Стандарта' ),
		'STD Summoner Mage'           => array( 'Маг-призыватель из Стандарта' ),
		'STD Thief Priest'            => array( 'Жрец на воровстве из Стандарта', 'Жрец на воровстве' ),
		'STD Unholy DK'               => array( 'Анхоли Рыцарь смерти из Стандарта', 'Анхоли Рыцарь Смерти' ),
		"STD Void C'Thun DH"          => array( "ДХ Бездны с К'Туном из Стандарта", "Агро К'Тун Охотник на демонов" ),
		'STD Void Soul DH'            => array( 'ДХ с Душой Бездны из Стандарта', 'Охотник на демонов Бездны' ),
		'STD Yogg Warrior'            => array( 'Йогг-Сарон Воин из Стандарта', 'Йогг-Сарон Пират Воин' ),
		"STD Zee C'Thun Shaman"       => array( "Шаман с Граб'Зи и К'Туном из Стандарта", "Зи К'Тун Шаман" ),
		'STD Zee Shaman'              => array( "Шаман с Граб'Зи на существах из Стандарта", 'Зи Шаман' ),
		'STD Zoolock'                 => array( 'Зоолок из Стандарта', 'Зоолок' ),
	);

	/**
	 * Only these five corrections were part of the stored catalogue before the
	 * display dictionary. Other labels must not change taxonomy or redirect keys.
	 *
	 * @param array<string, array<string, mixed>> $items Original catalogue.
	 * @return array<string, array<string, mixed>>
	 */
	public static function catalogue( array $items ): array {
		foreach ( array( 'Summoner Mage', 'Hybrid Warrior', "Void C'Thun DH", 'XL HL Thief Priest', 'XL HL Leoroxx Hunter' ) as $english ) {
			$slug  = HS_Archetypes_Values::slug( $english );
			$label = self::NAMES[ $english ];
			if ( ( $items[ $slug ]['en'] ?? '' ) === $english && ( $items[ $slug ]['name'] ?? '' ) === ( $label[1] ?? $english ) ) {
				$items[ $slug ]['name'] = $label[0];
			}
		}
		return $items;
	}

	/** Register display filters without changing the saved dictionary, posts or taxonomy. */
	public static function register(): void {
		add_filter( 'hs_parses_graphs_archetype_labels', array( self::class, 'dictionary' ) );
		add_filter( 'the_title', array( self::class, 'deck_title' ), 9, 2 );
		add_filter( 'post_title', array( self::class, 'deck_title' ), 9, 3 );
		add_filter( 'hs_decks_card_title', array( self::class, 'card_title' ), 10, 2 );
		add_filter( 'hs_decks_related_archetype_name', array( self::class, 'public_heading' ) );
	}

	/**
	 * English identities for lookups with only a slug and a translated name.
	 *
	 * @return array<string, string>
	 */
	public static function by_slug(): array {
		static $keys = null;
		if ( null !== $keys ) {
			return $keys;
		}
		$keys = array();
		foreach ( self::NAMES as $english => $label ) {
			$keys[ HS_Archetypes_Values::slug( $english ) ] = $english;
		}
		return $keys;
	}

	/**
	 * Correct a missing translation or a known old value for this specific archetype.
	 *
	 * @param string $english English catalogue key.
	 * @param string $name    Existing label.
	 */
	public static function resolve( string $english, string $name ): string {
		$label = self::NAMES[ $english ] ?? null;
		return null !== $label && ( 0 === strcasecmp( $name, $english ) || ( $label[1] ?? null ) === $name ) ? $label[0] : $name;
	}

	/**
	 * Legacy deck cards and headings can still hold an untranslated provider name.
	 *
	 * @param string $title   Current title.
	 * @param int    $post_id WordPress ID.
	 * @param string $context Post field context.
	 */
	public static function deck_title( string $title, int $post_id = 0, string $context = 'display' ): string {
		if ( 'display' !== $context || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( is_admin() && ! wp_doing_ajax() ) ) {
			return $title;
		}
		return self::card_title( $title, $post_id );
	}

	/**
	 * The CLI warmer renders visitor HTML, but imports must still read the stored title.
	 *
	 * @param string $title   Current title.
	 * @param int    $post_id WordPress ID.
	 */
	public static function card_title( string $title, int $post_id ): string {
		if ( ! $post_id || '' === $title ) {
			return $title;
		}

		// A feed card passes its translated copy through the_title. Only the
		// stored title can be matched against the last automatic translation.
		$post = get_post( $post_id );
		if ( ! $post || 'hs_deck' !== $post->post_type || $title !== $post->post_title || 'publish' !== get_post_status( $post ) ) {
			return $title;
		}
		$source = self::source( $post_id, $title );
		if ( '' === $source ) {
			return $title;
		}
		$label = self::public_heading( $source );
		return $label === $source ? $title : $label;
	}

	/**
	 * Preserve the original identity for grouping, even when two labels coincide. In the feed the archetype Morph
	 * found by the code comes before the saved title, except one an editor wrote over an automatic translation.
	 *
	 * @param int    $post_id Deck ID.
	 * @param string $title Stored title.
	 */
	public static function source( int $post_id, string $title ): string {
		$english = isset( self::NAMES[ $title ] ) || ( class_exists( HS_Archetypes_Morph::class ) && preg_match( '/[a-z]/i', $title ) && isset( HS_Archetypes_Morph::names()[ $title ] ) );
		$auto    = (string) get_post_meta( $post_id, '_hs_english_title_auto', true );
		$found   = $english || '' === $auto || $auto === $title ? self::detected( $post_id ) : '';
		if ( '' !== $found ) {
			return $found;
		}
		if ( $english ) {
			return $title;
		}
		if ( '' === $title || $auto !== $title ) {
			return '';
		}
		$source = get_post_meta( $post_id, '_hs_english_title_source', true );
		if ( ! is_string( $source ) || '' === $source ) {
			return '';
		}
		// Known shared legacy terms are precisely why the original English key is needed.
		if ( ( self::NAMES[ $source ][1] ?? '' ) !== $title && class_exists( HS_Archetypes_Links::class )
			&& HS_Archetypes_Links::conflicting_title( $source, $title ) ) {
			return '';
		}
		return $source;
	}

	/**
	 * Archetype Morph found by the code of a feed deck, if the site can name it in Russian. A deck hidden from the
	 * feed was made for an article or a guide and keeps the name written there.
	 *
	 * @param int $post_id Deck ID.
	 */
	private static function detected( int $post_id ): string {
		if ( '1' === (string) get_post_meta( $post_id, '_hide_from_feed', true ) ) {
			return '';
		}
		foreach ( array( 'standard', 'wild' ) as $format ) {
			$identity = (string) apply_filters( 'hs_morph_deck_identity', '', $post_id, $format );
			if ( '' !== $identity ) {
				return self::public_heading( $identity ) === $identity ? '' : $identity;
			}
		}
		return '';
	}

	/**
	 * Use the same name as the guide when confirming a deck's automatic source.
	 *
	 * @param string $english Known automatic title.
	 */
	public static function public_heading( string $english ): string {
		$label = class_exists( HS_Archetypes_Morph::class ) ? HS_Archetypes_Morph::label( HS_Archetypes_Values::slug( $english ) ) : '';
		return '' !== $label ? $label : self::heading( $english );
	}

	/**
	 * Translate a display label without filtering terms used for imports or matching.
	 *
	 * @param string $title Unmodified name.
	 */
	public static function heading( string $title ): string {
		if ( ! isset( self::NAMES[ $title ] ) ) {
			return $title;
		}
		$name = trim( wp_strip_all_tags( (string) apply_filters( 'hs_archetypes_russian_name', '', $title ) ) );
		return self::resolve( $title, '' !== $name && mb_strlen( $name ) <= 80 ? $name : $title );
	}

	/**
	 * The radar can spell class names in full or use DK/DH, with different casing and apostrophes.
	 *
	 * @param string $english English name.
	 */
	private static function key( string $english ): string {
		return str_replace( array( '’', '‘', '`', 'ʼ', ' demon hunter', ' death knight' ), array( "'", "'", "'", "'", ' dh', ' dk' ), strtolower( trim( $english ) ) );
	}

	/**
	 * Keep upstream keys and fill gaps for both the server-rendered radar and its class tabs.
	 *
	 * @param array<string, string> $names English to Russian dictionary.
	 * @return array<string, string>
	 */
	public static function dictionary( array $names ): array {
		$keys = array();
		foreach ( self::NAMES as $english => $label ) {
			$keys[ self::key( $english ) ] = $english;
		}
		$missing = self::NAMES;
		foreach ( $names as $original => $name ) {
			$english = $keys[ self::key( (string) $original ) ] ?? null;
			if ( null !== $english ) {
				$names[ $original ] = self::resolve( $english, self::key( $name ) === self::key( $english ) ? $english : $name );
				unset( $missing[ $english ] );
			}
		}
		foreach ( $missing as $english => $label ) {
			$names[ $english ] = $label[0];
		}
		if ( class_exists( HS_Archetypes_Morph::class ) ) {
			$names += HS_Archetypes_Morph::names();
			foreach ( $names as $original => $name ) {
				$label = HS_Archetypes_Morph::label( HS_Archetypes_Values::slug( (string) $original ) );
				if ( '' !== $label ) {
					$names[ $original ] = $label;
				}
			}
		}
		return $names;
	}
}
