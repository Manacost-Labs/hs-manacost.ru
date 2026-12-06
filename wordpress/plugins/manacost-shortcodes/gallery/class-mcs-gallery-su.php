<?php
/**
 * Shortcode gallery: cards of the plugin's own [su_*] shortcodes from their generator data.
 *
 * @package Manacost_Shortcodes
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the attribute definitions the «Insert shortcode» generator uses and turns them into
 * gallery data: Russian name and description, attributes with defaults and an example.
 */
final class MCS_Gallery_Su {

	/** Deprecated sliders whose Swiper script is registered only while deprecated shortcodes are shown. */
	private const NEEDS_DEPRECATED_SCRIPTS = array( 'slider', 'carousel' );

	/** Attributes every SU shortcode has; they say nothing about the shortcode itself. */
	private const SERVICE_ATTS = array( 'class', 'id' );

	/**
	 * Generator data of a registered [su_*] tag, or null for other tags.
	 *
	 * @param string $tag Registered tag with prefix.
	 * @return array<string,mixed>|null
	 */
	public static function shortcode( string $tag ): ?array {
		if ( ! function_exists( 'su_get_shortcode_prefix' ) || ! function_exists( 'su_get_shortcode' ) ) {
			return null;
		}
		$prefix = su_get_shortcode_prefix();
		if ( '' === $prefix || 0 !== strpos( $tag, $prefix ) ) {
			return null;
		}
		$data = su_get_shortcode( substr( $tag, strlen( $prefix ) ) );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Gallery fields from generator data; curated overrides (`su` section) win.
	 *
	 * @param string              $tag      Registered tag with prefix.
	 * @param array<string,mixed> $data     Generator data.
	 * @param array<string,mixed> $override Curated override.
	 * @return array<string,mixed>
	 */
	public static function spec( string $tag, array $data, array $override ): array {
		$id         = (string) ( $data['id'] ?? '' );
		$deprecated = ! empty( $data['deprecated'] ) || ! empty( $override['deprecated'] );
		$spec       = array(
			'name'       => wp_strip_all_tags( (string) ( $data['name'] ?? $id ) ) . ( $deprecated ? ' (устаревший)' : '' ),
			'desc'       => self::sentence( (string) ( $data['desc'] ?? '' ) ),
			'kind'       => self::kind( (string) ( $data['group'] ?? '' ) ),
			'atts'       => self::atts( (array) ( $data['atts'] ?? array() ) ),
			'example'    => self::example( $tag, $data ),
			'deprecated' => $deprecated,
		);
		if ( isset( $override['example'] ) ) {
			$spec['example'] = self::with_prefix( (string) $override['example'] );
		}
		foreach ( array( 'mode', 'reason', 'animated', 'real', 'note' ) as $key ) {
			if ( isset( $override[ $key ] ) ) {
				$spec[ $key ] = $override[ $key ];
			}
		}
		if ( in_array( $id, self::NEEDS_DEPRECATED_SCRIPTS, true ) && 'on' === get_option( 'su_option_hide_deprecated' ) ) {
			$spec['mode']   = 'static';
			$spec['reason'] = 'Устаревший шорткод: в настройках плагина включено «Скрыть устаревшие шорткоды», поэтому его скрипт прокрутки (Swiper) не подключается и на сайте слайды не листаются. Для новых статей — «Карусель изображений» [su_image_carousel].';
		}
		return $spec;
	}

	/**
	 * Generic example the generator would insert with default values.
	 *
	 * @param string              $tag  Registered tag.
	 * @param array<string,mixed> $data Generator data.
	 */
	private static function example( string $tag, array $data ): string {
		$content = $data['content'] ?? '';
		if ( is_array( $content ) && isset( $content['id'], $content['number'] ) ) {
			$child = su_get_shortcode_prefix() . (string) $content['id'];
			$inner = '';
			for ( $index = 1; $index <= (int) $content['number']; $index++ ) {
				$inner .= '[' . $child . ']' . $index . '[/' . $child . ']';
			}
			$content = $inner;
		}
		$open = '[' . $tag . ']';
		if ( 'single' === ( $data['type'] ?? '' ) || ( '' === $content && 'wrap' !== ( $data['type'] ?? '' ) ) ) {
			return $open;
		}
		return $open . (string) $content . '[/' . $tag . ']';
	}

	/**
	 * Attribute list: name, Russian label and default value.
	 *
	 * @param array<string,mixed> $atts Generator attribute definitions.
	 * @return list<array{name:string,desc:string,default:string}>
	 */
	private static function atts( array $atts ): array {
		$list = array();
		foreach ( $atts as $name => $att ) {
			if ( in_array( $name, self::SERVICE_ATTS, true ) || ! is_array( $att ) ) {
				continue;
			}
			$list[] = array(
				'name'    => (string) $name,
				'desc'    => wp_strip_all_tags( (string) ( $att['name'] ?? $name ) ),
				'default' => is_scalar( $att['default'] ?? '' ) ? (string) ( $att['default'] ?? '' ) : '',
			);
		}
		return $list;
	}

	/**
	 * Russian label of the generator group («Содержимое», «Медиа»…).
	 *
	 * @param string $groups Space-separated generator groups.
	 */
	private static function kind( string $groups ): string {
		$first  = explode( ' ', trim( $groups ) )[0];
		$labels = function_exists( 'su_get_config' ) ? (array) su_get_config( 'groups' ) : array();
		if ( 'extra' === $first ) {
			return 'Extra';
		}
		return isset( $labels[ $first ] ) ? (string) $labels[ $first ] : '';
	}

	/**
	 * Description as one sentence without markup.
	 *
	 * @param string $text Generator description.
	 */
	private static function sentence( string $text ): string {
		$text = trim( wp_strip_all_tags( $text ) );
		if ( '' === $text ) {
			return 'Шорткод Shortcodes Ultimate.';
		}
		return (string) preg_replace( '/[^.!?…]$/u', '$0.', $text );
	}

	/**
	 * Curated examples are written with `su_`; the site may use another prefix.
	 *
	 * @param string $example Example with the default prefix.
	 */
	public static function with_prefix( string $example ): string {
		$prefix = function_exists( 'su_get_shortcode_prefix' ) ? su_get_shortcode_prefix() : 'su_';
		if ( 'su_' === $prefix ) {
			return $example;
		}
		return str_replace( array( '[su_', '[/su_' ), array( '[' . $prefix, '[/' . $prefix ), $example );
	}
}
