<?php
/**
 * Public markup of the About page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * [hs_about] — the whole About page. Texts and links are code-owned; numbers and
 * authors come from HS_About_Stats.
 *
 * @phpstan-import-type AboutAuthor from HS_About_Stats
 */
final class HS_About_Render {

	public const SHORTCODE = 'hs_about';
	public const VERSION   = '1.0.0';
	private const SINCE    = 2014;

	/** Title, description, site-relative path. */
	private const SECTIONS = array(
		array( 'Лента колод', 'Свежие колоды игроков с фильтрами по классу и формату — копируйте код и играйте.', '/hearthstone-top-decks/' ),
		array( 'Мета-отчёт', 'Каждую неделю: какие колоды сильнее всего в рейтинге и чем их контрить.', '/category/meta-game/' ),
		array( 'Гайды', 'Разборы колод, классов и механик для новичков и опытных игроков.', '/category/gajdy-hearthstone/' ),
		array( 'Поля сражений', 'Герои, существа, хрономалии и стратегии каждого сезона.', '/category/polya-srazhenij/' ),
		array( 'Арена', 'Колоды с Арены и гайды по драфту.', '/arena-decks/' ),
		array( 'Вольный формат', 'Колоды и мета Вольного формата.', '/volnyj/' ),
		array( 'Новости', 'Патчи, анонсы дополнений и изменения карт в день выхода.', '/category/novosti/' ),
		array( 'VIP-раздел', 'Большие гайды и аналитика для тех, кто поддерживает проект.', '/viprazdel/' ),
	);

	/** Icon, name, description, URL. Icons come from the theme's icon font. */
	private const SOCIAL = array(
		array( 'telegram', 'Telegram', 'Новости и патчи быстрее всего', 'https://t.me/manacost_ru' ),
		array( 'vk', 'ВКонтакте', 'Сообщество Манакоста', 'https://vk.com/manacost' ),
		array( 'twitch', 'Twitch', 'Трансляции', 'https://www.twitch.tv/hsmanacost' ),
		array( 'boosty', 'Boosty', 'Поддержать проект', 'https://boosty.to/kolodahearthstone' ),
		array( 'patreon', 'Patreon', 'Поддержать из-за рубежа', 'https://www.patreon.com/cw/manacostru' ),
		array( 'github', 'GitHub', 'Manacost Labs', 'https://github.com/Manacost-Labs' ),
	);

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/** Whether the current request shows the About page. */
	public static function is_about_request(): bool {
		$post = is_singular() ? get_post() : null;
		return $post instanceof WP_Post && has_shortcode( $post->post_content, self::SHORTCODE );
	}

	/** Enqueue the scoped stylesheet only on the About page. */
	public static function enqueue(): void {
		if ( self::is_about_request() ) {
			wp_enqueue_style( 'hs-manacost-about', plugin_dir_url( __FILE__ ) . 'about.css', array(), self::VERSION );
		}
	}

	/** Shortcode output. */
	public static function shortcode(): string {
		$stats = HS_About_Stats::get();
		return '<div class="hsab">'
			. self::hero( $stats['posts'], $stats['decks'], $stats['year_posts'] )
			. self::sections()
			. self::authors( $stats['authors'] )
			. self::story()
			. self::social()
			. self::contacts()
			. '</div>';
	}

	/**
	 * Lead text, counters and the two main actions.
	 *
	 * @param int $posts      Published articles.
	 * @param int $decks      Published decks.
	 * @param int $year_posts Articles in the last 12 months.
	 */
	private static function hero( int $posts, int $decks, int $year_posts ): string {
		$years = max( 1, (int) gmdate( 'Y' ) - self::SINCE );
		$tiles = array(
			array( (string) $years, self::plural( $years, 'год', 'года', 'лет' ) . ' пишем о Hearthstone' ),
			array( HS_About_Stats::short( $posts ), 'статей, гайдов и новостей' ),
			array( HS_About_Stats::short( $year_posts ), 'материалов за последний год' ),
		);
		if ( $decks > 0 ) {
			$tiles[] = array( HS_About_Stats::short( $decks ), 'колод в ленте' );
		}
		$vk = HS_About_Stats::vk_subscribers();
		if ( '' !== $vk ) {
			$tiles[] = array( $vk, 'подписчиков ВКонтакте' );
		}

		$html = '<section class="hsab-hero"><p class="hsab-kicker">Манакост · с ' . self::SINCE . ' года</p>'
			. '<p class="hsab-title">Всё о Hearthstone на русском языке</p>'
			. '<p class="hsab-lead">Гайды, колоды и разборы каждого патча — для тех, кто играет в рейтинге, на Арене и на Полях сражений.</p>'
			. '<ul class="hsab-tiles">';
		foreach ( $tiles as $tile ) {
			$html .= '<li><b>' . esc_html( $tile[0] ) . '</b><span>' . esc_html( $tile[1] ) . '</span></li>';
		}
		return $html . '</ul><p class="hsab-btns">'
			. self::link( '/feedback/', 'Написать нам', 'hsab-btn hsab-btn-main' )
			. '<a class="hsab-btn" href="https://t.me/manacost_ru" target="_blank" rel="noopener">Наш Telegram</a>'
			. '</p></section>';
	}

	/** Grid of the main site sections. */
	private static function sections(): string {
		$html = self::heading( 'razdely', 'Что есть на сайте' ) . '<ul class="hsab-cards">';
		foreach ( self::SECTIONS as $item ) {
			$html .= '<li><a class="hsab-card" href="' . esc_url( home_url( $item[2] ) ) . '"><b>' . esc_html( $item[0] ) . '</b><span>' . esc_html( $item[1] ) . '</span></a></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Authors active in the last 12 months.
	 *
	 * @param list<array<string, mixed>> $authors Authors.
	 * @phpstan-param list<AboutAuthor> $authors
	 */
	private static function authors( array $authors ): string {
		$html = self::heading( 'avtory', 'Кто пишет' );
		if ( array() !== $authors ) {
			$html .= '<ul class="hsab-people">';
			foreach ( $authors as $author ) {
				$initial = mb_strtoupper( mb_substr( $author['name'], 0, 1 ) );
				$html   .= '<li><a href="' . esc_url( $author['url'] ) . '"><span class="hsab-avatar" aria-hidden="true">' . esc_html( $initial ) . '</span>'
					. '<span><b>' . esc_html( $author['name'] ) . '</b>'
					. '<small>' . esc_html( HS_About_Stats::short( $author['year'] ) . ' ' . self::plural( $author['year'], 'материал', 'материала', 'материалов' ) . ' за год · всего ' . HS_About_Stats::short( $author['total'] ) ) . '</small></span></a></li>';
			}
			$html .= '</ul>';
		}
		return $html . '<p class="hsab-note">Хотите писать гайды или новости вместе с нами? ' . self::link( '/jobs/', 'Открытые вакансии', '' ) . '.</p>';
	}

	/** Short history taken from the previous version of the page. */
	private static function story(): string {
		return self::heading( 'istoriya', 'Как всё началось' )
			. '<div class="hsab-story"><p>Манакост начинался с сайта Manacost.ru, где мы писали о разных играх Blizzard. Потом мы решили, что у каждой игры должен быть свой дом, и hs-manacost.ru стал сайтом только о Hearthstone.</p>'
			. '<p>С тех пор мы выпускаем гайды и мета-отчёты к каждому патчу и дополнению, собираем ленту колод и рассказываем обо всём, что происходит в игре: от рейтинга и Арены до Полей сражений.</p></div>';
	}

	/** Social channels. */
	private static function social(): string {
		$html = self::heading( 'soczseti', 'Где нас читать' ) . '<ul class="hsab-social">';
		foreach ( self::SOCIAL as $item ) {
			$html .= '<li><a class="hsab-soc hsab-soc-' . esc_attr( $item[0] ) . '" href="' . esc_url( $item[3] ) . '" target="_blank" rel="noopener">'
				. '<i class="td-icon-font td-icon-' . esc_attr( $item[0] ) . '" aria-hidden="true"></i>'
				. '<span><b>' . esc_html( $item[1] ) . '</b><small>' . esc_html( $item[2] ) . '</small></span></a></li>';
		}
		return $html . '</ul>';
	}

	/** Ways to reach the team. */
	private static function contacts(): string {
		$rows = array(
			array( 'Нашли ошибку или есть идея', 'Сообщения приходят прямо команде, можно приложить скриншот.', self::link( '/feedback/?type=bug', 'Сообщить об ошибке', 'hsab-btn hsab-btn-main' ) . self::link( '/feedback/?type=idea', 'Предложить идею', 'hsab-btn' ) ),
			array( 'Реклама и сотрудничество', 'Форматы, охваты и цены — на отдельной странице.', self::link( '/reklama-na-sajte/', 'Реклама на сайте', 'hsab-btn' ) . '<a class="hsab-btn" href="mailto:ad@hs-manacost.ru">ad@hs-manacost.ru</a>' ),
			array( 'Работа в команде', 'Ищем авторов и помощников.', self::link( '/jobs/', 'Вакансии', 'hsab-btn' ) ),
		);
		$html = self::heading( 'kontakty', 'Связаться с нами' ) . '<div class="hsab-contacts">';
		foreach ( $rows as $row ) {
			$html .= '<div class="hsab-contact"><div><b>' . esc_html( $row[0] ) . '</b><span>' . esc_html( $row[1] ) . '</span></div><p class="hsab-btns">' . $row[2] . '</p></div>';
		}
		return $html . '</div>';
	}

	/**
	 * Section heading in the theme's block-title style.
	 *
	 * @param string $id    Anchor.
	 * @param string $title Text.
	 */
	private static function heading( string $id, string $title ): string {
		return '<h2 class="hsab-bt" id="' . esc_attr( $id ) . '"><span>' . esc_html( $title ) . '</span></h2>';
	}

	/**
	 * Internal link.
	 *
	 * @param string $path  Site-relative path.
	 * @param string $label Text.
	 * @param string $css   CSS class.
	 */
	private static function link( string $path, string $label, string $css ): string {
		$attr = '' !== $css ? ' class="' . esc_attr( $css ) . '"' : '';
		return '<a' . $attr . ' href="' . esc_url( home_url( $path ) ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $num  Number.
	 * @param string $one  «1 год».
	 * @param string $few  «2 года».
	 * @param string $many «5 лет».
	 */
	public static function plural( int $num, string $one, string $few, string $many ): string {
		$mod100 = $num % 100;
		$mod10  = $num % 10;
		if ( $mod100 >= 11 && $mod100 <= 14 ) {
			return $many;
		}
		if ( 1 === $mod10 ) {
			return $one;
		}
		return ( $mod10 >= 2 && $mod10 <= 4 ) ? $few : $many;
	}
}
