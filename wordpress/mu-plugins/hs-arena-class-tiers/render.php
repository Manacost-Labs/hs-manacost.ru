<?php
/**
 * Arena class tier list: page frame, heading band and links to the other Arena pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/links.php';
require_once __DIR__ . '/../common-virtual-page/masthead.php';

/**
 * Pure HTML builders; every value is escaped where it is printed.
 */
final class HS_Arena_Class_Tiers_Render {

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param array{classes: array<string, list<float>>, fetched_at: int, history: array<string, array<string, list<float>>>, patches: list<array{version: string, at: int, url: string}>} $stored Stored data.
	 */
	public static function page( array $stored ): string {
		$classes = $stored['classes'];
		$patches = self::released( $stored['patches'] );
		$trail   = array( array( 'Главная', home_url( '/' ) ), array( 'Арена', home_url( '/arena/' ) ), array( 'Тир-лист классов', '' ) );
		$facts   = self::facts( $classes, $stored['fetched_at'], $patches[0] ?? null );
		$head    = HS_Section_Masthead::tier_list_head( 'Тир-лист классов Арены', $trail, HS_Section_Masthead::head_images( 'arena-classes' ), $facts, 233 );
		if ( array() === $classes ) {
			return self::frame( '<p class="hs-act-empty">Статистика классов загружается и появится здесь в течение часа. Пока можно посмотреть <a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">колоды для Арены на 12 побед</a>.</p>', $head );
		}
		return self::frame( HS_Arena_Class_Tiers_List::html( $classes, $stored['history'], $patches ) . self::links(), $head );
	}

	/**
	 * Patches dated by their release day: the linked report can arrive after midnight. The chart and the
	 * line under the title format local timestamps.
	 *
	 * @param list<array{version: string, at: int, url: string}> $patches Stored patches, newest first.
	 * @return list<array{version: string, at: int, url: string}>
	 */
	public static function released( array $patches ): array {
		if ( array() === $patches || ! class_exists( 'HS_Patch_Archive' ) ) {
			return $patches;
		}
		$catalog = HS_Patch_Archive::catalog();
		foreach ( $patches as $index => $patch ) {
			$day = $catalog[ $patch['version'] ]['date'] ?? '';
			if ( '' !== $day ) {
				$patches[ $index ]['at'] = ( new DateTimeImmutable( $day, wp_timezone() ) )->getTimestamp();
			}
		}
		return $patches;
	}

	/**
	 * Change of a figure since the day before, when the last two stored days are neighbours and both have the class.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 * @param string                                    $key     Class.
	 * @param int                                       $index   Figure index.
	 */
	public static function delta( array $history, string $key, int $index ): ?float {
		$days = array_slice( $history, -2, null, true );
		$keys = array_keys( $days );
		// After a gap the two last days are not neighbours: no change rather than a several-day one.
		if ( 2 !== count( $keys ) || gmdate( 'Y-m-d', (int) strtotime( $keys[1] . ' 00:00:00 UTC' ) - DAY_IN_SECONDS ) !== $keys[0] ) {
			return null;
		}
		$days = array_values( $days );
		return isset( $days[0][ $key ], $days[1][ $key ] ) ? round( $days[1][ $key ][ $index ] - $days[0][ $key ][ $index ], 2 ) : null;
	}

	/**
	 * Line under the title of the Arena pages: the runs, the patch and the collection time.
	 *
	 * @param array<string, list<float>>                        $classes Classes.
	 * @param int                                               $fetched When the statistics were collected.
	 * @param array{version: string, at: int, url: string}|null $patch Latest patch.
	 * @return array<int, string|array{text: string, before?: string, url?: string, time?: int}>
	 */
	public static function facts( array $classes, int $fetched, ?array $patch ): array {
		$facts = array();
		$runs  = (int) array_sum( array_column( $classes, 3 ) );
		if ( $runs > 0 ) {
			$facts[] = HS_Arena_Class_Tiers_Format::number( $runs ) . ' ' . HS_Arena_Class_Tiers_Format::plural( $runs, 'забег', 'забега', 'забегов' ) . ' за сутки';
		}
		if ( null !== $patch ) {
			$facts[] = array(
				'text' => 'патч ' . $patch['version'] . ' от ' . HS_Arena_Class_Tiers_Format::day( $patch['at'] ),
				'url'  => $patch['url'],
			);
		}
		if ( $fetched > 0 ) {
			$facts[] = HS_Section_Masthead::updated( $fetched );
		}
		return $facts;
	}

	/** Links to the other Arena pages. */
	private static function links(): string {
		$links = array(
			array( '/arena/', 'Обзор Арены' ),
			array( '/arena/legendary-groups/', 'Легендарные группы на Арене' ),
			array( '/arena/card-tier-list/', 'Тир-лист карт Арены' ),
			array( '/arena-decks/', 'Колоды для Арены на 12 побед' ),
		);
		return HS_Section_Links::html( 'Ещё по Арене', array_merge( $links, HS_Section_Links::category( 'arena-hearthstone', 'Гайды по Арене' ) ) );
	}

	/**
	 * The masthead across the site's content width, then the Newspaper content frame.
	 *
	 * @param string $body Page markup.
	 * @param string $head Masthead.
	 */
	private static function frame( string $body, string $head ): string {
		return $head . '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-arena-class-tiers" class="hs-act">' . $body . '</main></div></div></div></div>';
	}
}
