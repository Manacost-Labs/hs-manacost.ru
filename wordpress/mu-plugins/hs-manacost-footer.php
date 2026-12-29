<?php
/**
 * Plugin Name: HS Manacost Footer
 * Description: Подвал сайта: вместо сплошной строки из меню шапки — разделы по колонкам (колоды, гайды, Поля сражений, новости, о сайте, помощь) и копирайт с текущим годом.
 * Version: 1.2.0
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the Newspaper sub-footer menu through supported filters; the theme, its options and menus stay untouched.
 */
final class HS_Manacost_Footer {

	public const VERSION = '1.2.0';

	/** Column title => list of [label, site-relative path]. */
	private const COLUMNS = array(
		'Колоды'        => array(
			array( 'Лента колод', '/hearthstone-top-decks/' ),
			array( 'Подборки колод', '/category/top-decks-article/' ),
			array( 'Колоды для Арены', '/arena-decks/' ),
			array( 'Вольный формат', '/volnyj/' ),
			array( 'Статьи о фан-колодах', '/category/gajdy-hearthstone/fun-kolodi/' ),
			array( 'VIP-раздел', '/viprazdel/' ),
		),
		'Гайды'         => array(
			array( 'Все гайды', '/category/gajdy-hearthstone/' ),
			array( 'Мета-отчёт недели', '/category/meta-game/' ),
			array( 'VS Радар', '/vs-radar/' ),
			array( 'Гайды по Арене', '/category/gajdy-hearthstone/arena-hearthstone/' ),
			array( 'Новичкам', '/category/gajdy-hearthstone/new-player-hearthstone/' ),
			array( 'Анти-гайды', '/category/gajdy-hearthstone/anti-guides/' ),
			array( 'Классический режим', '/category/gajdy-hearthstone/klassicheskij-rezhim/' ),
			array( 'Наёмники', '/category/naemniki/' ),
		),
		'Поля сражений' => array(
			array( 'Все материалы', '/category/polya-srazhenij/' ),
			array( 'Видеоразборы', '/battleground/video/' ),
			array( 'Другие гайды', '/category/polya-srazhenij/gajdy-polja-srazhenij/' ),
		),
		'Новости'       => array(
			array( 'Новости', '/category/novosti/' ),
			array( 'Лента сайта', '/lenta-sajta-hearthstone/' ),
			array( 'Потасовка недели', '/category/pot/' ),
			array( 'Блог', '/category/blog/' ),
		),
		'Манакост'      => array(
			array( 'О нас', '/o-nas/' ),
			array( 'Авторы', '/avtory/' ),
			array( 'Ассеты', '/assets/' ),
			array( 'API для разработчиков', 'https://api.hs-manacost.ru/docs' ),
			array( 'Вакансии', '/jobs/' ),
			array( 'Реклама на сайте', '/reklama-na-sajte/' ),
			array( 'Конфиденциальность', '/politika-konfidencialnosti/' ),
		),
		'Помощь'        => array(
			array( 'Сообщить об ошибке', '/feedback/?type=bug' ),
			array( 'Предложить идею', '/feedback/?type=idea' ),
		),
	);

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'pre_wp_nav_menu', array( self::class, 'menu' ), 10, 2 );
		add_filter( 'option_td_011', array( self::class, 'copyright' ), 20 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'styles' ), 20 );
	}

	/**
	 * Footer columns in place of the theme's «footer-menu» location.
	 *
	 * Types stay loose: another plugin may short-circuit with any value, and a TypeError here would break every page.
	 *
	 * @param mixed $output Short-circuit output (null when nobody short-circuited).
	 * @param mixed $args   wp_nav_menu() arguments.
	 */
	public static function menu( mixed $output, mixed $args ): mixed {
		if ( null !== $output || ! is_object( $args ) || 'footer-menu' !== ( $args->theme_location ?? '' ) ) {
			return $output;
		}
		$html = self::html();
		if ( empty( $args->echo ) ) {
			return $html;
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from constants with esc_html()/esc_url().
		return '';
	}

	/** Markup of the footer columns. */
	public static function html(): string {
		$html = '<nav class="hs-footer" aria-label="Разделы сайта">';
		foreach ( self::COLUMNS as $title => $links ) {
			$html .= '<div class="hs-footer-col"><h2 class="hs-footer-h">' . esc_html( $title ) . '</h2><ul>';
			foreach ( $links as $link ) {
				$html .= '<li><a href="' . esc_url( str_starts_with( $link[1], '/' ) ? home_url( $link[1] ) : $link[1] ) . '">' . esc_html( $link[0] ) . '</a></li>';
			}
			$html .= '</ul></div>';
		}
		return $html . '</nav>';
	}

	/**
	 * Keep the copyright year current: «2013-2025» becomes «2013–<this year>».
	 *
	 * @param mixed $options Newspaper theme options.
	 * @return mixed
	 */
	public static function copyright( $options ) {
		if ( is_array( $options ) && isset( $options['tds_footer_copyright'] ) && is_string( $options['tds_footer_copyright'] ) ) {
			$options['tds_footer_copyright'] = (string) preg_replace( '/\b(20\d\d)\s*[-–]\s*20\d\d\b/u', '$1–' . gmdate( 'Y' ), $options['tds_footer_copyright'] );
		}
		return $options;
	}

	/** Small inline stylesheet; the footer is on every page, so no extra request. */
	public static function styles(): void {
		$css = (string) file_get_contents( __DIR__ . '/hs-manacost-footer/footer.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin asset.
		wp_register_style( 'hs-manacost-footer', false, array(), self::VERSION );
		wp_enqueue_style( 'hs-manacost-footer' );
		wp_add_inline_style( 'hs-manacost-footer', $css );
	}
}

HS_Manacost_Footer::register();
