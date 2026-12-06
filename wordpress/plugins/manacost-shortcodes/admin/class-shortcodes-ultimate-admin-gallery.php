<?php
/**
 * «Шорткоды → Все шорткоды»: gallery of every shortcode on the site with live previews.
 *
 * @package Manacost_Shortcodes
 */

defined( 'ABSPATH' ) || exit;

/**
 * The home page of the top-level «Шорткоды» menu (admin.php?page=shortcodes-ultimate).
 *
 * Open to everyone who writes articles (edit_posts); the plugin settings stay manage_options.
 * The page itself runs no shortcode: it lists the registry and each preview is a separate,
 * lazily loaded request to MCS_Gallery_Preview.
 */
final class Shortcodes_Ultimate_Admin_Gallery extends Shortcodes_Ultimate_Admin {

	/** Register the gallery as the first item of the top-level menu (same slug). */
	public function add_menu_pages(): void {
		$slug = rtrim( $this->plugin_prefix, '-_' );
		$this->add_submenu_page(
			$slug,
			'Все шорткоды сайта',
			'Все шорткоды',
			self::capability(),
			$slug,
			array( $this, 'render' )
		);
	}

	/** Capability to see the gallery and its previews. */
	public static function capability(): string {
		return MCS_Gallery_Preview::CAPABILITY;
	}

	/** Gallery markup (the menu page callback). */
	public function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html( 'Недостаточно прав для просмотра шорткодов.' ), 403 );
		}
		$this->the_template(
			'admin/partials/pages/gallery',
			array(
				'entries'      => MCS_Gallery_Catalog::entries(),
				'groups'       => MCS_Gallery_Catalog::groups(),
				'nonce'        => wp_create_nonce( MCS_Gallery_Preview::NONCE_ACTION ),
				'settings_url' => current_user_can( $this->get_capability() ) ? admin_url( 'admin.php?page=' . $this->plugin_prefix . 'settings' ) : '',
			)
		);
	}

	/** Gallery styles and script, only on this screen. */
	public function enqueue_scripts(): void {
		if ( ! $this->is_component_page() ) {
			return;
		}
		$base = plugins_url( 'gallery/assets/', $this->plugin_file );
		$path = plugin_dir_path( $this->plugin_file ) . 'gallery/assets/';
		wp_enqueue_style( 'mcs-gallery', $base . 'gallery.css', array(), (string) filemtime( $path . 'gallery.css' ) );
		wp_enqueue_script( 'mcs-gallery', $base . 'gallery.js', array(), (string) filemtime( $path . 'gallery.js' ), true );
		wp_localize_script(
			'mcs-gallery',
			'mcsGallery',
			array(
				'concurrency' => 3,
				'text'        => array(
					'waiting'  => 'Предпросмотр загрузится, когда карточка появится на экране.',
					'loading'  => 'Загрузка предпросмотра…',
					'empty'    => 'Шорткод ничего не вывел для вас: он показывает текст только другим пользователям или в другом месте.',
					'timeout'  => 'Предпросмотр не ответил. Возможно, шорткод завершился с ошибкой.',
					'retry'    => 'Повторить',
					'copy'     => 'Копировать',
					'copied'   => 'Скопировано',
					'copyFail' => 'Не удалось скопировать. Выделите пример и нажмите Ctrl+C.',
					'copiedOf' => 'Пример %s скопирован.',
					'count'    => 'Показано: %1$s из %2$s',
					'blocked'  => 'В предпросмотре переходы по ссылкам и отправка данных отключены.',
				),
			)
		);
	}
}
