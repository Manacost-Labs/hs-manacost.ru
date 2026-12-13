<?php
/**
 * Стиль игры по основной колоде. В ленте читаются уже сохранённые теги.
 *
 * @package Unified_HS
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Сначала определяем конкретные механики и связки, затем оцениваем темп игры. */
final class Unified_HS_Deck_Style {
	private const CARD_CACHE = 'hs_deck_card_roles_v1';
	public const STYLES      = array( 'агро', 'темп', 'контроль', 'комбо', 'отк', 'милл' );

	// Для связок нужны все части. Механика COMBO у отдельной карты означает «Серия приёмов».
	private const PACKAGES = array(
		'отк'   => array(
			array( 'BOT_424', 'LOOT_417' ), // Меха-К'Тун + Катаклизм.
			array( 'BOT_424', 'EX1_161' ), // Меха-К'Тун + Близость к природе.
			array( 'EX1_559', 'EX1_608', 'UNG_948' ), // Антонидас и копии Ученицы чародея.
			array( 'END_012', 'NEW1_018', 'JAIL_326' ), // Бесконечная атака, Налётчица, Суд.
		),
		'комбо' => array(
			array( 'CS2_236', 'CS1_129' ), // Божественный дух + Внутренний огонь.
			array( 'CS2_236', 'BOT_517' ), // Божественный дух + Переворот.
			array( 'CFM_020', 'ICC_830' ), // Раза + Андуин.
			array( 'TRL_528', 'ULD_134', 'UNG_108' ), // Лайнкрекер, пчёлы и броня.
			array( 'AV_317', 'TSC_001' ), // Филактерия Тамсин + Морская мина.
		),
	);

	/**
	 * Учитывает только полный список основных карт.
	 *
	 * @param mixed    $code     Код импортируемой колоды.
	 * @param string[] $explicit Стили из архетипа, названия и ручных тегов.
	 * @return string[]
	 */
	public static function tags_for( $code, array $explicit ): array {
		if ( ! is_string( $code ) || trim( $code ) === '' ) {
			return array();
		}
		$deck = Unified_HS_Deckstring_Helper::decode( $code );
		if ( is_wp_error( $deck ) || empty( $deck['complete'] ) || empty( $deck['cards'] ) ) {
			return array();
		}

		$cards = $deck['cards'];
		$size  = array_sum( $cards );
		if ( ! in_array( $size, array( 20, 30, 40 ), true ) ) {
			return array();
		}
		$rows = self::card_rows( array_keys( $cards ) );
		$ids  = array();
		$tags = array();
		foreach ( $rows as $row ) {
			$id         = preg_replace( '~^/?(?:CORE_)?~i', '', (string) $row['card_id'] );
			$ids[ $id ] = true;
		}
		// Азалина добавляет остальные карты из колоды соперника.
		if ( 20 === $size && ! isset( $ids['JAIL_430'] ) ) {
			return array();
		}
		if ( $size >= 30 && max( $cards ) === 1 ) {
			$tags[] = 'рено';
		}
		if ( isset( $ids['BOT_424'] ) ) {
			$tags[] = "меха'ктун";
		}

		$stats = self::summarize( $cards, $rows );
		if ( $stats['questline'] ) {
			$tags[] = 'квестлайн';
		} elseif ( $stats['quest'] ) {
			$tags[] = 'квест';
		}
		if ( $stats['deathrattle'] * 5 >= $size || isset( $ids['BE_017'] ) ) {
			$tags[] = 'хрипы';
		}
		$mug = isset( $ids['JAIL_800'] ) && $stats['known'] === $size && ( 1 === $stats['minions'] || ! $stats['spells'] );
		if ( $mug || isset( $ids['JAIL_EVENT_101'] ) ) {
			$tags[] = 'на силе героя';
		}

		if ( ! array_intersect( self::STYLES, $explicit ) ) {
			$style = self::package( array_keys( $ids ) ) ?? self::curve( $stats, $size );
			if ( null !== $style ) {
				$tags[] = $style;
			}
		}
		return $tags;
	}

	/**
	 * Один запрос к локальному справочнику на все неизвестные карты.
	 *
	 * @param (int|string)[] $ids Идентификаторы DBF.
	 * @return array<int, array<string, string>>
	 */
	private static function card_rows( array $ids ): array {
		$rows    = array_filter( wp_cache_get_multiple( $ids, self::CARD_CACHE ), 'is_array' );
		$missing = array_diff( $ids, array_keys( $rows ) );
		if ( $missing ) {
			$fresh = HS_Decks_Manager::get_deck_style_cards( $missing );
			if ( $fresh && function_exists( 'wp_cache_set_multiple' ) ) {
				wp_cache_set_multiple( $fresh, self::CARD_CACHE, DAY_IN_SECONDS );
			}
			$rows += $fresh;
		}
		return $rows;
	}

	/**
	 * Ищет полные связки, даже если карты выпущены в разных наборах.
	 *
	 * @param string[] $ids Идентификаторы карт без префикса CORE_.
	 * @return string|null
	 */
	private static function package( array $ids ): ?string {
		foreach ( self::PACKAGES as $style => $packages ) {
			foreach ( $packages as $package ) {
				if ( ! array_diff( $package, $ids ) ) {
					return $style;
				}
			}
		}
		return null;
	}

	/**
	 * Считает копии карт. В справочнике есть и русские, и английские описания.
	 *
	 * @param array<int, int>                   $cards Количество копий по DBF.
	 * @param array<int, array<string, string>> $rows Свойства известных карт.
	 * @return array<string, int>
	 */
	private static function summarize( array $cards, array $rows ): array {
		$s = array_fill_keys(
			array(
				'known',
				'mana',
				'cheap',
				'one',
				'early',
				'board',
				'late',
				'minions',
				'spells',
				'defense',
				'clear',
				'deathrattle',
				'quest',
				'questline',
			),
			0
		);
		foreach ( $rows as $dbf => $row ) {
			$count             = $cards[ $dbf ];
			$mechanics         = (array) preg_split( '/[,\s|]+/', strtoupper( (string) $row['mechanics'] ) );
			$text              = trim( preg_replace( '/\s+/u', ' ', str_replace( '[x]', '', wp_strip_all_tags( (string) $row['description'] ) ) ) );
			$s['questline']   += (int) preg_match( '/^(?:Questline|Цепочка заданий|Цепочка задач|Серия заданий):/iu', $text );
			$s['quest']       += (int) in_array( 'QUEST', $mechanics, true );
			$s['deathrattle'] += $count * in_array( 'DEATHRATTLE', $mechanics, true );
			if ( ! ctype_digit( (string) $row['mana'] ) ) {
				continue;
			}

			$mana          = (int) $row['mana'];
			$type          = strtoupper( (string) $row['type'] );
			$board         = 'MINION' === $type || 'WEAPON' === $type;
			$s['minions'] += $count * ( 'MINION' === $type );
			$s['spells']  += $count * ( 'SPELL' === $type );
			$s['known']   += $count;
			$s['mana']    += $count * min( 10, $mana );
			$s['cheap']   += $count * ( $mana <= 2 );
			$s['one']     += $count * ( $board && $mana <= 1 );
			$s['early']   += $count * ( $board && $mana <= 2 );
			$s['board']   += $count * $board;
			$s['late']    += $count * ( $mana >= 6 );
			$s['defense'] += $count * ( array_intersect( array( 'TAUNT', 'LIFESTEAL', 'FREEZE' ), $mechanics )
				|| preg_match( '/\b(?:armor|restore|freeze|destroy|брон[иею]|восполня\p{L}*|восстанов\p{L}*|замораж\p{L}*|уничтож\p{L}*|провокаци\p{L}*|похищение жизни)\b/iu', $text ) );
			$s['clear']   += $count * ( preg_match( '/damage|destroy|freeze|урона|уничтож|замораж/iu', $text )
				&& preg_match( '/all (?:other |enemy )?(?:characters|minions|enemies)|все[мх] (?:други[мх] |вражески[мх] )?(?:существ|противник|персонаж)|существам противника/iu', $text ) );
		}
		return $s;
	}

	/**
	 * Для оценки стиля учитывает и кривую маны, и роль карт.
	 *
	 * @param array<string, int> $s Счётчики по всем копиям карт.
	 * @param int                $size Число карт с учётом неизвестных.
	 * @return string|null
	 */
	private static function curve( array $s, int $size ): ?string {
		if ( $s['known'] < $size * 0.85 ) {
			return null;
		}
		$average = $s['mana'] / $s['known'];
		if ( $average <= 2.8 && $s['cheap'] >= $size * 0.55 && $s['early'] >= $size * 0.30
			&& $s['one'] >= $size * 0.17 && $s['late'] <= $size * 0.14 && $s['clear'] < $size * 0.10 ) {
			return 'агро';
		}
		if ( ( $average >= 3.3 || $s['late'] >= $size * 0.17 || $s['early'] <= $size * 0.10 )
			&& ( $s['defense'] >= $size * 0.30 || $s['clear'] >= $size * 0.13
				|| ( $s['defense'] >= $size * 0.20 && $s['clear'] >= 2 ) ) ) {
			return 'контроль';
		}
		if ( $average <= 3.6 && $s['early'] >= $size * 0.20 && $s['board'] >= $size * 0.50
			&& $s['late'] <= $size * 0.17 && $s['clear'] < $size * 0.10 ) {
			return 'темп';
		}
		return null;
	}
}
