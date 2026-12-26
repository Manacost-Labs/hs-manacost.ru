<?php
/**
 * Public card filter labels shared by the library and patch archive.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Provider keys and their public Russian labels. */
final class HS_Card_Taxonomy {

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
}
