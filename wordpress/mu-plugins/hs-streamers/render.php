<?php
/**
 * Directory and profiles of streamers: masthead, toolbar and results.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/../hs-soft-nav/controls.php';
require_once __DIR__ . '/parts.php';

/** Server-rendered controls and results. */
final class HS_Streamers_Render extends HS_Archetypes_Render_Parts {

	/** Head picture of the directory and of a profile without decks. */
	public const LIST_ART = array(
		'standard' => 'streamers',
		'wild'     => 'streamers',
	);

	/** Broadcasts shown before the «ещё» list. */
	private const LIVE_SHOWN = 3;

	/**
	 * Compose the masthead and the responsive results.
	 *
	 * @param array<string,mixed>  $view Snapshot projection.
	 * @param array<string,string> $args Selection.
	 */
	public static function page( array $view, array $args ): string {
		$profile = $view['profile'];
		if ( $profile ) {
			$head = self::profile_head( $view );
			$html = self::profile( $view, $args );
		} else {
			$head = self::section_head( 'Стримеры Hearthstone', self::LIST_ART['standard'], HS_Streamers_Seo::trail(), self::directory_desc( $view ) );
			$html = self::directory( $view, $args );
		}
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main class="hs-tools" id="hs-streamers" data-expires="' . (int) $view['expires'] . '" data-base="' . esc_url( home_url( HS_Streamers_Page::BASE ) ) . '">' . $html . '</main></div></div></div></div>';
		return HS_Soft_Nav::region( 'streamers', $head . $frame );
	}

	/**
	 * «117 стримеров и их колоды», with the date of the snapshot.
	 *
	 * @param array<string,mixed> $view Snapshot projection.
	 */
	private static function directory_desc( array $view ): string {
		$count = (int) ( $view['directory_count'] ?? 0 );
		$desc  = $count > 0 ? self::number( $count ) . ' ' . self::plural( $count, 'стример', 'стримера', 'стримеров' ) . ' и их колоды' : 'Колоды стримеров';
		return ! empty( $view['fetched'] ) ? $desc . ' · Обновлено ' . wp_date( 'd.m.Y, H:i', (int) $view['fetched'] ) : $desc;
	}

	/**
	 * Toolbar, broadcasts and cards of the directory.
	 *
	 * @param array<string,mixed>  $view Snapshot projection.
	 * @param array<string,string> $args Selection.
	 */
	private static function directory( array $view, array $args ): string {
		$html = self::toolbar( $args, $view ) . self::directory_status( $view, $args );
		if ( ! $args ) {
			$html .= self::broadcasts( $view );
		}
		if ( ! $view['rows'] ) {
			$html .= self::empty_state( $view, $args );
		} else {
			$html .= '<div class="hs-stream-grid">';
			foreach ( $view['rows'] as $index => $player ) {
				$html .= HS_Streamers_Parts::card( $player, $index < 3 );
			}
			$html .= '</div>';
		}
		return $html . self::pager( $view, $args ) . self::directory_index_script( $view );
	}

	/**
	 * Masthead of a profile: avatar, name and the main numbers over the art of the favourite class.
	 *
	 * @param array<string,mixed> $view Profile projection.
	 */
	private static function profile_head( array $view ): string {
		$player  = $view['profile'];
		$summary = $view['summary'];
		$stored  = (int) $summary['stored'];
		$total   = max( $stored, (int) $player['total'] );
		$ranks   = array_filter( array( $summary['best'], $player['best'] ?? null ) );
		$facts   = array();
		if ( $ranks ) {
			$facts['Лучшее место'] = '#' . self::number( min( $ranks ) );
		}
		if ( $summary['games'] > 0 ) {
			$facts['Винрейт'] = self::pct( (float) $summary['winrate'] );
			$facts['Игр']     = self::number( (int) $summary['games'] );
		}
		$facts['Колод'] = self::number( $stored ) . ( $stored < $total ? ' из ' . self::number( $total ) : '' );
		$list           = '';
		foreach ( $facts as $label => $value ) {
			$list .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		$hero  = HS_Streamers_Parts::favourite( $view['favourites'] );
		$desc  = null !== ( $player['followers'] ?? null ) ? HS_Streamers_Parts::followers( (int) $player['followers'] ) . ' на Twitch' : 'Twitch';
		$image = '' === $hero ? self::list_art( 'standard' ) : self::hero_image( $hero, HS_Streamers_Parts::hero_art( $hero, $player['slug'] ) );
		return self::masthead( $player['name'], HS_Streamers_Seo::trail(), $image, '', $desc, array(), HS_Streamers_Parts::avatar( $player, 88 ), '<dl class="hs-stream-facts">' . $list . '</dl>' );
	}

	/**
	 * Head art of a profile: the skin in a scene of its class, or the class picture when the site has no skins yet.
	 *
	 * @param string $hero Class key.
	 * @param string $src  Picture of the hero.
	 * @return array<string,mixed>
	 */
	private static function hero_image( string $hero, string $src ): array {
		$skin = 1 === preg_match( '~/512x/([A-Za-z0-9_]+)\.webp$~', $src, $found ) ? HS_Section_Masthead::hero_art( $found[1], $hero, $src ) : null;
		return $skin ?? array(
			'kind'   => 'class',
			'src'    => $src,
			'srcset' => '',
			'sizes'  => '',
			'width'  => 512,
			'height' => 512,
		);
	}

	/**
	 * Toolbar, decks and side sections of a profile.
	 *
	 * @param array<string,mixed>  $view Profile projection.
	 * @param array<string,string> $args Selection.
	 */
	private static function profile( array $view, array $args ): string {
		$html  = empty( $view['profile']['live'] ) ? '' : '<p data-stream-live>' . HS_Streamers_Parts::live_link( $view['profile'] ) . '</p>';
		$html .= self::toolbar( $args, array() ) . self::places( $view['profile'] ) . self::sample( $view, $args );
		if ( ! $view['rows'] ) {
			return $html . self::empty_state( $view, $args );
		}
		$note = self::freshness( $view, (int) $view['summary']['stored'], max( (int) $view['summary']['stored'], (int) $view['profile']['total'] ), self::period_text( $view['summary'] ), empty( $view['history_fetched'] ) ? '' : (string) wp_date( 'd.m.Y, H:i', (int) $view['history_fetched'] ) );
		return $html . '<div class="hs-stream-columns"><section class="hs-stream-decks" id="hs-stream-decks">' . self::feed( $view['rows'], (int) $view['total'] ) . self::pager( $view, $args )
			. '<p class="hs-stream-note">' . esc_html( $note ) . '</p></section><aside>'
			. HS_Streamers_Charts::render( $view['filtered'], empty( $args['class'] ) ) . self::channel( $view['profile'] ) . '</aside></div>';
	}

	/**
	 * Current places of the streamer in the leaderboards.
	 *
	 * @param array<string,mixed> $player Channel.
	 */
	private static function places( array $player ): string {
		$links = '';
		foreach ( (array) apply_filters( 'hs_leaderboards_player_places', array(), $player ) as $place ) {
			$links .= ' <a href="' . esc_url( $place['url'] ) . '">' . esc_html( $place['label'] ) . '</a>';
		}
		return '' === $links ? '' : '<p class="hs-stream-sample">Сейчас в таблице лидеров:' . $links . '</p>';
	}

	/**
	 * Description and links of the channel.
	 *
	 * @param array<string,mixed> $player Channel.
	 */
	private static function channel( array $player ): string {
		$html = '<section>' . HS_Tool_Controls::section( 'Канал' );
		if ( '' !== (string) ( $player['description'] ?? '' ) ) {
			$html .= '<p>' . esc_html( (string) $player['description'] ) . '</p>';
		}
		$html .= '<ul class="hs-stream-socials">';
		foreach ( HS_Streamers_Data::social_links( $player ) as $platform => $link ) {
			$icon  = function_exists( 'hs_reader_platform_icon' ) ? hs_reader_platform_icon( $platform ) : '';
			$html .= '<li><a rel="nofollow noopener noreferrer" href="' . esc_url( $link ) . '">' . $icon . '<span>' . esc_html( HS_Streamers_Data::PLATFORMS[ $platform ] ?? $platform ) . '</span></a></li>';
		}
		return $html . '</ul></section>';
	}

	/**
	 * One line about the selected format or class, strictly from the selected decks.
	 *
	 * @param array<string,mixed>  $view Profile view.
	 * @param array<string,string> $args Active filters.
	 */
	private static function sample( array $view, array $args ): string {
		$sum = $view['filtered_summary'];
		if ( empty( $view['is_filtered'] ) || ! $view['rows'] ) {
			return '';
		}
		$count = (int) $sum['stored'];
		$parts = array( HS_Archetypes_Data::CLASSES[ $args['class'] ?? '' ] ?? '', HS_Streamers_Data::FORMATS[ $args['format'] ?? '' ] ?? '', self::number( $count ) . ' ' . self::plural( $count, 'колода', 'колоды', 'колод' ) );
		if ( $sum['games'] > 0 ) {
			$parts[] = self::pct( (float) $sum['winrate'] ) . ' побед';
		}
		if ( null !== $sum['best'] ) {
			$parts[] = 'лучшее место #' . self::number( (int) $sum['best'] );
		}
		return '<p class="hs-stream-sample">' . esc_html( implode( ' · ', array_filter( $parts ) ) ) . ' <a href="' . esc_url( HS_Streamers_Page::url( array() ) ) . '" data-hs-soft>Сбросить</a></p>';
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
			? ' <a href="' . esc_url( HS_Streamers_Page::url( array() ) ) . '" data-hs-soft>Сбросить фильтры</a>'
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
		return '<p class="hs-stream-sample" role="status">' . esc_html( $text )
			. ' <a href="' . esc_url( HS_Streamers_Page::url( array() ) ) . '" data-hs-soft>Сбросить</a></p>';
	}

	/**
	 * Running broadcasts: the first few, the rest folded.
	 *
	 * @param array<string,mixed> $view Directory.
	 */
	private static function broadcasts( array $view ): string {
		if ( ! $view['live'] ) {
			return '';
		}
		$items = array();
		foreach ( $view['live'] as $login => $channel ) {
			$meta = array();
			if ( null !== ( $channel['viewers'] ?? null ) ) {
				$viewers = (int) $channel['viewers'];
				$meta[]  = self::number( $viewers ) . ' ' . self::plural( $viewers, 'зритель', 'зрителя', 'зрителей' );
			}
			$meta[]  = (string) ( $channel['mode'] ?? '' );
			$slug    = $view['by_login'][ (string) $login ] ?? '';
			$items[] = '<li><b>' . ( '' !== $slug ? '<a href="' . esc_url( home_url( HS_Streamers_Page::path( $slug ) ) ) . '">' . esc_html( $channel['name'] ) . '</a>' : esc_html( $channel['name'] ) ) . '</b>'
				. '<a rel="nofollow noopener noreferrer" href="' . esc_url( 'https://www.twitch.tv/' . $login ) . '">Twitch</a>'
				. '<small>' . esc_html( implode( ' · ', array_filter( $meta ) ) ) . '</small><small>' . esc_html( (string) ( $channel['title'] ?? '' ) ) . '</small></li>';
		}
		$rest = array_slice( $items, self::LIVE_SHOWN );
		return '<section class="hs-stream-air" data-stream-live>' . HS_Tool_Controls::section( 'Сейчас в эфире', self::number( count( $items ) ) )
			. '<ul>' . implode( '', array_slice( $items, 0, self::LIVE_SHOWN ) ) . '</ul>'
			. ( $rest ? '<details><summary>Ещё ' . count( $rest ) . '</summary><ul>' . implode( '', $rest ) . '</ul></details>' : '' ) . '</section>';
	}

	/**
	 * Search, format, order and classes. A profile keeps only the format and the class.
	 *
	 * @param array<string,string> $args Selection.
	 * @param array<string,mixed>  $view Directory, or an empty array on a profile.
	 */
	private static function toolbar( array $args, array $view ): string {
		unset( $args['pg'] );
		$modes = array();
		foreach ( array( 'standard', 'wild' ) as $format ) {
			$modes[ $format ] = HS_Streamers_Page::url( array( 'format' => $format ) + $args );
		}
		$all     = '<li><a href="' . esc_url( HS_Streamers_Page::url( array( 'format' => '' ) + $args ) ) . '"' . ( empty( $args['format'] ) ? ' aria-current="true"' : '' ) . '>Все</a></li>';
		$formats = HS_Tool_Controls::nav( 'format', 'Формат', $all . HS_Tool_Controls::modes( $modes, $args['format'] ?? '', false, 'true' ) );
		$heroes  = array( '' => array( 'Все', HS_Streamers_Page::url( array( 'class' => '' ) + $args ), '' ) );
		foreach ( HS_Archetypes_Data::CLASSES as $hero => $label ) {
			$heroes[ $hero ] = array( $label, HS_Streamers_Page::url( array( 'class' => $hero ) + $args ), self::crest_url( $hero ) );
		}
		$classes = HS_Tool_Controls::crests( $heroes, $args['class'] ?? '' );
		return $view
			? HS_Tool_Controls::bar( '', home_url( HS_Streamers_Page::BASE ), self::search( $args['q'] ?? '' ) . $formats . self::selects( $args, $view ), $classes )
			: HS_Tool_Controls::bar( $formats, '', '', $classes );
	}

	/**
	 * Name search with the instant list of matches from the whole directory.
	 *
	 * @param string $query Current text.
	 */
	private static function search( string $query ): string {
		return '<div class="hs-stream-search" role="search"><label for="hs-stream-q"><span>Поиск стримера</span>'
			. '<input id="hs-stream-q" type="search" maxlength="64" autocomplete="off" spellcheck="false" enterkeyhint="search" name="q" placeholder="Ник стримера" value="' . esc_attr( $query ) . '"'
			. ' aria-controls="hs-stream-search-hits" aria-expanded="false"></label>'
			. '<div class="hs-stream-search__panel" id="hs-stream-search-hits" hidden><p class="hs-stream-search__status" role="status" aria-live="polite"></p>'
			. '<ul class="hs-stream-search__list" role="listbox" aria-label="Стримеры по запросу"></ul></div></div>';
	}

	/**
	 * Order, language and broadcasts. «В эфире» appears only while broadcasts are known.
	 *
	 * @param array<string,string> $args Selection.
	 * @param array<string,mixed>  $view Directory.
	 */
	private static function selects( array $args, array $view ): string {
		if ( ! class_exists( 'HS_Card_Library_Render' ) ) {
			return '';
		}
		$html = HS_Card_Library_Render::select(
			'sort',
			'Сортировка',
			array(
				''     => 'Сначала активные',
				'rank' => 'По месту в легенде',
			),
			$args['sort'] ?? ''
		)
			. HS_Card_Library_Render::select(
				'language',
				'Язык',
				array(
					''   => 'Любой язык',
					'ru' => 'Русский',
				),
				$args['language'] ?? ''
			);
		if ( $view['live'] || ! empty( $args['live'] ) ) {
			$html .= HS_Card_Library_Render::select(
				'live',
				'Каналы',
				array(
					''  => 'Все каналы',
					'1' => 'В эфире',
				),
				$args['live'] ?? ''
			);
		}
		return $html . HS_Card_Library_Render::hidden( array_intersect_key( $args, array_flip( array( 'format', 'class' ) ) ) );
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
	 * Select the plain-text freshness description matching the current history state.
	 *
	 * @param array<string,mixed> $view   Profile view.
	 * @param int                 $stored Saved deck count.
	 * @param int                 $total  Total decks reported by provider.
	 * @param string              $period Human date range or empty.
	 * @param string              $h_time Formatted history sync timestamp or empty.
	 */
	private static function freshness( array $view, int $stored, int $total, string $period, string $h_time ): string {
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
	 * Row of the shared deck feed.
	 *
	 * @param array<string,mixed> $deck Deck record; «url» is the page of the deck itself.
	 * @return array<string,mixed>
	 */
	public static function feed_item( array $deck ): array {
		$name   = HS_Streamers_Parts::display_label( $deck );
		$hero   = $deck['class'];
		$format = $deck['format'];
		$slug   = HS_Archetypes_Data::slug( $deck['name'] );
		$item   = HS_Archetypes_Data::items( $format )[ $slug ] ?? null;
		$data   = HS_Archetypes_Data::decode( $deck['code'] );
		$cards  = $data ? HS_Archetypes_Data::deck_cards( $data ) : array();
		$has_wl = is_int( $deck['wins'] ?? null ) && is_int( $deck['losses'] ?? null );
		$games  = $has_wl ? $deck['wins'] + $deck['losses'] : 0;
		$link   = (string) ( $deck['url'] ?? '' );
		$link   = '' === $link && $item && ! HS_Archetypes_Page::disabled() ? HS_Archetypes_Page::detail_url( $format, $slug ) : $link;
		return array(
			'title'       => $name,
			'code'        => $deck['code'],
			'class'       => $hero,
			'class_name'  => HS_Archetypes_Data::CLASSES[ $hero ],
			'games'       => $games,
			'winrate'     => $games > 0 ? 100 * (int) $deck['wins'] / $games : null,
			'mode'        => $format,
			'permalink'   => $link,
			'cards_html'  => hs_deck_tiles( (array) $cards, $name ),
			'played_html' => HS_Streamers_Parts::played( $deck ),
		);
	}

	/**
	 * Decks of the page in the shared feed with its views.
	 *
	 * @param list<array<string,mixed>> $decks Current page.
	 * @param int                       $total Total matching decks.
	 */
	private static function feed( array $decks, int $total ): string {
		$rows     = array_map( array( self::class, 'feed_item' ), $decks );
		$fallback = '';
		foreach ( $rows as $row ) {
			$fallback .= '<label>' . esc_html( $row['title'] ) . '<input readonly value="' . esc_attr( $row['code'] ) . '"></label>';
		}
		$html = (string) apply_filters(
			'hs_decks_embed',
			'',
			array(
				'rows' => $rows,
				'wrap' => 'hs-stream-feed',
			)
		);
		return HS_Tool_Controls::section( 'Колоды со стримов', self::number( $total ) . ' ' . self::plural( $total, 'колода', 'колоды', 'колод' ) )
			. ( '' !== $html ? hs_deck_view_switch() . $html : $fallback );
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
