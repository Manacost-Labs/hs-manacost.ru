<?php
/**
 * Editor entry point: a button in the «Вставить» menu and a dialog with the server-rendered blocks.
 *
 * No AJAX, no save hook and no post meta: the dialog carries every block as an inert template and the
 * script inserts the chosen one into the editor like any pasted HTML.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Classic Editor button, block editor meta box and the picker dialog. */
final class HS_Page_Promos_Admin {

	/**
	 * Media-row priority: 11–23 land in the «Вставить» menu of hs-editor-toolbar; 15 follows the article
	 * picker (12), the shortcode generator (13) and the ad slot picker (14).
	 */
	public const BUTTON_PRIORITY = 15;

	/** Register the supported WordPress extension points. */
	public static function register(): void {
		add_action( 'media_buttons', array( self::class, 'button' ), self::BUTTON_PRIORITY );
		add_action( 'add_meta_boxes', array( self::class, 'block_metabox' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_footer', array( self::class, 'dialog' ) );
	}

	/** The main article or page editor, when the user may edit that document. */
	private static function document(): ?WP_Post {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = $GLOBALS['post'] ?? null;
		if ( ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, array( 'post', 'page' ), true )
			|| ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * Classic Editor control beside «Добавить медиафайл».
	 *
	 * @param string $editor_id Editor instance.
	 */
	public static function button( $editor_id = 'content' ): void {
		if ( 'content' !== $editor_id || ! self::document() ) {
			return;
		}
		echo '<button type="button" class="button hs-page-promos-open"><span class="dashicons dashicons-cover-image" aria-hidden="true"></span> ' . esc_html__( 'Баннер раздела', 'hs-page-promos' ) . '</button>';
	}

	/** The same button in the block editor's meta-box area. */
	public static function block_metabox(): void {
		$post = self::document();
		if ( $post && use_block_editor_for_post( $post ) ) {
			add_meta_box( 'hs-page-promos', __( 'Баннер раздела', 'hs-page-promos' ), array( self::class, 'metabox' ), $post->post_type, 'side' );
		}
	}

	/** Block editor meta box body. */
	public static function metabox(): void {
		self::button();
		echo '<p>' . esc_html__( 'Реклама раздела сайта внутри статьи: ленты колод, Полей сражений, VIP и других.', 'hs-page-promos' ) . '</p>';
	}

	/** Assets only on the supported editor screens. */
	public static function enqueue(): void {
		$post = self::document();
		if ( ! $post ) {
			return;
		}
		$block = use_block_editor_for_post( $post );
		wp_enqueue_style( 'hs-page-promos', HS_Page_Promos_Render::css_url(), array(), HS_Page_Promos_Render::asset_version( 'promo.css' ) );
		wp_enqueue_style( 'hs-page-promos-editor', plugins_url( 'editor.css', __FILE__ ), array( 'hs-page-promos' ), HS_Page_Promos_Render::asset_version( 'editor.css' ) );
		wp_enqueue_script( 'hs-page-promos-editor', plugins_url( 'editor.js', __FILE__ ), $block ? array( 'wp-blocks', 'wp-data', 'wp-block-editor' ) : array(), HS_Page_Promos_Render::asset_version( 'editor.js' ), true );
		wp_localize_script(
			'hs-page-promos-editor',
			'hsPagePromos',
			array(
				'blockEditor' => $block,
				'editorError' => __( 'Редактор ещё не готов. Закройте окно и повторите вставку.', 'hs-page-promos' ),
			)
		);
	}

	/** The initially closed dialog. */
	public static function dialog(): void {
		if ( self::document() ) {
			require __DIR__ . '/dialog.php';
		}
	}
}
