<?php
/**
 * Battlegrounds timewarp: the filter bar with in-game icons.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One bar like the in-game collection filters: timewarp switch, chronum price and minion type
 * icons (several may be pressed), card type and mechanic lists, search and view. Its place is
 * kept but it stays invisible until timewarp.js takes over, so nothing below it moves.
 */
final class HS_BG_Timewarp_Tools {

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
		'ALL'        => 'tribe-all.webp',
	);

	/** Prices that have an in-game chronum icon. */
	public const CHRONUM_ICONS = array( 1, 2, 3 );

	/**
	 * The filter bar for the cards of a slice.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 */
	public static function render( array $cards ): string {
		return '<section class="hs-bgt-tools" aria-label="Фильтры хрономальных карт" data-hs-bgt-tools>'
			. '<div class="hs-bgt-bar">'
			. self::warps( $cards )
			. self::costs( $cards )
			. self::tribes( $cards )
			. '</div>'
			. '<div class="hs-bgt-bar hs-bgt-bar--second">'
			. self::types( $cards ) . self::mechanics( $cards )
			. '<label class="hs-bgt-search"><span class="screen-reader-text">Найти карту</span>'
			. '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M10.5 4a6.5 6.5 0 1 0 4.03 11.6l4.43 4.43 1.06-1.06-4.43-4.43A6.5 6.5 0 0 0 10.5 4Zm0 1.5a5 5 0 1 1 0 10 5 5 0 0 1 0-10Z"/></svg>'
			. '<input type="search" placeholder="Название или текст карты" autocomplete="off" maxlength="60" data-hs-bgt-search></label>'
			. '<p class="hs-bgt-found" aria-live="polite" data-hs-bgt-found></p>'
			. '<button type="button" class="hs-bgt-reset" data-hs-bgt-reset aria-label="Сбросить фильтры" hidden>Сбросить</button>'
			. '<div class="hs-bgt-seg hs-bgt-seg--view" role="group" aria-label="Вид"><button type="button" data-hs-bgt-view="tiers" aria-pressed="true">Тир-лист</button><button type="button" data-hs-bgt-view="table" aria-pressed="false">Таблица</button></div>'
			. '</div>'
			. '</section>';
	}

	/**
	 * Minor / major switch with card counts.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 */
	private static function warps( array $cards ): string {
		$counts = array_count_values( array_column( $cards, 'warp' ) );
		$html   = '<div class="hs-bgt-seg" role="group" aria-label="Хрономалия">';
		foreach ( HS_BG_Timewarp_Render::WARPS as $warp => $labels ) {
			$html .= '<button type="button" data-hs-bgt-warp="' . esc_attr( $warp ) . '" aria-pressed="' . ( 'minor' === $warp ? 'true' : 'false' ) . '" title="' . esc_attr( $labels[0] . ', ' . $labels[2] . '-й уровень таверны' ) . '">'
				. esc_html( $labels[1] ) . ' <span class="hs-bgt-seg__count">' . (int) ( $counts[ $warp ] ?? 0 ) . '</span></button>';
		}
		return $html . '</div>';
	}

	/**
	 * Chronum price icons; prices without an icon get a plain button.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 */
	private static function costs( array $cards ): string {
		$costs = array_unique( array_filter( array_column( $cards, 'cost' ), 'is_int' ) );
		sort( $costs );
		if ( array() === $costs ) {
			return '';
		}
		$html = '<div class="hs-bgt-icons" role="group" aria-label="Цена в хронумах">';
		foreach ( $costs as $cost ) {
			$label = HS_BG_Timewarp_Render::chronum( $cost );
			$face  = in_array( $cost, self::CHRONUM_ICONS, true )
				? '<img src="' . esc_url( HS_BG_Timewarp_Page::asset( 'chronum-' . $cost . '.webp' ) ) . '" alt="" width="96" height="96" decoding="async" data-no-lazy="1">'
				: '<span class="hs-bgt-icon__number" aria-hidden="true">' . $cost . '</span>';
			$html .= '<button type="button" class="hs-bgt-icon hs-bgt-icon--cost" data-hs-bgt-cost="' . $cost . '" aria-pressed="false" title="' . esc_attr( $label ) . '">'
				. $face . '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button>';
		}
		return $html . '</div>';
	}

	/**
	 * Minion type icons of the types present in the slice.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 */
	private static function tribes( array $cards ): string {
		$present = array();
		foreach ( $cards as $card ) {
			foreach ( $card['tribes'] as $tribe ) {
				$present[ $tribe ] = true;
			}
		}
		$tribes = array_intersect_key( self::TRIBE_ICONS, $present );
		if ( array() === $tribes ) {
			return '';
		}
		$html = '<div class="hs-bgt-icons hs-bgt-icons--tribes" role="group" aria-label="Тип существ">';
		foreach ( $tribes as $tribe => $icon ) {
			$label = HS_BG_Timewarp_Render::TRIBES[ $tribe ][0];
			$html .= '<button type="button" class="hs-bgt-icon hs-bgt-icon--tribe" data-hs-bgt-tribe="' . esc_attr( $tribe ) . '" aria-pressed="false" title="' . esc_attr( $label ) . '">'
				. '<img src="' . esc_url( HS_BG_Timewarp_Page::asset( $icon ) ) . '" alt="" width="88" height="88" decoding="async" data-no-lazy="1">'
				. '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button>';
		}
		return $html . '</div>';
	}

	/**
	 * Card type list.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 */
	private static function types( array $cards ): string {
		$counts = array_count_values( array_column( $cards, 'type' ) );
		return self::select(
			'type',
			'Тип карты',
			'Все карты',
			array(
				'minion' => 'Существа (' . (int) ( $counts['minion'] ?? 0 ) . ')',
				'spell'  => 'Заклинания (' . (int) ( $counts['spell'] ?? 0 ) . ')',
			)
		);
	}

	/**
	 * Mechanic list of the mechanics present in the slice.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 */
	private static function mechanics( array $cards ): string {
		$counts = array();
		foreach ( $cards as $card ) {
			foreach ( $card['mech'] ?? array() as $mechanic ) {
				$counts[ $mechanic ] = ( $counts[ $mechanic ] ?? 0 ) + 1;
			}
		}
		if ( array() === $counts ) {
			return '';
		}
		$options = array();
		foreach ( array_intersect_key( HS_BG_Timewarp_Card::MECHANICS, $counts ) as $mechanic => $label ) {
			$options[ $mechanic ] = $label . ' (' . $counts[ $mechanic ] . ')';
		}
		asort( $options, SORT_STRING );
		return self::select( 'mech', 'Механики', 'Все механики', $options );
	}

	/**
	 * Native list styled as a bar control.
	 *
	 * @param string                $filter  Filter name.
	 * @param string                $label   Accessible label.
	 * @param string                $all     Text of the empty choice.
	 * @param array<string, string> $options Value => text.
	 */
	private static function select( string $filter, string $label, string $all, array $options ): string {
		$html = '<label class="hs-bgt-select"><span class="screen-reader-text">' . esc_html( $label ) . '</span>'
			. '<select data-hs-bgt-' . esc_attr( $filter ) . '><option value="">' . esc_html( $all ) . '</option>';
		foreach ( $options as $value => $text ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $text ) . '</option>';
		}
		return $html . '</select></label>';
	}
}
