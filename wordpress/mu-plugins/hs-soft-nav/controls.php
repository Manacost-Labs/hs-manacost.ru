<?php
/**
 * Linked choices shared by the public game tools. Pages own their URLs and state.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-card-data/image.php';

/** Render links before the page-specific navigation controllers take over. */
final class HS_Tool_Controls {

	public const MODES = array(
		'standard' => 'Стандарт',
		'wild'     => 'Вольный',
		'bg'       => 'Поля сражений',
	);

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
	 * @param string                                    $css     Optional class of the group.
	 */
	public static function filter( string $key, string $label, array $options, string $active, string $current = 'page', string $css = '' ): string {
		$items = '';
		foreach ( $options as $value => list( $name, $url ) ) {
			$selected = (string) $value === $active ? ' aria-current="' . esc_attr( $current ) . '"' : '';
			$items   .= '<li><a href="' . esc_url( $url ) . '"' . $selected . '>' . esc_html( $name ) . '</a></li>';
		}
		return self::nav( $key, $label, $items, $css );
	}

	/**
	 * A group compatible with HS_Soft_Nav, including image-only class filters.
	 *
	 * @param string $key   Navigation key.
	 * @param string $label Visible and accessible name.
	 * @param string $items Already escaped list items.
	 * @param string $css   Optional class of the group.
	 */
	public static function nav( string $key, string $label, string $items, string $css = '' ): string {
		$panel = 'format' === $key ? ' data-hs-modes' : '';
		return '<nav' . ( '' === $css ? '' : ' class="' . esc_attr( $css ) . '"' ) . ' data-hs-swap-nav="' . esc_attr( $key ) . '" aria-label="' . esc_attr( $label ) . '"><strong>'
			. esc_html( $label ) . '</strong><ul' . $panel . '>' . $items . '</ul></nav>';
	}

	/**
	 * Filter panel: tabs, a GET form that applies itself, and more links. Classes start its second row; captions are
	 * for screen readers only.
	 *
	 * @param string $before Escaped navigation before the fields.
	 * @param string $action Form address.
	 * @param string $fields Escaped fields; '' leaves the form out.
	 * @param string $after  Escaped navigation after the fields.
	 */
	public static function bar( string $before, string $action, string $fields, string $after = '' ): string {
		$form = '' === $fields ? '' : '<form method="get" action="' . esc_url( $action ) . '" data-hs-soft>' . $fields
			// Enter in a form with several fields needs a submit button; it is not painted while lists submit themselves.
			. '<button class="hs-bar__send" type="submit" tabindex="-1">Показать</button><noscript><button type="submit">Показать</button></noscript></form>';
		return '<div class="hs-bar">' . $before . $form . $after . '</div>';
	}

	/**
	 * Lists of the panel form that take their own row on wide screens and fold under a button on phones.
	 *
	 * @param string $fields Escaped fields.
	 * @param bool   $open   Unfold: one of the lists differs from its default.
	 */
	public static function more( string $fields, bool $open ): string {
		return '<details class="hs-bar__more"' . ( $open ? ' open' : '' ) . '><summary>Ещё фильтры</summary><div>' . $fields . '</div></details>';
	}

	/**
	 * Class filter drawn as crests; an option without a picture shows its name.
	 *
	 * @param array<array-key,array{0:string,1:string,2:string,3?:string,4?:bool}> $options Name, URL, crest URL, tooltip and «nothing here» by class key.
	 * @param string                                                               $active  Selected class key.
	 * @param string                                                               $current ARIA current value.
	 */
	public static function crests( array $options, string $active, string $current = 'true' ): string {
		$items = '';
		foreach ( $options as $key => $option ) {
			list( $name, $url, $crest ) = $option;

			$items .= '<li><a' . ( empty( $option[4] ) ? '' : ' class="is-empty"' ) . ' href="' . esc_url( $url ) . '"' . ( (string) $key === $active ? ' aria-current="' . esc_attr( $current ) . '"' : '' )
				. ( '' === $crest ? '>' . esc_html( $name ) : ' aria-label="' . esc_attr( $name ) . '" title="' . esc_attr( $option[3] ?? $name ) . '">'
				. '<img src="' . esc_url( $crest ) . '" width="30" height="30" alt="" decoding="async">' ) . '</a></li>';
		}
		return self::nav( 'class', 'Класс', $items );
	}

	/**
	 * Art with its caption on a dark fade. A missing picture gives way to the fallback, then to plain navy.
	 *
	 * @param string $image    Picture URL.
	 * @param string $text     Escaped caption.
	 * @param string $href     Optional address of the whole cover.
	 * @param string $fallback Local picture for a failed load.
	 * @param bool   $eager    Above the fold.
	 */
	public static function cover( string $image, string $text, string $href = '', string $fallback = '', bool $eager = false ): string {
		$tag = '' === $href ? 'div' : 'a';
		$img = '' === $image ? '' : '<img src="' . esc_url( $image ) . '" width="512" height="512" alt="" decoding="async"' . ( $eager ? ' loading="eager" data-no-lazy="1"' : ' loading="lazy"' )
			. HS_Card_Image::attributes( $fallback ) . '>';
		return '<' . $tag . ' class="hs-cover"' . ( '' === $href ? '' : ' href="' . esc_url( $href ) . '"' ) . '>' . $img
			. '<div class="hs-cover__text">' . $text . '</div></' . $tag . '>';
	}

	/**
	 * Section title over the site's gold and navy line, with an optional short fact at the right edge.
	 *
	 * @param string $title Plain title.
	 * @param string $note  Plain text such as a count.
	 * @param string $id    Optional heading id.
	 */
	public static function section( string $title, string $note = '', string $id = '' ): string {
		return '<div class="hs-sec"><h2' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . esc_html( $title ) . '</h2>'
			. ( '' !== $note ? '<p>' . esc_html( $note ) . '</p>' : '' ) . '</div>';
	}
}
