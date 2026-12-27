<?php
/**
 * Directory, streamer profiles, charts and playable decks.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** Server-rendered controls and results. */
final class HS_Streamers_Render extends HS_Archetypes_Render_Parts {
	/**
	 * Compose the masthead and the responsive results.
	 *
	 * @param array<string,mixed>  $view Snapshot projection.
	 * @param array<string,string> $args Selection.
	 */
	public static function page( array $view, array $args ): string {
		$profile = $view['profile'];
		$title   = $profile['name'] ?? 'Стримеры Hearthstone';
		$desc    = self::masthead_desc( $view );
		$head    = self::section_head( $title, 'brann', HS_Streamers_Seo::trail(), $desc );
		if ( $profile ) {
			$summary = is_array( $view['summary'] ?? null ) ? $view['summary'] : array();
			$context = array(
				'stored' => (int) ( $summary['stored'] ?? 0 ),
				'total'  => (int) ( $profile['total'] ?? 0 ),
			);
			$html    = self::profile( $view )
				. self::controls( $args, true )
				. self::sample_summary( $view, $args )
				. HS_Streamers_Charts::render( $view['filtered'] ?? array(), $args, $context )
				. self::week( $view['week'] );
		} else {
			$html = self::broadcasts( $view )
				. self::controls( $args, false, $view )
				. self::directory_status( $view, $args );
		}
		if ( ! $view['rows'] ) {
			$html .= self::empty_state( $view, $args );
		} elseif ( $profile ) {
			$html .= self::feed( $view['rows'], (int) $view['total'] );
		} else {
			$html .= '<div class="hs-stream-grid">';
			foreach ( $view['rows'] as $player ) {
				$html .= self::card( $player );
			}
			$html .= '</div>';
		}
		$html .= self::pager( $view, $args );
		if ( ! $profile ) {
			$html .= self::directory_index_script( $view );
		}
		$html  = HS_Tool_Controls::players( 'streamers' ) . $html;
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main class="hs-tools" id="hs-streamers" data-expires="' . (int) $view['expires'] . '" data-base="' . esc_url( home_url( HS_Streamers_Page::BASE ) ) . '">' . $html . '</main></div></div></div></div>';
		return HS_Soft_Nav::region( 'streamers', $head . $frame );
	}

	/**
	 * Build one concise masthead subtitle reflecting actual data scope and freshness.
	 *
	 * @param array<string,mixed> $view Snapshot projection.
	 */
	private static function masthead_desc( array $view ): string {
		if ( ! empty( $view['profile'] ) ) {
			$desc  = 'Профиль стримера: графики, соцсети и колоды со стримов';
			$stamp = ! empty( $view['history_fetched'] ) ? (int) $view['history_fetched'] : (int) ( $view['fetched'] ?? 0 );
			if ( $stamp > 0 ) {
				$label = ! empty( $view['history_fetched'] ) ? 'История на ' : 'Каталог на ';
				$desc .= ' · ' . $label . wp_date( 'd.m.Y, H:i', $stamp );
			}
			return $desc;
		}
		$desc  = 'Эфиры, профили и колоды стримеров за 30 дней';
		$count = (int) ( $view['directory_count'] ?? 0 );
		if ( $count > 0 ) {
			$desc .= ' · ' . self::number( $count ) . ' ' . self::plural( $count, 'стример', 'стримера', 'стримеров' );
		}
		if ( ! empty( $view['fetched'] ) ) {
			$desc .= ' · Данные на ' . wp_date( 'd.m.Y, H:i', (int) $view['fetched'] );
		}
		return $desc;
	}

	/**
	 * Render an honest empty state with a direct reset link when filters or search hide results.
	 *
	 * @param array<string,mixed>  $view Snapshot projection.
	 * @param array<string,string> $args Active filters.
	 */
	private static function empty_state( array $view, array $args ): string {
		if ( empty( $view['fetched'] ) && empty( $view['history_fetched'] ) ) {
			return '<p class="hs-stream-empty" role="status">Данные временно недоступны.</p>';
		}
		$has_filter = array() !== array_diff_key( $args, array( 'pg' => true ) );
		$reset      = $has_filter
			? ' <a class="hs-stream-reset" href="' . esc_url( HS_Streamers_Page::url( array() ) ) . '" data-hs-soft>Сбросить фильтры</a>'
			: '';
		return '<p class="hs-stream-empty" role="status">Ничего не найдено. Измените фильтры.' . $reset . '</p>';
	}

	/**
	 * Embed compact full-directory JSON for instant local search without extra network requests.
	 *
	 * @param array<string,mixed> $view Directory view.
	 */
	private static function directory_index_script( array $view ): string {
		$items = is_array( $view['directory_index'] ?? null ) ? $view['directory_index'] : array();
		if ( array() === $items ) {
			return '';
		}
		$json = wp_json_encode(
			$items,
			JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		return is_string( $json ) ? '<script type="application/json" id="hs-streamers-dir-index">' . $json . '</script>' : '';
	}

	/**
	 * Summarize active directory search/filter results count above the grid.
	 *
	 * @param array<string,mixed>  $view Directory view.
	 * @param array<string,string> $args Active filters.
	 */
	private static function directory_status( array $view, array $args ): string {
		$active = array_diff_key( $args, array( 'pg' => true ) );
		if ( array() === $active || empty( $view['rows'] ) ) {
			return '';
		}
		$found = (int) $view['total'];
		$all   = (int) ( $view['directory_count'] ?? $found );
		$text  = 'Найдено ' . self::number( $found ) . ' из ' . self::number( $all ) . ' ' . self::plural( $all, 'стримера', 'стримеров', 'стримеров' );
		if ( ! empty( $args['q'] ) ) {
			$text .= ' по запросу «' . $args['q'] . '»';
		}
		return '<p class="hs-stream-dir-status" role="status">' . esc_html( $text )
			. ' · <a class="hs-stream-reset" href="' . esc_url( HS_Streamers_Page::url( array() ) ) . '" data-hs-soft>Сбросить</a></p>';
	}

	/**
	 * Distinguish no broadcasts from an unavailable observation and link known streamers to profiles.
	 *
	 * @param array<string,mixed> $view Directory.
	 */
	private static function broadcasts( array $view ): string {
		if ( ! $view['live'] ) {
			return '<p class="hs-stream-live-note">' . ( $view['expires'] <= time() ? 'Сведения об эфирах временно недоступны.' : 'Сейчас нет трансляций.' ) . '</p>';
		}
		$by_login = is_array( $view['by_login'] ?? null ) ? $view['by_login'] : array();
		$html     = '<details class="hs-stream-live-box" data-stream-live><summary>Сейчас в эфире · ' . count( $view['live'] ) . '</summary><div class="hs-stream-live-grid">';
		foreach ( $view['live'] as $login => $channel ) {
			$meta_parts = array();
			if ( null !== ( $channel['viewers'] ?? null ) ) {
				$viewers      = (int) $channel['viewers'];
				$meta_parts[] = self::number( $viewers ) . ' ' . self::plural( $viewers, 'зритель', 'зрителя', 'зрителей' );
			}
			if ( '' !== (string) ( $channel['mode'] ?? '' ) ) {
				$meta_parts[] = (string) $channel['mode'];
			}
			$meta   = implode( ' · ', $meta_parts );
			$twitch = 'https://www.twitch.tv/' . $login;
			$slug   = $by_login[ (string) $login ] ?? '';
			$html  .= '<div class="hs-stream-live-item">';
			$html  .= '<div class="hs-stream-live-item__head"><strong>'
				. ( '' !== $slug
					? '<a href="' . esc_url( home_url( HS_Streamers_Page::path( $slug ) ) ) . '">' . esc_html( $channel['name'] ) . '</a>'
					: esc_html( $channel['name'] ) )
				. '</strong><a class="hs-stream-live-item__watch" rel="nofollow noopener noreferrer" href="' . esc_url( $twitch ) . '">Twitch</a></div>';
			if ( '' !== $meta ) {
				$html .= '<div class="hs-stream-live-item__meta">' . esc_html( $meta ) . '</div>';
			}
			if ( '' !== (string) ( $channel['title'] ?? '' ) ) {
				$html .= '<p class="hs-stream-live-item__title">' . esc_html( (string) $channel['title'] ) . '</p>';
			}
			$html .= '</div>';
		}
		return $html . '</div></details>';
	}

	/**
	 * Retain compatible filters when switching selections.
	 *
	 * @param array<string,string> $args   Selection.
	 * @param bool                 $detail Profile page.
	 * @param array<string,mixed>  $view   Optional view context.
	 */
	private static function controls( array $args, bool $detail, array $view = array() ): string {
		unset( $args['pg'] );
		$html = '<div class="hs-stream-controls">';
		if ( ! $detail ) {
			$html .= self::search_form( $args, (int) ( $view['directory_count'] ?? 0 ) );
			$html .= self::choices(
				$args,
				'sort',
				'Сортировка',
				array(
					''     => 'По активности',
					'rank' => 'По рангу',
				)
			)
				. self::choices(
					$args,
					'language',
					'Язык',
					array(
						''   => 'Все',
						'ru' => 'Русский',
					)
				)
				. self::choices(
					$args,
					'live',
					'Каналы',
					array(
						''  => 'Все',
						'1' => 'В эфире',
					)
				);
		}
		$modes = array();
		foreach ( array( 'standard', 'wild' ) as $format ) {
			$modes[ $format ] = HS_Streamers_Page::url( array( 'format' => $format ) + $args );
		}
		$all   = empty( $args['format'] ) ? ' aria-current="true"' : '';
		$links = '<li><a href="' . esc_url( HS_Streamers_Page::url( array( 'format' => '' ) + $args ) ) . '"' . $all . '>Все</a></li>';
		$html .= HS_Tool_Controls::nav( 'format', 'Формат', $links . HS_Tool_Controls::modes( $modes, $args['format'] ?? '', false, 'true' ) );
		$items = '';
		foreach ( array( '' => 'Все' ) + HS_Archetypes_Data::CLASSES as $hero => $label ) {
			$selected = ( $args['class'] ?? '' ) === $hero ? ' aria-current="true"' : '';
			$url      = HS_Streamers_Page::url( array( 'class' => $hero ) + $args );
			$items   .= '<li><a href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '"' . $selected . '>' . ( $hero ? self::crest( $hero, 30 ) : 'Все' ) . '</a></li>';
		}
		return $html . HS_Tool_Controls::nav( 'class', 'Класс', $items ) . '</div>';
	}

	/**
	 * Render prominent directory name search with progressive-enhancement instant suggestions container.
	 *
	 * @param array<string,string> $args            Active filters.
	 * @param int                  $directory_count Total streamers in local index.
	 */
	private static function search_form( array $args, int $directory_count ): string {
		$hint  = $directory_count > 0
			? 'Поиск среди ' . self::number( $directory_count ) . ' стримеров'
			: 'Ник или канал Twitch';
		$html  = '<form class="hs-stream-search" role="search" method="get" action="' . esc_url( home_url( HS_Streamers_Page::BASE ) ) . '">';
		$html .= '<div class="hs-stream-search__row"><label for="hs-stream-q">Поиск стримера</label>'
			. '<input id="hs-stream-q" type="search" maxlength="64" autocomplete="off" spellcheck="false" name="q"'
			. ' placeholder="' . esc_attr( $hint ) . '" value="' . esc_attr( $args['q'] ?? '' ) . '"'
			. ' aria-controls="hs-stream-search-hits" aria-expanded="false">';
		foreach ( $args as $key => $value ) {
			if ( 'q' !== $key ) {
				$html .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
			}
		}
		$html .= '<button class="td-btn td-btn-md" type="submit">Найти</button>';
		if ( ! empty( $args['q'] ) ) {
			$clear_url = HS_Streamers_Page::url( array_diff_key( $args, array( 'q' => true ) ) );
			$html     .= '<a class="hs-stream-reset" href="' . esc_url( $clear_url ) . '" data-hs-soft>Очистить</a>';
		}
		$html .= '</div><div class="hs-stream-search__panel" id="hs-stream-search-hits" hidden>'
			. '<p class="hs-stream-search__status" role="status" aria-live="polite"></p>'
			. '<ul class="hs-stream-search__list" role="listbox" aria-label="Стримеры по запросу"></ul></div></form>';
		return $html;
	}

	/**
	 * Build the linked options for a single filter.
	 *
	 * @param array<string,string>    $args Selection.
	 * @param string                  $key Filter.
	 * @param string                  $label Label.
	 * @param array<array-key,string> $values Choices.
	 */
	private static function choices( array $args, string $key, string $label, array $values ): string {
		$options = array();
		foreach ( $values as $value => $name ) {
			$options[ $value ] = array( $name, HS_Streamers_Page::url( array( $key => (string) $value ) + $args ) );
		}
		return HS_Tool_Controls::filter( $key, $label, $options, $args[ $key ] ?? '', 'true' );
	}

	/**
	 * Render standalone streamer profile overview with confirmed facts and real social links.
	 *
	 * @param array<string,mixed> $view Profile view.
	 */
	private static function profile( array $view ): string {
		$player  = $view['profile'];
		$summary = is_array( $view['summary'] ?? null ) ? $view['summary'] : array();
		$socials = HS_Streamers_Data::social_links( $player );
		$html    = '<section class="hs-stream-profile" aria-label="Профиль стримера"><div class="hs-stream-profile__head">';
		$html   .= self::avatar_markup( $player, 64 );
		$html   .= '<div class="hs-stream-profile__main">';
		if ( ! empty( $player['live'] ) ) {
			$twitch  = $socials['twitch'] ?? ( 'https://www.twitch.tv/' . $player['slug'] );
			$viewers = null !== ( $player['live']['viewers'] ?? null )
				? ' · ' . self::number( (int) $player['live']['viewers'] ) . ' ' . self::plural( (int) $player['live']['viewers'], 'зритель', 'зрителя', 'зрителей' )
				: '';
			$stream  = '' !== (string) ( $player['live']['title'] ?? '' ) ? ' · ' . (string) $player['live']['title'] : '';
			$html   .= '<p class="hs-stream-live-bar" data-stream-live><a rel="nofollow noopener noreferrer" href="' . esc_url( $twitch ) . '">В эфире на Twitch' . esc_html( $viewers . $stream ) . '</a></p>';
		}
		if ( '' !== (string) ( $player['description'] ?? '' ) ) {
			$html .= '<p class="hs-stream-profile__bio">' . esc_html( (string) $player['description'] ) . '</p>';
		}
		$html .= self::profile_stats( $player, $summary );
		$html .= self::freshness_note( $view, $player, $summary );
		$html .= '</div></div>';
		$html .= self::socials_nav( $socials );
		return $html . '</section>';
	}

	/**
	 * Render strictly scoped profile metrics list.
	 *
	 * @param array<string,mixed> $player  Channel data.
	 * @param array<string,mixed> $summary Saved-decks summary.
	 */
	private static function profile_stats( array $player, array $summary ): string {
		$stored = (int) ( $summary['stored'] ?? 0 );
		$total  = max( $stored, (int) ( $player['total'] ?? 0 ) );
		$items  = array(
			$stored < $total
				? array( 'Сохранено колод', self::number( $stored ) . ' из ' . self::number( $total ) )
				: array( 'Колод', self::number( $stored ) ),
		);
		if ( null !== ( $player['followers'] ?? null ) ) {
			$items[] = array( 'Подписчиков', self::number( (int) $player['followers'] ) );
		}
		$items[] = self::rank_stat_item( $summary, $player );
		$items[] = self::winrate_stat_item( $summary );
		$played  = (int) ( $summary['last_played'] ?? ( $player['last_played'] ?? 0 ) );
		if ( $played > 0 ) {
			$items[] = array( 'Последняя игра', (string) wp_date( 'd.m.Y', $played ) );
		}
		return self::stats_dl( $items );
	}

	/**
	 * Format confirmed Legend rank metric with explicit scope when 30-day window rank differs.
	 *
	 * @param array<string,mixed> $summary Saved-decks summary.
	 * @param array<string,mixed> $player  Optional channel record for 30-day window rank.
	 * @return array{0:string,1:string}
	 */
	private static function rank_stat_item( array $summary, array $player = array() ): array {
		$deck_best   = is_int( $summary['best'] ?? null ) ? $summary['best'] : null;
		$window_best = is_int( $player['best'] ?? null ) ? $player['best'] : null;
		if ( null !== $deck_best ) {
			$val = 'Легенда #' . $deck_best;
			if ( null !== $window_best && $window_best < $deck_best ) {
				$val .= ' (30 дн.: #' . $window_best . ')';
			}
			return array( 'Лучший ранг', $val );
		}
		if ( null !== $window_best ) {
			return array( 'Лучший ранг (30 дн.)', 'Легенда #' . $window_best );
		}
		return array( 'Лучший ранг', 'Нет данных' );
	}

	/**
	 * Format confirmed winrate metric with exact games and record-coverage count.
	 *
	 * @param array<string,mixed> $summary Deck slice summary.
	 * @return array{0:string,1:string}
	 */
	private static function winrate_stat_item( array $summary ): array {
		$games = (int) ( $summary['games'] ?? 0 );
		if ( $games < 1 || null === ( $summary['winrate'] ?? null ) ) {
			return array( 'Винрейт', 'Нет данных' );
		}
		$value    = self::pct( (float) $summary['winrate'] ) . ' (' . self::number( $games ) . ' ' . self::plural( $games, 'игра', 'игры', 'игр' ) . ')';
		$recorded = (int) ( $summary['decks_with_record'] ?? 0 );
		$stored   = (int) ( $summary['stored'] ?? 0 );
		if ( $recorded > 0 && $recorded < $stored ) {
			$value .= ' · ' . $recorded . ' из ' . $stored . ' кол.';
		}
		return array( 'Винрейт', $value );
	}

	/**
	 * Render a horizontal definition list of metrics.
	 *
	 * @param list<array{0:string,1:string}> $items   Label/value pairs.
	 * @param string                         $classes Extra CSS classes.
	 */
	private static function stats_dl( array $items, string $classes = '' ): string {
		$html = '<dl class="hs-stream-stats' . ( '' !== $classes ? ' ' . esc_attr( $classes ) : '' ) . '">';
		foreach ( $items as list( $label, $value ) ) {
			$html .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		return $html . '</dl>';
	}

	/**
	 * Format a date range from first_played..last_played timestamps.
	 *
	 * @param array<string,mixed> $summary Deck summary.
	 */
	private static function period_text( array $summary ): string {
		$first = (int) ( $summary['first_played'] ?? 0 );
		$last  = (int) ( $summary['last_played'] ?? 0 );
		if ( $first <= 0 || $last <= 0 ) {
			return '';
		}
		$from = (string) wp_date( 'd.m.Y', $first );
		$to   = (string) wp_date( 'd.m.Y', $last );
		return $from === $to ? $to : $from . '–' . $to;
	}

	/**
	 * Explain exact sample coverage and snapshot freshness without hiding partial or stale history.
	 *
	 * @param array<string,mixed> $view    Profile view.
	 * @param array<string,mixed> $player  Channel data.
	 * @param array<string,mixed> $summary Saved-decks summary.
	 */
	private static function freshness_note( array $view, array $player, array $summary ): string {
		$stored = (int) ( $summary['stored'] ?? 0 );
		$total  = max( $stored, (int) ( $player['total'] ?? 0 ) );
		$period = self::period_text( $summary );
		$h_time = ! empty( $view['history_fetched'] ) ? (string) wp_date( 'd.m.Y, H:i', (int) $view['history_fetched'] ) : '';
		$text   = self::freshness_message( $view, $stored, $total, $period, $h_time );
		return '' !== $text ? '<p class="hs-stream-profile__sync-note">' . esc_html( $text ) . '</p>' : '';
	}

	/**
	 * Select the plain-text freshness description matching the current history state.
	 *
	 * @param array<string,mixed> $view   Profile view.
	 * @param int                 $stored Saved deck count.
	 * @param int                 $total  Total decks reported by provider.
	 * @param string              $period Human date range or empty.
	 * @param string              $h_time Formatted history sync timestamp or empty.
	 */
	private static function freshness_message( array $view, int $stored, int $total, string $period, string $h_time ): string {
		$span = '' !== $period ? ' (' . $period . ')' : '';
		if ( ! empty( $view['archived'] ) ) {
			return 'Стример не играл за последние 30 дней — показана сохранённая история (' . self::number( $stored ) . ' кол.'
				. ( '' !== $period ? ', ' . $period : '' ) . ')' . ( '' !== $h_time ? '. Обновлена ' . $h_time : '' ) . '.';
		}
		if ( empty( $view['history_loaded'] ) && $stored < $total ) {
			return 'Показаны последние ' . self::number( $stored ) . ' из ' . self::number( $total ) . ' колод из каталога'
				. $span . ' — полная история обновляется в фоне. Метрики и графики рассчитаны только по этим ' . self::number( $stored ) . ' колодам.';
		}
		if ( ! empty( $view['history_stale'] ) ) {
			$count_text = self::number( $stored ) . ( $stored < $total ? ' из ' . self::number( $total ) : '' );
			return 'История колод' . ( '' !== $h_time ? ' от ' . $h_time : '' ) . ' (' . $count_text . ' кол.'
				. ( '' !== $period ? ', ' . $period : '' ) . ') — свежее обновление в очереди. Метрики рассчитаны по сохранённым колодам.';
		}
		$parts = array_filter(
			array(
				'' !== $h_time ? 'История колод обновлена ' . $h_time : '',
				$stored < $total ? 'сохранено ' . self::number( $stored ) . ' из ' . self::number( $total ) . ' (часть без кода или дубли)' : '',
				'' !== $period ? 'период ' . $period : '',
			)
		);
		return $parts ? implode( ' · ', $parts ) . '.' : '';
	}

	/**
	 * Render strictly scoped summary strip for an active profile format/class filter.
	 *
	 * @param array<string,mixed>  $view Profile view.
	 * @param array<string,string> $args Active filters.
	 */
	private static function sample_summary( array $view, array $args ): string {
		if ( empty( $view['is_filtered'] ) ) {
			return '';
		}
		$parts = array();
		if ( ! empty( $args['format'] ) && isset( HS_Streamers_Data::FORMATS[ $args['format'] ] ) ) {
			$parts[] = HS_Streamers_Data::FORMATS[ $args['format'] ];
		}
		if ( ! empty( $args['class'] ) && isset( HS_Archetypes_Data::CLASSES[ $args['class'] ] ) ) {
			$parts[] = HS_Archetypes_Data::CLASSES[ $args['class'] ];
		}
		$fs    = is_array( $view['filtered_summary'] ?? null ) ? $view['filtered_summary'] : array();
		$all   = (int) ( $view['summary']['stored'] ?? 0 );
		$count = (int) ( $fs['stored'] ?? 0 );
		$reset = '<a class="hs-stream-reset" href="' . esc_url( HS_Streamers_Page::url( array() ) ) . '" data-hs-soft>Сбросить фильтр</a>';
		$html  = '<section class="hs-stream-sample" aria-label="Статистика выборки"><div class="hs-stream-sample__head">'
			. '<strong>Выборка: ' . esc_html( implode( ' · ', $parts ) ) . '</strong>' . $reset . '</div>';
		if ( 0 === $count ) {
			return $html . '<p class="hs-stream-sample__empty">В этой выборке нет сохранённых колод (всего сохранено: ' . esc_html( self::number( $all ) ) . ').</p></section>';
		}
		$items = array(
			array( 'Колод в выборке', self::number( $count ) . ' из ' . self::number( $all ) ),
			self::rank_stat_item( $fs ),
			self::winrate_stat_item( $fs ),
		);
		$span  = self::period_text( $fs );
		if ( '' !== $span ) {
			$items[] = array( 'Период', $span );
		}
		return $html . self::stats_dl( $items, 'hs-stream-stats--compact' ) . '</section>';
	}

	/**
	 * Render vetted social links with human platform labels and an honest empty state.
	 *
	 * @param array<string,string> $socials Ordered map of platform key => URL.
	 */
	private static function socials_nav( array $socials ): string {
		$html = '<nav class="hs-stream-socials" aria-label="Соцсети стримера"><span class="hs-stream-socials__label">Соцсети</span><ul>';
		foreach ( $socials as $platform => $link ) {
			$label = HS_Streamers_Data::PLATFORMS[ $platform ] ?? $platform;
			$icon  = function_exists( 'hs_reader_platform_icon' ) ? hs_reader_platform_icon( $platform ) : '';
			$html .= '<li><a class="hs-stream-social hs-stream-social--' . esc_attr( $platform ) . '" rel="nofollow noopener noreferrer" href="' . esc_url( $link ) . '">'
				. $icon . '<span>' . esc_html( $label ) . '</span></a></li>';
		}
		$html .= '</ul>';
		if ( count( $socials ) <= 1 ) {
			$html .= '<p class="hs-stream-socials__empty">Другие соцсети в профиле канала не указаны.</p>';
		}
		return $html . '</nav>';
	}

	/**
	 * Render a directory streamer card linking to their standalone profile.
	 *
	 * @param array<string,mixed> $player Public channel.
	 */
	private static function card( array $player ): string {
		$url   = home_url( HS_Streamers_Page::path( $player['slug'] ) );
		$html  = '<article class="hs-stream-card"><div class="hs-stream-user">';
		$html .= self::avatar_markup( $player, 56 );
		$html .= '<div class="hs-stream-user__meta"><h2><a href="' . esc_url( $url ) . '">' . esc_html( $player['name'] ) . '</a></h2>';
		$facts = array( 'Колод: ' . self::number( (int) $player['total'] ) );
		if ( null !== ( $player['followers'] ?? null ) ) {
			$facts[] = 'Подписчиков: ' . self::number( (int) $player['followers'] );
		}
		if ( ! empty( $player['best'] ) ) {
			$facts[] = 'Легенда #' . (int) $player['best'];
		}
		$html .= '<p class="hs-stream-user__facts">' . esc_html( implode( ' · ', $facts ) ) . '</p></div></div>';
		if ( ! empty( $player['live'] ) ) {
			$twitch  = HS_Streamers_Data::social_links( $player )['twitch'] ?? ( 'https://www.twitch.tv/' . $player['slug'] );
			$viewers = null !== ( $player['live']['viewers'] ?? null )
				? ' · ' . self::number( (int) $player['live']['viewers'] ) . ' ' . self::plural( (int) $player['live']['viewers'], 'зритель', 'зрителя', 'зрителей' )
				: '';
			$stream  = '' !== (string) ( $player['live']['title'] ?? '' ) ? ' · ' . (string) $player['live']['title'] : '';
			$html   .= '<a class="hs-stream-live-link" data-stream-live rel="nofollow noopener noreferrer" href="' . esc_url( $twitch ) . '">В эфире' . esc_html( $viewers . $stream ) . '</a>';
		}
		foreach ( array_slice( $player['decks'], 0, 3 ) as $deck ) {
			$html .= '<div class="hs-stream-recent">' . self::crest( $deck['class'], 24 ) . '<a href="' . esc_url(
				add_query_arg(
					array(
						'format' => $deck['format'],
						'class'  => $deck['class'],
					),
					$url
				) . '#hs-stream-decks'
			) . '">' . esc_html( self::label( $deck ) ) . '</a><small>' . esc_html( (string) wp_date( 'd.m.Y', $deck['played'] ) ) . '</small></div>';
		}
		return $html . '</article>';
	}

	/**
	 * Render a validated Twitch avatar or a plain initial placeholder.
	 *
	 * @param array<string,mixed> $player Channel.
	 * @param int                 $size   Width and height in px.
	 */
	private static function avatar_markup( array $player, int $size ): string {
		if ( ! empty( $player['avatar'] ) ) {
			return '<img class="hs-stream-avatar" width="' . $size . '" height="' . $size . '" loading="lazy" decoding="async" referrerpolicy="no-referrer" alt="" src="' . esc_url( (string) $player['avatar'] ) . '">';
		}
		$initial = mb_strtoupper( mb_substr( (string) ( $player['name'] ?? '' ), 0, 1 ) );
		return '<span class="hs-stream-avatar hs-stream-avatar--fallback" style="width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true">' . esc_html( $initial ) . '</span>';
	}

	/**
	 * Resolve the local archetype translation.
	 *
	 * @param array<string,mixed> $deck Deck.
	 */
	private static function label( array $deck ): string {
		$name = $deck['name'];
		return '' !== $name ? (string) apply_filters( 'hs_archetypes_russian_name', $name, $name ) : HS_Archetypes_Data::CLASSES[ $deck['class'] ];
	}

	/**
	 * Group recent decks by format and archetype over the 7-day window.
	 *
	 * @param array<string,mixed> $week Weekly results.
	 */
	private static function week( array $week ): string {
		if ( empty( $week['decks'] ) ) {
			return '';
		}
		$range  = ! empty( $week['from'] ) && ! empty( $week['to'] )
			? ' (' . wp_date( 'd.m', (int) $week['from'] ) . '–' . wp_date( 'd.m', (int) $week['to'] ) . ')'
			: '';
		$record = ! empty( $week['has_record'] )
			? ' · ' . (int) $week['wins'] . '–' . (int) $week['losses']
			: '';
		$html   = '<details class="hs-stream-week"><summary>Колоды за 7 дней' . esc_html( $range ) . ' · ' . (int) $week['decks'] . esc_html( $record ) . '</summary><ul>';
		foreach ( $week['groups'] as $group ) {
			$wl    = ! empty( $group['has_record'] ) ? ' · ' . (int) $group['wins'] . '–' . (int) $group['losses'] : '';
			$html .= '<li>' . esc_html( self::label( $group['deck'] ) . ' · ' . HS_Streamers_Data::FORMATS[ $group['deck']['format'] ] . ' × ' . $group['count'] . $wl ) . '</li>';
		}
		return $html . '</ul></details>';
	}

	/**
	 * Build one shared deck embed row and optional VOD item.
	 *
	 * @param array<string,mixed> $deck Deck record.
	 * @return array{row:array<string,mixed>,title:string,vod:string}
	 */
	private static function feed_item( array $deck ): array {
		$name   = self::label( $deck );
		$hero   = $deck['class'];
		$format = $deck['format'];
		$slug   = HS_Archetypes_Data::slug( $deck['name'] );
		$item   = HS_Archetypes_Data::items( $format )[ $slug ] ?? null;
		$data   = HS_Archetypes_Data::decode( $deck['code'] );
		$cards  = $data ? HS_Archetypes_Data::deck_cards( $data ) : array();
		$has_wl = is_int( $deck['wins'] ?? null ) && is_int( $deck['losses'] ?? null );
		$games  = $has_wl ? $deck['wins'] + $deck['losses'] : 0;
		$title  = $name . ' · ' . wp_date( 'd.m.Y', $deck['played'] );
		$title .= ! empty( $deck['peak'] ) ? ' · #' . (int) $deck['peak'] : '';
		if ( ! empty( $deck['latest'] ) && $deck['latest'] !== $deck['peak'] ) {
			$title .= ' · Последний #' . (int) $deck['latest'];
		}
		$vod = '';
		if ( ! empty( $deck['vod'] ) ) {
			$vod_note = ! empty( $deck['vod_title'] ) ? ' — ' . (string) $deck['vod_title'] : '';
			$vod      = '<li><a rel="nofollow noopener noreferrer" href="' . esc_url( (string) $deck['vod'] ) . '">Запись: ' . esc_html( $title ) . '</a>'
				. ( '' !== $vod_note ? '<span class="hs-stream-vods__title">' . esc_html( $vod_note ) . '</span>' : '' ) . '</li>';
		}
		return array(
			'title' => $title,
			'vod'   => $vod,
			'row'   => array(
				'title'      => $title,
				'code'       => $deck['code'],
				'class'      => $hero,
				'class_name' => HS_Archetypes_Data::CLASSES[ $hero ],
				'games'      => $games,
				'winrate'    => $games > 0 ? 100 * (int) $deck['wins'] / $games : null,
				'mode'       => $format,
				'permalink'  => $item && ! HS_Archetypes_Page::disabled() ? HS_Archetypes_Page::detail_url( $format, $slug ) : '',
				'cards_html' => hs_deck_tiles( (array) $cards, $name ),
			),
		);
	}

	/**
	 * Hand decoded builds to the shared deck feed and list confirmed Twitch VODs.
	 *
	 * @param list<array<string,mixed>> $decks Current page.
	 * @param int                       $total Total matching decks.
	 */
	private static function feed( array $decks, int $total ): string {
		$rows     = array();
		$vods     = '';
		$fallback = '';
		foreach ( $decks as $deck ) {
			$built     = self::feed_item( $deck );
			$rows[]    = $built['row'];
			$vods     .= $built['vod'];
			$fallback .= '<label>' . esc_html( $built['title'] ) . '<input readonly value="' . esc_attr( $deck['code'] ) . '"></label>';
		}
		$html     = (string) apply_filters(
			'hs_decks_embed',
			'',
			array(
				'rows' => $rows,
				'wrap' => 'hs-stream-feed',
			)
		);
		$vod_list = '' !== $vods ? '<div class="hs-stream-vods"><h3>Записи трансляций</h3><ul>' . $vods . '</ul></div>' : '';
		return '<section class="hs-stream-decks" id="hs-stream-decks" aria-labelledby="hs-stream-decks-h">'
			. '<div class="hs-stream-sec-head"><h2 id="hs-stream-decks-h">Колоды со стримов</h2>'
			. '<p class="hs-stream-sec-note">' . esc_html( self::number( $total ) . ' ' . self::plural( $total, 'колода', 'колоды', 'колод' ) ) . '</p></div>'
			. ( '' !== $html ? hs_deck_view_switch( true ) . $html : $fallback ) . $vod_list . '</section>';
	}

	/**
	 * Link adjacent pages of the current selection.
	 *
	 * @param array<string,mixed>  $view Page counts.
	 * @param array<string,string> $args Selection.
	 */
	private static function pager( array $view, array $args ): string {
		$pages = (int) ceil( $view['total'] / $view['size'] );
		if ( $pages < 2 ) {
			return '';
		}
		$html = '<nav class="hs-stream-pager" aria-label="Страницы">';
		foreach ( array(
			-1 => 'Назад',
			1  => 'Далее',
		) as $step => $label ) {
			$next = $view['page'] + $step;
			if ( $next >= 1 && $next <= $pages ) {
				$html .= '<a href="' . esc_url( HS_Streamers_Page::url( array( 'pg' => (string) $next ) + $args ) ) . '">' . esc_html( $label ) . '</a>';
			}
		}
		return $html . '<span class="hs-stream-pager__pos">' . (int) $view['page'] . ' / ' . $pages . '</span></nav>';
	}
}
