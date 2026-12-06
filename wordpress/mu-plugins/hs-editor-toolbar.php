<?php
/**
 * Plugin Name: HS Editor Toolbar
 * Description: Порядок в Classic Editor: над редактором «Добавить медиафайл» и меню «Вставить» и «ИИ-помощник», панель TinyMCE — два ряда без меню «Файл…Таблица», дублей и неиспользуемых кнопок, у выделенного текста своя панель.
 * Version: 1.2.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * Набор кнопок определяют TinyMCE Advanced и плагины, здесь задаются их порядок и группы,
 * а кнопки из DROPPED и строка меню TinyMCE Advanced («menubar») в редакторе статьи
 * не показываются. Неизвестная кнопка не теряется, а встаёт в конец.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Arranges the controls of the main Classic Editor on post and page screens. */
final class HS_Editor_Toolbar {

	/** Only the article body editor is arranged; other wp_editor instances keep their toolbars. */
	private const EDITOR_ID = 'content';

	/**
	 * Media-row callbacks moved into the «Вставить» menu (priorities 11–23), so the in-text
	 * inserts come first and «Галерея из API» (20) and «Загрузка» (20) follow them.
	 */
	private const MOVED_MEDIA_BUTTONS = array(
		array( 'HS_Article_Cards_Admin', 'button', 12 ),
		array( 'Su_Generator', 'button_classic_editor', 13 ),
	);

	/** Section that holds core «Добавить медиафайл» (priority 10). */
	private const MEDIA_GROUP = 9;

	/** Menu with every insert button registered at priorities 11–23. */
	private const INSERT_MENU = 11;

	/** Menu with the AI buttons (25) and anything registered later. */
	private const AI_MENU = 24;

	/**
	 * Colours the articles use most (2025–2026 posts) go first in the colour pickers;
	 * TinyMCE's standard palette follows unchanged.
	 */
	private const SITE_TEXT_COLORS = array(
		'000000' => 'Чёрный',
		'003366' => 'Тёмно-синий',
		'00CCFF' => 'Голубой',
		'FF0000' => 'Красный',
		'00AB00' => 'Зелёный',
		'800080' => 'Фиолетовый',
		'B3982D' => 'Золотой',
		'FF6600' => 'Оранжевый',
	);

	/** Background colours the articles use most. */
	private const SITE_BACKGROUND_COLORS = array(
		'ECDAB3' => 'Бежевый',
		'F8E6BE' => 'Светло-бежевый',
		'FF0000' => 'Красный',
		'993366' => 'Красно-фиолетовый',
		'339966' => 'Морская волна',
		'FF6600' => 'Оранжевый',
		'333399' => 'Индиго',
		'CCFFCC' => 'Бледно-зелёный',
	);

	/** TinyMCE 4.9 default palette; English names are translated by TinyMCE itself. */
	private const STANDARD_COLORS = array(
		'000000' => 'Black',
		'993300' => 'Burnt orange',
		'333300' => 'Dark olive',
		'003300' => 'Dark green',
		'003366' => 'Dark azure',
		'000080' => 'Navy Blue',
		'333399' => 'Indigo',
		'333333' => 'Very dark gray',
		'800000' => 'Maroon',
		'FF6600' => 'Orange',
		'808000' => 'Olive',
		'008000' => 'Green',
		'008080' => 'Teal',
		'0000FF' => 'Blue',
		'666699' => 'Grayish blue',
		'808080' => 'Gray',
		'FF0000' => 'Red',
		'FF9900' => 'Amber',
		'99CC00' => 'Yellow green',
		'339966' => 'Sea green',
		'33CCCC' => 'Turquoise',
		'3366FF' => 'Royal blue',
		'800080' => 'Purple',
		'999999' => 'Medium gray',
		'FF00FF' => 'Magenta',
		'FFCC00' => 'Gold',
		'FFFF00' => 'Yellow',
		'00FF00' => 'Lime',
		'00FFFF' => 'Aqua',
		'00CCFF' => 'Sky blue',
		'993366' => 'Red violet',
		'FFFFFF' => 'White',
		'FF99CC' => 'Pink',
		'FFCC99' => 'Peach',
		'FFFF99' => 'Light yellow',
		'CCFFCC' => 'Pale green',
		'CCFFFF' => 'Pale cyan',
		'99CCFF' => 'Light sky blue',
		'CC99FF' => 'Plum',
	);

	/** Columns of the TinyMCE colour grid. */
	private const COLOR_COLUMNS = 8;

	/**
	 * Media-row section currently open while the row renders: '', 'group' or 'menu'.
	 *
	 * @var string
	 */
	private static $open_section = '';

	/**
	 * TinyMCE rows → groups → buttons. Absent buttons are skipped, empty groups vanish.
	 *
	 * Row 1 stays visible when «Панель инструментов» (wp_adv) hides the rest, so it holds
	 * everyday text tools and the project inserts (реклама, баннер, спойлер, VIP, опрос, колода).
	 */
	private const ROWS = array(
		array(
			array( 'formatselect' ),
			array( 'bold', 'italic', 'underline', 'strikethrough' ),
			array( 'bullist', 'numlist', 'blockquote' ),
			array( 'alignleft', 'aligncenter', 'alignright', 'alignjustify' ),
			array( 'link' ),
			array( 'manacost_rsya', 'mtp_banner', 'mtp_spoiler', 'svl_vip_btn', 'khs_poll', 'spqi_picker', 'hs_manacost_inline_deck' ),
			array( 'undo', 'redo' ),
			array( 'fullscreen', 'wp_adv', 'dfw' ),
		),
		array(
			array( 'fontselect', 'fontsizeselect' ),
			array( 'forecolor', 'backcolor', 'subscript', 'removeformat' ),
			array( 'outdent', 'indent' ),
			array( 'media', 'table' ),
			array( 'hr', 'anchor', 'charmap' ),
			array( 'pastetext', 'searchreplace', 'code' ),
		),
	);

	/**
	 * Never shown in the article editor (usage checked on the 2025–2026 articles, 2026-12-06):
	 * - copy/cut/paste: browsers block them, TinyMCE only shows a hint to press Ctrl+C/V;
	 * - wp_code: a second «<>» next to «Исходный код»;
	 * - unlink: the link toolbar over a link has «Удалить ссылку», and the core toolbar has none;
	 * - image: «Добавить медиафайл» inserts and the image toolbar edits pictures;
	 * - td_button_key («Shortcodes»): tagDiv video playlists and smart-list end, used by no article;
	 * - styleselect («Форматы»): tagDiv quote/column/dropcap/button styles, two quotes in two years;
	 * - tadv_mark, emoticons, wp_page, wp_more: no article uses them (wp_more none since 2025);
	 * - nonbreaking: the same space is in «Специальные символы» (Ω);
	 * - wp_help: Alt+Shift+H still opens the shortcut list.
	 */
	private const DROPPED = array( 'copy', 'cut', 'paste', 'wp_code', 'unlink', 'image', 'td_button_key', 'styleselect', 'tadv_mark', 'emoticons', 'wp_page', 'wp_more', 'nonbreaking', 'wp_help' );

	/**
	 * Core TinyMCE buttons added to the toolbar: subscript was only in the removed menu bar
	 * («Формат»), and the meta-report chart captions use it.
	 */
	private const ADDED = array( 'subscript' );

	/** Register hooks. */
	public static function register(): void {
		add_filter( 'tiny_mce_before_init', array( self::class, 'arrange_tinymce' ), 1000, 2 );
		add_filter( 'mce_external_plugins', array( self::class, 'selection_plugin' ), 10, 2 );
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
		if ( '' !== $init['toolbar1'] ) {
			// «Файл…Таблица» repeats the toolbar, and its «Вставить» competed with the menu above
			// the editor; tables keep their full menu on the «Таблица» button.
			$init['menubar'] = false;
		}

		// A palette set by another plugin wins; otherwise the site colours come first.
		if ( ! isset( $init['textcolor_map'] ) && ! isset( $init['forecolor_map'] ) && ! isset( $init['backcolor_map'] ) ) {
			foreach ( array(
				'forecolor' => self::SITE_TEXT_COLORS,
				'backcolor' => self::SITE_BACKGROUND_COLORS,
			) as $picker => $site ) {
				$map = array();
				foreach ( array( $site, self::STANDARD_COLORS ) as $colors ) {
					foreach ( $colors as $hex => $name ) {
						// PHP turns keys like '993300' into integers; TinyMCE expects strings.
						$map[] = (string) $hex;
						$map[] = $name;
					}
				}
				$init[ $picker . '_map' ]  = (string) wp_json_encode( $map );
				$init[ $picker . '_rows' ] = (int) ceil( ( count( $map ) / 2 + 1 ) / self::COLOR_COLUMNS );
			}
		}

		return $init;
	}

	/**
	 * Floating toolbar over selected text in the article editor (TinyMCE plugin).
	 *
	 * @param mixed  $plugins   External TinyMCE plugins.
	 * @param string $editor_id Editor instance.
	 * @return mixed
	 */
	public static function selection_plugin( $plugins, $editor_id = '' ) {
		if ( ! is_array( $plugins ) || self::EDITOR_ID !== $editor_id || ! self::is_article_screen() ) {
			return $plugins;
		}
		$file                            = __DIR__ . '/hs-editor-toolbar/selection.js';
		$plugins['hs_selection_toolbar'] = add_query_arg( 'ver', (string) filemtime( $file ), plugins_url( 'hs-editor-toolbar/selection.js', __FILE__ ) );

		return $plugins;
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
				$buttons = array_values( array_filter( $group, static fn( string $button ): bool => isset( $present[ $button ] ) || in_array( $button, self::ADDED, true ) ) );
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

	/** Reorder the media row so its DOM order follows the visible sections, and wrap the sections. */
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

		// Each section opens where the previous one closes, so every button lands in exactly one.
		foreach ( array_keys( self::media_sections() ) as $priority ) {
			add_action(
				'media_buttons',
				static function ( $editor_id = '' ) use ( $priority ): void {
					if ( self::EDITOR_ID === $editor_id ) {
						self::close_section();
						self::open_section( $priority );
					}
				},
				$priority
			);
		}
		add_action( 'media_buttons', array( self::class, 'close_group' ), PHP_INT_MAX );
	}

	/**
	 * Media-row sections by the priority that opens them: [type, label, menu id, icon].
	 *
	 * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
	 */
	private static function media_sections(): array {
		return array(
			self::MEDIA_GROUP => array( 'group', __( 'Медиа', 'manacost' ), '', '' ),
			self::INSERT_MENU => array( 'menu', __( 'Вставить', 'manacost' ), 'hs-editor-toolbar-insert', 'dashicons-plus-alt2' ),
			self::AI_MENU     => array( 'menu', __( 'ИИ-помощник', 'manacost' ), 'hs-editor-toolbar-ai', 'dashicons-lightbulb' ),
		);
	}

	/**
	 * Print the opening markup of a media-row section.
	 *
	 * A menu is a disclosure button with a closed panel: the buttons inside keep their own
	 * classes and handlers, toolbar.js only shows and hides the panel.
	 *
	 * @param int $priority Priority that opens the section.
	 */
	private static function open_section( int $priority ): void {
		list( $type, $label, $id, $icon ) = self::media_sections()[ $priority ];
		if ( 'group' === $type ) {
			printf( '<span class="hs-editor-toolbar__group" role="group" aria-label="%s">', esc_attr( $label ) );
		} else {
			printf(
				'<div class="hs-editor-toolbar__menu"><button type="button" class="button hs-editor-toolbar__toggle" id="%1$s-toggle" aria-expanded="false" aria-controls="%1$s"><span class="dashicons %3$s" aria-hidden="true"></span>%2$s<span class="dashicons dashicons-arrow-down-alt2 hs-editor-toolbar__caret" aria-hidden="true"></span></button><div class="hs-editor-toolbar__panel" id="%1$s" role="group" aria-labelledby="%1$s-toggle" hidden>',
				esc_attr( $id ),
				esc_html( $label ),
				esc_attr( $icon )
			);
		}
		self::$open_section = $type;
	}

	/** Print the closing markup of the open media-row section, if any. */
	private static function close_section(): void {
		if ( 'group' === self::$open_section ) {
			echo '</span>';
		} elseif ( 'menu' === self::$open_section ) {
			echo '</div></div>';
		}
		self::$open_section = '';
	}

	/**
	 * Close the last media-row section.
	 *
	 * @param string $editor_id Editor instance.
	 */
	public static function close_group( $editor_id = '' ): void {
		if ( self::EDITOR_ID === $editor_id ) {
			self::close_section();
		}
	}

	/**
	 * Styles and the menu script for the post and page editor screens only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) || ! self::is_article_screen() ) {
			return;
		}
		$dir = __DIR__ . '/hs-editor-toolbar/';
		wp_enqueue_style( 'hs-editor-toolbar', plugins_url( 'hs-editor-toolbar/toolbar.css', __FILE__ ), array(), (string) filemtime( $dir . 'toolbar.css' ) );
		wp_enqueue_script( 'hs-editor-toolbar', plugins_url( 'hs-editor-toolbar/toolbar.js', __FILE__ ), array( 'jquery' ), (string) filemtime( $dir . 'toolbar.js' ), true );
	}

	/** Post or page edit screen, where every media-row section exists. */
	private static function is_article_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen instanceof WP_Screen && 'post' === $screen->base && in_array( $screen->post_type, array( 'post', 'page' ), true );
	}
}

HS_Editor_Toolbar::register();
