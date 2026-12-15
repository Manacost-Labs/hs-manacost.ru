<?php
/**
 * Plugin Name: HS Article Images
 * Description: «Картинка в тексте»: по клику на картинку в Classic Editor — панель с положением (слева, по центру, справа, в ряд), возвратом к размеру в пикселях и видом на телефоне. На сайте и в редакторе те же классы дают резиновый размер и предсказуемую раскладку на телефоне.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * The contract is a set of classes on the picture (images.css lists them); articles keep plain
 * <img> markup, so revisions, the «Код» tab and the feeds see nothing new.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Image panel in the article editor and the matching layout on the site. */
final class HS_Article_Images {

	/** Every class of the contract starts with this; articles without it get no extra stylesheet. */
	public const MARKER = 'hs-img-';

	/** Only the article body editor gets the panel. */
	private const EDITOR_ID = 'content';

	/**
	 * Widest share of the screen on a phone (vw) and share of the column on a computer (%), by size class,
	 * as images.css lays them out: ¼ is at most half a phone, ⅓ two thirds, larger ones the whole width.
	 */
	private const SHARES = array(
		'25'  => array( 50, 25 ),
		'33'  => array( 67, 33.333 ),
		'50'  => array( 100, 50 ),
		'75'  => array( 100, 75 ),
		'100' => array( 100, 100 ),
	);

	/** Widest Newspaper article column (full-width template), px. */
	private const COLUMN = 1068;

	/** Register hooks. */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_site' ), 20 );
		add_filter( 'mce_external_plugins', array( self::class, 'editor_plugins' ), 10, 2 );
		add_filter( 'mce_css', array( self::class, 'editor_css' ) );
		add_filter( 'wp_content_img_tag', array( self::class, 'image_sizes' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_admin' ) );
		// The phone rules only match at phone widths: «unused CSS» removal on a desktop render would drop them.
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'keep_stylesheet' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'keep_stylesheet' ) );
	}

	/**
	 * Keep images.css whole in WP Rocket and Perfmatters «remove unused CSS».
	 *
	 * @param mixed $exclusions Stylesheet paths the optimizer leaves alone.
	 * @return mixed
	 */
	public static function keep_stylesheet( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-article-images/images.css';

		return array_values( array_unique( $exclusions ) );
	}

	/** The layout stylesheet on an article or page (also its preview) whose text uses the classes. */
	public static function enqueue_site(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! self::uses_classes( (string) $post->post_content ) ) {
			return;
		}
		wp_enqueue_style( 'hs-article-images', plugins_url( 'hs-article-images/images.css', __FILE__ ), array(), self::version( 'images.css' ) );
	}

	/**
	 * `sizes` for a picture with a share: WordPress derives it from the width attribute, so a quarter cut
	 * from a large file would download that file, and a full-width picture inserted at «medium» would
	 * stay blurry. The browser then picks the srcset file for the width the picture really takes.
	 *
	 * @param mixed $image An <img> tag of the article, after WordPress added srcset and sizes.
	 * @return mixed
	 */
	public static function image_sizes( $image ) {
		if ( ! is_string( $image ) || ! str_contains( $image, self::MARKER ) || 1 !== preg_match( '/\ssizes\s*=/i', $image ) ) {
			return $image;
		}
		if ( 1 !== preg_match( '/\sclass\s*=\s*(["\'])(?:(?!\1).)*\b' . preg_quote( self::MARKER, '/' ) . 'w(25|33|50|75|100)\b/i', $image, $match ) ) {
			return $image;
		}
		list( $phone, $share ) = self::SHARES[ $match[2] ];
		$sizes                 = sprintf( '(max-width: 767px) %dvw, %dpx', $phone, (int) round( self::COLUMN * $share / 100 ) );

		return (string) preg_replace_callback(
			'/\ssizes\s*=\s*(["\'])(.*?)\1/i',
			// Keep WordPress's «auto» for lazy pictures: the browser may still use the laid-out width.
			static fn( array $found ): string => ' sizes=' . $found[1] . ( 1 === preg_match( '/^\s*auto\s*(,|$)/i', $found[2] ) ? 'auto, ' : '' ) . $sizes . $found[1],
			$image,
			1
		);
	}

	/**
	 * Whether stored article text uses the contract (a class attribute naming one of its classes).
	 *
	 * @param string $content Post content.
	 */
	public static function uses_classes( string $content ): bool {
		return str_contains( $content, self::MARKER ) && 1 === preg_match( '/class\s*=\s*["\'][^"\']*\b' . preg_quote( self::MARKER, '/' ) . '(?:w(?:25|33|50|75|100)|m-(?:keep|stack)|row)\b/i', $content );
	}

	/**
	 * The panel's TinyMCE plugin for the article body editor.
	 *
	 * @param mixed  $plugins   External TinyMCE plugins.
	 * @param string $editor_id Editor instance.
	 * @return mixed
	 */
	public static function editor_plugins( $plugins, $editor_id = '' ) {
		if ( ! is_array( $plugins ) || self::EDITOR_ID !== $editor_id || ! self::is_article_screen() ) {
			return $plugins;
		}
		$plugins['hs_image_toolbar'] = self::asset_url( 'image-toolbar.js' );

		return $plugins;
	}

	/**
	 * The same layout inside the editor, so the author sees what readers will see.
	 *
	 * @param mixed $styles Comma-separated editor stylesheets.
	 * @return mixed
	 */
	public static function editor_css( $styles ) {
		if ( ! is_string( $styles ) || ! self::is_article_screen() ) {
			return $styles;
		}

		return $styles . ( '' === $styles ? '' : ',' ) . self::asset_url( 'images.css' );
	}

	/**
	 * Panel styles on the post and page editor screens.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue_admin( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) || ! self::is_article_screen() ) {
			return;
		}
		wp_enqueue_script( 'hs-article-images-insert', plugins_url( 'hs-article-images/insert-size.js', __FILE__ ), array( 'media-editor' ), self::version( 'insert-size.js' ), true );
		wp_enqueue_style( 'hs-article-images-toolbar', plugins_url( 'hs-article-images/toolbar.css', __FILE__ ), array(), self::version( 'toolbar.css' ) );
	}

	/**
	 * Versioned URL of a file in hs-article-images/, for TinyMCE, which takes no separate version.
	 *
	 * @param string $file File name.
	 */
	private static function asset_url( string $file ): string {
		return add_query_arg( 'ver', self::version( $file ), plugins_url( 'hs-article-images/' . $file, __FILE__ ) );
	}

	/**
	 * Version that changes with the file, so browsers and the CDN pick up every edit.
	 *
	 * @param string $file File name in hs-article-images/.
	 */
	private static function version( string $file ): string {
		$path = __DIR__ . '/hs-article-images/' . $file;

		return (string) ( is_readable( $path ) ? filemtime( $path ) : '1.0.0' );
	}

	/** Post or page edit screen. */
	private static function is_article_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen instanceof WP_Screen && 'post' === $screen->base && in_array( $screen->post_type, array( 'post', 'page' ), true );
	}
}

HS_Article_Images::register();
