<?php
/**
 * «Реклама» admin screen: formats, prices and visibility for the advertiser page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One settings screen with a server-rendered form; no JavaScript is required.
 *
 * @phpstan-import-type AdData from HS_Ad_Rates_Model
 */
final class HS_Ad_Rates_Admin {

	public const SLUG     = 'hs-ad-rates';
	private const ACTION  = 'hs_ad_rates_save';
	private const NONCE   = 'hs_ad_rates_save';
	private const FIELD   = 'hs_ad_rates';
	private const DRAFT   = 'hs_ad_rates_draft_';
	private const VERSION = '1.0.0';
	private const PAGE    = 'reklama-na-sajte';

	/**
	 * Hook suffix of the owned screen.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'removable_query_args', array( self::class, 'removable_args' ) );
	}

	/**
	 * Drops the one-time status flag from the address bar after display.
	 *
	 * @param array<int, string> $args Removable query args.
	 * @return array<int, string>
	 */
	public static function removable_args( array $args ): array {
		$args[] = 'hs-ad-rates';
		return $args;
	}

	/** Top-level «Реклама» menu requested by the site owner. */
	public static function menu(): void {
		self::$hook = (string) add_menu_page( 'Реклама — форматы и цены', 'Реклама', HS_Ad_Rates_Model::CAP, self::SLUG, array( self::class, 'page' ), 'dashicons-megaphone', 27 );
	}

	/**
	 * Styles only on the owned screen.
	 *
	 * @param string $hook Current admin hook suffix.
	 */
	public static function assets( string $hook ): void {
		if ( '' === self::$hook || self::$hook !== $hook ) {
			return;
		}
		wp_enqueue_style( 'hs-ad-rates-admin', plugin_dir_url( __FILE__ ) . 'admin.css', array(), self::VERSION );
	}

	/** Saves the form; a failed validation keeps the entered values for correction. */
	public static function save(): void {
		if ( ! current_user_can( HS_Ad_Rates_Model::CAP ) ) {
			wp_die( 'Недостаточно прав для изменения цен на рекламу.', 'Нет доступа', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		// Raw input is validated field by field in HS_Ad_Rates_Model::sanitize().
		$raw    = isset( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$result = HS_Ad_Rates_Model::sanitize( $raw );
		if ( array() !== $result['errors'] ) {
			set_transient(
				self::DRAFT . get_current_user_id(),
				array(
					'input'  => $result['input'],
					'errors' => $result['errors'],
				),
				15 * MINUTE_IN_SECONDS
			);
			self::redirect( 'error' );
		}
		if ( HS_Ad_Rates_Model::save( $result['data'] ) ) {
			HS_Ad_Rates_Cache::refresh();
		}
		self::redirect( 'saved' );
	}

	/** Renders the screen. */
	public static function page(): void {
		if ( ! current_user_can( HS_Ad_Rates_Model::CAP ) ) {
			wp_die( 'Недостаточно прав.', 'Нет доступа', array( 'response' => 403 ) );
		}
		$data   = HS_Ad_Rates_Model::get();
		$values = self::form_values( $data );
		$errors = array();
		$draft  = get_transient( self::DRAFT . get_current_user_id() );
		if ( is_array( $draft ) && isset( $draft['input'], $draft['errors'] ) && is_array( $draft['input'] ) && is_array( $draft['errors'] ) ) {
			$values = array_replace_recursive( $values, $draft['input'] );
			$errors = $draft['errors'];
			delete_transient( self::DRAFT . get_current_user_id() );
		}
		echo '<div class="wrap hs-ad-rates">';
		echo '<h1>Реклама — форматы и цены</h1>';
		self::intro( $data );
		self::notices( $errors );
		printf( '<form method="post" action="%s" novalidate>', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION ) );
		wp_nonce_field( self::NONCE );
		foreach ( HS_Ad_Rates_Model::PLATFORMS as $platform => $label ) {
			self::platform_table( $platform, $label, $values, $errors );
		}
		self::settings_table( $values, $errors );
		submit_button( 'Сохранить цены и форматы' );
		echo '</form></div>';
	}

	/**
	 * Header text with the page link and a short status.
	 *
	 * @param array<string, mixed> $data Saved data.
	 * @phpstan-param AdData $data
	 */
	private static function intro( array $data ): void {
		$page    = get_page_by_path( self::PAGE );
		$link    = $page instanceof WP_Post ? get_permalink( $page ) : false;
		$shown   = 0;
		$missing = 0;
		foreach ( $data['formats'] as $format ) {
			if ( $format['enabled'] ) {
				++$shown;
				$missing += null === $format['price'] ? 1 : 0;
			}
		}
		echo '<p class="hs-ad-rates-intro">Цены и тексты для страницы ';
		echo $link ? '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">«Реклама на сайте»</a>' : '«Реклама на сайте»';
		echo '. Страница обновляется в течение нескольких минут после сохранения.</p>';
		echo '<p class="description hs-ad-rates-help">Цена — целое число рублей, например 15000; пустое поле или 0 показывается как «по запросу». Охват — свободный текст, например «106 тыс. посетителей за 30 дней»; пусто — прочерк. Снятая галочка скрывает формат со страницы.</p>';
		printf(
			'<p class="hs-ad-rates-status"><strong>Показывается %1$d из %2$d форматов.</strong> %3$s</p>',
			(int) $shown,
			count( $data['formats'] ),
			esc_html( 0 === $missing ? 'У всех показанных форматов есть цена.' : sprintf( 'Без цены: %d — у них написано «по запросу».', $missing ) )
		);
	}

	/**
	 * Success or validation notice from the redirect.
	 *
	 * @param array<string, string> $errors Field errors.
	 */
	private static function notices( array $errors ): void {
		$state = isset( $_GET['hs-ad-rates'] ) ? sanitize_key( wp_unslash( $_GET['hs-ad-rates'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( array() !== $errors ) {
			printf( '<div class="notice notice-error" role="alert"><p>Не сохранено. Полей с ошибками: %d — они отмечены ниже, остальные введённые значения сохранились в форме.</p></div>', count( $errors ) );
			return;
		}
		if ( 'error' === $state ) {
			echo '<div class="notice notice-error" role="alert"><p>Не сохранено, а введённые значения устарели. Проверьте цены ниже и сохраните ещё раз.</p></div>';
			return;
		}
		if ( 'saved' === $state ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>Сохранено. Новые цены появятся на странице рекламы в течение нескольких минут.</p></div>';
		}
	}

	/**
	 * Formats of one platform.
	 *
	 * @param string                              $platform Platform key.
	 * @param string                              $label    Platform label.
	 * @param array<string, array<string, mixed>> $values   Form values.
	 * @param array<string, string>               $errors   Field errors.
	 */
	private static function platform_table( string $platform, string $label, array $values, array $errors ): void {
		printf( '<h2 class="hs-ad-rates-h2">%s</h2>', esc_html( $label ) );
		echo '<table class="widefat hs-ad-rates-table"><thead><tr><th scope="col" class="hs-ad-rates-col-show">Показывать</th><th scope="col">Формат и описание</th><th scope="col" class="hs-ad-rates-col-price">Цена от, ₽</th><th scope="col">Охват</th></tr></thead><tbody>';
		foreach ( HS_Ad_Rates_Model::catalog() as $key => $entry ) {
			if ( $platform === $entry['platform'] ) {
				HS_Ad_Rates_Admin_Fields::format_row( $key, (array) ( $values['formats'][ $key ] ?? array() ), $errors[ $key ] ?? '' );
			}
		}
		echo '</tbody></table>';
	}

	/**
	 * Package discount and shared values.
	 *
	 * @param array<string, array<string, mixed>> $values Form values.
	 * @param array<string, string>               $errors Field errors.
	 */
	private static function settings_table( array $values, array $errors ): void {
		$settings = (array) ( $values['settings'] ?? array() );
		echo '<h2 class="hs-ad-rates-h2">Пакет и общие данные</h2><table class="form-table" role="presentation"><tbody>';
		HS_Ad_Rates_Admin_Fields::setting( 'package_discount', 'Скидка на пакет, %', (string) ( $settings['package_discount'] ?? '' ), 'Скидка при заказе сайта, Telegram и ВКонтакте вместе. Пусто — «по запросу».', $errors['package_discount'] ?? '', true );
		HS_Ad_Rates_Admin_Fields::setting( 'response_time', 'Срок ответа', (string) ( $settings['response_time'] ?? '' ), 'Например «в течение рабочего дня». Показывается под кнопками связи.' );
		HS_Ad_Rates_Admin_Fields::setting( 'vk_subscribers', 'Подписчиков ВКонтакте', (string) ( $settings['vk_subscribers'] ?? '' ), 'Например «12 400». Пусто — показывается прочерк.' );
		HS_Ad_Rates_Admin_Fields::setting( 'vk_views', 'Просмотров поста ВКонтакте', (string) ( $settings['vk_views'] ?? '' ), 'Например «3–4 тыс.». Пусто — показывается прочерк.' );
		echo '</tbody></table>';
	}

	/**
	 * Saved data as form strings.
	 *
	 * @param array<string, mixed> $data Saved data.
	 * @phpstan-param AdData $data
	 * @return array<string, array<string, mixed>>
	 */
	private static function form_values( array $data ): array {
		$values = array(
			'formats'  => array(),
			'settings' => array(),
		);
		foreach ( $data['formats'] as $key => $format ) {
			$values['formats'][ $key ] = array(
				'enabled'     => $format['enabled'] ? '1' : '',
				'title'       => $format['title'],
				'description' => $format['description'],
				'reach'       => $format['reach'],
				'price'       => null === $format['price'] ? '' : (string) $format['price'],
				'unit'        => $format['unit'],
			);
		}
		foreach ( $data['settings'] as $key => $value ) {
			$values['settings'][ $key ] = null === $value ? '' : (string) $value;
		}
		return $values;
	}

	/**
	 * Back to the screen with a display flag.
	 *
	 * @param string $state saved|error.
	 * @return never
	 */
	private static function redirect( string $state ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::SLUG,
					'hs-ad-rates' => $state,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
