<?php
/**
 * Battlegrounds games: markup of the feed, a game page, a board and a minion.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure HTML builders of the feed, game pages and tiers. Every value is escaped where
 * it is printed. Elements with data-card show the rendered card on hover, focus or
 * tap (games.js); minion tokens live in HS_BG_Games_Token.
 */
final class HS_BG_Games_Render {

	private const ART_BASE    = 'https://art.hearthstonejson.com/v1/256x/';
	private const CARD_BASE   = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/';
	private const REPLAY_BASE = 'https://replays.firestoneapp.com/?reviewId=';
	private const MAX_BUYS    = 40;

	/**
	 * Minion types: Russian label and the minion whose portrait stands for the type
	 * (the same reference minions the Firestone tracker uses for its type icons).
	 */
	public const TRIBES = array(
		'BEAST'      => array( 'Звери', 'BGS_018' ),
		'DEMON'      => array( 'Демоны', 'BG21_006' ),
		'DRAGON'     => array( 'Драконы', 'BG29_813' ),
		'ELEMENTAL'  => array( 'Элементали', 'BGS_115' ),
		'MECH'       => array( 'Механизмы', 'BGS_071' ),
		'MURLOC'     => array( 'Мурлоки', 'BGS_020' ),
		'NAGA'       => array( 'Наги', 'BG23_002' ),
		'PIRATE'     => array( 'Пираты', 'BG26_135' ),
		'QUILBOAR'   => array( 'Свинобразы', 'BG20_301' ),
		'UNDEAD'     => array( 'Нежить', 'BG25_001' ),
		'ABERRATION' => array( 'Аберрации', 'BG36_098' ),
		'ALL'        => array( 'Все типы', 'BG_TSC_069' ),
	);

	/**
	 * Feed page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $games   Games of this page.
	 * @param int                        $page    Current page number.
	 * @param int                        $pages   Page count.
	 * @param int                        $updated Last import time.
	 * @param list<array<string, mixed>> $all     Every stored game.
	 * @param array<string, mixed>       $filter  Active filter.
	 * @param int                        $found   Games matching the filter.
	 */
	public static function page( array $games, int $page, int $pages, int $updated, array $all, array $filter, int $found ): string {
		$html = self::masthead( $all, $updated ) . HS_BG_Games_Filters::render( $all, $filter, $found );
		if ( array() === $all ) {
			$html .= '<p class="hs-bgg__empty">Партии загружаются. Загляните через несколько минут.</p>';
		} elseif ( array() === $games ) {
			$html .= '<p class="hs-bgg__empty">Таких партий пока нет. <a href="' . esc_url( HS_BG_Games_Page::url() ) . '">Показать все</a></p>';
		} else {
			$html .= '<ol class="hs-bgg__list">';
			foreach ( $games as $game ) {
				$html .= '<li>' . self::card( $game ) . '</li>';
			}
			$html .= '</ol>' . self::pager( $page, $pages, $filter );
		}
		return self::frame( $html );
	}

	/**
	 * Feed heading over Battlegrounds art, with the size of the archive.
	 *
	 * @param list<array<string, mixed>> $all     Every stored game.
	 * @param int                        $updated Last import time.
	 */
	private static function masthead( array $all, int $updated ): string {
		$ratings = array_filter( array_map( static fn( array $game ): int => (int) $game['rating'], $all ) );
		$stats   = '';
		if ( array() !== $all ) {
			$stats .= '<div><dt>партий в ленте</dt><dd>' . count( $all ) . '</dd></div>';
		}
		if ( array() !== $ratings ) {
			$stats .= '<div><dt>средний рейтинг</dt><dd>' . esc_html( number_format( (int) round( array_sum( $ratings ) / count( $ratings ) ), 0, ',', "\u{00A0}" ) ) . '</dd></div>';
		}
		if ( $updated > 0 ) {
			$stats .= '<div><dt>обновлено</dt><dd>' . esc_html( self::date( $updated ) ) . '</dd></div>';
		}
		$art = HS_BG_Games_Page::asset( 'masthead-820.webp' );
		return '<header class="hs-bgg-masthead">'
			. '<img class="hs-bgg-masthead__art" src="' . esc_url( $art ) . '" srcset="' . esc_attr( esc_url( $art ) . ' 820w, ' . esc_url( HS_BG_Games_Page::asset( 'masthead-1640.webp' ) ) . ' 1640w' ) . '" sizes="(max-width: 1040px) 100vw, 1040px" alt="" width="820" height="315" fetchpriority="high" decoding="async">'
			. '<div class="hs-bgg-masthead__text"><p class="hs-bgg-masthead__eyebrow">Hearthstone · Поля сражений</p>'
			. '<h1 class="hs-bgg__title">Игры на Полях сражений</h1>'
			. '<p class="hs-bgg__lead">Свежие партии сильных игроков: герой, хрономальные карты, итоговый стол и путь к нему. Наведите на карту, чтобы увидеть её, нажмите, чтобы открыть крупно.</p>'
			. ( '' !== $stats ? '<dl class="hs-bgg-masthead__stats">' . $stats . '</dl>' : '' )
			. '</div></header>';
	}

	/**
	 * One feed item: hero with badges, final board, chronomal cards and the way to the game page.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function card( array $game ): string {
		$url = HS_BG_Games_Page::game_url( (string) $game['id'] );
		return '<article class="hs-bgg-card">'
			. '<div class="hs-bgg-who">' . self::hero_image( $game, 64 )
			. '<div class="hs-bgg-who__text"><h2 class="hs-bgg-card__name"><a href="' . esc_url( $url ) . '">' . esc_html( self::hero_name( $game ) ) . '</a></h2>'
			. self::badges( $game ) . '</div></div>'
			. '<div class="hs-bgg-card__body">'
			. '<div class="hs-bgg-card__board"><h3 class="screen-reader-text">Итоговый стол</h3>' . HS_BG_Games_Token::table( is_array( $game['final'] ) ? $game['final'] : array(), 'final' ) . '</div>'
			. '<div class="hs-bgg-card__chrono"><h3 class="hs-bgg-label">Хрономальные карты</h3>' . self::tiles( self::picks( $game ), 'feed-' . substr( (string) $game['id'], 0, 8 ) ) . '</div>'
			. '</div>'
			. '<p class="hs-bgg-card__foot"><a class="hs-bgg-button" href="' . esc_url( $url ) . '">Путь к столу по уровням таверны<span class="screen-reader-text">: ' . esc_html( self::hero_name( $game ) ) . '</span> <span aria-hidden="true">→</span></a></p>'
			. '</article>';
	}

	/**
	 * Game page: hero, jump links, final board, chronomal cards, statistics and the path by tavern tier.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function game( array $game ): string {
		$picks  = self::picks( $game );
		$tiers  = is_array( $game['tiers'] ) ? $game['tiers'] : array();
		$charts = HS_BG_Games_Charts::section( $game );
		$jumps  = array(
			'board'  => 'Итоговый стол',
			'chrono' => 'Хрономальные карты',
			'stats'  => '' === $charts ? '' : 'Статистика',
			'path'   => array() === $tiers ? '' : 'Путь по тавернам',
		);
		$nav    = '';
		foreach ( array_filter( $jumps ) as $anchor => $label ) {
			$nav .= '<li><a href="#' . esc_attr( $anchor ) . '">' . esc_html( $label ) . '</a></li>';
		}
		$html = '<p class="hs-bgg-back"><a href="' . esc_url( HS_BG_Games_Page::url() ) . '">← Все игры на Полях сражений</a></p>'
			. '<header class="hs-bgg-who hs-bgg-who--page">' . self::hero_image( $game, 96 )
			. '<div class="hs-bgg-who__text"><h1 class="hs-bgg__title">' . esc_html( self::hero_name( $game ) ) . ': путь к итоговому столу</h1>'
			. self::badges( $game )
			. '<p class="hs-bgg-replay"><a href="' . esc_url( self::REPLAY_BASE . rawurlencode( (string) $game['id'] ) ) . '" rel="nofollow noopener" target="_blank">Смотреть реплей в Firestone<span class="screen-reader-text"> (откроется в новой вкладке)</span></a></p>'
			. '</div></header>'
			. '<nav class="hs-bgg-jump" aria-label="Разделы партии"><ul>' . $nav . '</ul></nav>';

		$html .= '<section class="hs-bgg-section" id="board"><h2 class="hs-bgg-section__title">Итоговый стол</h2>'
			. HS_BG_Games_Token::table( is_array( $game['final'] ) ? $game['final'] : array(), 'final' ) . '</section>';
		$html .= '<section class="hs-bgg-section" id="chrono"><h2 class="hs-bgg-section__title">Хрономальные карты</h2>'
			. ( array() === $picks ? '<p class="hs-bgg-none">В этой игре хрономальные карты не выбирались.</p>' : self::cards( $picks ) ) . '</section>';
		$html .= $charts;
		if ( array() !== $tiers ) {
			$html .= '<section class="hs-bgg-section" id="path"><h2 class="hs-bgg-section__title">Путь к столу по уровням таверны</h2>' . self::steps( $tiers ) . '<ol class="hs-bgg-tiers">';
			foreach ( $tiers as $tier ) {
				$html .= self::tier( $tier, $picks );
			}
			$html .= '</ol></section>';
		}
		return self::frame( $html );
	}

	/**
	 * Tier shields linking to each tier of the path.
	 *
	 * @param array<int, mixed> $tiers Stored tiers.
	 */
	private static function steps( array $tiers ): string {
		$html = '<nav class="hs-bgg-steps" aria-label="Уровни таверны"><ol>';
		foreach ( $tiers as $tier ) {
			$number = (int) $tier['tier'];
			$html  .= '<li><a href="#tier-' . $number . '">' . self::tier_icon( $number, 44 )
				. '<span class="hs-bgg-steps__name">Таверна ' . $number . '</span>'
				. '<span class="hs-bgg-steps__turns">' . esc_html( self::turn_range( $tier ) ) . '</span></a></li>';
		}
		return $html . '</ol></nav>';
	}

	/**
	 * One tavern tier: shield, turns, the board at the end of the tier and what was bought on it.
	 *
	 * @param array<string, mixed>               $tier  Stored tier record.
	 * @param list<array{tier: int, id: string}> $picks Chronomal picks of the game.
	 */
	private static function tier( array $tier, array $picks ): string {
		$number = (int) $tier['tier'];
		$turns  = self::turn_range( $tier );
		$html   = '<li class="hs-bgg-tier" id="tier-' . $number . '">' . self::tier_icon( $number, 56 )
			. '<div class="hs-bgg-tier__main"><h3 class="hs-bgg-tier__title">Таверна ' . $number
			. ( '' !== $turns ? ' <span class="hs-bgg-tier__turns">' . esc_html( $turns ) . '</span>' : '' ) . '</h3>';

		$html .= self::tier_board( $tier );

		$groups = '';
		$chrono = array_values( array_filter( $picks, static fn( array $pick ): bool => $pick['tier'] === $number ) );
		if ( array() !== $chrono ) {
			$groups .= '<div class="hs-bgg-group hs-bgg-group--chrono"><h4 class="hs-bgg-label">Хрономальная таверна</h4>' . self::tiles( $chrono, 'tier-' . $number ) . '</div>';
		}
		foreach ( array(
			'Куплены существа'   => $tier['minions'],
			'Куплены заклинания' => $tier['spells'],
		) as $label => $rows ) {
			$icons = self::buys( $rows );
			if ( '' !== $icons ) {
				$groups .= '<div class="hs-bgg-group"><h4 class="hs-bgg-label">' . esc_html( $label ) . '</h4>' . $icons . '</div>';
			}
		}
		return $html . ( '' !== $groups ? '<div class="hs-bgg-tier__groups">' . $groups . '</div>' : '' ) . '</div></li>';
	}

	/**
	 * The board at the end of a tier, or why there is none.
	 *
	 * @param array<string, mixed> $tier Stored tier record.
	 */
	private static function tier_board( array $tier ): string {
		if ( is_array( $tier['board'] ) && array() !== $tier['board'] ) {
			$caption = (int) $tier['turn'] > 0 && (int) $tier['turn'] !== (int) $tier['to'] ? 'Стол на ' . (int) $tier['turn'] . '-м ходу' : '';
			return HS_BG_Games_Token::table( $tier['board'], 'tier' ) . ( '' !== $caption ? '<p class="hs-bgg-tier__note">' . esc_html( $caption ) . '</p>' : '' );
		}
		if ( (int) $tier['from'] > 0 && (int) $tier['to'] < (int) $tier['from'] ) {
			return '<p class="hs-bgg-tier__note">Таверну сразу повысили дальше.</p>';
		}
		return '<p class="hs-bgg-tier__note">Стол на этом уровне не записан.</p>';
	}

	/**
	 * Chronomal picks as art tiles: cropped art and name; a click opens the card in the lightbox.
	 *
	 * @param list<array{tier: int, id: string}> $picks Picks.
	 * @param string                             $group Gallery group of the lightbox.
	 */
	private static function tiles( array $picks, string $group ): string {
		if ( array() === $picks ) {
			return '<p class="hs-bgg-none">Не выбирались</p>';
		}
		$html = '<ul class="hs-bgg-tiles gallery" data-group="' . esc_attr( $group ) . '">';
		foreach ( $picks as $pick ) {
			$name    = self::chrono_name( $pick['id'] );
			$preview = HS_BG_Games_Catalog::preview_id( $pick['id'] );
			$html   .= '<li><a class="hs-bgg-tile" href="' . esc_url( self::card_image( $preview, 512 ) ) . '" data-hs-lightbox data-card="' . esc_attr( $preview ) . '" data-caption="' . esc_attr( $name . ' · таверна ' . $pick['tier'] ) . '">'
				. self::crop( $pick['id'], 'hs-bgg-tile__art' )
				. '<span class="hs-bgg-tile__name">' . esc_html( $name ) . '</span></a></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Chronomal picks as full rendered cards (game page).
	 *
	 * @param list<array{tier: int, id: string}> $picks Picks.
	 */
	private static function cards( array $picks ): string {
		$html = '<ul class="hs-bgg-cards gallery">';
		foreach ( $picks as $pick ) {
			$name    = self::chrono_name( $pick['id'] );
			$preview = HS_BG_Games_Catalog::preview_id( $pick['id'] );
			$html   .= '<li class="hs-bgg-cards__item"><a href="' . esc_url( self::card_image( $preview, 512 ) ) . '" data-hs-lightbox data-caption="' . esc_attr( $name . ' · таверна ' . $pick['tier'] ) . '">'
				. '<img src="' . esc_url( self::card_image( $preview, 256 ) ) . '" alt="' . esc_attr( $name ) . '" width="256" height="388" loading="lazy" decoding="async"></a>'
				. '<span class="hs-bgg-cards__tier">' . self::tier_icon( $pick['tier'], 20 ) . 'Таверна ' . $pick['tier'] . '</span></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Purchases as round portraits with copies; the card shows on hover, focus or tap.
	 *
	 * @param mixed $rows Stored [card id, copies] list.
	 */
	private static function buys( $rows ): string {
		$rows  = is_array( $rows ) ? array_values( array_filter( $rows, static fn( $row ): bool => is_array( $row ) && is_string( $row[0] ?? null ) && is_int( $row[1] ?? null ) ) ) : array();
		$shown = array_slice( $rows, 0, self::MAX_BUYS );
		if ( array() === $shown ) {
			return '';
		}
		$html = '<ul class="hs-bgg-buys gallery">';
		foreach ( $shown as list( $card, $copies ) ) {
			$name    = HS_BG_Games_Catalog::name( $card );
			$name    = '' === $name ? 'Карта' : $name;
			$label   = $name . ( $copies > 1 ? ', ' . $copies . ' шт.' : '' );
			$preview = HS_BG_Games_Catalog::preview_id( $card );
			$html   .= '<li><a class="hs-bgg-buy" href="' . esc_url( self::card_image( $preview, 512 ) ) . '" data-hs-lightbox data-card="' . esc_attr( $preview ) . '" data-caption="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $name ) . '">'
				. self::crop( $card, 'hs-bgg-buy__art' )
				. ( $copies > 1 ? '<span class="hs-bgg-buy__count" aria-hidden="true">×' . $copies . '</span>' : '' )
				. '</a></li>';
		}
		$rest = count( $rows ) - count( $shown );
		return $html . ( $rest > 0 ? '<li class="hs-bgg-buys__more">и ещё ' . $rest . '</li>' : '' ) . '</ul>';
	}

	/**
	 * Rating and minion type badges with game icons, then date, turns and patch.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	private static function badges( array $game ): string {
		$badges = '';
		if ( (int) $game['rating'] > 0 ) {
			$badges .= '<li class="hs-bgg-badge hs-bgg-badge--rating"><span class="hs-bgg-badge__crown" aria-hidden="true"></span>'
				. '<span class="screen-reader-text">Рейтинг </span>' . esc_html( number_format( (int) $game['rating'], 0, ',', "\u{00A0}" ) ) . '</li>';
		}
		$tribe = self::TRIBES[ (string) $game['tribe'] ] ?? null;
		if ( null !== $tribe ) {
			$badges .= '<li class="hs-bgg-badge hs-bgg-badge--tribe">' . self::crop( $tribe[1], 'hs-bgg-badge__art' )
				. '<span class="screen-reader-text">Основной тип существ: </span>' . esc_html( $tribe[0] ) . '</li>';
		}
		$meta = array( '<time datetime="' . esc_attr( gmdate( 'c', (int) $game['played_at'] ) ) . '">' . esc_html( self::date( (int) $game['played_at'] ) ) . '</time>', esc_html( self::turns( (int) $game['turns'] ) ) );
		if ( '' !== $game['patch'] ) {
			$meta[] = 'патч ' . esc_html( (string) $game['patch'] );
		}
		return '<div class="hs-bgg-badges">' . ( '' !== $badges ? '<ul>' . $badges . '</ul>' : '' )
			. '<p class="hs-bgg-meta">' . implode( ' · ', $meta ) . '</p></div>';
	}

	/**
	 * Square art cropped past the white margins some HearthstoneJSON art has.
	 *
	 * @param string $card   Card id.
	 * @param string $styles Wrapper class.
	 */
	private static function crop( string $card, string $styles ): string {
		return '<span class="hs-bgg-crop ' . esc_attr( $styles ) . '"><img src="' . esc_url( self::art( $card ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>';
	}

	/**
	 * Tavern tier shield from the game.
	 *
	 * @param int $tier Tier 1–7.
	 * @param int $size Display height.
	 */
	private static function tier_icon( int $tier, int $size ): string {
		$tier = max( 1, min( 7, $tier ) );
		return '<img class="hs-bgg-tier-icon" src="' . esc_url( HS_BG_Games_Page::asset( 'tier' . $tier . '.webp' ) ) . '" alt="" width="' . (int) round( $size * 129 / 134 ) . '" height="' . $size . '" decoding="async">';
	}

	/**
	 * «ход 6», «ходы 8–14» or empty for a tier skipped in one turn.
	 *
	 * @param array<string, mixed> $tier Stored tier record.
	 */
	private static function turn_range( array $tier ): string {
		$from = (int) $tier['from'];
		$to   = (int) $tier['to'];
		if ( $from < 1 || $to < $from ) {
			return '';
		}
		return $from === $to ? 'ход ' . $from : 'ходы ' . $from . '–' . $to;
	}

	/**
	 * Valid chronomal picks of a stored game.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 * @return list<array{tier: int, id: string}>
	 */
	private static function picks( array $game ): array {
		$picks = array();
		foreach ( is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array() as $pick ) {
			if ( is_array( $pick ) && is_string( $pick['id'] ?? null ) && is_int( $pick['tier'] ?? null ) ) {
				$picks[] = array(
					'tier' => $pick['tier'],
					'id'   => $pick['id'],
				);
			}
		}
		return $picks;
	}

	/**
	 * Hero portrait; skins use the base hero art, like the name.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 * @param int                  $size Display size.
	 */
	private static function hero_image( array $game, int $size ): string {
		$hero = (string) preg_replace( '/_SKIN_[A-Za-z0-9]+$/D', '', (string) $game['hero'] );
		return '<span class="hs-bgg-crop hs-bgg-hero hs-bgg-hero--' . $size . '"><img src="' . esc_url( self::art( $hero ) ) . '" alt="" width="' . $size . '" height="' . $size . '" decoding="async"></span>';
	}

	/**
	 * Hero name or a neutral fallback.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function hero_name( array $game ): string {
		$name = HS_BG_Games_Catalog::name( (string) $game['hero'] );
		return '' === $name ? 'Герой' : $name;
	}

	/**
	 * Previous/next links and page numbers.
	 *
	 * @param int                  $page   Current page.
	 * @param int                  $pages  Page count.
	 * @param array<string, mixed> $filter Active filter.
	 */
	private static function pager( int $page, int $pages, array $filter ): string {
		if ( $pages < 2 ) {
			return '';
		}
		$html = '<nav class="hs-bgg-pager" aria-label="Страницы ленты"><ul>';
		for ( $number = 1; $number <= $pages; $number++ ) {
			$html .= $number === $page
				? '<li><span aria-current="page">' . $number . '</span></li>'
				: '<li><a href="' . esc_url( HS_BG_Games_Filters::url( $filter, $number ) ) . '">' . $number . '</a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * Newspaper content frame around a page body; the root tells the script where rendered cards live.
	 *
	 * @param string $body Escaped page body.
	 */
	private static function frame( string $body ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-bg-games" class="hs-bgg" data-card-base="' . esc_url( self::CARD_BASE . '256x/' ) . '">' . $body . '</main></div></div></div></div>';
	}

	/**
	 * Local date and time, «5 декабря, 21:52».
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function date( int $timestamp ): string {
		$text = wp_date( 'j F, H:i', $timestamp );
		return false === $text ? '' : $text;
	}

	/**
	 * Name of a chronomal pick; a pick the libraries do not know yet gets a descriptive label.
	 *
	 * @param string $card Card id.
	 */
	private static function chrono_name( string $card ): string {
		$name = HS_BG_Games_Catalog::name( $card );
		if ( '' !== $name ) {
			return $name;
		}
		return false !== strpos( $card, 'HeroPower' ) ? 'Хрономальная сила героя' : 'Хрономальная карта';
	}

	/**
	 * Rendered Battlegrounds card in Russian.
	 *
	 * @param string $card Card id.
	 * @param int    $size 256 or 512.
	 */
	public static function card_image( string $card, int $size ): string {
		return self::CARD_BASE . ( 512 === $size ? '512x/' : '256x/' ) . rawurlencode( $card ) . '.png';
	}

	/**
	 * Square card art.
	 *
	 * @param string $card Card id.
	 */
	public static function art( string $card ): string {
		return self::ART_BASE . rawurlencode( $card ) . '.webp';
	}

	/**
	 * «14 ходов».
	 *
	 * @param int $turns Turn count.
	 */
	private static function turns( int $turns ): string {
		$last = $turns % 10;
		$teen = $turns % 100 >= 11 && $turns % 100 <= 14;
		if ( 1 === $last && ! $teen ) {
			return $turns . ' ход';
		}
		return $turns . ( $last >= 2 && $last <= 4 && ! $teen ? ' хода' : ' ходов' );
	}
}
