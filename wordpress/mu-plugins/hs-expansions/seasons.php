<?php
/**
 * Hearthstone Battlegrounds seasons: the fixed list behind /battleground/seasons/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure data, in the shape HS_Expansions_Render::card() draws. A season starts on the day of the
 * patch that opened it (the site's «Обновление … уже в игре» posts); «До сезонов» is the mode's
 * launch, Early Access on 5 November 2019. The art is the header of Blizzard's announcement of
 * the season, cut to 13:8; the mark is the Russian «Hearthstone Поля сражений» logo. A new season
 * is one new row at the top plus art/season-<number>.webp and band/season-<number>-*.webp.
 */
final class HS_Expansions_Seasons {

	/** The Battlegrounds logo over every season card: file, width, height. */
	public const MARK = array( 'icons/battlegrounds.webp', 480, 248 );

	/** Season number (0 for the time before seasons) and its first day, newest first. */
	private const SEASONS = array(
		array( 15, '2026-12-01' ),
		array( 14, '2026-08-04' ),
		array( 13, '2026-04-14' ),
		array( 12, '2025-12-02' ),
		array( 11, '2025-08-05' ),
		array( 10, '2025-04-29' ),
		array( 9, '2024-12-03' ),
		array( 8, '2024-08-20' ),
		array( 7, '2024-04-16' ),
		array( 6, '2023-12-05' ),
		array( 5, '2023-08-22' ),
		array( 4, '2023-05-09' ),
		array( 3, '2023-01-17' ),
		array( 2, '2022-08-30' ),
		array( 1, '2022-05-10' ),
		array( 0, '2019-11-05' ),
	);

	/** Site tag of the time before seasons. */
	private const BEFORE_TAG = 'polya-srazhenij-do-sezonov';

	/**
	 * The seasons, newest first, as cards: slug season-<n>, name «15-й сезон» or «До сезонов», kind
	 * season or pre, first day, calendar year, site tag, art size, no wordmark logo but the
	 * Battlegrounds mark, no extra set.
	 *
	 * @return list<array{slug: string, name: string, kind: string, date: string, year: int, tag: string, art: array{0: int, 1: int}, logo: null, icon: array{0: string, 1: int, 2: int}, extra: null}>
	 */
	public static function sets(): array {
		$sets = array();
		foreach ( self::SEASONS as list( $number, $date ) ) {
			$sets[] = array(
				'slug'  => 'season-' . $number,
				'name'  => 0 === $number ? 'До сезонов' : $number . '-й сезон',
				'kind'  => 0 === $number ? 'pre' : 'season',
				'date'  => $date,
				'year'  => (int) substr( $date, 0, 4 ),
				'tag'   => 0 === $number ? self::BEFORE_TAG : $number . '-sezon-polej-srazhenij',
				'art'   => array( 800, 492 ),
				'logo'  => null,
				'icon'  => self::MARK,
				'extra' => null,
			);
		}
		return $sets;
	}

	/**
	 * The seasons by calendar year of their first day, newest year first.
	 *
	 * @return array<int, list<array<string, mixed>>>
	 */
	public static function by_year(): array {
		$groups = array();
		foreach ( self::sets() as $set ) {
			$groups[ $set['year'] ][] = $set;
		}
		return $groups;
	}
}
