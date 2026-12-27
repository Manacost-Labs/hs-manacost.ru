<?php
/**
 * Arena class tier list: Russian number and date formatting.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deterministic formatting, independent of the site locale: decimal comma, a no-break space
 * between thousands, a real minus sign and genitive month names.
 */
final class HS_Arena_Class_Tiers_Format {

	private const NBSP  = "\u{00A0}";
	private const MINUS = "\u{2212}";

	private const MONTHS = array( 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря' );
	private const SHORT  = array( 'янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек' );

	/**
	 * A percentage: 52,3%.
	 *
	 * @param float $value    Percent.
	 * @param int   $decimals Digits after the comma.
	 */
	public static function percent( float $value, int $decimals = 1 ): string {
		return self::number( $value, $decimals ) . '%';
	}

	/**
	 * A number: 1 541 or 52,3.
	 *
	 * @param float $value    Number.
	 * @param int   $decimals Digits after the comma.
	 */
	public static function number( float $value, int $decimals = 0 ): string {
		$text = number_format( abs( $value ), $decimals, ',', self::NBSP );
		return ( $value < 0 && (float) str_replace( ',', '.', $text ) > 0 ? self::MINUS : '' ) . $text;
	}

	/**
	 * A signed change: +0,4 or −1,2; zero has no sign.
	 *
	 * @param float $value    Change.
	 * @param int   $decimals Digits after the comma.
	 */
	public static function signed( float $value, int $decimals = 1 ): string {
		$text = self::number( $value, $decimals );
		return round( $value, $decimals ) > 0 ? '+' . $text : $text;
	}

	/**
	 * Day and month: 5 декабря.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function day( int $timestamp ): string {
		return wp_date( 'j', $timestamp ) . ' ' . self::MONTHS[ (int) wp_date( 'n', $timestamp ) - 1 ];
	}

	/**
	 * The archive records the release day. The linked report can arrive after midnight.
	 *
	 * @param array{version: string, at: int, url: string} $patch Stored article.
	 */
	public static function patch_day( array $patch ): string {
		$day = class_exists( 'HS_Patch_Archive' ) ? HS_Patch_Archive::catalog()[ $patch['version'] ]['date'] ?? '' : '';
		if ( '' !== $day ) {
			return $day;
		}
		$published = wp_date( 'Y-m-d', $patch['at'] );
		return false === $published ? gmdate( 'Y-m-d', $patch['at'] ) : $published;
	}

	/**
	 * Day, month and time: 5 декабря, 20:00.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function moment( int $timestamp ): string {
		return self::day( $timestamp ) . ', ' . wp_date( 'H:i', $timestamp );
	}

	/**
	 * Short day of a history key: 5 дек.
	 *
	 * @param string $day Day as Y-m-d.
	 */
	public static function short_day( string $day ): string {
		$parts = array_map( 'intval', explode( '-', $day ) );
		return 3 === count( $parts ) && $parts[1] >= 1 && $parts[1] <= 12 ? $parts[2] . self::NBSP . self::SHORT[ $parts[1] - 1 ] : $day;
	}

	/**
	 * Long day of a history key: 5 декабря.
	 *
	 * @param string $day Day as Y-m-d.
	 */
	public static function long_day( string $day ): string {
		$parts = array_map( 'intval', explode( '-', $day ) );
		return 3 === count( $parts ) && $parts[1] >= 1 && $parts[1] <= 12 ? $parts[2] . ' ' . self::MONTHS[ $parts[1] - 1 ] : $day;
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $count Number.
	 * @param string $one   Form for 1, 21.
	 * @param string $few   Form for 2–4, 22–24.
	 * @param string $many  Form for 0, 5–20.
	 */
	public static function plural( int $count, string $one, string $few, string $many ): string {
		$mod100 = $count % 100;
		$mod10  = $count % 10;
		if ( $mod100 >= 11 && $mod100 <= 14 ) {
			return $many;
		}
		if ( 1 === $mod10 ) {
			return $one;
		}
		return $mod10 >= 2 && $mod10 <= 4 ? $few : $many;
	}
}
