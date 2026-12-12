<?php
/**
 * A time-boxed, composition-checked ladder selection for the deck feed.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A later editorial provider takes precedence over this short pilot. */
final class HS_Manacost_SEO_Ladder {

	private const REVIEWED = 1797115200; // 2026-12-12 22:40 UTC.
	private const PATCH    = '37.2.2';

	/** Only load stored patch sources on the unfiltered feed during the review window. */
	public static function register(): void {
		$now = time();
		if ( ! self::active( $now ) || has_filter( 'hs_decks_current_patch' ) || has_filter( 'hs_decks_editorial_picks' )
			|| ! class_exists( 'HS_Arena_Class_Tiers_Sync' ) || ! class_exists( 'HS_BG_Games_Sync' ) || ! class_exists( 'HS_BG_Games_Meta' ) ) {
			return;
		}

		try {
			$news = HS_Arena_Class_Tiers_Sync::stored();
			$feed = HS_BG_Games_Sync::feed();
			if ( '' !== $news['error'] || max( $news['checked'], $feed['updated'] ) > $now ) {
				return;
			}
			$patch = self::patch(
				$news['patches'][0]['version'] ?? '',
				HS_BG_Games_Meta::patch( $feed['games'] ),
				min( $news['checked'], $feed['updated'] ),
				(int) ( $feed['games'][0]['played_at'] ?? 0 ),
				$now
			);
		} catch ( Throwable $error ) {
			do_action( 'hs_decks_picks_unavailable', get_class( $error ) );
			return;
		}
		$rows = self::reviewed( $patch, $now );
		if ( array() !== $rows ) {
			add_filter( 'hs_decks_current_patch', static fn(): string => $patch );
			add_filter( 'hs_decks_editorial_picks', static fn(): array => $rows );
		}
	}

	/**
	 * Require agreement between release coverage and observed game versions.
	 *
	 * @param string $release Latest release article version.
	 * @param string $observed Version observed in a match.
	 * @param int    $checked Older of the two refresh times.
	 * @param int    $played  Time of the newest game, independent of sync attempts.
	 * @param int    $now     UTC timestamp.
	 */
	public static function patch( string $release, string $observed, int $checked, int $played, int $now ): string {
		return $release === $observed && max( $checked, $played ) <= $now && min( $checked, $played ) > $now - 6 * HOUR_IN_SECONDS ? $release : '';
	}

	/**
	 * Never renew a review on render.
	 *
	 * @param int $now UTC timestamp.
	 */
	private static function active( int $now ): bool {
		return self::REVIEWED <= $now && $now < self::REVIEWED + 3 * DAY_IN_SECONDS;
	}

	/**
	 * Public deck IDs with digests of the reviewed compositions. No win-rate claims.
	 *
	 * @param string $patch Confirmed patch.
	 * @param int    $now   UTC timestamp.
	 * @return list<array<string,mixed>>
	 */
	public static function reviewed( string $patch, int $now ): array {
		if ( self::PATCH !== $patch || ! self::active( $now ) ) {
			return array();
		}

		$common = array(
			'patch'       => $patch,
			'format'      => 'standart',
			'author'      => 'Подборка ИИ',
			'reviewed_at' => self::REVIEWED,
			'expires_at'  => self::REVIEWED + 3 * DAY_IN_SECONDS,
		);
		return array(
			$common + array(
				'deck_id'     => 327235,
				'code_sha256' => '6fbb7d1275a74ebf58b340005669df412dfe47f96a8d9966ca2fbbfc096ae1f8',
				'why'         => 'Для быстрого старта — 14 карт за одну ману.',
			),
			$common + array(
				'deck_id'     => 327229,
				'code_sha256' => '88befbf8debed1b5373390932727f37e5b3ea11b94ede9d78cac2ada23593f35',
				'why'         => 'Чтобы сдерживать натиск, в списке две «Снежные бури».',
			),
			$common + array(
				'deck_id'     => 327258,
				'code_sha256' => 'e1f0d5072f19eb654790876502f2319ba13bc1cafc7a619dd135761618c6a441',
				'why'         => 'Для долгих партий с заданием «Достичь равновесия» и Н’Зотом.',
			),
		);
	}
}
