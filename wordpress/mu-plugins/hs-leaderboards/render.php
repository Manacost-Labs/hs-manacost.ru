<?php
/**
 * Server-rendered leaderboard and interactive fragments.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** Board links preserve the selection in normal browser history. */
final class HS_Leaderboards_Render {
	/**
	 * Build a compact shareable link.
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	private static function url( array $args ): string {
		$values = array_diff_assoc( $args, HS_Leaderboards_Data::selection( array() ) );
		return HS_Leaderboards_Page::PATH . ( $values ? '?' . http_build_query( $values, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Render an accessible link with soft navigation.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param string                   $text Label.
	 */
	private static function link( array $args, string $text ): string {
		return '<a data-hs-soft href="' . esc_url( self::url( $args ) ) . '">' . esc_html( $text ) . '</a>';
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
	 * @param array<string,int|string> $args Selection.
	 * @param array<int,int>           $seasons Available seasons.
	 */
	private static function controls( array $args, array $seasons ): string {
		$base = array(
			'mode'   => $args['mode'],
			'region' => $args['region'],
		);
		$html = '<div class="lb-controls" data-hs-swap-scale>';
		foreach ( array(
			'mode'   => HS_Leaderboards_Data::MODES,
			'region' => HS_Leaderboards_Data::REGIONS,
		) as $key => $labels ) {
			$options = array();
			foreach ( $labels as $value => $label ) {
				$options[ $value ] = array( $label, self::url( array( $key => $value ) + $base ) );
			}
			$html .= HS_Tool_Controls::filter( $key, 'mode' === $key ? 'Режим' : 'Регион', $options, (string) $args[ $key ] );
		}
		$html .= '</div>';
		if ( ! $seasons ) {
			return $html;
		}
		$html  .= '<form method="get" action="/leaderboards/"><input type="hidden" name="mode" value="' . esc_attr( (string) $args['mode'] ) . '">'
			. '<input type="hidden" name="region" value="' . esc_attr( (string) $args['region'] ) . '"><label>Сезон<select name="season">';
		$active = $args['season'] ? $args['season'] : max( $seasons );
		foreach ( $seasons as $id ) {
			$html .= '<option value="' . (int) $id . '"' . selected( $active, $id, false ) . '>' . (int) $id . '</option>';
		}
		return $html . '</select></label><label>Ник игрока<input type="search" maxlength="32" name="q" value="' . esc_attr( (string) $args['q'] ) . '"></label>'
			. '<label>Место<input type="number" min="1" max="50000" name="rank" value="' . esc_attr( (string) ( $args['rank'] ? $args['rank'] : '' ) ) . '"></label>'
			. '<button type="submit">Показать</button>' . self::link( $base, 'Сбросить' ) . '</form>';
	}

	/**
	 * Display the selected board and its pager.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<string,mixed>      $view Validated table.
	 */
	public static function table( array $args, array $view ): string {
		$missing = $args['rank'] && ! in_array( $args['rank'], array_column( $view['rows'], 'rank' ), true );
		$notice  = $missing ? '<p role="status">Место ' . (int) $args['rank'] . ' отсутствует в этой выборке.</p>' : '';
		if ( ! $view['rows'] ) {
			return $notice ? $notice : '<p role="status">Нет игроков для этой выборки.</p>';
		}
		$rated  = ! empty( $view['board']['rated'] );
		$rating = array(
			'arena'            => 'Ср. побед',
			'undergroundarena' => 'Очки',
		);
		$date   = gmdate( 'd.m.Y', (int) strtotime( $view['snapshot']['captured_at'] ) );
		$info   = ! empty( $view['board']['final'] ) ? 'Итоги' : 'Данные на';
		$html   = '<table><caption>' . esc_html( $info . ' ' . $date ) . ' · ' . (int) $view['total'] . ' игроков'
			. ( ! empty( $view['snapshot']['truncated'] ) ? ' · показана часть таблицы' : '' ) . '</caption>'
			. '<thead><tr><th scope="col">Место</th><th scope="col">Игрок</th>'
			. ( $rated ? '<th scope="col">' . esc_html( $rating[ $args['mode'] ] ?? 'Рейтинг' ) . '</th>' : '' )
			. '<th scope="col">За сутки</th></tr></thead><tbody>';
		foreach ( $view['rows'] as $row ) {
			$delta  = isset( $row['previous_rank'] ) ? $row['previous_rank'] - $row['rank'] : null;
			$change = null === $delta ? '—' : ( $delta > 0 ? '+' : '' ) . $delta;
			$active = $args['rank'] === $row['rank'] || $args['player'] === $row['name'];
			$html  .= '<tr' . ( $active ? ' aria-current="true"' : '' ) . '><td>' . (int) $row['rank'] . '</td><th scope="row">'
				. self::link( array( 'player' => $row['name'] ) + $args, $row['name'] ) . '</th>'
				. ( $rated ? '<td>' . esc_html( (string) ( $row['rating'] ?? '—' ) ) . '</td>' : '' ) . '<td>' . esc_html( $change ) . '</td></tr>';
		}
		return $notice . $html . '</tbody></table>' . self::pager( $args, (int) $view['total'] );
	}

	/**
	 * Page links retain the active search but clear a specific row.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param int                      $total Result count.
	 */
	private static function pager( array $args, int $total ): string {
		$pages = min( 1000, (int) ceil( $total / HS_Leaderboards_Data::SIZE ) );
		if ( $pages < 2 ) {
			return '';
		}
		$page = (int) $args['page'];
		unset( $args['player'], $args['rank'] );
		return '<nav aria-label="Страницы рейтинга">'
			. ( $page > 1 ? self::link( array( 'page' => $page - 1 ) + $args, 'Назад' ) : '' )
			. '<span>' . $page . ' из ' . $pages . '</span>'
			. ( $page < $pages ? self::link( array( 'page' => $page + 1 ) + $args, 'Далее' ) : '' ) . '</nav>';
	}

	/**
	 * Link to published ranking thresholds.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<mixed>             $stats Statistics.
	 */
	public static function summary( array $args, array $stats ): string {
		$links = array();
		foreach ( is_array( $stats['thresholds'] ?? null ) ? $stats['thresholds'] : array() as $item ) {
			if ( ! empty( $item['reached'] ) && in_array( $item['rank'] ?? null, array( 100, 1000, 5000 ), true ) ) {
				$text    = 'Топ-' . $item['rank'] . ( is_numeric( $item['rating'] ?? null ) ? ' · ' . $item['rating'] : '' );
				$links[] = self::link( array( 'rank' => $item['rank'] ) + $args, $text );
			}
		}
		return $links ? '<nav aria-label="Пороги рейтинга">' . implode( ' ', $links ) . '</nav>' : '';
	}

	/**
	 * List suggestions from all regions.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<mixed>             $hits Matches across all regions.
	 */
	public static function hits( array $args, array $hits ): string {
		$links = array();
		foreach ( array_slice( $hits, 0, 8 ) as $hit ) {
			$name   = HS_Leaderboards_Data::name( $hit['name'] ?? null );
			$region = $hit['region'] ?? null;
			if ( '' !== $name && is_string( $region ) && isset( HS_Leaderboards_Data::REGIONS[ $region ] ) ) {
				$links[] = self::link(
					array(
						'player' => $name,
						'region' => $region,
						'mode'   => $args['mode'],
					),
					$name . ' · ' . $region
				);
			}
		}
		return $links ? '<nav aria-label="Игроки во всех регионах">' . implode( ' ', $links ) . '</nav>' : '';
	}

	/**
	 * Group player results by season.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<mixed>             $profile Career from the public API.
	 */
	public static function profile( array $args, array $profile ): string {
		$close = self::link( array( 'player' => '' ) + $args, 'Закрыть' );
		if ( empty( $profile['seasons'] ) || ! is_array( $profile['seasons'] ) ) {
			return '<p>История игрока недоступна. ' . $close . '</p>';
		}
		$html = '<section><h2>' . esc_html( (string) $args['player'] ) . ' · ' . esc_html( (string) $args['region'] ) . '</h2>' . $close
			. ' <button type="button" data-remember="' . esc_attr( (string) $args['player'] ) . '">Запомнить ник</button>';
		if ( ! empty( $profile['shared_name'] ) ) {
			$html .= '<p>Этот ник используют несколько игроков.</p>';
		}
		foreach ( array_slice( $profile['seasons'], 0, 100 ) as $item ) {
			$mode = $item['mode'] ?? null;
			if ( ! is_string( $mode ) || ! isset( HS_Leaderboards_Data::MODES[ $mode ] ) || ! is_int( $item['last_rank'] ?? null ) || ! is_int( $item['season_id'] ?? null ) ) {
				continue;
			}
			$link  = array(
				'mode'   => $mode,
				'region' => $args['region'],
				'season' => $item['season_id'],
				'rank'   => $item['last_rank'],
			);
			$label = HS_Leaderboards_Data::MODES[ $mode ] . ' · сезон ' . $item['season_id'] . ' · место ' . $item['last_rank'];
			$html .= '<details><summary>' . esc_html( $label ) . '</summary>';
			if ( $item['last_rank'] > 0 && $item['last_rank'] <= 50000 ) {
				$html .= self::link( $link, 'К месту в таблице' );
			}
			if ( is_int( $item['best_rank'] ?? null ) && $item['best_rank'] > 0 ) {
				$html .= '<p>Лучшее место за сезон — №' . (int) $item['best_rank'] . '</p>';
			}
			$html .= self::history( $item ) . '</details>';
		}
		return $html . '</section>';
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
