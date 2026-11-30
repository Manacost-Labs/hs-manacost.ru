<?php
/**
 * Plugin Name: HS Editor Toolbar
 * Description: Порядок в Classic Editor: кнопки над редактором идут группами, панель TinyMCE разложена по смыслу и без дублей.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * Набор кнопок по-прежнему определяют TinyMCE Advanced и плагины, здесь задаётся
 * только их порядок и группы. Неизвестная кнопка не теряется, а встаёт в конец.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Arranges the controls of the main Classic Editor on post and page screens. */
final class HS_Editor_Toolbar {

	/** Only the article body editor is arranged; other wp_editor instances keep their toolbars. */
	private const EDITOR_ID = 'content';

	/**
	 * Media-row callbacks moved behind the media group, so the DOM order (and Tab order)
	 * matches the visible groups: Медиа (10–20) | Вставка (22–23) | ИИ (25+).
	 */
	private const MOVED_MEDIA_BUTTONS = array(
		array( 'HS_Article_Cards_Admin', 'button', 22 ),
		array( 'Su_Generator', 'button_classic_editor', 23 ),
	);

	/** Priority that opens the first media-row group (before core «Добавить медиафайл» at 10). */
	private const FIRST_GROUP_PRIORITY = 9;

	/**
	 * TinyMCE rows → groups → buttons. Absent buttons are skipped, empty groups vanish.
	 *
	 * Row 1 stays visible when «Панель инструментов» (wp_adv) hides the rest, so it holds
	 * everyday text tools and the project inserts (реклама, баннер, спойлер, колода).
	 */
	private const ROWS = array(
		array(
			array( 'formatselect' ),
			array( 'bold', 'italic', 'underline', 'strikethrough' ),
			array( 'bullist', 'numlist', 'blockquote' ),
			array( 'alignleft', 'aligncenter', 'alignright', 'alignjustify' ),
			array( 'link', 'unlink' ),
			array( 'manacost_rsya', 'mtp_banner', 'mtp_spoiler', 'spqi_picker', 'hs_manacost_inline_deck', 'td_button_key' ),
			array( 'undo', 'redo' ),
			array( 'fullscreen', 'wp_adv', 'dfw' ),
		),
		array(
			array( 'styleselect', 'fontselect', 'fontsizeselect' ),
			array( 'forecolor', 'backcolor', 'tadv_mark', 'removeformat' ),
			array( 'outdent', 'indent' ),
			array( 'image', 'media', 'table' ),
			array( 'hr', 'wp_more', 'wp_page', 'anchor' ),
			array( 'charmap', 'emoticons', 'nonbreaking' ),
			array( 'pastetext', 'searchreplace', 'code' ),
			array( 'wp_help' ),
		),
	);

	/**
	 * Never shown: browsers block toolbar copy/cut/paste (TinyMCE only shows a hint to press
	 * Ctrl+C/V), and wp_code is a second «<>» icon next to «Исходный код» (still in «Формат»).
	 */
	private const DROPPED = array( 'copy', 'cut', 'paste', 'wp_code' );

	/** Register hooks. */
	public static function register(): void {
		add_filter( 'tiny_mce_before_init', array( self::class, 'arrange_tinymce' ), 1000, 2 );
		add_action( 'load-post.php', array( self::class, 'arrange_media_buttons' ) );
		add_action( 'load-post-new.php', array( self::class, 'arrange_media_buttons' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Lay out the main editor toolbars from whatever buttons the stack registered.
	 *
	 * @param mixed  $init      TinyMCE settings.
	 * @param string $editor_id Editor instance.
	 * @return mixed
	 */
	public static function arrange_tinymce( $init, $editor_id = '' ) {
		if ( ! is_array( $init ) || self::EDITOR_ID !== $editor_id ) {
			return $init;
		}

		$rows = array();
		for ( $row = 1; $row <= 4; $row++ ) {
			$value  = $init[ 'toolbar' . $row ] ?? '';
			$rows[] = is_string( $value ) ? $value : '';
		}

		foreach ( self::layout( $rows ) as $index => $toolbar ) {
			$init[ 'toolbar' . ( $index + 1 ) ] = $toolbar;
		}

		return $init;
	}

	/**
	 * Build toolbar1–toolbar4 from the registered buttons.
	 *
	 * @param string[] $rows Comma-separated toolbar rows as registered.
	 * @return string[] Exactly four rows; groups are separated by «|».
	 */
	public static function layout( array $rows ): array {
		$present = array();
		foreach ( $rows as $row ) {
			$buttons = preg_split( '/[\s,]+/', $row, -1, PREG_SPLIT_NO_EMPTY );
			foreach ( is_array( $buttons ) ? $buttons : array() as $button ) {
				if ( '|' !== $button ) {
					$present[ $button ] = true;
				}
			}
		}
		if ( array() === $present ) {
			return array_pad( $rows, 4, '' );
		}

		$dropped = self::DROPPED;
		if ( isset( $present['dfw'] ) ) {
			// One full-screen control: core «без отвлечения» stays, TinyMCE fullscreen goes.
			$dropped[] = 'fullscreen';
		}
		foreach ( $dropped as $button ) {
			unset( $present[ $button ] );
		}

		$result = array();
		foreach ( self::ROWS as $groups ) {
			$placed = array();
			foreach ( $groups as $group ) {
				$buttons = array_values( array_filter( $group, static fn( string $button ): bool => isset( $present[ $button ] ) ) );
				foreach ( $buttons as $button ) {
					unset( $present[ $button ] );
				}
				if ( array() !== $buttons ) {
					$placed[] = $buttons;
				}
			}
			$result[] = $placed;
		}

		// Buttons from plugins this layout does not know yet keep their order at the end.
		if ( array() !== $present ) {
			$result[1][] = array_keys( $present );
		}

		$toolbars = array();
		foreach ( $result as $groups ) {
			$toolbars[] = implode( ',|,', array_map( static fn( array $group ): string => implode( ',', $group ), $groups ) );
		}

		return array_pad( $toolbars, 4, '' );
	}

	/** Reorder the media row so its DOM order follows the visible groups, and wrap the groups. */
	public static function arrange_media_buttons(): void {
		if ( ! self::is_article_screen() ) {
			return;
		}

		global $wp_filter;
		$hook = $wp_filter['media_buttons'] ?? null;
		if ( $hook instanceof WP_Hook ) {
			foreach ( self::MOVED_MEDIA_BUTTONS as list( $class, $method, $priority ) ) {
				foreach ( $hook->callbacks as $current => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						$function = $callback['function'];
						if ( ! is_array( $function ) || ! is_callable( $function ) || $function[1] !== $method || ! is_a( $function[0], $class, true ) ) {
							continue;
						}
						remove_action( 'media_buttons', $function, $current );
						add_action( 'media_buttons', $function, $priority, (int) $callback['accepted_args'] );
					}
				}
			}
		}

		// A group wraps as a unit, so a line never starts with a stray separator.
		foreach ( self::media_groups() as $priority => $label ) {
			add_action(
				'media_buttons',
				static function ( $editor_id = '' ) use ( $priority, $label ): void {
					if ( self::EDITOR_ID !== $editor_id ) {
						return;
					}
					if ( self::FIRST_GROUP_PRIORITY !== $priority ) {
						echo '</span>';
					}
					printf( '<span class="hs-editor-toolbar__group" role="group" aria-label="%s">', esc_attr( $label ) );
				},
				$priority
			);
		}
		add_action( 'media_buttons', array( self::class, 'close_group' ), PHP_INT_MAX );
	}

	/**
	 * Media-row groups by the priority that opens them.
	 *
	 * @return array<int, string>
	 */
	private static function media_groups(): array {
		return array(
			self::FIRST_GROUP_PRIORITY => __( 'Медиа', 'manacost' ),
			21                         => __( 'Вставка в текст', 'manacost' ),
			24                         => __( 'ИИ-помощник', 'manacost' ),
		);
	}

	/**
	 * Close the last media-row group.
	 *
	 * @param string $editor_id Editor instance.
	 */
	public static function close_group( $editor_id = '' ): void {
		if ( self::EDITOR_ID === $editor_id ) {
			echo '</span>';
		}
	}

	/**
	 * Styles for the post and page editor screens only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) || ! self::is_article_screen() ) {
			return;
		}
		$file = __DIR__ . '/hs-editor-toolbar/toolbar.css';
		wp_enqueue_style( 'hs-editor-toolbar', plugins_url( 'hs-editor-toolbar/toolbar.css', __FILE__ ), array(), (string) filemtime( $file ) );
	}

	/** Post or page edit screen, where every media-row group exists. */
	private static function is_article_screen(): bool {
		$screen = get_current_screen();

		return $screen instanceof WP_Screen && 'post' === $screen->base && in_array( $screen->post_type, array( 'post', 'page' ), true );
	}
}

HS_Editor_Toolbar::register();
