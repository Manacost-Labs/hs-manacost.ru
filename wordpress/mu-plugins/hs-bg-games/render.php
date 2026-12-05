<?php
/**
 * Battlegrounds games: markup of the feed, a game page, a board and a minion.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure HTML builders. Every value is escaped where it is printed.
 *
 * A minion is layered like the in-game token (see Zulut30/buildbgframe): taunt shield,
 * oval portrait, stone or golden frame, legendary dragon, divine shield, keyword icon
 * and the attack/health numbers on the frame. Boards sit on a dark table panel.
 */
final class HS_BG_Games_Render {

	private const ART_BASE    = 'https://art.hearthstonejson.com/v1/256x/';
	private const CARD_BASE   = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/';
	private const REPLAY_BASE = 'https://replays.firestoneapp.com/?reviewId=';
	private const MAX_CHIPS   = 24;

	/** Russian labels of the dominant minion type. */
	private const TRIBES = array(
		'BEAST'      => 'звери',
		'DEMON'      => 'демоны',
		'DRAGON'     => 'драконы',
		'ELEMENTAL'  => 'элементали',
		'MECH'       => 'механизмы',
		'MURLOC'     => 'мурлоки',
		'NAGA'       => 'наги',
		'PIRATE'     => 'пираты',
		'QUILBOAR'   => 'свинобразы',
		'UNDEAD'     => 'нежить',
		'ALL'        => 'все типы',
		'ABERRATION' => 'аберрации',
	);

	/** Spoken keywords of a minion, by stored flag. */
	private const KEYWORDS = array(
		'g' => 'золотое',
		't' => 'провокация',
		's' => 'божественный щит',
		'd' => 'предсмертный хрип',
		'v' => 'яд',
		'r' => 'перерождение',
		'w' => 'неистовство ветра',
		'm' => 'ранено',
	);

	/**
	 * Feed page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $games   Games of this page.
	 * @param int                        $page    Current page number.
	 * @param int                        $pages   Page count.
	 * @param int                        $updated Last import time.
	 */
	public static function page( array $games, int $page, int $pages, int $updated ): string {
		$html = '<header class="hs-bgg__head"><h1 class="hs-bgg__title">Игры на Полях сражений</h1>'
			. '<p class="hs-bgg__lead">Свежие партии сильных игроков: герой, хрономальные карты и итоговый стол. '
			. 'Нажмите на игру, чтобы увидеть, как стол собирался на каждом уровне таверны.</p>'
			. ( $updated > 0 ? '<p class="hs-bgg__updated">Обновлено ' . esc_html( self::date( $updated ) ) . '</p>' : '' )
			. '</header>';
		if ( array() === $games ) {
			$html .= '<p class="hs-bgg__empty">Партии загружаются. Загляните через несколько минут.</p>';
		} else {
			$html .= '<ol class="hs-bgg__list">';
			foreach ( $games as $game ) {
				$html .= '<li>' . self::card( $game ) . '</li>';
			}
			$html .= '</ol>' . self::pager( $page, $pages );
		}
		return self::frame( $html . '<p class="hs-bgg__source">Партии из архива Firestone, данные — API KolodaHearthstone, арт карт — HearthstoneJSON.</p>' );
	}

	/**
	 * One feed item: hero, final board and chronomal cards; the whole card opens the game page.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function card( array $game ): string {
		$picks = self::picks( $game );
		return '<article class="hs-bgg-card">'
			. '<div class="hs-bgg-card__top">' . self::hero_image( $game, 64 )
			. '<div class="hs-bgg-card__who"><h2 class="hs-bgg-card__name"><a class="hs-bgg-card__link" href="' . esc_url( HS_BG_Games_Page::game_url( (string) $game['id'] ) ) . '">'
			. esc_html( self::hero_name( $game ) ) . '<span class="screen-reader-text"> — путь к итоговому столу</span></a></h2>'
			. '<p class="hs-bgg-meta">' . self::meta( $game ) . '</p></div></div>'
			. '<div class="hs-bgg-card__body">'
			. '<div class="hs-bgg-card__board"><h3 class="screen-reader-text">Итоговый стол</h3>' . self::table( is_array( $game['final'] ) ? $game['final'] : array(), 'final' ) . '</div>'
			. '<div class="hs-bgg-card__chrono"><h3 class="hs-bgg-label">Хрономальные карты</h3>' . self::tiles( $picks ) . '</div>'
			. '</div>'
			. '<p class="hs-bgg-card__cta" aria-hidden="true">Путь к столу по уровням таверны <span>→</span></p>'
			. '</article>';
	}

	/**
	 * Game page: hero, chronomal cards, final board and the board on every tavern tier.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function game( array $game ): string {
		$picks = self::picks( $game );
		$html  = '<p class="hs-bgg-back"><a href="' . esc_url( HS_BG_Games_Page::url() ) . '">← Все игры на Полях сражений</a></p>'
			. '<header class="hs-bgg-game__head">' . self::hero_image( $game, 96 )
			. '<div><h1 class="hs-bgg__title">' . esc_html( self::hero_name( $game ) ) . ': путь к итоговому столу</h1>'
			. '<p class="hs-bgg-meta">' . self::meta( $game ) . '</p>'
			. '<p class="hs-bgg-game__replay"><a href="' . esc_url( self::REPLAY_BASE . rawurlencode( (string) $game['id'] ) ) . '" rel="nofollow noopener" target="_blank">Смотреть реплей в Firestone<span class="screen-reader-text"> (откроется в новой вкладке)</span></a></p>'
			. '</div></header>';

		$html .= '<section class="hs-bgg-section"><h2 class="hs-bgg-section__title">Итоговый стол</h2>'
			. self::table( is_array( $game['final'] ) ? $game['final'] : array(), 'final' ) . '</section>';

		$html .= '<section class="hs-bgg-section"><h2 class="hs-bgg-section__title">Хрономальные карты</h2>'
			. ( array() === $picks ? '<p class="hs-bgg-none">В этой игре хрономальные карты не выбирались.</p>' : self::cards( $picks ) ) . '</section>';

		$tiers = is_array( $game['tiers'] ) ? $game['tiers'] : array();
		if ( array() !== $tiers ) {
			$html .= '<section class="hs-bgg-section"><h2 class="hs-bgg-section__title">Путь к столу по уровням таверны</h2><ol class="hs-bgg-tiers">';
			foreach ( $tiers as $tier ) {
				$html .= self::tier( $tier, $picks );
			}
			$html .= '</ol></section>';
		}
		return self::frame( $html );
	}

	/**
	 * One tavern tier: turns, the board at the end of the tier and what was bought on it.
	 *
	 * @param array<string, mixed>               $tier  Stored tier record.
	 * @param list<array{tier: int, id: string}> $picks Chronomal picks of the game.
	 */
	private static function tier( array $tier, array $picks ): string {
		$number = (int) $tier['tier'];
		$from   = (int) $tier['from'];
		$to     = (int) $tier['to'];
		$turns  = '';
		if ( $from > 0 && $to >= $from ) {
			$turns = $from === $to ? 'ход ' . $from : 'ходы ' . $from . '–' . $to;
		}
		$html = '<li class="hs-bgg-tier"><h3 class="hs-bgg-tier__title"><span class="hs-bgg-tier__badge" aria-hidden="true">' . $number . '</span>'
			. 'Таверна ' . $number . ( '' !== $turns ? ' <span class="hs-bgg-tier__turns">' . esc_html( $turns ) . '</span>' : '' ) . '</h3>';

		if ( is_array( $tier['board'] ) && array() !== $tier['board'] ) {
			$caption = (int) $tier['turn'] > 0 && (int) $tier['turn'] !== $to ? 'Стол на ' . (int) $tier['turn'] . '-м ходу' : '';
			$html   .= self::table( $tier['board'], 'tier' ) . ( '' !== $caption ? '<p class="hs-bgg-tier__note">' . esc_html( $caption ) . '</p>' : '' );
		} elseif ( $from > 0 && $to < $from ) {
			$html .= '<p class="hs-bgg-tier__note">Таверну сразу повысили дальше.</p>';
		} else {
			$html .= '<p class="hs-bgg-tier__note">Стол на этом уровне не записан.</p>';
		}

		$chrono = array_values( array_filter( $picks, static fn( array $pick ): bool => (int) $pick['tier'] === $number ) );
		if ( array() !== $chrono ) {
			$html .= '<div class="hs-bgg-tier__line"><h4 class="hs-bgg-label">Хрономальная таверна</h4>' . self::tiles( $chrono, false ) . '</div>';
		}
		foreach ( array(
			'Куплены существа'   => $tier['minions'],
			'Куплены заклинания' => $tier['spells'],
		) as $label => $rows ) {
			$list = self::chips( $rows );
			if ( '' !== $list ) {
				$html .= '<div class="hs-bgg-tier__line"><h4 class="hs-bgg-label">' . esc_html( $label ) . '</h4>' . $list . '</div>';
			}
		}
		return $html . '</li>';
	}

	/**
	 * A board on the dark table panel.
	 *
	 * @param array<int, mixed> $minions Stored minions.
	 * @param string            $size    final|tier.
	 */
	public static function table( array $minions, string $size ): string {
		$html = '<div class="hs-bgg-table hs-bgg-table--' . esc_attr( $size ) . '"><ul class="hs-bgg-board">';
		foreach ( $minions as $minion ) {
			if ( is_array( $minion ) ) {
				$html .= self::minion( $minion );
			}
		}
		return $html . '</ul></div>';
	}

	/**
	 * One minion token.
	 *
	 * @param array<string, mixed> $minion Stored minion.
	 */
	public static function minion( array $minion ): string {
		$card    = (string) $minion['id'];
		$attack  = (int) $minion['a'];
		$health  = (int) $minion['h'];
		$flags   = (string) $minion['f'];
		$name    = HS_BG_Games_Catalog::name( $card );
		$name    = '' === $name ? 'Существо' : $name;
		$base    = HS_BG_Games_Catalog::stats( $card );
		$classes = array( 'hs-bgg-m' );
		foreach ( str_split( $flags ) as $flag ) {
			if ( false !== strpos( 'gtslr', $flag ) ) {
				$classes[] = 'is-' . $flag;
			}
		}
		$icon = '';
		foreach ( array( 'd', 'v', 'x' ) as $flag ) {
			if ( false !== strpos( $flags, $flag ) ) {
				$icon = $flag;
				break;
			}
		}
		$spoken = array( $name, $attack . ' атаки, ' . $health . ' здоровья' );
		foreach ( self::KEYWORDS as $flag => $word ) {
			if ( false !== strpos( $flags, $flag ) ) {
				$spoken[] = $word;
			}
		}
		$attack_text  = self::stat( $attack );
		$health_text  = self::stat( $health );
		$attack_state = ( null !== $base && $attack > $base[0] ? ' is-up' : '' ) . ( strlen( $attack_text ) > 3 ? ' is-long' : '' );
		$health_state = ( false !== strpos( $flags, 'm' ) ? ' is-down' : ( null !== $base && $health > $base[1] ? ' is-up' : '' ) ) . ( strlen( $health_text ) > 3 ? ' is-long' : '' );

		return '<li class="' . esc_attr( implode( ' ', $classes ) ) . '" title="' . esc_attr( $name . ' — ' . $attack . '/' . $health ) . '">'
			. '<span class="hs-bgg-m__art"><img src="' . esc_url( self::art( $card ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>'
			. '<span class="hs-bgg-m__frame" aria-hidden="true"></span>'
			. ( '' !== $icon ? '<span class="hs-bgg-m__icon hs-bgg-m__icon--' . esc_attr( $icon ) . '" aria-hidden="true"></span>' : '' )
			. '<span class="hs-bgg-m__stat hs-bgg-m__stat--atk' . $attack_state . '" aria-hidden="true">' . esc_html( $attack_text ) . '</span>'
			. '<span class="hs-bgg-m__stat hs-bgg-m__stat--hp' . $health_state . '" aria-hidden="true">' . esc_html( $health_text ) . '</span>'
			. '<span class="screen-reader-text">' . esc_html( implode( ', ', $spoken ) ) . '</span>'
			. '</li>';
	}

	/**
	 * Chronomal picks as art tiles: large square art, name and the tier.
	 *
	 * @param list<array{tier: int, id: string}> $picks     Picks.
	 * @param bool                               $with_tier Whether to print the tier under the name.
	 */
	private static function tiles( array $picks, bool $with_tier = true ): string {
		if ( array() === $picks ) {
			return '<p class="hs-bgg-none">Не выбирались</p>';
		}
		$html = '<ul class="hs-bgg-tiles">';
		foreach ( $picks as $pick ) {
			$card  = (string) $pick['id'];
			$name  = HS_BG_Games_Catalog::name( $card );
			$html .= '<li class="hs-bgg-tile"><img class="hs-bgg-tile__art" src="' . esc_url( self::art( $card ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async">'
				. '<span class="hs-bgg-tile__name">' . esc_html( '' === $name ? 'Хрономальная карта' : $name ) . '</span>'
				. ( $with_tier ? '<span class="hs-bgg-tile__tier">таверна ' . (int) $pick['tier'] . '</span>' : '' )
				. '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Chronomal picks as full rendered cards (game page).
	 *
	 * @param list<array{tier: int, id: string}> $picks Picks.
	 */
	private static function cards( array $picks ): string {
		$html = '<ul class="hs-bgg-cards">';
		foreach ( $picks as $pick ) {
			$card  = (string) $pick['id'];
			$name  = HS_BG_Games_Catalog::name( $card );
			$html .= '<li class="hs-bgg-cards__item"><img src="' . esc_url( self::CARD_BASE . rawurlencode( $card ) . '.png' ) . '" alt="' . esc_attr( '' === $name ? 'Хрономальная карта' : $name ) . '" width="256" height="388" loading="lazy" decoding="async">'
				. '<span class="hs-bgg-cards__tier">Таверна ' . (int) $pick['tier'] . '</span></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Purchases as small art chips with copies.
	 *
	 * @param mixed $rows Stored [card id, copies] list.
	 */
	private static function chips( $rows ): string {
		$rows  = is_array( $rows ) ? array_values( array_filter( $rows, static fn( $row ): bool => is_array( $row ) && isset( $row[0], $row[1] ) ) ) : array();
		$shown = array_slice( $rows, 0, self::MAX_CHIPS );
		if ( array() === $shown ) {
			return '';
		}
		$html = '<ul class="hs-bgg-chips">';
		foreach ( $shown as $row ) {
			$name  = HS_BG_Games_Catalog::name( (string) $row[0] );
			$html .= '<li class="hs-bgg-chip"><img class="hs-bgg-chip__art" src="' . esc_url( self::art( (string) $row[0] ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async">'
				. '<span>' . esc_html( '' === $name ? 'Карта' : $name ) . '</span>'
				. ( (int) $row[1] > 1 ? '<span class="hs-bgg-chip__count">×' . (int) $row[1] . '</span>' : '' ) . '</li>';
		}
		$rest = count( $rows ) - count( $shown );
		return $html . ( $rest > 0 ? '<li class="hs-bgg-chip hs-bgg-chip--more">и ещё ' . $rest . '</li>' : '' ) . '</ul>';
	}

	/**
	 * Hero portrait; skins use the base hero art, like the name.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 * @param int                  $size Display size.
	 */
	private static function hero_image( array $game, int $size ): string {
		$hero = (string) preg_replace( '/_SKIN_[A-Za-z0-9]+$/D', '', (string) $game['hero'] );
		return '<img class="hs-bgg-hero" src="' . esc_url( self::art( $hero ) ) . '" alt="" width="' . $size . '" height="' . $size . '" decoding="async">';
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
	 * Date, rating, turns, minion type and patch.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	private static function meta( array $game ): string {
		$meta  = array( '<time datetime="' . esc_attr( gmdate( 'c', (int) $game['played_at'] ) ) . '">' . esc_html( self::date( (int) $game['played_at'] ) ) . '</time>' );
		$tribe = self::TRIBES[ (string) $game['tribe'] ] ?? '';
		if ( (int) $game['rating'] > 0 ) {
			$meta[] = 'рейтинг ' . esc_html( number_format( (int) $game['rating'], 0, ',', "\u{00A0}" ) );
		}
		$meta[] = esc_html( self::turns( (int) $game['turns'] ) );
		if ( '' !== $tribe ) {
			$meta[] = esc_html( $tribe );
		}
		if ( '' !== $game['patch'] ) {
			$meta[] = 'патч ' . esc_html( (string) $game['patch'] );
		}
		return implode( ' · ', $meta );
	}

	/**
	 * Previous/next links and page numbers.
	 *
	 * @param int $page  Current page.
	 * @param int $pages Page count.
	 */
	private static function pager( int $page, int $pages ): string {
		if ( $pages < 2 ) {
			return '';
		}
		$html = '<nav class="hs-bgg-pager" aria-label="Страницы ленты"><ul>';
		for ( $number = 1; $number <= $pages; $number++ ) {
			$html .= $number === $page
				? '<li><span aria-current="page">' . $number . '</span></li>'
				: '<li><a href="' . esc_url( HS_BG_Games_Page::url( $number ) ) . '">' . $number . '</a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * Newspaper content frame around a page body.
	 *
	 * @param string $body Escaped page body.
	 */
	private static function frame( string $body ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-bg-games" class="hs-bgg">' . $body . '</main></div></div></div></div>';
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
	 * Local date and time, «5 декабря, 21:52».
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function date( int $timestamp ): string {
		$text = wp_date( 'j F, H:i', $timestamp );
		return false === $text ? '' : $text;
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
	 * Stat as shown on the frame: 1047 → 1k, 1234 → 1,2k.
	 *
	 * @param int $value Stat.
	 */
	public static function stat( int $value ): string {
		if ( $value < 1000 ) {
			return (string) $value;
		}
		$short = round( $value / 1000, $value < 10000 ? 1 : 0 );
		return str_replace( '.', ',', rtrim( rtrim( number_format( $short, 1, '.', '' ), '0' ), '.' ) ) . 'k';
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
