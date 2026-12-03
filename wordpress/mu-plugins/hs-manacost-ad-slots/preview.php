<?php
/**
 * Advertising slots: the trial page that shows every place with a demo creative.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * /reklama-na-sajte/primer/ renders all places inside the site theme. Visitors
 * see «Ваш бренд» examples; an administrator sees the creatives saved in the
 * admin, even switched-off ones. Nothing here is counted, and real articles get
 * no new advertising from this page.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 */
final class HS_Ad_Slots_Preview {

	/** Demo texts by slot: title, text, button, promo code. */
	private const TEXTS = array(
		'feed_sponsor'    => array( '', 'Лента колод при поддержке «Ваш бренд»', '', '' ),
		'copy_toast'      => array( '', 'Соберите её дешевле с «Ваш бренд» — скидка 10%', '', '' ),
		'streamer_deck'   => array( '', 'Играет стример «Ваш бренд» — смотреть на Twitch', '', '' ),
		'patch_summary'   => array( '', 'Патч за 30 секунд — при поддержке «Ваш бренд»', '', '' ),
		'section_sponsor' => array( '', 'Раздел при поддержке «Ваш бренд»', '', '' ),
		'text_link'       => array( '', 'наборы со скидкой у «Ваш бренд»', '', '' ),
		'guide_sponsor'   => array( '', 'Гайд подготовлен при поддержке «Ваш бренд»', '', '' ),
		'category_head'   => array( '', 'Рубрику ведём при поддержке «Ваш бренд»', '', '' ),
		'category_tab'    => array( '', 'Тир-лист от «Ваш бренд»', '', '' ),
		'class_sponsor'   => array( '', 'Колоды класса при поддержке «Ваш бренд»', '', '' ),
		'arena_sponsor'   => array( '', 'Статистика Арены при поддержке «Ваш бренд»', '', '' ),
		'partner_tip'     => array( 'Как быстрее собрать колоду', 'Совет, который редакция пишет вместе с партнёром: польза для читателя и ссылка на предложение.', 'Узнать больше', '' ),
		'promo_code'      => array( 'Скидка 15% для читателей Манакоста', 'Действует до конца месяца', 'Активировать', 'MANACOST15' ),
		'mobile_sticky'   => array( 'Ваш бренд — предложение для игроков', '', 'Открыть', '' ),
	);

	/** Demo pictures by layout. */
	private const PICTURES = array(
		'slide'     => 'demo/slide.webp',
		'wide'      => 'demo/wide.webp',
		'card'      => 'demo/card.webp',
		'logo'      => 'demo/logo.webp',
		'wallpaper' => 'demo/wallpaper.webp',
		'compact'   => 'demo/wallpaper-768.webp',
	);

	/** Slides of the partner carousel and the opening banner use the 729×90 shape. */
	private const SLIDE_SLOTS = array( 'header', 'header_1', 'header_2', 'article_top' );

	/**
	 * Whether the current request is the trial page.
	 *
	 * @var bool
	 */
	private static bool $active = false;

	/** Whether the trial page is being rendered. */
	public static function active(): bool {
		return self::$active;
	}

	/**
	 * Creative shown on the trial page without counters: the saved one for an
	 * administrator, otherwise a demo; carousel slides 1 and 2 keep the real partners.
	 *
	 * @param string $slot Slot key.
	 * @return Creative|null
	 */
	public static function creative( string $slot ): ?array {
		$def = HS_Ad_Slots_Catalog::get( $slot );
		if ( null === $def ) {
			return null;
		}
		$saved = current_user_can( HS_Ad_Slots_Model::CAP ) ? HS_Ad_Slots_Model::current( $slot ) : null;
		if ( in_array( $slot, array( 'header_1', 'header_2' ), true ) ) {
			// Slides 1 and 2 show what visitors see on the site: the live creative or the built-in partner.
			$saved = $saved ?? HS_Ad_Slots_Model::live( $slot );
			if ( null === $saved ) {
				return null;
			}
		}
		if ( null !== $saved ) {
			$saved['id'] = 0;
			return $saved;
		}
		return self::demo( $slot, $def['kind'] );
	}

	/** Prints the trial page inside the site theme and stops. */
	public static function page(): never {
		global $wp_query;
		self::$active = true;
		if ( $wp_query instanceof WP_Query ) {
			$wp_query->is_404 = false;
		}
		status_header( 200 );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		add_filter( 'pre_get_document_title', static fn(): string => 'Пробная страница рекламных мест — Манакост', 1000 );
		add_filter(
			'wp_robots',
			static fn( $robots ): array => array_merge(
				is_array( $robots ) ? $robots : array(),
				array(
					'noindex'  => true,
					'nofollow' => true,
				)
			),
			1000
		);
		add_filter( 'body_class', static fn( $classes ): array => array_merge( array_diff( is_array( $classes ) ? $classes : array(), array( 'error404' ) ), array( 'hs-ad-trial-page' ) ) );
		get_header();
		echo self::body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		get_footer();
		exit;
	}

	/** Page content: an example article, deck blocks and section blocks. */
	private static function body(): string {
		$admin = current_user_can( HS_Ad_Slots_Model::CAP );
		$intro = $admin
			? 'Вы вошли как администратор: в местах с сохранённой рекламой показан ваш креатив, даже выключенный. Остальные места и посетители видят пример «Ваш бренд». Показы и клики здесь не считаются.'
			: 'Здесь собраны все рекламные места сайта с примером креатива «Ваш бренд». На настоящих страницах блок появляется только после размещения. Слайд в шапке и фон по бокам страницы (на компьютере) тоже показаны прямо здесь.';
		$html  = '<div class="td-main-content-wrap td-container-wrap hs-ad-trial"><div class="td-container"><div class="td-pb-row">'
			. '<div class="td-pb-span8 td-main-content"><div class="td-ss-main-content">'
			. '<div class="td-page-header"><h1 class="entry-title td-page-title"><span>Пробная страница рекламных мест</span></h1></div>'
			. '<div class="hs-ad-trial__intro"><p>' . esc_html( $intro ) . '</p><p>'
			. '<a href="' . esc_url( HS_Ad_Slots_Route::showcase_url() ) . '">Скриншоты всех мест</a> · '
			. '<a href="' . esc_url( home_url( '/reklama-na-sajte/' ) ) . '">Цены и охват</a></p></div>'
			. '<div class="td-page-content tagdiv-type">'
			. self::article()
			. self::decks()
			. self::sections()
			. '</div></div></div>'
			. '<div class="td-pb-span4 td-main-sidebar"><div class="td-ss-main-sidebar">'
			. self::place( 'category_sidebar', HS_Ad_Slots_Render::slot( 'category_sidebar' ) )
			. '</div></div></div></div></div>';
		return $html;
	}

	/** Places inside an article. */
	private static function article(): string {
		$opening = class_exists( 'Manacost_Partner_Placements' ) ? Manacost_Partner_Placements::opening_markup() : HS_Ad_Slots_Render::slot( 'article_top' );
		return '<h2 class="hs-ad-trial__group">Статья, патч или гайд</h2>'
			. self::place( 'article_top', $opening )
			. self::place( 'patch_summary', HS_Ad_Slots_Render::slot( 'patch_summary' ) )
			. '<p>Так выглядит начало статьи. Первый абзац рассказывает, о чём материал, а сразу после него стоит баннер, который видят почти все читатели.</p>'
			. self::place( 'article_lead', HS_Ad_Slots_Render::slot( 'article_lead' ) )
			. '<h3>Раздел статьи</h3>'
			. self::place( 'section_sponsor', HS_Ad_Slots_Render::slot( 'section_sponsor' ) )
			. self::place( 'guide_sponsor', HS_Ad_Slots_Render::slot( 'guide_sponsor' ) )
			. self::place( 'text_link', '<p>Обычный текст статьи, в котором редакция упоминает ' . HS_Ad_Slots_Render::slot( 'text_link' ) . ' — ссылка помечена как реклама.</p>' )
			. self::place( 'partner_tip', HS_Ad_Slots_Render::slot( 'partner_tip' ) )
			. self::place( 'promo_code', HS_Ad_Slots_Render::slot( 'promo_code' ) )
			. self::place( 'article_end', HS_Ad_Slots_Render::slot( 'article_end' ) )
			. self::place( 'read_also', HS_Ad_Slots_Render::slot( 'read_also' ) );
	}

	/** Places of the deck feed and deck collections. */
	private static function decks(): string {
		$card = HS_Ad_Slots_Render::slot( 'feed_card' );
		return '<h2 class="hs-ad-trial__group">Колоды</h2>'
			. self::place( 'feed_sponsor', HS_Ad_Slots_Render::slot( 'feed_sponsor' ) )
			. self::place( 'feed_card', '' === $card ? '' : '<div class="hs-ad-trial__deck">' . $card . '</div>' )
			. self::place( 'collection_card', HS_Ad_Slots_Render::slot( 'collection_card' ) )
			. self::place( 'streamer_deck', HS_Ad_Slots_Render::slot( 'streamer_deck' ) )
			. self::place( 'copy_toast', '<p><button type="button" class="copy-code-btn hs-ad-trial__copy">Скопировать код</button> — нажмите, и внизу экрана появится подсказка партнёра.</p>' );
	}

	/** Places of category pages, the site feed, the Arena, the home page and the menu. */
	private static function sections(): string {
		return '<h2 class="hs-ad-trial__group">Рубрики, лента сайта, Арена и главная</h2>'
			. self::place( 'category_head', HS_Ad_Slots_Render::slot( 'category_head' ) )
			. self::place( 'category_tab', '<nav class="hs-ad-trial__tabs"><span>Все</span><span>Гайды</span><span>Новости</span>' . HS_Ad_Slots_Render::slot( 'category_tab' ) . '</nav>' )
			. self::place( 'category_row', HS_Ad_Slots_Render::slot( 'category_row' ) )
			. self::place( 'lenta_tile', '<div class="hs-ad-trial__tiles">' . HS_Ad_Slots_Render::slot( 'lenta_tile' ) . '</div>' )
			. self::place( 'lenta_row', HS_Ad_Slots_Render::slot( 'lenta_row' ) )
			. self::place( 'class_sponsor', HS_Ad_Slots_Render::slot( 'class_sponsor' ) )
			. self::place( 'arena_sponsor', HS_Ad_Slots_Render::slot( 'arena_sponsor' ) )
			. self::place( 'arena_card', '<div class="hs-ad-trial__deck">' . HS_Ad_Slots_Render::slot( 'arena_card' ) . '</div>' )
			. self::place( 'home_tile', HS_Ad_Slots_Render::slot( 'home_tile' ) )
			. self::place( 'mobile_menu', HS_Ad_Slots_Render::slot( 'mobile_menu' ) )
			. self::place( 'mobile_sticky', '<p>На телефоне эта плашка появляется внизу экрана, на компьютере её нет.</p>' )
			. self::place( 'branding', '<p>Фон и боковые поля этой страницы на компьютере — пример брендирования. Клик по полям ведёт на сайт рекламодателя.</p>' )
			. self::place( 'header', '<p>' . esc_html( sprintf( 'Посмотрите на карусель под шапкой: слайд «Ваш бренд» идёт после Playerok и Sirus, слайды меняются каждые %d с.', HS_Ad_Slots_Model::rotation() ) ) . '</p>' );
	}

	/**
	 * One place with its number and name.
	 *
	 * @param string $slot Slot key.
	 * @param string $html Rendered block.
	 */
	private static function place( string $slot, string $html ): string {
		$def = HS_Ad_Slots_Catalog::get( $slot );
		if ( null === $def ) {
			return '';
		}
		return '<section class="hs-ad-trial__place" id="' . esc_attr( 'mesto-' . $slot ) . '">'
			. '<p class="hs-ad-trial__cap"><b>' . esc_html( (string) $def['n'] ) . '</b> ' . esc_html( $def['title'] ) . '</p>'
			. $html . '</section>';
	}

	/**
	 * Demo creative of a slot.
	 *
	 * @param string $slot Slot key.
	 * @param string $kind Creative layout.
	 * @return Creative
	 */
	private static function demo( string $slot, string $kind ): array {
		$text = self::TEXTS[ $slot ] ?? array( 'Заголовок вашего предложения', 'Короткий текст: что получит читатель и почему стоит перейти.', 'Подробнее', '' );
		$demo = array(
			'id'          => 0,
			'slot'        => $slot,
			'enabled'     => true,
			'advertiser'  => 'Ваш бренд',
			'erid'        => '',
			'link'        => home_url( '/reklama-na-sajte/' ),
			'image_id'    => 0,
			'alt'         => 'Ваш бренд',
			'title'       => $text[0],
			'text'        => $text[1],
			'cta'         => $text[2],
			'code'        => $text[3],
			'starts'      => 0,
			'ends'        => 0,
			'created'     => 0,
			'updated'     => 0,
			'src'         => self::picture( self::picture_kind( $slot, $kind ) ),
			'src_compact' => self::picture( 'compact' ),
		);
		return $demo;
	}

	/**
	 * Which demo picture fits a slot.
	 *
	 * @param string $slot Slot key.
	 * @param string $kind Creative layout.
	 */
	private static function picture_kind( string $slot, string $kind ): string {
		if ( 'branding' === $slot ) {
			return 'wallpaper';
		}
		if ( in_array( $slot, self::SLIDE_SLOTS, true ) ) {
			return 'slide';
		}
		if ( 'banner' === $kind ) {
			return 'wide';
		}
		return 'card' === $kind ? 'card' : 'logo';
	}

	/**
	 * URL of a bundled demo picture.
	 *
	 * @param string $kind Picture key.
	 */
	private static function picture( string $kind ): string {
		return plugins_url( self::PICTURES[ $kind ], __FILE__ );
	}
}
