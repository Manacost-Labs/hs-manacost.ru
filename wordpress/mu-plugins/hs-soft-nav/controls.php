<?php
/**
 * Linked choices shared by the public game tools. Pages own their URLs and state.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Render links before the page-specific navigation controllers take over. */
final class HS_Tool_Controls {

	public const MODES = array(
		'standard' => 'Стандарт',
		'wild'     => 'Вольный',
		'bg'       => 'Поля сражений',
	);

	/**
	 * Switch between player tools with separate scripts and page lifecycles.
	 *
	 * @param string $active Current tool.
	 */
	public static function players( string $active ): string {
		if ( ! class_exists( 'HS_Leaderboards_Page' ) || ! class_exists( 'HS_Streamers_Page' )
			|| HS_Leaderboards_Page::disabled() || HS_Streamers_Page::disabled() ) {
			return '';
		}
		$links = array(
			'leaderboards' => array( 'Таблица лидеров', HS_Leaderboards_Page::PATH ),
			'streamers'    => array( 'Стримеры', HS_Streamers_Page::BASE ),
		);
		return '<div data-hs-full-page>' . self::filter( 'players', 'Игроки', $links, $active ) . '</div>';
	}

	/**
	 * Preserve the caller's order. An empty URL for the active mode marks plain text.
	 *
	 * @param array<string,string> $links  Mode key to URL.
	 * @param string               $active Selected mode.
	 * @param bool                 $inline Use direct links for an in-page gallery.
	 * @param string               $current ARIA current value for the group.
	 */
	public static function modes( array $links, string $active, bool $inline = false, string $current = 'page' ): string {
		$html = '';
		foreach ( $links as $key => $url ) {
			if ( ! isset( self::MODES[ $key ] ) || ( '' === $url && $key !== $active ) ) {
				continue;
			}
			$attrs  = ' data-hs-mode="' . esc_attr( $key ) . '"';
			$attrs .= $active === $key ? ' aria-current="' . esc_attr( $current ) . '"' : '';
			$label  = esc_html( self::MODES[ $key ] );
			$format = $inline ? ' data-format="' . esc_attr( $key ) . '"' : '';
			$item   = '' === $url ? '<span' . $attrs . '>' . $label . '</span>'
				: '<a' . $format . ' href="' . esc_url( $url ) . '"' . $attrs . '>' . $label . '</a>';
			$html  .= $inline ? $item : '<li>' . $item . '</li>';
		}
		return $html;
	}

	/**
	 * Client-side lists use the same mode strip without navigating to a URL.
	 *
	 * @param array<string,string> $labels Ordered mode keys and labels.
	 */
	public static function mode_buttons( array $labels ): string {
		$html = '';
		foreach ( $labels as $key => $label ) {
			$html .= '<button type="button" data-hs-mode="' . esc_attr( $key ) . '" aria-pressed="false">' . esc_html( $label ) . '</button>';
		}
		return $html;
	}

	/**
	 * Render a labelled text filter. The caller supplies URLs including retained filters.
	 *
	 * @param string                                    $key     Navigation key.
	 * @param string                                    $label   Accessible group name.
	 * @param array<array-key,array{0:string,1:string}> $options Labels and URLs by option value.
	 * @param string                                    $active  Selected value.
	 * @param string                                    $current ARIA current value.
	 */
	public static function filter( string $key, string $label, array $options, string $active, string $current = 'page' ): string {
		$items = '';
		foreach ( $options as $value => list( $name, $url ) ) {
			$selected = (string) $value === $active ? ' aria-current="' . esc_attr( $current ) . '"' : '';
			$items   .= '<li><a href="' . esc_url( $url ) . '"' . $selected . '>' . esc_html( $name ) . '</a></li>';
		}
		return self::nav( $key, $label, $items );
	}

	/**
	 * A group compatible with HS_Soft_Nav, including image-only class filters.
	 *
	 * @param string $key   Navigation key.
	 * @param string $label Visible and accessible name.
	 * @param string $items Already escaped list items.
	 */
	public static function nav( string $key, string $label, string $items ): string {
		$panel = 'format' === $key ? ' data-hs-modes' : '';
		return '<nav data-hs-swap-nav="' . esc_attr( $key ) . '" aria-label="' . esc_attr( $label ) . '"><strong>'
			. esc_html( $label ) . '</strong><ul' . $panel . '>' . $items . '</ul></nav>';
	}
}
