<?php
/**
 * Server-rendered leaderboard and interactive fragments.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-archetypes/render-parts.php';
require_once __DIR__ . '/board.php';
require_once __DIR__ . '/player.php';

/** One table with its pager and search results. */
final class HS_Leaderboards_Render extends HS_Archetypes_Render_Parts {
	/**
	 * Compose the section in the shared theme.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<string,mixed>      $view Cached first page.
	 */
	public static function page( array $args, array $view ): string {
		$overview = HS_Leaderboards_Page::$overview;
		// A search without a region goes through all of them.
		$asked    = $overview ? array_intersect_key( $args, array_flip( array( 'mode', 'q' ) ) ) : $args;
		$endpoint = admin_url( 'admin-ajax.php', 'relative' ) . '?action=hs_leaderboards&' . http_build_query( $asked, '', '&', PHP_QUERY_RFC3986 );
		if ( '' !== $args['player'] ) {
			// Not a soft region: every link of this long page opens its table from the top.
			return '<div class="lb-page">' . HS_Leaderboards_Player::page( $args, $endpoint ) . '</div>';
		}
		$head    = HS_Archetypes_Render::section_head( HS_Leaderboards_Seo::TITLE, 'leaderboards', HS_Leaderboards_Seo::TRAIL, 'Места игроков по сезонам и регионам' );
		$boards  = HS_Leaderboards_Data::snapshot()[ $args['mode'] ] ?? array();
		$entry   = $boards[ $args['region'] ] ?? array();
		$seasons = $overview ? array_merge( ...array_column( $boards, 'seasons' ) ) : ( $entry['seasons'] ?? array() );
		$html    = HS_Leaderboards_Board::controls( $args, $seasons, $overview );
		if ( '' !== $args['view'] ) {
			$html .= HS_Leaderboards_Decks::leaders( (string) $args['mode'], $overview ? '' : (string) $args['region'] );
		} elseif ( $overview && '' === $args['q'] ) {
			$html .= HS_Leaderboards_Board::overview( $args );
		} elseif ( ! $seasons ) {
			$html .= '<p role="status">Для этого режима и региона пока нет данных.</p>';
		} elseif ( $args['season'] && ! in_array( $args['season'], $seasons, true ) ) {
			$html .= '<p>Сезон пока недоступен. ' . HS_Leaderboards_Board::link( array_intersect_key( $args, array_flip( array( 'mode', 'region' ) ) ), 'Последний сезон' ) . '</p>';
		} elseif ( $view ) {
			$html .= self::table( $args, $view, self::summary( $args, $entry ) );
		} else {
			$html .= '<div data-ladder="' . esc_url( $endpoint ) . '"><p role="status"></p><div>'
				. '<noscript>Для загрузки этой выборки включите JavaScript.</noscript></div></div>';
		}
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main class="hs-tools" id="hs-leaderboards">' . $html . '</main></div></div></div></div>';
		// The decks need the assets of the feed: their page is left by a normal visit.
		return '' !== $args['view'] ? $head . $frame : HS_Soft_Nav::region( 'leaderboards', $head . $frame );
	}

	/**
	 * Display the selected board and its pager.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<string,mixed>      $view Validated table.
	 * @param string                   $tools Escaped links between the title and the rows.
	 */
	public static function table( array $args, array $view, string $tools = '' ): string {
		$total   = (int) $view['total'];
		$pages   = min( 1000, (int) ceil( $total / HS_Leaderboards_Data::SIZE ) );
		$missing = $args['rank'] && ! in_array( $args['rank'], array_column( $view['rows'], 'rank' ), true );
		$notice  = $missing ? '<p role="status">Место ' . (int) $args['rank'] . ' отсутствует в этой выборке.</p>' : '';
		if ( ! $view['rows'] ) {
			return self::empty_state( $args, $total, $pages, $notice );
		}
		$title = ( HS_Leaderboards_Data::REGIONS[ $args['region'] ] ?? '' ) . ' · ' . HS_Leaderboards_Board::season( (string) $args['mode'], (int) $view['board']['season_id'] );
		return HS_Tool_Controls::section( $title, self::caption( $args, $view, $total, ! empty( $view['board']['final'] ) ) )
			. $tools . $notice . HS_Leaderboards_Board::rows( $args, $view ) . self::pager( $args, $total );
	}

	/**
	 * Build an informative table caption with the actual snapshot date.
	 *
	 * @param array<string,int|string> $args     Selection.
	 * @param array<string,mixed>      $view     Validated table.
	 * @param int                      $total    Row count.
	 * @param bool                     $is_final Whether season is finalized.
	 */
	private static function caption( array $args, array $view, int $total, bool $is_final ): string {
		$raw_date = $is_final && is_string( $view['snapshot']['as_of_day'] ?? null ) && strtotime( $view['snapshot']['as_of_day'] )
			? $view['snapshot']['as_of_day']
			: (string) $view['snapshot']['captured_at'];
		$date     = gmdate( 'd.m.Y', (int) strtotime( $raw_date ) );
		$info     = $is_final ? 'Итоги' : 'Данные на';
		$count    = HS_Leaderboards_Board::players( $total );
		$parts    = array( $info . ' ' . $date );
		if ( '' !== $args['q'] ) {
			$parts[] = 'по запросу «' . (string) $args['q'] . '»: ' . $count;
		} else {
			$parts[] = $count;
		}
		$rating = array(
			'arena'            => 'средние победы',
			'undergroundarena' => 'очки',
		)[ $args['mode'] ] ?? '';
		if ( '' !== $rating ) {
			$parts[] = $rating;
		}
		if ( ! empty( $view['snapshot']['truncated'] ) ) {
			$parts[] = 'показана часть таблицы';
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Actionable empty or out-of-range states so readers are never stranded.
	 *
	 * @param array<string,int|string> $args   Selection.
	 * @param int                      $total  Total rows in selection.
	 * @param int                      $pages  Maximum pages.
	 * @param string                   $notice Rank-missing notice.
	 */
	private static function empty_state( array $args, int $total, int $pages, string $notice ): string {
		$clean = array_intersect_key( $args, array_flip( array( 'mode', 'region', 'season' ) ) );
		if ( $notice ) {
			if ( $total > 0 && $pages > 0 ) {
				return $notice . '<p class="lb-empty-links">' . HS_Leaderboards_Board::link( $clean, 'К первой странице' ) . ' '
					. HS_Leaderboards_Board::link( array( 'page' => $pages ) + $clean, 'К последней странице (' . $pages . ')' ) . '</p>';
			}
			return $notice;
		}
		if ( $total > 0 && $pages > 0 && (int) $args['page'] > $pages ) {
			$base = '' !== $args['q'] ? array( 'q' => $args['q'] ) + $clean : $clean;
			return '<p role="status">Страница ' . (int) $args['page'] . ' вне диапазона (всего ' . $pages . ').</p>'
				. '<p class="lb-empty-links">' . HS_Leaderboards_Board::link( $base, 'К первой странице' ) . ' '
				. HS_Leaderboards_Board::link( array( 'page' => $pages ) + $base, 'К последней странице (' . $pages . ')' ) . '</p>';
		}
		if ( '' !== $args['q'] ) {
			return '<p role="status">По запросу «' . esc_html( (string) $args['q'] ) . '» в этом режиме и регионе игроков не найдено.</p>'
				. '<p class="lb-empty-links">' . HS_Leaderboards_Board::link( array_intersect_key( $args, array_flip( array( 'mode', 'q' ) ) ), 'Искать во всех регионах' ) . ' '
				. HS_Leaderboards_Board::link( $clean, 'Показать всю таблицу' ) . '</p>';
		}
		return '<p role="status">Нет игроков для этой выборки.</p>';
	}

	/**
	 * Page links retain the active search but clear a specific row.
	 *
	 * @param array<string,int|string> $args  Selection.
	 * @param int                      $total Result count.
	 */
	private static function pager( array $args, int $total ): string {
		$pages = min( 1000, (int) ceil( $total / HS_Leaderboards_Data::SIZE ) );
		if ( $pages < 2 ) {
			return '';
		}
		$page = min( max( 1, (int) $args['page'] ), $pages );
		unset( $args['player'], $args['rank'] );
		$parts = array();
		if ( $page > 2 ) {
			$parts[] = HS_Leaderboards_Board::link( array( 'page' => 1 ) + $args, '1', 'aria-label="Первая страница"' );
		}
		if ( $page > 1 ) {
			$parts[] = HS_Leaderboards_Board::link( array( 'page' => $page - 1 ) + $args, 'Назад' );
		}
		$parts[] = '<span class="lb-pager__current" aria-current="page">' . $page . ' из ' . $pages . '</span>';
		if ( $page < $pages ) {
			$parts[] = HS_Leaderboards_Board::link( array( 'page' => $page + 1 ) + $args, 'Далее' );
		}
		if ( $page < $pages - 1 ) {
			$parts[] = HS_Leaderboards_Board::link( array( 'page' => $pages ) + $args, (string) $pages, 'aria-label="Последняя страница"' );
		}
		return '<nav class="lb-pager" aria-label="Страницы рейтинга">' . implode( ' ', $parts ) . '</nav>';
	}

	/**
	 * Link to published ranking thresholds without leaking stale page or player params.
	 *
	 * @param array<string,int|string> $args  Selection.
	 * @param array<mixed>             $stats Statistics.
	 */
	public static function summary( array $args, array $stats ): string {
		$base  = array_intersect_key( $args, array_flip( array( 'mode', 'region', 'season' ) ) );
		$links = array();
		foreach ( is_array( $stats['thresholds'] ?? null ) ? $stats['thresholds'] : array() as $item ) {
			if ( ! empty( $item['reached'] ) && in_array( $item['rank'] ?? null, array( 100, 1000, 5000 ), true ) ) {
				$text    = 'Топ-' . $item['rank'] . ( is_numeric( $item['rating'] ?? null ) ? ' · ' . $item['rating'] : '' );
				$current = $args['rank'] === $item['rank'] ? 'aria-current="true"' : '';
				$links[] = HS_Leaderboards_Board::link( array( 'rank' => $item['rank'] ) + $base, $text, $current );
			}
		}
		return $links ? '<nav class="lb-strip" aria-label="Пороги рейтинга"><strong>Пороги</strong>' . implode( ' ', $links ) . '</nav>' : '';
	}

	/**
	 * Namesakes from the other tables when the present one has none, with their active positions.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<mixed>             $hits Matches across all regions.
	 */
	public static function hits( array $args, array $hits ): string {
		$links = array();
		foreach ( array_slice( $hits, 0, 8 ) as $hit ) {
			$name   = HS_Leaderboards_Data::name( $hit['name'] ?? null );
			$region = $hit['region'] ?? null;
			if ( '' === $name || ! is_string( $region ) || ! isset( HS_Leaderboards_Data::REGIONS[ $region ] ) ) {
				continue;
			}
			$active = self::hit_current( $hit, (string) $args['mode'] );
			$mode   = $active['mode'] ?? (string) $args['mode'];
			$target = array(
				'player' => $name,
				'region' => $region,
				'mode'   => $mode,
			);
			if ( '' !== $args['q'] ) {
				$target['q'] = $args['q'];
			}
			if ( $region === $args['region'] && $mode === $args['mode'] && $args['season'] ) {
				$target['season'] = $args['season'];
			}
			$label   = $name . ' · ' . HS_Leaderboards_Data::REGIONS[ $region ]
				. ( $active ? ' · ' . HS_Leaderboards_Data::MODES[ $active['mode'] ] . ' №' . $active['rank'] : '' );
			$links[] = HS_Leaderboards_Board::link( $target, $label );
		}
		return $links ? '<nav class="lb-strip" aria-label="В других таблицах"><strong>В других таблицах</strong>' . implode( ' ', $links ) . '</nav>' : '';
	}

	/**
	 * Pick the most relevant active position from a /players search hit.
	 *
	 * @param array<string,mixed> $hit            Single /players entry.
	 * @param string              $preferred_mode Currently selected mode.
	 * @return array{mode:string,rank:int}|null
	 */
	private static function hit_current( array $hit, string $preferred_mode ): ?array {
		$current = $hit['current'] ?? null;
		if ( ! is_array( $current ) ) {
			return null;
		}
		$fallback = null;
		foreach ( $current as $entry ) {
			$mode = $entry['mode'] ?? null;
			$rank = $entry['rank'] ?? null;
			if ( ! is_string( $mode ) || ! isset( HS_Leaderboards_Data::MODES[ $mode ] ) || ! is_int( $rank ) || $rank <= 0 ) {
				continue;
			}
			$item = array(
				'mode' => $mode,
				'rank' => $rank,
			);
			if ( $mode === $preferred_mode ) {
				return $item;
			}
			if ( null === $fallback ) {
				$fallback = $item;
			}
		}
		return $fallback;
	}
}
