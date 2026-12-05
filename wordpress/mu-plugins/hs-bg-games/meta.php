<?php
/**
 * Battlegrounds games: what the stored final boards say about current builds.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds, heroes and chronomal picks counted over the stored games: visible content for the feed and the
 * minion-type pages, which answer «какие сборки сейчас сильны» from real final boards, not from opinion.
 * A minion type with enough games is its own landing page (?type=beast); other selections are not indexed.
 */
final class HS_BG_Games_Meta {

	/** Games a minion type needs before its selection is a landing page. */
	public const MIN_TRIBE = 3;

	/** «Сборка через …» of each minion type. */
	public const THROUGH = array(
		'BEAST'      => 'Зверей',
		'DEMON'      => 'Демонов',
		'DRAGON'     => 'Драконов',
		'ELEMENTAL'  => 'Элементалей',
		'MECH'       => 'Механизмы',
		'MURLOC'     => 'Мурлоков',
		'NAGA'       => 'Наг',
		'PIRATE'     => 'Пиратов',
		'QUILBOAR'   => 'Свинобразов',
		'UNDEAD'     => 'Нежить',
		'ABERRATION' => 'Аберраций',
	);

	/**
	 * Landing page of a request: '' for the feed, a minion type key for its page, null for any other selection.
	 *
	 * @param list<array<string, mixed>> $games  Stored games.
	 * @param array<string, mixed>       $filter Request filter.
	 * @param int                        $page   Feed page.
	 */
	public static function landing( array $games, array $filter, int $page ): ?string {
		if ( 1 !== $page || '' !== $filter['hero'] || $filter['rating'] > 0 ) {
			return null;
		}
		$type = (string) $filter['type'];
		if ( '' === $type ) {
			return '';
		}
		$count = count( array_filter( $games, static fn( array $game ): bool => $game['tribe'] === $type ) );
		return isset( self::THROUGH[ $type ] ) && $count >= self::MIN_TRIBE ? $type : null;
	}

	/**
	 * Patch of the newest game, «37.2», or ''.
	 *
	 * @param list<array<string, mixed>> $games Stored games, newest first.
	 */
	public static function patch( array $games ): string {
		$patch = array() === $games ? '' : (string) ( $games[0]['patch'] ?? '' );
		return 1 === preg_match( '/^\d{1,3}\.\d{1,3}(?:\.\d{1,3})?$/D', $patch ) ? $patch : '';
	}

	/**
	 * «Сборка через Зверей» / «Сборки» for titles.
	 *
	 * @param string $type Minion type key, '' for all.
	 */
	public static function build_name( string $type ): string {
		return isset( self::THROUGH[ $type ] ) ? 'Сборка через ' . self::THROUGH[ $type ] : 'Сборки';
	}

	/**
	 * Counted builds, heroes and picks.
	 *
	 * @param list<array<string, mixed>> $games Games to count.
	 * @return array{games: int, tribes: array<string, array{count: int, rating: int, power: int, minions: list<string>}>, heroes: array<string, int>, picks: array<string, int>, rating: array{0: int, 1: int}}
	 */
	public static function stats( array $games ): array {
		$tribes  = array();
		$heroes  = array();
		$picks   = array();
		$ratings = array();
		foreach ( $games as $game ) {
			$tribe                       = (string) $game['tribe'];
			$tribes[ $tribe ]['games'][] = $game;
			$hero                        = HS_BG_Games_Filters::hero_of( $game );
			$heroes[ $hero ]             = ( $heroes[ $hero ] ?? 0 ) + 1;
			foreach ( is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array() as $pick ) {
				$card           = HS_BG_Games_Catalog::preview_id( (string) ( $pick['id'] ?? '' ) );
				$picks[ $card ] = ( $picks[ $card ] ?? 0 ) + 1;
			}
			if ( (int) $game['rating'] > 0 ) {
				$ratings[] = (int) $game['rating'];
			}
		}
		$summary = array();
		foreach ( $tribes as $tribe => $group ) {
			$summary[ $tribe ] = self::tribe( $group['games'] );
		}
		uasort( $summary, static fn( array $left, array $right ): int => $right['count'] <=> $left['count'] );
		arsort( $heroes );
		arsort( $picks );
		return array(
			'games'  => count( $games ),
			'tribes' => $summary,
			'heroes' => $heroes,
			'picks'  => $picks,
			'rating' => array() === $ratings ? array( 0, 0 ) : array( min( $ratings ), max( $ratings ) ),
		);
	}

	/**
	 * One minion type: games, average rating and final strength, and its most frequent final minions.
	 *
	 * @param list<array<string, mixed>> $games Games of the type.
	 * @return array{count: int, rating: int, power: int, minions: list<string>}
	 */
	private static function tribe( array $games ): array {
		$ratings = array();
		$powers  = array();
		$minions = array();
		foreach ( $games as $game ) {
			if ( (int) $game['rating'] > 0 ) {
				$ratings[] = (int) $game['rating'];
			}
			$power = 0;
			foreach ( is_array( $game['final'] ?? null ) ? $game['final'] : array() as $minion ) {
				$power += (int) ( $minion['a'] ?? 0 ) + (int) ( $minion['h'] ?? 0 );
				$card   = HS_BG_Games_Catalog::preview_id( (string) ( $minion['id'] ?? '' ) );
				// A card counts once per board: «in how many final boards», not how many copies.
				$minions[ $card ][ (string) $game['id'] ] = true;
			}
			$powers[] = $power;
		}
		$minions = array_map( 'count', $minions );
		arsort( $minions );
		return array(
			'count'   => count( $games ),
			'rating'  => (int) round( array_sum( $ratings ) / max( 1, count( $ratings ) ) ),
			'power'   => (int) round( array_sum( $powers ) / max( 1, count( $powers ) ) ),
			'minions' => array_slice( array_map( 'strval', array_keys( $minions ) ), 0, 3 ),
		);
	}

	/**
	 * Visible summary under the feed (all builds) or a minion-type page (that build).
	 *
	 * @param list<array<string, mixed>> $all  Every stored game.
	 * @param string                     $type Minion type of the landing page, '' for the feed.
	 */
	public static function section( array $all, string $type ): string {
		$games = '' === $type ? $all : array_values( array_filter( $all, static fn( array $game ): bool => $game['tribe'] === $type ) );
		if ( count( $games ) < self::MIN_TRIBE ) {
			return '';
		}
		$stats = self::stats( $games );
		$patch = self::patch( $all );
		$title = '' === $type ? 'Сборки' . ( '' !== $patch ? ' патча ' . $patch : '' ) . ' по финальным столам' : self::build_name( $type ) . ': что стоит в финальных столах';
		$html  = '<section class="hs-bgg-section hs-bgg-builds" id="meta"><h2 class="hs-bgg-section__title">' . esc_html( $title ) . '</h2>'
			. '<p class="hs-bgg-builds__lead">' . esc_html( self::lead( $stats, $type ) ) . '</p>'
			. '<div class="hs-bgg-builds__grid">'
			. ( '' === $type ? self::tribes_table( $stats ) : self::minions_list( $stats['tribes'][ $type ]['minions'] ?? array(), $stats['tribes'][ $type ] ?? null ) )
			. self::ranked( 'Чаще всего герои', $stats['heroes'], $type, 'hero' )
			. self::ranked( 'Чаще всего хрономальные карты', $stats['picks'], $type, 'pick' )
			. '</div>' . self::guides() . '</section>';
		return $html;
	}

	/**
	 * One factual sentence about the counted games.
	 *
	 * @param array<string, mixed> $stats Counted stats.
	 * @param string               $type  Minion type, '' for all.
	 */
	private static function lead( array $stats, string $type ): string {
		$count = $stats['games'] . ' ' . HS_BG_Games_Figures::plural( $stats['games'], 'финальный стол', 'финальных стола', 'финальных столов' );
		$range = $stats['rating'][0] > 0 ? 'рейтинг игроков от ' . number_format( $stats['rating'][0], 0, ',', "\u{00A0}" ) . ' до ' . number_format( $stats['rating'][1], 0, ',', "\u{00A0}" ) : '';
		if ( '' !== $type ) {
			return 'В ленте ' . $count . ' со сборкой через ' . self::THROUGH[ $type ] . ( '' !== $range ? ', ' . $range : '' ) . '.';
		}
		$top = array();
		foreach ( array_slice( $stats['tribes'], 0, 3, true ) as $tribe => $row ) {
			if ( isset( self::THROUGH[ $tribe ] ) ) {
				$top[] = self::THROUGH[ $tribe ] . ' (' . self::share( $row['count'], $stats['games'] ) . ')';
			}
		}
		return 'В ленте ' . $count . ( '' !== $range ? ', ' . $range : '' ) . '.' . ( array() !== $top ? ' Чаще всего встречаются сборки через ' . implode( ', ', $top ) . '.' : '' );
	}

	/**
	 * Every minion type with its share, average rating, final strength and key minions; types with a page link to it.
	 *
	 * @param array<string, mixed> $stats Counted stats.
	 */
	private static function tribes_table( array $stats ): string {
		$rows = '';
		foreach ( $stats['tribes'] as $tribe => $row ) {
			$label = HS_BG_Games_Render::TRIBES[ $tribe ][0] ?? '';
			if ( '' === $label ) {
				continue;
			}
			$name  = isset( self::THROUGH[ $tribe ] ) && $row['count'] >= self::MIN_TRIBE
				? '<a href="' . esc_url(
					HS_BG_Games_Filters::url(
						array(
							'hero'   => '',
							'type'   => $tribe,
							'rating' => 0,
						)
					)
				) . '">' . esc_html( $label ) . '</a>'
				: esc_html( $label );
			$rows .= '<tr><th scope="row">' . $name . '</th><td>' . esc_html( self::share( $row['count'], $stats['games'] ) ) . '</td>'
				. '<td>' . esc_html( number_format( $row['rating'], 0, ',', "\u{00A0}" ) ) . '</td><td>' . esc_html( number_format( $row['power'], 0, ',', "\u{00A0}" ) ) . '</td>'
				. '<td>' . esc_html( implode( ', ', array_filter( array_map( array( HS_BG_Games_Catalog::class, 'name' ), $row['minions'] ) ) ) ) . '</td></tr>';
		}
		return '<div class="hs-bgg-builds__block hs-bgg-builds__block--wide"><h3 class="hs-bgg-label">Типы существ в финальных столах</h3>'
			. '<div class="hs-bgg-builds__scroll"><table class="hs-bgg-builds__table"><thead><tr><th scope="col">Тип</th><th scope="col">Доля</th><th scope="col">Средний рейтинг</th><th scope="col">Сила стола</th><th scope="col">Ключевые существа</th></tr></thead><tbody>'
			. $rows . '</tbody></table></div></div>';
	}

	/**
	 * Key minions of one build with art; the card shows on hover.
	 *
	 * @param array<int, string>        $minions Card ids.
	 * @param array<string, mixed>|null $row     Counted row of the type.
	 * @phpstan-param list<string> $minions
	 */
	private static function minions_list( array $minions, ?array $row ): string {
		$items = '';
		foreach ( $minions as $card ) {
			$name = HS_BG_Games_Catalog::name( $card );
			if ( '' !== $name ) {
				$items .= '<li data-card="' . esc_attr( $card ) . '" tabindex="0">' . HS_BG_Games_Render::crop( $card, 'hs-bgg-builds__art' ) . '<span>' . esc_html( $name ) . '</span></li>';
			}
		}
		$note = null === $row ? '' : '<p class="hs-bgg-builds__note">Средний рейтинг ' . esc_html( number_format( (int) $row['rating'], 0, ',', "\u{00A0}" ) ) . ', сила стола ' . esc_html( number_format( (int) $row['power'], 0, ',', "\u{00A0}" ) ) . '.</p>';
		return '<div class="hs-bgg-builds__block"><h3 class="hs-bgg-label">Ключевые существа</h3><ol class="hs-bgg-builds__list">' . $items . '</ol>' . $note . '</div>';
	}

	/**
	 * Top heroes or chronomal picks with how many final boards they appear in.
	 *
	 * @param string             $label  Heading.
	 * @param array<string, int> $counts Card id => games.
	 * @param string             $type   Minion type of the page, '' for all.
	 * @param string             $kind   hero|pick.
	 */
	private static function ranked( string $label, array $counts, string $type, string $kind ): string {
		$items = '';
		foreach ( array_slice( $counts, 0, 5, true ) as $card => $count ) {
			$card   = (string) $card;
			$name   = 'hero' === $kind ? HS_BG_Games_Render::hero_name( array( 'hero' => $card ) ) : HS_BG_Games_Render::chrono_name( $card );
			$text   = '<span>' . esc_html( $name ) . '</span><span class="hs-bgg-builds__count">' . (int) $count . '</span>';
			$link   = 'hero' === $kind ? HS_BG_Games_Filters::url(
				array(
					'hero'   => $card,
					'type'   => $type,
					'rating' => 0,
				)
			) : '';
			$items .= '<li data-card="' . esc_attr( $card ) . '"' . ( '' === $link ? ' tabindex="0"' : '' ) . '>' . HS_BG_Games_Render::crop( $card, 'hs-bgg-builds__art' )
				. ( '' === $link ? $text : '<a href="' . esc_url( $link ) . '">' . $text . '</a>' ) . '</li>';
		}
		return '' === $items ? '' : '<div class="hs-bgg-builds__block"><h3 class="hs-bgg-label">' . esc_html( $label ) . '</h3><ol class="hs-bgg-builds__list">' . $items . '</ol></div>';
	}

	/** Links to the strategy and hero guides of the site. */
	private static function guides(): string {
		$links = array();
		foreach ( array(
			'gajdy-po-strategijam-polej-srazhenij' => 'гайды по стратегиям',
			'gajdy-geroi-polej-srazhenij'          => 'гайды по героям',
		) as $slug => $label ) {
			$category = get_category_by_slug( $slug );
			if ( $category instanceof WP_Term ) {
				$links[] = '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">' . esc_html( $label ) . '</a>';
			}
		}
		return array() === $links ? '' : '<p class="hs-bgg-builds__guides">Как играть эти сборки и героев, разбираем в разделах ' . implode( ' и ', $links ) . '.</p>';
	}

	/**
	 * «18%».
	 *
	 * @param int $part  Part.
	 * @param int $whole Whole.
	 */
	private static function share( int $part, int $whole ): string {
		return (string) (int) round( $part / max( 1, $whole ) * 100 ) . '%';
	}
}
