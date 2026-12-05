<?php
/**
 * Battlegrounds heroes: the filter bar with in-game icons.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One bar like the in-game collection filters: minion type icons of the hero's best build
 * (several may be pressed), armor, search and view. Its place is kept but it stays invisible
 * until heroes.js takes over, so nothing below it moves.
 */
final class HS_BG_Heroes_Tools {

	/** Minion type => icon file. */
	private const TRIBE_ICONS = array(
		'BEAST'      => 'tribe-beast.webp',
		'DEMON'      => 'tribe-demon.webp',
		'DRAGON'     => 'tribe-dragon.webp',
		'ELEMENTAL'  => 'tribe-elemental.webp',
		'MECHANICAL' => 'tribe-mech.webp',
		'MURLOC'     => 'tribe-murloc.webp',
		'NAGA'       => 'tribe-naga.webp',
		'PIRATE'     => 'tribe-pirate.webp',
		'QUILBOAR'   => 'tribe-quilboar.webp',
		'UNDEAD'     => 'tribe-undead.webp',
		'ABERRATION' => 'tribe-aberration.webp',
	);

	/** Armor ranges: value => [label, lowest, highest]. */
	public const ARMOR = array(
		'low'  => array( 'Броня до 10', 0, 10 ),
		'mid'  => array( 'Броня 11–14', 11, 14 ),
		'high' => array( 'Броня 15 и больше', 15, 60 ),
	);

	/**
	 * The filter bar for the heroes of a slice.
	 *
	 * @param list<array<string, mixed>> $heroes Heroes of the slice.
	 */
	public static function render( array $heroes ): string {
		return '<section class="hs-bgh-tools" aria-label="Фильтры героев" data-hs-bgh-tools>'
			. '<div class="hs-bgh-bar">'
			. self::builds( $heroes )
			. '</div>'
			. '<div class="hs-bgh-bar hs-bgh-bar--second">'
			. self::armor( $heroes )
			. '<label class="hs-bgh-search"><span class="screen-reader-text">Найти героя</span>'
			. '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M10.5 4a6.5 6.5 0 1 0 4.03 11.6l4.43 4.43 1.06-1.06-4.43-4.43A6.5 6.5 0 0 0 10.5 4Zm0 1.5a5 5 0 1 1 0 10 5 5 0 0 1 0-10Z"/></svg>'
			. '<input type="search" placeholder="Герой, сила героя или существо" autocomplete="off" maxlength="60" data-hs-bgh-search></label>'
			. '<p class="hs-bgh-found" aria-live="polite" data-hs-bgh-found></p>'
			. '<button type="button" class="hs-bgh-reset" data-hs-bgh-reset aria-label="Сбросить фильтры" hidden>Сбросить</button>'
			. '<div class="hs-bgh-seg hs-bgh-seg--view" role="group" aria-label="Вид"><button type="button" data-hs-bgh-view="tiers" aria-pressed="true">Тир-лист</button><button type="button" data-hs-bgh-view="table" aria-pressed="false">Таблица</button></div>'
			. '</div>'
			. '</section>';
	}

	/**
	 * Minion type icons of the best builds present in the slice, with hero counts.
	 *
	 * @param list<array<string, mixed>> $heroes Heroes of the slice.
	 */
	private static function builds( array $heroes ): string {
		$counts = array();
		foreach ( $heroes as $hero ) {
			foreach ( is_array( $hero['build'] ?? null ) ? $hero['build']['tribes'] : array() as $tribe ) {
				$counts[ $tribe ] = ( $counts[ $tribe ] ?? 0 ) + 1;
			}
		}
		$tribes = array_intersect_key( self::TRIBE_ICONS, $counts );
		if ( array() === $tribes ) {
			return '';
		}
		$html = '<span class="hs-bgh-bar__label" id="hs-bgh-builds-label">Лучшая сборка</span><div class="hs-bgh-icons hs-bgh-icons--tribes" role="group" aria-labelledby="hs-bgh-builds-label">';
		foreach ( $tribes as $tribe => $icon ) {
			$label = HS_BG_Heroes_Render::TRIBES[ $tribe ][0] . ': ' . $counts[ $tribe ] . ' ' . HS_BG_Heroes_Render::plural( $counts[ $tribe ], 'герой', 'героя', 'героев' );
			$html .= '<button type="button" class="hs-bgh-icon hs-bgh-icon--tribe" data-hs-bgh-tribe="' . esc_attr( $tribe ) . '" aria-pressed="false" title="' . esc_attr( $label ) . '">'
				. '<img src="' . esc_url( HS_BG_Heroes_Page::asset( $icon ) ) . '" alt="" width="88" height="88" decoding="async" data-no-lazy="1">'
				. '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button>';
		}
		return $html . '</div>';
	}

	/**
	 * Armor ranges present in the slice.
	 *
	 * @param list<array<string, mixed>> $heroes Heroes of the slice.
	 */
	private static function armor( array $heroes ): string {
		$counts = array();
		foreach ( $heroes as $hero ) {
			$range = self::range( $hero['armor'] ?? null );
			if ( null !== $range ) {
				$counts[ $range ] = ( $counts[ $range ] ?? 0 ) + 1;
			}
		}
		if ( array() === $counts ) {
			return '';
		}
		$html = '<label class="hs-bgh-select"><span class="screen-reader-text">Броня</span><select data-hs-bgh-armor><option value="">Любая броня</option>';
		foreach ( self::ARMOR as $value => $range ) {
			if ( isset( $counts[ $value ] ) ) {
				$html .= '<option value="' . esc_attr( $value ) . '">' . esc_html( $range[0] . ' (' . $counts[ $value ] . ')' ) . '</option>';
			}
		}
		return $html . '</select></label>';
	}

	/**
	 * Armor range of a value.
	 *
	 * @param mixed $armor Armor or null.
	 */
	public static function range( $armor ): ?string {
		if ( ! is_int( $armor ) ) {
			return null;
		}
		foreach ( self::ARMOR as $value => $range ) {
			if ( $armor >= $range[1] && $armor <= $range[2] ) {
				return $value;
			}
		}
		return null;
	}
}
