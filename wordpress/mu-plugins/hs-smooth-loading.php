<?php
/**
 * Plugin Name: HS Smooth Loading
 * Description: Пока картинка грузится, на её месте спокойная серая заготовка того же размера, затем картинка плавно проявляется. Если список не загрузился, об этом сказано под ним. Подвал не меняет высоту страницы. Страницы сменяют друг друга без пустого кадра.
 * Version: 1.2.0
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

require_once __DIR__ . '/hs-smooth-loading/first-screen.php';

/** Skeletons and gentle appearance of late pictures. */
final class HS_Smooth_Loading {

	/** Mark on a WP Rocket lazy picture that is large enough for a skeleton. */
	public const ATTRIBUTE = 'data-hs-skeleton';

	/** Smaller pictures (icons, separators) appear without a skeleton. */
	private const MIN_WIDTH  = 64;
	private const MIN_HEIGHT = 48;

	/** Icons stored large and shown small: the width attribute does not describe them. */
	private const ICON = '~\sclass=(["\'])[^"\']*(?:-icon|emoji)\b[^"\']*\1|\sstyle=(["\'])(?:[^"\']*;)?\s*width:\s*\d{1,2}px~i';

	/** Register hooks. */
	public static function register(): void {
		add_filter( 'rocket_lazyload_html', array( self::class, 'mark_image' ) );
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

	/** Print the skeleton rules in the head, so they work from the first paint, and the fade in the footer. */
	public static function enqueue(): void {
		wp_register_style( 'hs-smooth-loading', false, array(), '1.2.0' );
		wp_enqueue_style( 'hs-smooth-loading' );
		wp_add_inline_style( 'hs-smooth-loading', (string) preg_replace( '~\s+~', ' ', self::asset( 'smooth-loading.css' ) ) );

		wp_register_script( 'hs-smooth-loading', false, array(), '1.2.0', array( 'in_footer' => true ) );
		wp_enqueue_script( 'hs-smooth-loading' );
		wp_add_inline_script( 'hs-smooth-loading', self::asset( 'smooth-loading.js' ) . "\n" . self::asset( 'failed.js' ) . "\n" . self::asset( 'unfold.js' ) );
	}

	/**
	 * Asset text without its block comments and indents, which readers do not need in every page.
	 *
	 * @param string $file File name inside the plugin folder.
	 */
	public static function asset( string $file ): string {
		$text = (string) file_get_contents( __DIR__ . '/hs-smooth-loading/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.
		return trim( (string) preg_replace( array( '~/\*.*?\*/~s', '~\n\s+~' ), array( '', "\n" ), $text ) );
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
HS_First_Screen::register();
