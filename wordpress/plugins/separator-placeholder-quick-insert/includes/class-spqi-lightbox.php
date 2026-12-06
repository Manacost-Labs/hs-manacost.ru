<?php
/**
 * Admin-only «В разделители и заглушки» button inside the site lightbox.
 *
 * @package SPQI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the lightbox button for administrators only.
 *
 * Cache safety: the script and its settings are printed only for a logged-in user
 * with the SPQI capability. Such requests are never stored by the page cache
 * (WP Rocket rejects the wordpress_logged_in cookie and does not cache logged-in
 * users) or by the regional proxies (they bypass and do not store requests with
 * that cookie). The printed settings hold no nonce and no user data: the REST
 * nonce is fetched from admin-ajax.php only when the administrator opens the
 * panel, so even a wrongly cached page could not leak a token. Visitors' HTML is
 * unchanged.
 */
class SPQI_Lightbox {

	const HANDLE        = 'spqi-lightbox-tools';
	const VIEWER_HANDLE = 'hs-manacost-lightbox';

	/** Hook the enqueue and optimizer exclusions. */
	public function register() {
		// After the viewer, which enqueues itself at PHP_INT_MAX from an MU-plugin.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), PHP_INT_MAX );
		add_filter( 'rocket_delay_js_exclusions', array( $this, 'exclude_from_delay' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( $this, 'exclude_from_delay' ) );
	}

	/**
	 * Whether the current front-end request gets the button.
	 *
	 * @return bool
	 */
	public static function should_enqueue() {
		return ! is_admin()
			&& is_user_logged_in()
			&& current_user_can( SPQI_Store::CAPABILITY )
			&& wp_script_is( self::VIEWER_HANDLE, 'enqueued' );
	}

	/** Enqueue the button for administrators on pages with the viewer. */
	public function enqueue() {
		if ( ! self::should_enqueue() ) {
			return;
		}
		wp_enqueue_style(
			self::HANDLE,
			SPQI_URL . 'assets/lightbox-tools.css',
			array( self::VIEWER_HANDLE ),
			SPQI_VERSION
		);
		wp_enqueue_script(
			self::HANDLE,
			SPQI_URL . 'assets/lightbox-tools.js',
			array( self::VIEWER_HANDLE ),
			SPQI_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			self::HANDLE,
			'spqiLightboxTools',
			array(
				'rest'      => wp_make_link_relative( rest_url( SPQI_REST::NAMESPACE_V1 . '/' ) ),
				'nonceUrl'  => wp_make_link_relative( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
				'manageUrl' => wp_make_link_relative( admin_url( 'tools.php?page=' . SPQI_Admin::PAGE_SLUG ) ),
				'i18n'      => array(
					'button'       => __( 'В разделители и заглушки', 'spqi' ),
					'heading'      => __( 'Добавить в секцию', 'spqi' ),
					'loading'      => __( 'Загружаю секции…', 'spqi' ),
					'loadError'    => __( 'Не удалось загрузить секции.', 'spqi' ),
					'retry'        => __( 'Повторить', 'spqi' ),
					'notInLibrary' => __( 'Этого изображения нет в медиатеке — добавить его нельзя.', 'spqi' ),
					'willImport'   => __( 'Картинка будет сохранена в медиатеку и добавлена в выбранную секцию.', 'spqi' ),
					'inSection'    => __( 'уже здесь', 'spqi' ),
					/* translators: %s: section name. */
					'adding'       => __( 'Добавляю в «%s»…', 'spqi' ),
					/* translators: %s: section name. */
					'importing'    => __( 'Сохраняю в медиатеку и добавляю в «%s»…', 'spqi' ),
					/* translators: %s: section name. */
					'added'        => __( 'Добавлено в «%s».', 'spqi' ),
					/* translators: %s: section name. */
					'exists'       => __( 'Уже в этой секции: «%s».', 'spqi' ),
					'addError'     => __( 'Не удалось добавить. Попробуйте ещё раз.', 'spqi' ),
					'sessionError' => __( 'Сессия истекла. Обновите страницу и войдите снова.', 'spqi' ),
					'manage'       => __( 'Настроить секции', 'spqi' ),
				),
			)
		);
	}

	/**
	 * Keep the button available on the first click when an optimizer delays scripts.
	 *
	 * @param mixed $exclusions Existing rules.
	 * @return mixed
	 */
	public function exclude_from_delay( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/separator-placeholder-quick-insert/assets/lightbox-tools.js';
		return array_values( array_unique( $exclusions ) );
	}
}
