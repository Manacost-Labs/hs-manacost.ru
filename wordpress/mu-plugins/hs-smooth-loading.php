<?php
/**
 * Plugin Name: HS Smooth Loading
 * Description: Пока картинка грузится, на её месте спокойная серая заготовка того же размера, затем картинка плавно проявляется. Картинки подгружаются заранее, подвал не меняет высоту страницы.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * The one place for loading states shared by the whole site. A component with its own shape
 * (comments, a tool list) draws its own skeleton from the same --hs-skeleton tone and the
 * hs-skeleton-pulse and hs-appear motions printed here.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Skeletons and gentle appearance of late pictures. */
final class HS_Smooth_Loading {

	/** Mark on a WP Rocket lazy picture that is large enough for a skeleton. */
	public const ATTRIBUTE = 'data-hs-skeleton';

	/** Smaller pictures (icons, separators) appear without a skeleton. */
	private const MIN_WIDTH  = 64;
	private const MIN_HEIGHT = 48;

	/** Distance below the screen, px, at which WP Rocket starts a picture; its own default is 300. */
	private const LAZY_DISTANCE = 1000;

	/** Icons stored large and shown small: the width attribute does not describe them. */
	private const ICON = '~\sclass=(["\'])[^"\']*(?:-icon|emoji)\b[^"\']*\1|\sstyle=(["\'])(?:[^"\']*;)?\s*width:\s*\d{1,2}px~i';

	/** Register hooks. */
	public static function register(): void {
		add_filter( 'rocket_lazyload_html', array( self::class, 'mark_image' ) );
		add_filter( 'rocket_lazyload_threshold', array( self::class, 'lazy_distance' ) );
		// After the theme: the icon font rule below must come later than the theme's own.
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), PHP_INT_MAX );
	}

	/**
	 * Mark one lazy picture prepared by WP Rocket.
	 *
	 * @param mixed $html The <img> tag with its data-lazy-src.
	 * @return mixed
	 */
	public static function mark_image( $html ) {
		if ( ! is_string( $html ) || ! str_starts_with( $html, '<img ' ) || ! str_contains( $html, 'data-lazy-src=' ) || 1 === preg_match( self::ICON, $html ) ) {
			return $html;
		}
		if ( self::dimension( $html, 'width' ) < self::MIN_WIDTH || self::dimension( $html, 'height' ) < self::MIN_HEIGHT ) {
			return $html;
		}
		return '<img ' . self::ATTRIBUTE . substr( $html, 4 );
	}

	/**
	 * Start pictures early enough to be ready when the reader reaches them.
	 *
	 * @param mixed $distance Distance set by WP Rocket or another filter, px.
	 */
	public static function lazy_distance( $distance ): int {
		return max( self::LAZY_DISTANCE, is_numeric( $distance ) ? (int) $distance : 0 );
	}

	/** Print the skeleton rules in the head, so they work from the first paint, and the fade in the footer. */
	public static function enqueue(): void {
		wp_register_style( 'hs-smooth-loading', false, array(), '1.0.0' );
		wp_enqueue_style( 'hs-smooth-loading' );
		wp_add_inline_style( 'hs-smooth-loading', (string) preg_replace( '~\s+~', ' ', self::asset( 'smooth-loading.css' ) ) );

		wp_register_script( 'hs-smooth-loading', false, array(), '1.0.0', array( 'in_footer' => true ) );
		wp_enqueue_script( 'hs-smooth-loading' );
		wp_add_inline_script( 'hs-smooth-loading', self::asset( 'smooth-loading.js' ) );
	}

	/**
	 * Asset text without its comments, which readers do not need in every page.
	 *
	 * @param string $file File name inside the plugin folder.
	 */
	private static function asset( string $file ): string {
		$text = (string) file_get_contents( __DIR__ . '/hs-smooth-loading/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.
		return trim( (string) preg_replace( '~/\*.*?\*/~s', '', $text ) );
	}

	/**
	 * Numeric width or height attribute of a tag, 0 when absent.
	 *
	 * @param string $html Image tag.
	 * @param string $name Attribute name.
	 */
	private static function dimension( string $html, string $name ): int {
		return 1 === preg_match( '~\s' . $name . '=(["\'])(\d+)\1~i', $html, $match ) ? (int) $match[2] : 0;
	}
}

HS_Smooth_Loading::register();
