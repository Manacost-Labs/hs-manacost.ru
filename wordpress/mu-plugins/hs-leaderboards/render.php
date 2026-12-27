<?php
/**
 * Server-rendered leaderboard and interactive fragments.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-archetypes/render-parts.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** Board links preserve the selection in normal browser history. */
final class HS_Leaderboards_Render extends HS_Archetypes_Render_Parts {
	private const PROFILE_VISIBLE = 8;

	/**
	 * Build a compact shareable link.
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	private static function url( array $args ): string {
		if ( ! empty( $args['rank'] ) ) {
			unset( $args['page'] );
		}
		$values = array_diff_assoc( $args, HS_Leaderboards_Data::selection( array() ) );
		return HS_Leaderboards_Page::PATH . ( $values ? '?' . http_build_query( $values, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Render an accessible link with soft navigation.
	 *
	 * @param array<string,int|string> $args  Selection.
	 * @param string                   $text  Label.
	 * @param string                   $attrs Optional pre-escaped attributes.
	 */
	private static function link( array $args, string $text, string $attrs = '' ): string {
		$extra = '' !== $attrs ? ' ' . $attrs : '';
		return '<a data-hs-soft' . $extra . ' href="' . esc_url( self::url( $args ) ) . '">' . esc_html( $text ) . '</a>';
	}

	/**
	 * Compose the section in the shared theme.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<string,mixed>      $view Cached first page.
	 */
	public static function page( array $args, array $view ): string {
		$head    = HS_Archetypes_Render::section_head( HS_Leaderboards_Seo::TITLE, 'brawl', HS_Leaderboards_Seo::TRAIL, 'Места игроков по сезонам и регионам' );
		$entry   = HS_Leaderboards_Data::snapshot()[ $args['mode'] ][ $args['region'] ] ?? array();
		$seasons = $entry['seasons'] ?? array();
		$html    = HS_Tool_Controls::players( 'leaderboards' ) . self::controls( $args, $seasons );
		if ( ! $seasons ) {
			$html .= '<p role="status">Для этого режима и региона пока нет данных.</p>';
		} elseif ( $args['season'] && ! in_array( $args['season'], $seasons, true ) ) {
			$html .= '<p>Сезон пока недоступен. ' . self::link( array_intersect_key( $args, array_flip( array( 'mode', 'region' ) ) ), 'Последний сезон' ) . '</p>';
		} elseif ( $view && '' === $args['player'] ) {
			$html .= self::summary( $args, $entry ) . self::table( $args, $view );
		} else {
			$endpoint = admin_url( 'admin-ajax.php', 'relative' ) . '?action=hs_leaderboards&' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
			$html    .= '<div data-ladder="' . esc_url( $endpoint ) . '"><p role="status"></p><div>'
				. ( $view ? self::table( $args, $view ) : '<noscript>Для загрузки этой выборки включите JavaScript.</noscript>' ) . '</div></div>';
		}
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main class="hs-tools" id="hs-leaderboards">' . $html . '</main></div></div></div></div>';
		return HS_Soft_Nav::region( 'leaderboards', $head . $frame );
	}

	/**
	 * Mode, region, season, nickname and rank controls.
	 *
	 * @param array<string,int|string> $args    Selection.
	 * @param array<int,int>           $seasons Available seasons.
	 */
	private static function controls( array $args, array $seasons ): string {
		$base = array(
			'mode'   => $args['mode'],
			'region' => $args['region'],
		);
		$keep = '' !== $args['q'] ? array( 'q' => $args['q'] ) : array();
		$html = '<div class="lb-controls" data-hs-swap-scale>';
		foreach ( array(
			'mode'   => HS_Leaderboards_Data::MODES,
			'region' => HS_Leaderboards_Data::REGIONS,
		) as $key => $labels ) {
			$options = array();
			foreach ( $labels as $value => $label ) {
				$options[ $value ] = array( $label, self::url( array( $key => $value ) + $base + $keep ) );
			}
			$html .= HS_Tool_Controls::filter( $key, 'mode' === $key ? 'Режим' : 'Регион', $options, (string) $args[ $key ] );
		}
		$html .= '</div>';
		if ( ! $seasons ) {
			return $html;
		}
		$latest = max( $seasons );
		$active = $args['season'] ? $args['season'] : $latest;
		$html  .= '<form method="get" action="/leaderboards/" data-latest-season="' . (int) $latest . '">'
			. '<input type="hidden" name="mode" value="' . esc_attr( (string) $args['mode'] ) . '">'
			. '<input type="hidden" name="region" value="' . esc_attr( (string) $args['region'] ) . '"><label>Сезон<select name="season">';
		foreach ( $seasons as $id ) {
			$html .= '<option value="' . (int) $id . '"' . selected( $active, $id, false ) . '>' . (int) $id . '</option>';
		}
		return $html . '</select></label><label>Ник игрока<input type="search" maxlength="32" name="q" placeholder="Поиск ника" value="' . esc_attr( (string) $args['q'] ) . '"></label>'
			. '<label>Место<input type="number" min="1" max="50000" name="rank" placeholder="№" value="' . esc_attr( (string) ( $args['rank'] ? $args['rank'] : '' ) ) . '"></label>'
			. '<button type="submit">Показать</button>' . self::link( $base, 'Сбросить' ) . '</form>';
	}

	/**
	 * Display the selected board and its pager.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<string,mixed>      $view Validated table.
	 */
	public static function table( array $args, array $view ): string {
		$total   = (int) $view['total'];
		$pages   = min( 1000, (int) ceil( $total / HS_Leaderboards_Data::SIZE ) );
		$missing = $args['rank'] && ! in_array( $args['rank'], array_column( $view['rows'], 'rank' ), true );
		$notice  = $missing ? '<p role="status">Место ' . (int) $args['rank'] . ' отсутствует в этой выборке.</p>' : '';
		if ( ! $view['rows'] ) {
			return self::empty_state( $args, $total, $pages, $notice );
		}
		$rated      = ! empty( $view['board']['rated'] );
		$final      = ! empty( $view['board']['final'] );
		$has_days   = ! isset( $view['days'] ) || ! is_array( $view['days'] ) || count( $view['days'] ) >= 2;
		$show_delta = ! $final;
		$rating     = array(
			'arena'            => 'Ср. побед',
			'undergroundarena' => 'Очки',
		);
		$html       = '<div class="lb-table-wrap"><table><caption>' . esc_html( self::caption( $args, $view, $total, $final ) ) . '</caption>'
			. '<thead><tr><th scope="col">Место</th><th scope="col">Игрок</th>'
			. ( $rated ? '<th scope="col">' . esc_html( $rating[ $args['mode'] ] ?? 'Рейтинг' ) . '</th>' : '' )
			. ( $show_delta ? '<th scope="col">За сутки</th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $view['rows'] as $row ) {
			$rank   = (int) $row['rank'];
			$active = $args['rank'] === $rank || $args['player'] === $row['name'];
			$medal  = $rank >= 1 && $rank <= 3 ? ' class="lb-rank lb-rank--' . $rank . '"' : ' class="lb-rank"';
			$html  .= '<tr' . ( $active ? ' aria-current="true"' : '' ) . '><td' . $medal . '>' . $rank . '</td><th scope="row">'
				. self::link( array( 'player' => $row['name'] ) + $args, $row['name'] ) . '</th>'
				. ( $rated ? '<td>' . esc_html( (string) ( $row['rating'] ?? '—' ) ) . '</td>' : '' )
				. ( $show_delta ? self::delta_cell( $row, $has_days ) : '' ) . '</tr>';
		}
		return $notice . $html . '</tbody></table></div>' . self::pager( $args, $total );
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
		$count    = self::number( $total ) . ' ' . self::plural( $total, 'игрок', 'игрока', 'игроков' );
		$parts    = array( $info . ' ' . $date );
		if ( '' !== $args['q'] ) {
			$parts[] = 'по запросу «' . (string) $args['q'] . '»: ' . $count;
		} else {
			$parts[] = $count;
		}
		if ( ! empty( $view['snapshot']['truncated'] ) ) {
			$parts[] = 'показана часть таблицы';
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Distinguish unavailable previous-day data from genuine zero movement.
	 *
	 * @param array<string,mixed> $row      Leaderboard row.
	 * @param bool                $has_days Whether a prior snapshot day exists.
	 */
	private static function delta_cell( array $row, bool $has_days ): string {
		$delta = $has_days && isset( $row['previous_rank'] ) ? (int) $row['previous_rank'] - (int) $row['rank'] : null;
		if ( null === $delta ) {
			return '<td class="lb-delta lb-delta--na" title="Нет данных за прошлые сутки" aria-label="Нет данных за прошлые сутки">—</td>';
		}
		if ( 0 === $delta ) {
			return '<td class="lb-delta lb-delta--same" title="Без изменений за сутки" aria-label="Без изменений за сутки">0</td>';
		}
		$class = $delta > 0 ? 'lb-delta--up' : 'lb-delta--down';
		$text  = ( $delta > 0 ? '+' : '' ) . $delta;
		return '<td class="lb-delta ' . $class . '">' . esc_html( $text ) . '</td>';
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
				return $notice . '<p class="lb-empty-links">' . self::link( $clean, 'К первой странице' ) . ' '
					. self::link( array( 'page' => $pages ) + $clean, 'К последней странице (' . $pages . ')' ) . '</p>';
			}
			return $notice;
		}
		if ( $total > 0 && $pages > 0 && (int) $args['page'] > $pages ) {
			$base = '' !== $args['q'] ? array( 'q' => $args['q'] ) + $clean : $clean;
			return '<p role="status">Страница ' . (int) $args['page'] . ' вне диапазона (всего ' . $pages . ').</p>'
				. '<p class="lb-empty-links">' . self::link( $base, 'К первой странице' ) . ' '
				. self::link( array( 'page' => $pages ) + $base, 'К последней странице (' . $pages . ')' ) . '</p>';
		}
		if ( '' !== $args['q'] ) {
			return '<p role="status">По запросу «' . esc_html( (string) $args['q'] ) . '» в этом режиме и регионе игроков не найдено.</p>'
				. '<p class="lb-empty-links">' . self::link( $clean, 'Показать всю таблицу' ) . '</p>';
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
			$parts[] = self::link( array( 'page' => 1 ) + $args, '1', 'aria-label="Первая страница"' );
		}
		if ( $page > 1 ) {
			$parts[] = self::link( array( 'page' => $page - 1 ) + $args, 'Назад' );
		}
		$parts[] = '<span class="lb-pager__current" aria-current="page">' . $page . ' из ' . $pages . '</span>';
		if ( $page < $pages ) {
			$parts[] = self::link( array( 'page' => $page + 1 ) + $args, 'Далее' );
		}
		if ( $page < $pages - 1 ) {
			$parts[] = self::link( array( 'page' => $pages ) + $args, (string) $pages, 'aria-label="Последняя страница"' );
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
				$links[] = self::link( array( 'rank' => $item['rank'] ) + $base, $text, $current );
			}
		}
		return $links ? '<nav class="lb-strip" aria-label="Пороги рейтинга"><strong>Пороги</strong>' . implode( ' ', $links ) . '</nav>' : '';
	}

	/**
	 * List suggestions from all regions, preserving search context and surfacing active positions.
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
			$label   = $name . ' · ' . $region
				. ( $active ? ' · ' . HS_Leaderboards_Data::MODES[ $active['mode'] ] . ' №' . $active['rank'] : '' );
			$links[] = self::link( $target, $label );
		}
		return $links ? '<nav class="lb-strip" aria-label="Игроки во всех регионах"><strong>Игроки во всех регионах</strong>' . implode( ' ', $links ) . '</nav>' : '';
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

	/**
	 * Group player results by season, prioritizing the currently selected mode and season.
	 *
	 * @param array<string,int|string> $args    Selection.
	 * @param array<mixed>             $profile Career from the public API.
	 */
	public static function profile( array $args, array $profile ): string {
		$back_label = '' !== $args['q'] ? 'К результатам' : 'К таблице';
		$close      = self::link( array( 'player' => '' ) + $args, $back_label, 'class="lb-profile__back"' );
		$heading    = esc_html( (string) $args['player'] . ' · ' . (string) $args['region'] );
		if ( empty( $profile['seasons'] ) || ! is_array( $profile['seasons'] ) ) {
			return '<section class="lb-profile"><div class="lb-profile__head"><h2>' . $heading . '</h2><div class="lb-profile__actions">'
				. $close . '</div></div><p>История игрока в этом регионе недоступна.</p></section>';
		}
		$html = '<section class="lb-profile"><div class="lb-profile__head"><h2>' . $heading . '</h2><div class="lb-profile__actions">'
			. $close . ' <button type="button" data-remember="' . esc_attr( (string) $args['player'] ) . '">Запомнить ник</button></div></div>';
		if ( ! empty( $profile['shared_name'] ) ) {
			$html .= '<p class="lb-profile__note">Этот ник используют несколько игроков.</p>';
		}
		$items = self::sort_seasons( $profile['seasons'], (string) $args['mode'], (int) $args['season'] );
		$shown = array_slice( $items, 0, self::PROFILE_VISIBLE );
		$rest  = array_slice( $items, self::PROFILE_VISIBLE, 100 - self::PROFILE_VISIBLE );
		foreach ( $shown as $item ) {
			$html .= self::season_details( $args, $item );
		}
		if ( $rest ) {
			$html .= '<details class="lb-profile__more"><summary>Другие сезоны (' . count( $rest ) . ')</summary>';
			foreach ( $rest as $item ) {
				$html .= self::season_details( $args, $item );
			}
			$html .= '</details>';
		}
		return $html . '</section>';
	}

	/**
	 * Order player seasons so the viewed mode and season appear first, newest to oldest.
	 *
	 * @param array<mixed> $seasons        Raw season records.
	 * @param string       $active_mode    Viewed mode.
	 * @param int          $active_season  Viewed season ID (0 for latest).
	 * @return array<int,array<string,mixed>>
	 */
	private static function sort_seasons( array $seasons, string $active_mode, int $active_season ): array {
		$mode_order = array_flip( array_keys( HS_Leaderboards_Data::MODES ) );
		$valid      = array();
		foreach ( $seasons as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$mode = $item['mode'] ?? null;
			if ( is_string( $mode ) && isset( HS_Leaderboards_Data::MODES[ $mode ] ) && is_int( $item['last_rank'] ?? null ) && is_int( $item['season_id'] ?? null ) ) {
				$valid[] = $item;
			}
		}
		usort(
			$valid,
			static function ( array $a, array $b ) use ( $active_mode, $active_season, $mode_order ): int {
				$a_exact = $active_season > 0 && $a['mode'] === $active_mode && $a['season_id'] === $active_season ? 0 : 1;
				$b_exact = $active_season > 0 && $b['mode'] === $active_mode && $b['season_id'] === $active_season ? 0 : 1;
				if ( $a_exact !== $b_exact ) {
					return $a_exact <=> $b_exact;
				}
				$a_mode = $a['mode'] === $active_mode ? -1 : ( $mode_order[ $a['mode'] ] ?? 99 );
				$b_mode = $b['mode'] === $active_mode ? -1 : ( $mode_order[ $b['mode'] ] ?? 99 );
				if ( $a_mode !== $b_mode ) {
					return $a_mode <=> $b_mode;
				}
				return $b['season_id'] <=> $a['season_id'];
			}
		);
		return $valid;
	}

	/**
	 * Render one collapsible season block inside a player profile.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<string,mixed>      $item Season entry.
	 */
	private static function season_details( array $args, array $item ): string {
		$mode  = (string) $item['mode'];
		$sid   = (int) $item['season_id'];
		$rank  = (int) $item['last_rank'];
		$label = HS_Leaderboards_Data::MODES[ $mode ] . ' · сезон ' . $sid . ' · место ' . $rank;
		$html  = '<details><summary>' . esc_html( $label ) . '</summary>';
		$can   = $rank > 0 && $rank <= 50000
			&& ( $item['in_latest_snapshot'] ?? true )
			&& HS_Leaderboards_Data::has_season( $mode, (string) $args['region'], $sid );
		if ( $can ) {
			$link  = array(
				'mode'   => $mode,
				'region' => $args['region'],
				'season' => $sid,
				'rank'   => $rank,
			);
			$html .= '<p class="lb-profile__jump">' . self::link( $link, 'К месту в таблице' ) . '</p>';
		}
		$meta = array();
		if ( is_int( $item['best_rank'] ?? null ) && $item['best_rank'] > 0 ) {
			$meta[] = 'Лучшее место за сезон — №' . (int) $item['best_rank'];
		}
		if ( is_numeric( $item['peak_rating'] ?? null ) ) {
			$meta[] = 'Пик рейтинга — ' . $item['peak_rating'];
		}
		if ( $meta ) {
			$html .= '<p>' . esc_html( implode( ' · ', $meta ) ) . '</p>';
		}
		return $html . self::history( $item ) . '</details>';
	}

	/**
	 * Display daily rank and rating values.
	 *
	 * @param array<string,mixed> $item Daily positions.
	 */
	private static function history( array $item ): string {
		$ranks  = array();
		$series = $item['series'] ?? null;
		$html   = '';
		foreach ( is_array( $series ) ? array_slice( $series, -180 ) : array() as $day ) {
			if ( is_string( $day['day'] ?? null ) && is_int( $day['rank'] ?? null ) ) {
				$ranks[] = $day['rank'];
				$html   .= '<li>' . esc_html( $day['day'] ) . ' · №' . (int) $day['rank']
					. ( is_numeric( $day['rating'] ?? null ) ? ' · ' . esc_html( (string) $day['rating'] ) : '' ) . '</li>';
			}
		}
		return $html ? self::chart( $ranks ) . '<ul>' . $html . '</ul>' : '';
	}

	/**
	 * Better positions are higher. The ordered values remain available below.
	 *
	 * @param int[] $ranks Published ranks in timeline order.
	 */
	private static function chart( array $ranks ): string {
		$last = count( $ranks ) - 1;
		if ( empty( $ranks ) || $last < 1 ) {
			return '';
		}
		$best   = min( $ranks );
		$range  = max( 1, max( $ranks ) - $best );
		$points = array();
		foreach ( $ranks as $index => $rank ) {
			$points[] = round( 300 * $index / $last ) . ',' . ( 4 + round( 72 * ( $rank - $best ) / $range ) );
		}
		return '<p>За показанный период · №' . (int) $ranks[0] . ' → №' . (int) $ranks[ $last ] . '</p>'
			. '<svg role="img" aria-label="Динамика места" viewBox="0 0 300 80" width="300" height="80">'
			. '<polyline fill="none" stroke="currentColor" stroke-width="2" points="' . esc_attr( implode( ' ', $points ) ) . '"/></svg>';
	}
}
