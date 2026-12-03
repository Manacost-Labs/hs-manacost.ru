<?php
/**
 * Advertising slots: the code-owned catalog of every place shown to advertisers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Static slot definitions. A slot is "wired" when the site already renders it;
 * the rest are shown in the showcase and in the admin as upcoming places.
 *
 * @phpstan-type SlotDef array{n: int, title: string, where: string, group: string, kind: string, devices: list<string>, wired: bool, placement: string, size: string}
 */
final class HS_Ad_Slots_Catalog {

	/** Creative layouts and the fields each one needs. */
	public const KINDS = array(
		'banner' => 'Картинка со ссылкой',
		'card'   => 'Карточка: картинка, заголовок, текст, кнопка',
		'line'   => 'Строка «при поддержке»: логотип и текст',
		'promo'  => 'Промокод: заголовок, код и кнопка',
		'sticky' => 'Плашка внизу экрана: логотип, заголовок, кнопка',
		'tip'    => 'Врезка: логотип, заголовок, текст и ссылка',
	);

	/**
	 * Places that already carry a partner (or the site wallpaper) in code. While
	 * such a place has no creative the built-in partner stays; its picture is optional.
	 */
	public const BUILTIN = array( 'header_1', 'header_2', 'article_top', 'branding' );

	/** Extra carousel slides that share the showcase card of slide 3. */
	private const SHOWCASE_HIDDEN = array( 'header_1', 'header_2' );

	/** Showcase groups in display order. */
	public const GROUPS = array(
		'everywhere' => 'На всех страницах',
		'decks'      => 'Лента колод и подборки',
		'articles'   => 'Статьи, патчи и гайды',
		'sections'   => 'Рубрики, лента сайта, классы и Арена',
	);

	/**
	 * Every slot keyed by a stable machine name.
	 *
	 * @return array<string, SlotDef>
	 */
	public static function all(): array {
		return array(
			'header_1'         => self::slot( 1, 'Баннер в шапке — слайд 1', 'Первый слайд карусели под шапкой: на компьютере справа от логотипа, на телефоне под меню. Сейчас здесь Playerok.', 'everywhere', 'banner', true, 'auto', '1458×180 (729×90 ×2)' ),
			'header_2'         => self::slot( 1, 'Баннер в шапке — слайд 2', 'Второй слайд той же карусели. Задержку смены слайдов можно поменять в разделе «Шапка сайта». Сейчас здесь Sirus.', 'everywhere', 'banner', true, 'auto', '1458×180 (729×90 ×2)' ),
			'header'           => self::slot( 1, 'Баннер в шапке — слайд 3', 'Карусель партнёров под шапкой сайта: на компьютере справа от логотипа, на телефоне под меню.', 'everywhere', 'banner', true, 'auto', '1458×180 (729×90 ×2)' ),
			'home_tile'        => self::slot( 2, 'Нативная плитка на главной', 'Плитка в стиле статей среди свежих материалов главной страницы.', 'everywhere', 'card', true, 'auto', '1200×630' ),
			'mobile_sticky'    => self::slot( 3, 'Плашка внизу экрана', 'Небольшая плашка у нижнего края экрана телефона. Читатель закрывает её крестиком, после этого сутки не видит.', 'everywhere', 'sticky', true, 'auto', 'логотип 96×96', array( 'mobile' ) ),
			'mobile_menu'      => self::slot( 4, 'Карточка в мобильном меню', 'Карточка партнёра под пунктами меню на телефоне.', 'everywhere', 'card', true, 'auto', '1200×630', array( 'mobile' ) ),
			'feed_sponsor'     => self::slot( 5, 'Лента колод «при поддержке»', 'Строка спонсора над фильтрами «Ленты колод».', 'decks', 'line', true, 'auto', 'логотип 96×96' ),
			'feed_card'        => self::slot( 6, 'Рекламная карточка в ленте колод', 'Карточка размером с колоду среди колод в «Ленте колод» и на страницах классов.', 'decks', 'card', true, 'auto', '900×1030 или 720×380' ),
			'copy_toast'       => self::slot( 7, 'Подсказка после «Скопировать код»', 'Короткое сообщение партнёра, когда читатель копирует код колоды.', 'decks', 'line', true, 'auto', 'логотип 96×96' ),
			'collection_card'  => self::slot( 8, 'Рекламная карточка в подборке колод', 'Карточка между классами в подборках вроде «45 колод после патча».', 'decks', 'card', true, 'shortcode', '720×380' ),
			'streamer_deck'    => self::slot( 9, 'Колода стримера', 'Строка «Играет стример — смотреть на Twitch» рядом с колодой.', 'decks', 'line', true, 'shortcode', 'аватар 96×96' ),
			'read_also'        => self::slot( 10, 'Реклама в блоке «Читайте также»', 'Карточка материала партнёра под ссылками на соседние статьи.', 'articles', 'card', true, 'auto', '1200×630' ),
			'article_top'      => self::slot( 28, 'Баннер в начале статьи', 'Баннер над текстом каждой статьи. Сейчас здесь Sirus.', 'articles', 'banner', true, 'auto', '1458×180 (729×90 ×2)' ),
			'article_lead'     => self::slot( 11, 'Баннер после вступления статьи', 'Баннер после первого абзаца в статьях. Его видят почти все читатели.', 'articles', 'banner', true, 'auto', '1400×360 (700×180 ×2)' ),
			'patch_summary'    => self::slot( 12, '«Патч за 30 секунд» от спонсора', 'Строка спонсора вверху статей о патчах и обновлениях.', 'articles', 'line', true, 'auto', 'логотип 96×96' ),
			'section_sponsor'  => self::slot( 13, 'Спонсор раздела патча', 'Строка «при поддержке» под заголовком раздела.', 'articles', 'line', true, 'shortcode', 'логотип 96×96' ),
			'text_link'        => self::slot( 14, 'Текстовая ссылка партнёра', 'Ссылка с пометкой «реклама» внутри текста статьи.', 'articles', 'line', true, 'shortcode' ),
			'guide_sponsor'    => self::slot( 15, 'Спонсор гайда у оглавления', 'Строка «Гайд подготовлен при поддержке» под блоком «Коротко».', 'articles', 'line', true, 'shortcode', 'логотип 96×96' ),
			'partner_tip'      => self::slot( 16, 'Совет партнёра внутри гайда', 'Врезка «Совет партнёра», которую пишет редакция.', 'articles', 'tip', true, 'shortcode', 'логотип 96×96' ),
			'promo_code'       => self::slot( 17, 'Промокод для читателей', 'Рамка с промокодом и кнопкой.', 'articles', 'promo', true, 'shortcode', 'логотип 96×96' ),
			'article_end'      => self::slot( 18, 'Карточка в конце статьи', 'Карточка после текста статьи, перед комментариями. Её видят те, кто дочитал.', 'articles', 'card', true, 'auto', '1200×630' ),
			'category_head'    => self::slot( 19, 'Спонсор рубрики в шапке', 'Подпись «Рубрику ведём при поддержке» в шапке рубрики.', 'sections', 'line', true, 'auto', 'логотип 96×96' ),
			'category_tab'     => self::slot( 20, 'Вкладка партнёра в рубрике', 'Вкладка вроде «Тир-лист от партнёра» рядом с вкладками рубрики.', 'sections', 'line', true ),
			'category_row'     => self::slot( 21, 'Рекламная запись в списке рубрики', 'Запись в стиле статьи на третьем месте списка рубрики.', 'sections', 'card', true, 'auto', '1200×630' ),
			'lenta_tile'       => self::slot( 22, 'Плитка в «Последних статьях»', 'Плитка партнёра в блоке последних статей «Ленты сайта».', 'sections', 'card', true, 'auto', '1200×630' ),
			'lenta_row'        => self::slot( 23, 'Запись в ленте сайта', 'Запись партнёра среди материалов «Ленты сайта».', 'sections', 'card', true, 'auto', '1200×630' ),
			'class_sponsor'    => self::slot( 24, 'Спонсор класса', 'Строка «при поддержке» на странице «Топ колоды» одного класса.', 'sections', 'line', true, 'auto', 'логотип 96×96' ),
			'arena_sponsor'    => self::slot( 25, 'Статистика Арены «при поддержке»', 'Строка спонсора под статистикой раздела «Колоды Арены».', 'sections', 'line', true, 'auto', 'логотип 96×96' ),
			'arena_card'       => self::slot( 26, 'Рекламная карточка среди колод Арены', 'Карточка размером с колоду в разделе «Колоды Арены».', 'sections', 'card', true, 'auto', '720×380' ),
			'branding'         => self::slot( 27, 'Брендирование: фон сайта', 'Фон страницы и боковые поля на компьютерах. Клик по полям ведёт на сайт рекламодателя. Сейчас здесь Sirus.', 'everywhere', 'banner', true, 'auto', '2400×1500', array( 'desktop' ) ),
			'category_sidebar' => self::slot( 30, 'Карточка в боковой колонке рубрики', 'Карточка над «Последними статьями» в правой колонке рубрик на компьютере.', 'sections', 'card', true, 'auto', '600×340', array( 'desktop' ) ),
		);
	}

	/**
	 * One slot definition or null.
	 *
	 * @param string $key Slot key.
	 * @return SlotDef|null
	 */
	public static function get( string $key ): ?array {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Slots the site renders today.
	 *
	 * @return array<string, SlotDef>
	 */
	public static function wired(): array {
		return array_filter( self::all(), static fn( array $slot ): bool => $slot['wired'] );
	}

	/**
	 * Whether the place carries a built-in partner.
	 *
	 * @param string $key Slot key.
	 */
	public static function builtin( string $key ): bool {
		return in_array( $key, self::BUILTIN, true );
	}

	/**
	 * Slots shown to advertisers.
	 *
	 * @return array<string, SlotDef>
	 */
	public static function showcase(): array {
		return array_diff_key( self::all(), array_flip( self::SHOWCASE_HIDDEN ) );
	}

	/**
	 * Mockup screenshots bundled with the plugin for one slot.
	 *
	 * @param array{n: int, devices: list<string>} $slot Slot definition.
	 * @return array<string, string> Device => relative file name.
	 */
	public static function mockups( array $slot ): array {
		$files = array();
		foreach ( $slot['devices'] as $device ) {
			$files[ $device ] = sprintf( 'mockups/%02d-%s.webp', $slot['n'], $device );
		}
		return $files;
	}

	/**
	 * Builds one slot definition.
	 *
	 * @param int                $n         Number shown on the mockups.
	 * @param string             $title     Name.
	 * @param string             $where     Where it appears.
	 * @param string             $group     Showcase group.
	 * @param string             $kind      Creative layout.
	 * @param bool               $wired     Whether the site renders it today.
	 * @param string             $placement auto or shortcode.
	 * @param string             $size      Recommended image size.
	 * @param array<int, string> $devices   Devices with a mockup.
	 * @phpstan-param list<string> $devices
	 * @return SlotDef
	 */
	private static function slot( int $n, string $title, string $where, string $group, string $kind, bool $wired, string $placement = 'auto', string $size = '', array $devices = array( 'mobile', 'desktop' ) ): array {
		return array(
			'n'         => $n,
			'title'     => $title,
			'where'     => $where,
			'group'     => $group,
			'kind'      => $kind,
			'devices'   => $devices,
			'wired'     => $wired,
			'placement' => $placement,
			'size'      => $size,
		);
	}
}
