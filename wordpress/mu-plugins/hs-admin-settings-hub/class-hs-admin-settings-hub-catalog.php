<?php
/**
 * Groups and plain-Russian explanations for the settings pages the hub knows.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Curated card texts, keyed by the settings page slug (the `page` query argument).
 */
final class HS_Admin_Settings_Hub_Catalog {
	/**
	 * Card groups in display order. Unknown pages go to «Другие настройки».
	 *
	 * @return array<string, string> Group key => heading.
	 */
	public static function groups(): array {
		return array(
			'speed'  => 'Скорость и кеш',
			'ads'    => 'Реклама',
			'editor' => 'Редактор и тексты',
			'site'   => 'Сайт',
			'other'  => 'Другие настройки',
		);
	}

	/**
	 * Group, one-line explanation and catalog position (null when unknown) for a settings page.
	 *
	 * @param string $slug  Settings page slug.
	 * @param string $title Menu title, used in the generic explanation.
	 * @return array{group: string, description: string, order: int|null}
	 */
	public static function describe( string $slug, string $title ): array {
		$known = self::known();
		if ( isset( $known[ $slug ] ) ) {
			return array(
				'group'       => $known[ $slug ][0],
				'description' => $known[ $slug ][1],
				'order'       => (int) array_search( $slug, array_keys( $known ), true ),
			);
		}

		return array(
			'group'       => 'other',
			'description' => sprintf( 'Настройки плагина «%s».', $title ),
			'order'       => null,
		);
	}

	/**
	 * Pages registered on hs-manacost.ru today.
	 *
	 * @return array<string, array{0: string, 1: string}> Slug => [group, explanation].
	 */
	private static function known(): array {
		return array(
			'wprocket'            => array( 'speed', 'Кеш страниц, сжатие CSS и JS, отложенная загрузка картинок. Здесь же — очистка всего кеша.' ),
			'perfmatters'         => array( 'speed', 'Отключает лишние скрипты и функции WordPress, чтобы страницы открывались быстрее.' ),
			'redis-cache'         => array( 'speed', 'Объектный кеш Redis ускоряет запросы к базе. Здесь видно, подключён ли он.' ),
			'cloudflare'          => array( 'speed', 'Связь сайта с Cloudflare: кеш на серверах сети и его очистка.' ),
			'ad-inserter.php'     => array( 'ads', 'Рекламные блоки и коды, которые вставляются в статьи и шаблоны.' ),
			'adstxt-settings'     => array( 'ads', 'Файл ads.txt: какие рекламные системы могут продавать рекламу на сайте.' ),
			'app-adstxt-settings' => array( 'ads', 'Файл app-ads.txt — то же самое для мобильных приложений.' ),
			'tinymce-advanced'    => array( 'editor', 'Набор кнопок на панели классического редактора статей.' ),
			'cyr-to-lat'          => array( 'editor', 'Латинские адреса записей и имена файлов вместо кириллицы.' ),
			'hs-smart-tooltip'    => array( 'site', 'Подсказки с картами Hearthstone при наведении на название карты и обновление их словаря.' ),
			'manacost-arena-feed' => array( 'site', 'Лента колод Арены с kolodahs.ru: синхронизация картинок, голоса и дата патча для фильтра.' ),
		);
	}
}
