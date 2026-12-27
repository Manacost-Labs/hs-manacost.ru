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
		$desc    = $profile ? 'Профиль стримера: графики, соцсети и колоды со стримов' : 'Эфиры, профили и колоды стримеров за 30 дней';
		$desc   .= $view['fetched'] ? ' · Данные на ' . wp_date( 'd.m.Y, H:i', $view['fetched'] ) : '';
		$head    = self::section_head( $title, 'brann', HS_Streamers_Seo::trail(), $desc );
		if ( $profile ) {
			$html = self::profile( $view )
				. self::controls( $args, true )
				. HS_Streamers_Charts::render( $view['filtered'] ?? array(), $args )
				. self::week( $view['week'] );
		} else {
			$html = self::broadcasts( $view ) . self::controls( $args, false );
		}
		if ( ! $view['rows'] ) {
			$html .= '<p class="hs-stream-empty" role="status">' . ( $view['fetched'] ? 'Ничего не найдено. Измените фильтры.' : 'Данные временно недоступны.' ) . '</p>';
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
		$html  = HS_Tool_Controls::players( 'streamers' ) . $html;
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main class="hs-tools" id="hs-streamers" data-expires="' . (int) $view['expires'] . '">' . $html . '</main></div></div></div></div>';
		return HS_Soft_Nav::region( 'streamers', $head . $frame );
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
	 * @param array<string,string> $args Selection.
	 * @param bool                 $detail Profile page.
	 */
	private static function controls( array $args, bool $detail ): string {
		unset( $args['pg'] );
		$html = '<div class="hs-stream-controls">';
		if ( ! $detail ) {
			$html .= '<form role="search" method="get" action="' . esc_url( home_url( HS_Streamers_Page::BASE ) ) . '"><label>Ник <input type="search" maxlength="64" name="q" value="' . esc_attr( $args['q'] ?? '' ) . '"></label>';
			foreach ( $args as $key => $value ) {
				if ( 'q' !== $key ) {
					$html .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
				}
			}
			$html .= '<button class="td-btn td-btn-md" type="submit">Найти</button></form>';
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
		if ( empty( $view['history_loaded'] ) && (int) ( $summary['stored'] ?? 0 ) < (int) $player['total'] ) {
			$html .= '<p class="hs-stream-profile__sync-note">Показаны последние ' . (int) ( $summary['stored'] ?? 0 ) . ' из ' . (int) $player['total'] . ' колод — полная история обновляется в фоне.</p>';
		}
		$html .= '</div></div>';
		$html .= self::socials_nav( $socials );
		return $html . '</section>';
	}

	/**
	 * Render confirmed profile metrics list.
	 *
	 * @param array<string,mixed> $player  Channel data.
	 * @param array<string,mixed> $summary Deck summary.
	 */
	private static function profile_stats( array $player, array $summary ): string {
		$items = array(
			array( 'Колод', self::number( (int) $player['total'] ) ),
		);
		if ( null !== ( $player['followers'] ?? null ) ) {
			$items[] = array( 'Подписчиков', self::number( (int) $player['followers'] ) );
		}
		if ( ! empty( $summary['best'] ) ) {
			$items[] = array( 'Лучший ранг', 'Легенда #' . (int) $summary['best'] );
		}
		if ( ! empty( $summary['games'] ) && null !== ( $summary['winrate'] ?? null ) ) {
			$items[] = array(
				'Винрейт',
				self::pct( (float) $summary['winrate'] ) . ' (' . self::number( (int) $summary['games'] ) . ' ' . self::plural( (int) $summary['games'], 'игра', 'игры', 'игр' ) . ')',
			);
		}
		if ( ! empty( $summary['last_played'] ) ) {
			$items[] = array( 'Последняя игра', (string) wp_date( 'd.m.Y', (int) $summary['last_played'] ) );
		}
		$html = '<dl class="hs-stream-stats">';
		foreach ( $items as list( $label, $value ) ) {
			$html .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		return $html . '</dl>';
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
			) . '">' . esc_html( self::label( $deck ) ) . '</a><small>' . esc_html( (string) wp_date( 'd.m', $deck['played'] ) ) . '</small></div>';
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
