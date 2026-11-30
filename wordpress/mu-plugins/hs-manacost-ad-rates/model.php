<?php
/**
 * Advertising format catalog and the stored prices.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the fixed format catalog, its editable defaults and the option shape.
 *
 * @phpstan-type AdFormat array{platform: string, mock: string, enabled: bool, title: string, description: string, reach: string, price: int|null, unit: string}
 * @phpstan-type AdSettings array{package_discount: int|null, response_time: string, vk_subscribers: string, vk_views: string}
 * @phpstan-type AdData array{formats: array<string, AdFormat>, settings: AdSettings}
 */
final class HS_Ad_Rates_Model {

	public const OPTION       = 'hs_ad_rates';
	public const CAP          = 'manage_options';
	public const MAX_PRICE    = 10000000;
	public const MAX_DISCOUNT = 90;

	/** Platforms in page order. */
	public const PLATFORMS = array(
		'site'     => 'Сайт',
		'telegram' => 'Telegram',
		'vk'       => 'ВКонтакте',
	);

	/** Price units shown under the price. */
	public const UNITS = array(
		'week'    => 'за неделю',
		'day'     => 'за день',
		'month'   => 'за месяц',
		'post'    => 'за пост',
		'article' => 'за статью',
		'once'    => 'разово',
	);

	/** Maximum lengths of editable texts. */
	public const TEXT_LIMITS = array(
		'title'       => 80,
		'description' => 240,
		'reach'       => 120,
	);

	/** Settings texts and their maximum lengths. */
	public const SETTING_TEXTS = array(
		'response_time'  => 80,
		'vk_subscribers' => 40,
		'vk_views'       => 40,
	);

	/** Fallback shown to advertisers when no price is set. */
	public const ON_REQUEST = 'по запросу';

	/**
	 * Fixed catalog: keys, platforms and schematic thumbnails never change; texts are defaults.
	 *
	 * @return array<string, array{platform: string, mock: string, enabled: bool, title: string, description: string, reach: string, unit: string}>
	 */
	public static function catalog(): array {
		return array(
			'brand'     => self::entry( 'site', 'brand', 'Брендирование', 'Фон, боковые поля и баннер в шапке на всех страницах. Только на компьютерах.', '106 тыс. посетителей за 30 дней', 'week' ),
			'inline'    => self::entry( 'site', 'inline', 'Баннер в статьях', 'Между абзацами в гайдах, колодах и новостях о патчах. Телефоны и компьютеры.', '250 тыс. просмотров статей за 30 дней', 'week' ),
			'popup'     => self::entry( 'site', 'popup', 'Всплывающее окно', 'Поверх страницы, частоту показа согласуем.', '232 тыс. посетителей за 30 дней', 'week' ),
			'native'    => self::entry( 'site', 'native', 'Нативная статья', 'Обзор или гайд о вашем продукте с пометкой «Реклама». Остаётся на сайте.', '8–15 тыс. читателей у популярных статей за месяц', 'article' ),
			'decks'     => self::entry( 'site', 'decks', 'Блок в «Ленте колод»', 'Карточка в разделе, где игроки выбирают колоды на текущую мету.', '59 тыс. посетителей за 30 дней', 'week', false ),
			'tg_1_24'   => self::entry( 'telegram', 'tg', 'Пост 1/24', 'Час первым в ленте, через сутки удаляется.', '4–5,6 тыс. просмотров', 'post' ),
			'tg_2_48'   => self::entry( 'telegram', 'tg', 'Пост 2/48', 'Два часа первым в ленте, двое суток в канале.', '4–5,6 тыс. просмотров', 'post' ),
			'tg_native' => self::entry( 'telegram', 'tgn', 'Нативная интеграция', 'Упоминание вашего продукта в обычном посте канала.', '4–5,6 тыс. просмотров', 'post' ),
			'vk_post'   => self::entry( 'vk', 'vk', 'Пост в сообществе', 'Текст, картинка или видео и ваша ссылка в сообществе ВКонтакте.', '', 'post' ),
		);
	}

	/**
	 * Default settings.
	 *
	 * @return AdSettings
	 */
	public static function default_settings(): array {
		return array(
			'package_discount' => null,
			'response_time'    => 'в течение рабочего дня',
			'vk_subscribers'   => '',
			'vk_views'         => '',
		);
	}

	/**
	 * Stored data merged over the catalog defaults.
	 *
	 * @return AdData
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return self::merge( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Persists normalized data without autoloading it on every request.
	 *
	 * @param array<string, mixed> $data Normalized data from sanitize().
	 * @phpstan-param AdData $data
	 * @return bool Whether the stored value changed.
	 */
	public static function save( array $data ): bool {
		return update_option( self::OPTION, self::storable( $data ), false );
	}

	/**
	 * Builds the full data set from a stored or submitted subset; unknown keys are dropped.
	 *
	 * @param array<mixed> $stored Stored option.
	 * @return AdData
	 */
	public static function merge( array $stored ): array {
		$formats      = array();
		$stored_rows  = isset( $stored['formats'] ) && is_array( $stored['formats'] ) ? $stored['formats'] : array();
		$stored_extra = isset( $stored['settings'] ) && is_array( $stored['settings'] ) ? $stored['settings'] : array();
		foreach ( self::catalog() as $key => $default ) {
			$row             = isset( $stored_rows[ $key ] ) && is_array( $stored_rows[ $key ] ) ? $stored_rows[ $key ] : array();
			$formats[ $key ] = self::merge_row( $default, $row );
		}
		$settings = self::default_settings();
		if ( isset( $stored_extra['package_discount'] ) && is_int( $stored_extra['package_discount'] ) && $stored_extra['package_discount'] >= 1 && $stored_extra['package_discount'] <= self::MAX_DISCOUNT ) {
			$settings['package_discount'] = $stored_extra['package_discount'];
		}
		foreach ( array_keys( self::SETTING_TEXTS ) as $key ) {
			if ( isset( $stored_extra[ $key ] ) && is_string( $stored_extra[ $key ] ) ) {
				$settings[ $key ] = $stored_extra[ $key ];
			}
		}
		return array(
			'formats'  => $formats,
			'settings' => $settings,
		);
	}

	/**
	 * Validates submitted form data. Invalid numbers are reported, never guessed.
	 *
	 * @param mixed $input Raw form data (already unslashed).
	 * @return array{data: AdData, errors: array<string, string>, input: array<string, mixed>}
	 */
	public static function sanitize( $input ): array {
		$input  = is_array( $input ) ? $input : array();
		$rows   = isset( $input['formats'] ) && is_array( $input['formats'] ) ? $input['formats'] : array();
		$extra  = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : array();
		$errors = array();
		$clean  = array(
			'formats'  => array(),
			'settings' => array(),
		);
		$echoed = array(
			'formats'  => array(),
			'settings' => array(),
		);
		foreach ( self::catalog() as $key => $defaults ) {
			$row                       = isset( $rows[ $key ] ) && is_array( $rows[ $key ] ) ? $rows[ $key ] : array();
			$echoed['formats'][ $key ] = self::echo_row( $row );
			$price                     = self::parse_int( self::text( $row['price'] ?? '', 64 ), self::MAX_PRICE );
			$clean['formats'][ $key ]  = self::clean_row( $defaults, $echoed['formats'][ $key ], $price );
			if ( false === $price ) {
				$errors[ $key ] = 'Цена — целое число рублей до 10 000 000, только цифры (пробелы можно). Пустое поле — «по запросу».';
			}
		}
		$discount_raw                           = self::text( $extra['package_discount'] ?? '', 4 );
		$discount                               = self::parse_int( $discount_raw, self::MAX_DISCOUNT, 1 );
		$echoed['settings']['package_discount'] = $discount_raw;
		$clean['settings']['package_discount']  = is_int( $discount ) && $discount > 0 ? $discount : null;
		if ( false === $discount ) {
			$errors['package_discount'] = 'Скидка — целое число процентов от 1 до 90. Пустое поле — «по запросу».';
		}
		foreach ( self::SETTING_TEXTS as $key => $limit ) {
			$echoed['settings'][ $key ] = self::text( $extra[ $key ] ?? '', $limit );
			$clean['settings'][ $key ]  = $echoed['settings'][ $key ];
		}
		return array(
			'data'   => self::merge( $clean ),
			'errors' => $errors,
			'input'  => $echoed,
		);
	}

	/**
	 * One submitted format reduced to the stored shape; merge() re-checks every type.
	 *
	 * @param array{title: string, unit: string}                                                                     $defaults Catalog entry.
	 * @param array{enabled: string, title: string, description: string, reach: string, price: string, unit: string} $echoed   Bounded submitted strings.
	 * @param int|null|false                                                                                         $price    Parsed price.
	 * @return array<string, mixed>
	 */
	private static function clean_row( array $defaults, array $echoed, $price ): array {
		return array(
			'enabled'     => '1' === $echoed['enabled'],
			'title'       => '' !== $echoed['title'] ? $echoed['title'] : $defaults['title'],
			'description' => $echoed['description'],
			'reach'       => $echoed['reach'],
			'price'       => is_int( $price ) && $price > 0 ? $price : null,
			'unit'        => isset( self::UNITS[ $echoed['unit'] ] ) ? $echoed['unit'] : $defaults['unit'],
		);
	}

	/**
	 * Price as advertisers read it.
	 *
	 * @param int|null $price Rubles or null when not set.
	 */
	public static function price_label( ?int $price ): string {
		if ( null === $price ) {
			return self::ON_REQUEST;
		}
		return 'от ' . number_format( $price, 0, '', "\u{00A0}" ) . "\u{00A0}₽";
	}

	/**
	 * Package discount as advertisers read it.
	 *
	 * @param int|null $discount Percent or null when not set.
	 */
	public static function discount_label( ?int $discount ): string {
		return null === $discount ? self::ON_REQUEST : '−' . $discount . '%';
	}

	/**
	 * Catalog entry builder.
	 *
	 * @param string $platform    Platform key.
	 * @param string $mock        Thumbnail key.
	 * @param string $title       Default title.
	 * @param string $description Default description.
	 * @param string $reach       Default reach text.
	 * @param string $unit        Default unit.
	 * @param bool   $enabled     Shown by default.
	 * @return array{platform: string, mock: string, enabled: bool, title: string, description: string, reach: string, unit: string}
	 */
	private static function entry( string $platform, string $mock, string $title, string $description, string $reach, string $unit, bool $enabled = true ): array {
		return array(
			'platform'    => $platform,
			'mock'        => $mock,
			'enabled'     => $enabled,
			'title'       => $title,
			'description' => $description,
			'reach'       => $reach,
			'unit'        => $unit,
		);
	}

	/**
	 * One format merged over its defaults.
	 *
	 * @param array{platform: string, mock: string, enabled: bool, title: string, description: string, reach: string, unit: string} $defaults Catalog entry.
	 * @param array<mixed>                                                                                                          $row     Stored row.
	 * @return AdFormat
	 */
	private static function merge_row( array $defaults, array $row ): array {
		$merged = $defaults + array( 'price' => null );
		if ( isset( $row['enabled'] ) && is_bool( $row['enabled'] ) ) {
			$merged['enabled'] = $row['enabled'];
		}
		foreach ( array_keys( self::TEXT_LIMITS ) as $field ) {
			if ( isset( $row[ $field ] ) && is_string( $row[ $field ] ) && ( 'title' !== $field || '' !== $row[ $field ] ) ) {
				$merged[ $field ] = $row[ $field ];
			}
		}
		if ( isset( $row['price'] ) && is_int( $row['price'] ) && $row['price'] >= 0 && $row['price'] <= self::MAX_PRICE ) {
			$merged['price'] = $row['price'];
		}
		if ( isset( $row['unit'] ) && is_string( $row['unit'] ) && isset( self::UNITS[ $row['unit'] ] ) ) {
			$merged['unit'] = $row['unit'];
		}
		return $merged;
	}

	/**
	 * Submitted row reduced to bounded plain strings, kept for re-display after an error.
	 *
	 * @param array<mixed> $row Submitted row.
	 * @return array{enabled: string, title: string, description: string, reach: string, price: string, unit: string}
	 */
	private static function echo_row( array $row ): array {
		$echoed = array(
			'enabled' => isset( $row['enabled'] ) && '1' === $row['enabled'] ? '1' : '',
			'price'   => self::text( $row['price'] ?? '', 12 ),
			'unit'    => sanitize_key( is_string( $row['unit'] ?? null ) ? $row['unit'] : '' ),
		);
		foreach ( self::TEXT_LIMITS as $field => $limit ) {
			$echoed[ $field ] = self::text( $row[ $field ] ?? '', $limit );
		}
		return $echoed;
	}

	/**
	 * Parses a non-negative whole number; empty means "not set".
	 *
	 * @param string $value Submitted text.
	 * @param int    $max   Inclusive upper bound.
	 * @param int    $min   Inclusive lower bound.
	 * @return int|null|false Number, null for empty, false for invalid.
	 */
	private static function parse_int( string $value, int $max, int $min = 0 ) {
		$value = str_replace( array( ' ', "\u{00A0}", "\u{202F}" ), '', $value );
		if ( '' === $value ) {
			return null;
		}
		if ( ! ctype_digit( $value ) || strlen( $value ) > 9 || (int) $value > $max || (int) $value < $min ) {
			return false;
		}
		return (int) $value;
	}

	/**
	 * Plain one-line text with a length limit.
	 *
	 * @param mixed $value Submitted value.
	 * @param int   $limit Maximum characters.
	 */
	private static function text( $value, int $limit ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return mb_substr( sanitize_text_field( (string) $value ), 0, $limit );
	}

	/**
	 * Only editable values are stored; platform and thumbnails stay in code.
	 *
	 * @param array<string, mixed> $data Normalized data.
	 * @phpstan-param AdData $data
	 * @return array{formats: array<string, array<string, mixed>>, settings: AdSettings}
	 */
	private static function storable( array $data ): array {
		$formats = array();
		foreach ( $data['formats'] as $key => $row ) {
			unset( $row['platform'], $row['mock'] );
			$formats[ $key ] = $row;
		}
		return array(
			'formats'  => $formats,
			'settings' => $data['settings'],
		);
	}
}
