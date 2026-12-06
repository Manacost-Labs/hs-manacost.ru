<?php
/**
 * Hearthstone expansions and adventures: the fixed list behind /expansions/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure data. Names are the official Russian ones (they match the Russian logos); dates are the
 * worldwide release days; the year groups follow Blizzard's own grouping, where Galakrond's
 * Awakening (January 2020) still belongs to the Year of the Dragon. A new expansion is one new
 * row at the top plus its art/ and logos/ files.
 */
final class HS_Expansions_Data {

	/** Hearthstone years, newest first: their key is the year group of a set. */
	public const YEARS = array(
		2026 => array( 'Год Скарабея', '2026' ),
		2025 => array( 'Год Ящера', '2025' ),
		2024 => array( 'Год Пегаса', '2024' ),
		2023 => array( 'Год Волка', '2023' ),
		2022 => array( 'Год Гидры', '2022' ),
		2021 => array( 'Год Грифона', '2021' ),
		2020 => array( 'Год Феникса', '2020' ),
		2019 => array( 'Год Дракона', '2019' ),
		2018 => array( 'Год Ворона', '2018' ),
		2017 => array( 'Год Мамонта', '2017' ),
		2016 => array( 'Год Кракена', '2016' ),
		2015 => array( '1-й и 2-й год', '2014–2015' ),
	);

	/** Kind of a set as the card names it. */
	public const KINDS = array(
		'expansion' => 'Дополнение',
		'adventure' => 'Приключение',
		'wild'      => 'Вольный набор',
		'season'    => 'Начало сезона',
		'pre'       => 'Запуск режима',
	);

	/** Mark of a set without an official wordmark, drawn over its name: file, width, height. */
	private const ICONS = array(
		'caverns-of-time' => array( 'icons/caverns-of-time.svg', 64, 64 ),
	);

	/**
	 * Every set, newest first: file slug, name, kind, release day, year group, site tag slug, art
	 * size, logo size. A set without an official wordmark (Caverns of Time, a Wild-only set) has a
	 * null logo: its card shows its mark from ICONS (the official set icon) and its name as text.
	 */
	private const SETS = array(
		array( 'reign-of-the-black-empire', 'Власть Темной Империи', 'expansion', '2026-10-20', 2026, 'temnaya-imperiya', array( 520, 320 ), array( 341, 226 ) ),
		array( 'escape-from-violet-hold', 'Побег из Аметистовой крепости', 'expansion', '2026-07-07', 2026, 'ametistovaya-krepost', array( 520, 320 ), array( 367, 241 ) ),
		array( 'cataclysm', 'Катаклизм', 'expansion', '2026-03-17', 2026, 'kataklizm', array( 520, 320 ), array( 342, 226 ) ),
		array( 'across-the-timeways', 'Сквозь потоки времени', 'expansion', '2025-11-04', 2025, 'potoki-vremeni', array( 520, 320 ), array( 355, 226 ) ),
		array( 'the-lost-city-of-ungoro', 'Затерянный город Ун\'Горо', 'expansion', '2025-07-08', 2025, 'zateryannyj-gorod', array( 520, 320 ), array( 520, 378 ) ),
		array( 'into-the-emerald-dream', 'Объятия Изумрудного сна', 'expansion', '2025-03-25', 2025, 'izumrudnyj-son', array( 520, 320 ), array( 371, 244 ) ),
		array( 'the-great-dark-beyond', 'Великая Запредельная Тьма', 'expansion', '2024-11-05', 2024, 'velikaya-zapredelnaya-tma', array( 800, 492 ), array( 435, 270 ) ),
		array( 'perils-in-paradise', 'Раздор в тропиках', 'expansion', '2024-07-23', 2024, 'razdor-v-tropikax', array( 800, 492 ), array( 404, 265 ) ),
		array( 'whizbangs-workshop', 'Мастерская Чудастера', 'expansion', '2024-03-19', 2024, 'masterskaya-chudastera', array( 800, 492 ), array( 513, 332 ) ),
		array( 'showdown-in-the-badlands', 'Битва в Бесплодных землях', 'expansion', '2023-11-14', 2023, 'bitva-v-besplodnyx-zemlyax', array( 528, 325 ), array( 519, 296 ) ),
		array( 'caverns-of-time', 'Пещеры Времени', 'wild', '2023-08-31', 2023, 'peshhery-vremeni', array( 800, 492 ), null ),
		array( 'titans', 'ТИТАНЫ', 'expansion', '2023-08-01', 2023, 'titany', array( 528, 325 ), array( 460, 294 ) ),
		array( 'festival-of-legends', 'Фестиваль легенд', 'expansion', '2023-04-11', 2023, 'festival-legend', array( 528, 325 ), array( 467, 324 ) ),
		array( 'march-of-the-lich-king', 'Марш Короля-лича', 'expansion', '2022-12-06', 2022, 'marsh-korolya-licha', array( 528, 325 ), array( 381, 278 ) ),
		array( 'murder-at-castle-nathria', 'Убийство в замке Нафрия', 'expansion', '2022-08-02', 2022, 'ubijstvo-v-zamke-nafriya', array( 528, 325 ), array( 503, 302 ) ),
		array( 'voyage-to-the-sunken-city', 'Путешествие в Затонувший город', 'expansion', '2022-04-12', 2022, 'zatonuvshij-gorod', array( 528, 325 ), array( 432, 295 ) ),
		array( 'fractured-in-alterac-valley', 'Разделенные Альтераком', 'expansion', '2021-12-07', 2021, 'razdelennye-alterakom', array( 527, 324 ), array( 428, 276 ) ),
		array( 'united-in-stormwind', 'Сплоченные Штормградом', 'expansion', '2021-08-03', 2021, 'splochennye-shtormgradom', array( 527, 324 ), array( 442, 295 ) ),
		array( 'forged-in-the-barrens', 'Закаленные Степями', 'expansion', '2021-03-30', 2021, 'zakalennye-stepyami', array( 527, 324 ), array( 475, 269 ) ),
		array( 'madness-at-the-darkmoon-faire', 'Ярмарка безумия', 'expansion', '2020-11-17', 2020, 'yarmarka-bezumiya', array( 527, 324 ), array( 497, 281 ) ),
		array( 'scholomance-academy', 'Некроситет', 'expansion', '2020-08-06', 2020, 'nekrositet', array( 527, 324 ), array( 519, 288 ) ),
		array( 'ashes-of-outland', 'Руины Запределья', 'expansion', '2020-04-07', 2020, 'ruiny-zapredelya', array( 527, 324 ), array( 504, 288 ) ),
		array( 'galakronds-awakening', 'Пробуждение Галакронда', 'adventure', '2020-01-21', 2019, 'probuzhdenie-galakronda', array( 527, 324 ), array( 438, 267 ) ),
		array( 'descent-of-dragons', 'Натиск драконов', 'expansion', '2019-12-10', 2019, 'natisk-drakonov', array( 527, 324 ), array( 438, 258 ) ),
		array( 'saviors-of-uldum', 'Спасители Ульдума', 'expansion', '2019-08-06', 2019, 'spasiteli-ulduma', array( 523, 322 ), array( 454, 273 ) ),
		array( 'rise-of-shadows', 'Возмездие теней', 'expansion', '2019-04-09', 2019, 'vozmezdie-tenej', array( 523, 322 ), array( 517, 264 ) ),
		array( 'rastakhans-rumble', 'Растахановы игрища', 'expansion', '2018-12-04', 2018, 'rastaxanovy-igrishha', array( 523, 322 ), array( 496, 328 ) ),
		array( 'the-boomsday-project', 'Проект Бумного дня', 'expansion', '2018-08-07', 2018, 'proekt-bumnogo-dnya', array( 523, 322 ), array( 520, 262 ) ),
		array( 'the-witchwood', 'Ведьмин лес', 'expansion', '2018-04-12', 2018, 'vedmin-les', array( 523, 322 ), array( 410, 313 ) ),
		array( 'kobolds-and-catacombs', 'Кобольды и катакомбы', 'expansion', '2017-12-07', 2017, 'koboldy-i-katakomby', array( 523, 322 ), array( 444, 333 ) ),
		array( 'knights-of-the-frozen-throne', 'Рыцари Ледяного Трона', 'expansion', '2017-08-10', 2017, 'rycari-ledyanogo-trona', array( 523, 322 ), array( 442, 355 ) ),
		array( 'journey-to-ungoro', 'Экспедиция в Ун\'Горо', 'expansion', '2017-04-06', 2017, 'ungoro', array( 525, 323 ), array( 428, 347 ) ),
		array( 'mean-streets-of-gadgetzan', 'Злачный город Прибамбасск', 'expansion', '2016-12-01', 2016, 'zlachnyj-gorod-pribambassk', array( 525, 323 ), array( 456, 333 ) ),
		array( 'one-night-in-karazhan', 'Вечеринка в Каражане', 'adventure', '2016-08-11', 2016, 'vecherinka-v-karazhane', array( 525, 323 ), array( 520, 260 ) ),
		array( 'whispers-of-the-old-gods', 'Пробуждение древних богов', 'expansion', '2016-04-26', 2016, 'probuzhdenie-drevnix-bogov', array( 525, 323 ), array( 435, 322 ) ),
		array( 'league-of-explorers', 'Лига исследователей', 'adventure', '2015-11-12', 2015, 'liga-issledovatelej', array( 525, 323 ), array( 495, 260 ) ),
		array( 'the-grand-tournament', 'Большой турнир', 'expansion', '2015-08-24', 2015, 'bolshoj-turnir', array( 525, 323 ), array( 456, 332 ) ),
		array( 'blackrock-mountain', 'Черная гора', 'adventure', '2015-04-02', 2015, 'chernaya-gora', array( 525, 323 ), array( 520, 340 ) ),
		array( 'goblins-vs-gnomes', 'Гоблины и гномы', 'expansion', '2014-12-08', 2015, 'gobliny-i-gnomy', array( 525, 323 ), array( 433, 365 ) ),
		array( 'naxxramas', 'Проклятие Наксрамаса', 'adventure', '2014-07-22', 2015, 'naksramas', array( 525, 323 ), array( 497, 322 ) ),
	);

	/** Size of every mini-set art file (mini/<expansion slug>.webp): the announcement art cut to 13:5. */
	public const MINI_ART = array( 800, 308 );

	/** Kind of an extra set as its card names it. */
	public const EXTRA_KINDS = array(
		'mini'  => 'Мини-набор',
		'class' => 'Классовые наборы',
	);

	/**
	 * Sets released inside an expansion's year, by the slug of that expansion: the mini-set
	 * (from Madness at the Darkmoon Faire to Across the Timeways) and, from 2026, the class sets
	 * that took its place. Name, kind, release day, the slug of its site tag and the size of its logo. Its card shows mini/<expansion slug>.webp with the set's own logo,
	 * mini-logos/<expansion slug>.webp: the official Russian mini-set logo (the expansion's logo
	 * with the «Мини-набор» ribbon); for Darkmoon Races, the Traveling Travel Agency and Embers of
	 * the World Tree, which have no Russian file, the same two official Russian parts put together;
	 * for the class sets, the official «Class Set» logo, which has no Russian version.
	 */
	private const EXTRAS = array(
		'escape-from-violet-hold'       => array( 'В розыске', 'class', '2026-08-25', 'v-rozyske', array( 480, 345 ) ),
		'cataclysm'                     => array( 'Исцеление Азерота', 'class', '2026-05-05', 'isczelenie-azerota', array( 480, 318 ) ),
		'across-the-timeways'           => array( 'Эхо Бесконечности', 'mini', '2026-01-13', 'exo-beskonechnosti', array( 414, 301 ) ),
		'the-lost-city-of-ungoro'       => array( 'День перерождения', 'mini', '2025-09-02', 'den-pererozhdeniya', array( 480, 349 ) ),
		'into-the-emerald-dream'        => array( 'Тлеющее Древо Жизни', 'mini', '2025-05-13', 'tleyushhee-drevo-zhizni', array( 371, 271 ) ),
		'the-great-dark-beyond'         => array( 'Герои StarCraft', 'mini', '2025-01-21', 'geroi-starcraft', array( 358, 244 ) ),
		'perils-in-paradise'            => array( 'Выездная турфирма', 'mini', '2024-09-10', 'vyezdnaya-turfirma', array( 404, 295 ) ),
		'whizbangs-workshop'            => array( 'Изобретения Доктора Бума', 'mini', '2024-05-14', 'izobreteniya-doktora-buma', array( 480, 311 ) ),
		'showdown-in-the-badlands'      => array( 'Исследуйте глубины Подземья', 'mini', '2024-01-18', 'issledujte-glubiny-podzemya', array( 417, 295 ) ),
		'titans'                        => array( 'Падение Ульдуара', 'mini', '2023-09-19', 'padenie-ulduara', array( 477, 337 ) ),
		'festival-of-legends'           => array( 'Аудиопокалипсис', 'mini', '2023-05-31', 'audiopokalipsis', array( 406, 345 ) ),
		'march-of-the-lich-king'        => array( 'Возвращение в Наксрамас', 'mini', '2023-02-14', 'vozvrashhenie-v-naksramas', array( 456, 340 ) ),
		'murder-at-castle-nathria'      => array( 'Неисправимые преступники', 'mini', '2022-09-27', 'neispravimye-prestupniki', array( 462, 281 ) ),
		'voyage-to-the-sunken-city'     => array( 'Трон Приливов', 'mini', '2022-06-01', 'tron-prilivov', array( 267, 229 ) ),
		'fractured-in-alterac-valley'   => array( 'Логово Ониксии', 'mini', '2022-02-15', 'logovo-oniksii', array( 428, 318 ) ),
		'united-in-stormwind'           => array( 'Мертвые копи', 'mini', '2021-11-02', 'mertvye-kopi', array( 400, 261 ) ),
		'forged-in-the-barrens'         => array( 'Пещеры Стенаний', 'mini', '2021-06-03', 'peshhery-stenanij', array( 360, 238 ) ),
		'madness-at-the-darkmoon-faire' => array( 'Гонки Новолуния', 'mini', '2021-01-21', 'gonki-novoluniya', array( 480, 315 ) ),
	);

	private const MONTHS = array( 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря' );

	/**
	 * The sets, newest first, each with its mini-set or class sets when it has them.
	 *
	 * @return list<array{slug: string, name: string, kind: string, date: string, year: int, tag: string, art: array{0: int, 1: int}, logo: array{0: int, 1: int}|null, icon: array{0: string, 1: int, 2: int}|null, extra: array{name: string, kind: string, date: string, tag: string, logo: array{0: int, 1: int}}|null}>
	 */
	public static function sets(): array {
		$sets = array();
		foreach ( self::SETS as list( $slug, $name, $kind, $date, $year, $tag, $art, $logo ) ) {
			$extra  = self::EXTRAS[ $slug ] ?? null;
			$sets[] = array(
				'slug'  => $slug,
				'name'  => $name,
				'kind'  => $kind,
				'date'  => $date,
				'year'  => $year,
				'tag'   => $tag,
				'art'   => $art,
				'logo'  => $logo,
				'icon'  => self::ICONS[ $slug ] ?? null,
				'extra' => null === $extra ? null : array(
					'name' => $extra[0],
					'kind' => $extra[1],
					'date' => $extra[2],
					'tag'  => $extra[3],
					'logo' => $extra[4],
				),
			);
		}
		return $sets;
	}

	/**
	 * The sets in their year groups, newest year first; a year without sets is left out.
	 *
	 * @return array<int, list<array<string, mixed>>>
	 */
	public static function by_year(): array {
		$groups = array();
		foreach ( array_keys( self::YEARS ) as $year ) {
			$groups[ $year ] = array();
		}
		foreach ( self::sets() as $set ) {
			$groups[ $set['year'] ][] = $set;
		}
		return array_filter( $groups );
	}

	/**
	 * Release day in Russian: «17 марта 2026».
	 *
	 * @param string $date Day as YYYY-MM-DD.
	 */
	public static function day( string $date ): string {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts ) ) {
			return '';
		}
		$month = (int) $parts[2];
		if ( $month < 1 || $month > 12 ) {
			return '';
		}
		return (int) $parts[3] . ' ' . self::MONTHS[ $month - 1 ] . ' ' . $parts[1];
	}
}
