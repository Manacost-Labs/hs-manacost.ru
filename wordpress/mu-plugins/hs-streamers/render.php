<?php
/**
 * Directory, weekly summary and playable decks.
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
		$desc    = $profile ? 'Колоды и результаты игр' : 'Эфиры и колоды за 30 дней';
		$desc   .= $view['fetched'] ? ' · Данные на ' . wp_date( 'd.m.Y, H:i', $view['fetched'] ) : '';
		$head    = self::section_head( $title, 'brann', HS_Streamers_Seo::trail(), $desc );
		$html    = $profile ? self::channel( $profile, true ) . self::week( $view['week'] ) : self::broadcasts( $view );
		$html   .= self::controls( $args, (bool) $profile );
		if ( ! $view['rows'] ) {
			$html .= '<p role="status">' . ( $view['fetched'] ? 'Ничего не найдено. Измените фильтры.' : 'Данные временно недоступны.' ) . '</p>';
		} elseif ( $profile ) {
			$html .= self::feed( $view['rows'] );
		} else {
			$html .= '<div class="hs-stream-grid">';
			foreach ( $view['rows'] as $player ) {
				$html .= self::channel( $player, false );
			}
			$html .= '</div>';
		}
		$html .= self::pager( $view, $args );
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main class="hs-tools" id="hs-streamers" data-expires="' . (int) $view['expires'] . '">' . $html . '</main></div></div></div></div>';
		return HS_Soft_Nav::region( 'streamers', $head . $frame );
	}

	/**
	 * Distinguish no broadcasts from an unavailable observation.
	 *
	 * @param array<string,mixed> $view Directory.
	 */
	private static function broadcasts( array $view ): string {
		if ( ! $view['live'] ) {
			return $view['expires'] <= time() ? '<p>Сведения об эфирах временно недоступны.</p>' : '<p>Сейчас нет трансляций.</p>';
		}
		$html = '<details data-stream-live><summary>Сейчас в эфире · ' . count( $view['live'] ) . '</summary><div class="hs-stream-grid">';
		foreach ( $view['live'] as $login => $channel ) {
			$html .= '<a rel="nofollow noreferrer" href="' . esc_url( 'https://www.twitch.tv/' . $login ) . '"><strong>' . esc_html( $channel['name'] ) . '</strong> '
				. esc_html( (string) $channel['viewers'] . ' · ' . $channel['mode'] . ' ' . $channel['title'] ) . '</a>';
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
	 * Render a channel summary or profile.
	 *
	 * @param array<string,mixed> $player Public channel.
	 * @param bool                $detail Include social links.
	 */
	private static function channel( array $player, bool $detail ): string {
		$url  = home_url( HS_Streamers_Page::path( $player['slug'] ) );
		$html = '<article><div class="hs-stream-user">';
		if ( $player['avatar'] ) {
			$html .= '<img width="56" height="56" loading="lazy" decoding="async" referrerpolicy="no-referrer" alt="" src="' . esc_url( $player['avatar'] ) . '">';
		}
		$html .= '<div>' . ( $detail ? '' : '<h2><a href="' . esc_url( $url ) . '">' . esc_html( $player['name'] ) . '</a></h2>' );
		$facts = array( 'Колод: ' . $player['total'] );
		if ( null !== $player['followers'] ) {
			$facts[] = 'Подписчиков: ' . self::number( $player['followers'] );
		}
		if ( $player['best'] ) {
			$facts[] = 'Легенда #' . $player['best'];
		}
		if ( ! empty( $player['ladder'] ) ) {
			$facts[] = 'В таблице по нику: ' . $player['ladder'];
		}
		$html  .= esc_html( implode( ' · ', $facts ) ) . '</div></div>';
		$twitch = 'https://www.twitch.tv/' . $player['login'];
		if ( $player['live'] ) {
			$html .= '<a data-stream-live rel="nofollow noreferrer" href="' . esc_url( $twitch ) . '">В эфире · ' . esc_html( (string) $player['live']['viewers'] . ' ' . $player['live']['title'] ) . '</a>';
		}
		if ( $detail ) {
			foreach ( array( 'Twitch' => $twitch ) + $player['links'] as $name => $link ) {
				$html .= ' <a rel="nofollow noreferrer" href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a> ';
			}
		} else {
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
		}
		return $html . '</article>';
	}

	/**
	 * Resolve the local archetype translation.
	 *
	 * @param array<string,mixed> $deck Deck.
	 */
	private static function label( array $deck ): string {
		$name = $deck['name'];
		return $name ? (string) apply_filters( 'hs_archetypes_russian_name', $name, $name ) : HS_Archetypes_Data::CLASSES[ $deck['class'] ];
	}

	/**
	 * Group recent decks by format and archetype.
	 *
	 * @param array<string,mixed> $week Weekly results.
	 */
	private static function week( array $week ): string {
		if ( ! $week['decks'] ) {
			return '';
		}
		$html = '<details><summary>Колоды за 7 дней · ' . (int) $week['decks'] . ' · Победы и поражения: ' . (int) $week['wins'] . '–' . (int) $week['losses'] . '</summary>';
		foreach ( $week['groups'] as $group ) {
			$html .= '<div>' . esc_html( self::label( $group['deck'] ) . ' · ' . HS_Streamers_Data::FORMATS[ $group['deck']['format'] ] . ' × ' . $group['count'] . ' · ' . $group['wins'] . '–' . $group['losses'] ) . '</div>';
		}
		return $html . '</details>';
	}

	/**
	 * Hand decoded builds to the shared deck feed.
	 *
	 * @param list<array<string,mixed>> $decks Current page.
	 */
	private static function feed( array $decks ): string {
		$rows     = array();
		$extra    = '';
		$fallback = '';
		foreach ( $decks as $deck ) {
			$name   = self::label( $deck );
			$hero   = $deck['class'];
			$format = $deck['format'];
			$slug   = HS_Archetypes_Data::slug( $deck['name'] );
			$item   = HS_Archetypes_Data::items( $format )[ $slug ] ?? null;
			$data   = HS_Archetypes_Data::decode( $deck['code'] );
			$cards  = $data ? HS_Archetypes_Data::deck_cards( $data ) : array();
			$games  = $deck['wins'] + $deck['losses'];
			$title  = $name . ' · ' . wp_date( 'd.m.Y', $deck['played'] );
			$title .= $deck['peak'] ? ' · #' . $deck['peak'] : '';
			if ( $deck['latest'] && $deck['latest'] !== $deck['peak'] ) {
				$title .= ' · Последний #' . $deck['latest'];
			}
			$rows[]    = array(
				'title'      => $title,
				'code'       => $deck['code'],
				'class'      => $hero,
				'class_name' => HS_Archetypes_Data::CLASSES[ $hero ],
				'games'      => $games,
				'winrate'    => $games ? 100 * $deck['wins'] / $games : null,
				'mode'       => $format,
				'permalink'  => $item && ! HS_Archetypes_Page::disabled() ? HS_Archetypes_Page::detail_url( $format, $slug ) : '',
				'cards_html' => hs_deck_tiles( (array) $cards, $name ),
			);
			$fallback .= '<label>' . esc_html( $title ) . '<input readonly value="' . esc_attr( $deck['code'] ) . '"></label>';
			if ( $deck['vod'] ) {
				$extra .= '<div><a rel="nofollow noreferrer" href="' . esc_url( $deck['vod'] ) . '">Запись: ' . esc_html( $title ) . '</a></div>';
			}
		}
		$html = (string) apply_filters(
			'hs_decks_embed',
			'',
			array(
				'rows' => $rows,
				'wrap' => 'hs-stream-feed',
			)
		);
		return '<section id="hs-stream-decks"><h2>Колоды</h2>' . ( $html ? hs_deck_view_switch( true ) . $html : $fallback ) . $extra . '</section>';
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
		$html = '<nav aria-label="Страницы">';
		foreach ( array(
			-1 => 'Назад',
			1  => 'Далее',
		) as $step => $label ) {
			$next = $view['page'] + $step;
			if ( $next >= 1 && $next <= $pages ) {
				$html .= ' <a href="' . esc_url( HS_Streamers_Page::url( array( 'pg' => (string) $next ) + $args ) ) . '">' . esc_html( $label ) . '</a> ';
			}
		}
		return $html . (int) $view['page'] . ' / ' . $pages . '</nav>';
	}
}
